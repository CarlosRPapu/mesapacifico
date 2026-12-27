<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\OrderRound;
use App\Models\Product;
use App\Models\PushSubscription;
use App\Models\Restaurant;
use App\Models\RestaurantTable;
use App\Models\Subscription;
use App\Models\TableSession;
use App\Models\User;
use App\Notifications\BusinessPushNotification;
use App\Services\OrderCreationService;
use App\Services\PushNotificationService;
use GuzzleHttp\Psr7\Request as HttpRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Minishlink\WebPush\MessageSentReport;
use Mockery;
use NotificationChannels\WebPush\Events\NotificationSent;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;
use Tests\TestCase;

class PushNotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.auto_notify' => false,
            'services.whatsapp.payment_alerts' => false,
            'webpush.vapid.public_key' => 'test-public-key',
            'webpush.vapid.private_key' => 'test-private-key',
        ]);
    }

    private function makeRestaurant(string $name = 'Mesa Pacífico'): Restaurant
    {
        $business = Business::query()->create([
            'name' => $name,
            'slug' => str()->slug($name).'-'.uniqid(),
            'type' => 'restaurant',
            'active' => true,
        ]);

        Subscription::query()->create([
            'business_id' => $business->id,
            'plan_name' => 'basic',
            'billing_cycle' => 'monthly',
            'amount' => 0,
            'starts_at' => now()->subDay()->toDateString(),
            'ends_at' => now()->addDays(30)->toDateString(),
            'status' => 'active',
        ]);

        return Restaurant::query()->create([
            'business_id' => $business->id,
            'status' => 'open',
            'delivery_paused' => false,
        ]);
    }

    private function makeUser(Restaurant $restaurant, string $role): User
    {
        return User::query()->create([
            'business_id' => $restaurant->business_id,
            'name' => ucfirst($role),
            'email' => $role.'-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'pin_hash' => Hash::make('0000'),
            'role' => $role,
            'active' => true,
        ]);
    }

    private function makeSubscription(User $user, string $suffix = 'a'): PushSubscription
    {
        $subscription = $user->updatePushSubscription(
            'https://push.example/'.$suffix.'-'.uniqid(),
            'p256dh-'.$suffix,
            'auth-'.$suffix,
            'aes128gcm',
        );

        $subscription->forceFill([
            'user_id' => $user->id,
            'role' => $user->role,
            'tenant_id' => $user->business_id,
        ])->save();

        return $subscription->fresh();
    }

    public function test_status_reports_configuration_and_subscription_metadata(): void
    {
        $restaurant = $this->makeRestaurant();
        $owner = $this->makeUser($restaurant, User::ROLE_OWNER);
        $subscription = $this->makeSubscription($owner);

        $response = $this->actingAs($owner)
            ->withSession(['pin_verified' => true, 'pin_verified_at' => now()->timestamp])
            ->getJson(route('push.status'))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('status.configured', true)
            ->assertJsonPath('status.publicKey', 'test-public-key')
            ->assertJsonPath('status.subscriptionCount', 1)
            ->assertJsonPath('status.hasSubscription', true)
            ->assertJsonPath('status.subscriptions.0.endpoint', $subscription->endpoint)
            ->assertJsonPath('status.subscriptions.0.role', User::ROLE_OWNER)
            ->assertJsonPath('status.subscriptions.0.tenant_id', $restaurant->business_id)
            ->assertJsonPath('status.subscriptions.0.active', true);

        $this->assertNotNull($response->json('status.subscriptions.0.id'));
    }

    public function test_subscription_is_saved_with_user_role_tenant_and_can_be_removed(): void
    {
        $restaurant = $this->makeRestaurant();
        $waiter = $this->makeUser($restaurant, User::ROLE_WAITER);
        $endpoint = 'https://push.example/device-'.uniqid();

        $this->actingAs($waiter)
            ->withSession(['pin_verified' => true, 'pin_verified_at' => now()->timestamp])
            ->postJson(route('push.store'), [
                'endpoint' => $endpoint,
                'keys' => ['p256dh' => 'p256dh-value', 'auth' => 'auth-value'],
                'contentEncoding' => 'aes128gcm',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('status.subscriptionCount', 1)
            ->assertJsonPath('status.subscriptions.0.role', User::ROLE_WAITER)
            ->assertJsonPath('status.subscriptions.0.tenant_id', $restaurant->business_id);

        $this->assertDatabaseHas('push_subscriptions', [
            'endpoint' => $endpoint,
            'user_id' => $waiter->id,
            'role' => User::ROLE_WAITER,
            'tenant_id' => $restaurant->business_id,
        ]);

        $this->actingAs($waiter)
            ->withSession(['pin_verified' => true, 'pin_verified_at' => now()->timestamp])
            ->deleteJson(route('push.destroy'), ['endpoint' => $endpoint])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('status.subscriptionCount', 0);

        $this->assertDatabaseMissing('push_subscriptions', ['endpoint' => $endpoint]);
    }

    public function test_store_rejects_insecure_endpoint_and_invalid_encoding(): void
    {
        $restaurant = $this->makeRestaurant();
        $owner = $this->makeUser($restaurant, User::ROLE_OWNER);

        $this->actingAs($owner)
            ->withSession(['pin_verified' => true, 'pin_verified_at' => now()->timestamp])
            ->postJson(route('push.store'), [
                'endpoint' => 'http://insecure.example/device',
                'keys' => ['p256dh' => 'p256dh-value', 'auth' => 'auth-value'],
                'contentEncoding' => 'invalid',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['endpoint', 'contentEncoding']);
    }

    public function test_new_order_notifies_only_owner_and_cashier_with_subscription_in_same_tenant_and_dedupes(): void
    {
        Notification::fake();

        $restaurant = $this->makeRestaurant();
        $otherRestaurant = $this->makeRestaurant('Otro Restaurante');

        $owner = $this->makeUser($restaurant, User::ROLE_OWNER);
        $cashier = $this->makeUser($restaurant, User::ROLE_CASHIER);
        $waiter = $this->makeUser($restaurant, User::ROLE_WAITER);
        $ownerWithoutSubscription = $this->makeUser($restaurant, User::ROLE_OWNER);
        $otherOwner = $this->makeUser($otherRestaurant, User::ROLE_OWNER);

        $this->makeSubscription($owner, 'owner');
        $this->makeSubscription($cashier, 'cashier');
        $this->makeSubscription($waiter, 'waiter');
        $this->makeSubscription($otherOwner, 'other');

        $product = Product::query()->create([
            'restaurant_id' => $restaurant->id,
            'category_id' => null,
            'name' => 'Pargo frito',
            'description' => '',
            'price' => 12000.0,
            'available' => true,
            'is_available' => true,
            'is_sold_out' => false,
            'stock' => 10,
            'featured' => false,
            'prep_minutes' => 0,
            'sort_order' => 0,
        ]);

        $order = app(OrderCreationService::class)->createDineIn($restaurant, null, [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ]);

        Notification::assertSentTo($owner, BusinessPushNotification::class);
        Notification::assertSentTo($cashier, BusinessPushNotification::class);
        Notification::assertNotSentTo($waiter, BusinessPushNotification::class);
        Notification::assertNotSentTo($ownerWithoutSubscription, BusinessPushNotification::class);
        Notification::assertNotSentTo($otherOwner, BusinessPushNotification::class);

        app(PushNotificationService::class)->notifyOrderCreated($order);

        Notification::assertSentToTimes($owner, BusinessPushNotification::class, 1);
        Notification::assertSentToTimes($cashier, BusinessPushNotification::class, 1);
    }

    public function test_round_notifies_kitchen_and_ready_notifies_waiter_or_delivery(): void
    {
        Notification::fake();

        $restaurant = $this->makeRestaurant();
        $kitchen = $this->makeUser($restaurant, User::ROLE_KITCHEN);
        $waiter = $this->makeUser($restaurant, User::ROLE_WAITER);
        $delivery = $this->makeUser($restaurant, User::ROLE_DELIVERY);
        $owner = $this->makeUser($restaurant, User::ROLE_OWNER);
        $this->makeSubscription($kitchen, 'kitchen');
        $this->makeSubscription($waiter, 'waiter');
        $this->makeSubscription($delivery, 'delivery');
        $this->makeSubscription($owner, 'owner');

        $order = Order::query()->create([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'dine_in',
            'status' => 'preparing',
            'order_number' => 'ORD-100',
            'total' => 12000,
        ]);

        $table = RestaurantTable::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Mesa 4',
            'code' => 'M4-'.uniqid(),
            'token' => 'mesa-token-'.uniqid(),
            'active' => true,
        ]);

        $tableSession = TableSession::query()->create([
            'restaurant_id' => $restaurant->id,
            'restaurant_table_id' => $table->id,
            'token' => (string) str()->uuid(),
            'status' => TableSession::STATUS_OPEN,
            'origin' => 'direct',
            'opened_at' => now(),
        ]);

        $round = OrderRound::query()->create([
            'restaurant_id' => $restaurant->id,
            'restaurant_table_id' => $table->id,
            'table_session_id' => $tableSession->id,
            'order_id' => $order->id,
            'round_number' => 1,
            'status' => 'pending',
            'idempotency_key' => 'round-test-'.uniqid(),
            'subtotal' => 12000,
            'discount_total' => 0,
            'total' => 12000,
            'requires_confirmation' => false,
        ]);

        app(PushNotificationService::class)->notifyRoundCreated($round);

        Notification::assertSentTo($kitchen, BusinessPushNotification::class);
        Notification::assertNotSentTo($waiter, BusinessPushNotification::class);
        Notification::assertNotSentTo($owner, BusinessPushNotification::class);

        app(PushNotificationService::class)->notifyOrderReady($order);
        Notification::assertSentTo($waiter, BusinessPushNotification::class);
        Notification::assertNotSentTo($delivery, BusinessPushNotification::class);

        $deliveryOrder = Order::query()->create([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'delivery',
            'status' => 'ready',
            'order_number' => 'ORD-101',
            'total' => 15000,
        ]);

        app(PushNotificationService::class)->notifyOrderReady($deliveryOrder);
        Notification::assertSentTo($delivery, BusinessPushNotification::class);
    }

    public function test_test_endpoint_returns_success_only_with_confirmed_delivery_and_records_it(): void
    {
        $restaurant = $this->makeRestaurant();
        $owner = $this->makeUser($restaurant, User::ROLE_OWNER);
        $subscription = $this->makeSubscription($owner);

        $channel = Mockery::mock(WebPushChannel::class);
        $channel->shouldReceive('send')->once()->andReturnUsing(function ($notifiable, $notification) use ($subscription): void {
            $report = new MessageSentReport(new HttpRequest('POST', 'https://push.example/device'));
            Event::dispatch(new NotificationSent($report, $subscription, new WebPushMessage));
        });
        $this->app->instance(WebPushChannel::class, $channel);

        $this->actingAs($owner)
            ->withSession(['pin_verified' => true, 'pin_verified_at' => now()->timestamp])
            ->postJson(route('push.test'))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('sent', 1)
            ->assertJsonPath('failed', 0);

        $this->assertNotNull($subscription->fresh()->last_success_at);
        $this->assertNull($subscription->fresh()->last_error);
    }

    public function test_test_endpoint_is_forbidden_for_operational_roles_without_demo_access(): void
    {
        Notification::fake();

        $restaurant = $this->makeRestaurant();
        $cashier = $this->makeUser($restaurant, User::ROLE_CASHIER);
        $this->makeSubscription($cashier);

        $this->actingAs($cashier)
            ->withSession(['pin_verified' => true, 'pin_verified_at' => now()->timestamp])
            ->postJson(route('push.test'))
            ->assertForbidden();

        Notification::assertNotSentTo($cashier, BusinessPushNotification::class);
    }

    public function test_only_owner_superadmin_or_demo_business_can_send_push_tests(): void
    {
        $restaurant = $this->makeRestaurant();
        $owner = $this->makeUser($restaurant, User::ROLE_OWNER);
        $cashier = $this->makeUser($restaurant, User::ROLE_CASHIER);

        $demoRestaurant = $this->makeRestaurant('Demo Restaurante');
        $demoCashier = $this->makeUser($demoRestaurant, User::ROLE_CASHIER);

        $root = User::query()->create([
            'name' => 'Root',
            'email' => 'root-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'pin_hash' => Hash::make('0000'),
            'role' => User::ROLE_SUPERADMIN,
            'active' => true,
        ]);

        $this->assertTrue($owner->canSendPushTest());
        $this->assertTrue($root->canSendPushTest());
        $this->assertTrue($demoCashier->canSendPushTest());
        $this->assertFalse($cashier->canSendPushTest());
        $this->assertTrue($demoRestaurant->business->isDemo());
        $this->assertFalse($restaurant->business->isDemo());
    }

    public function test_test_button_is_hidden_for_operational_roles_on_account_page(): void
    {
        $restaurant = $this->makeRestaurant();
        $cashier = $this->makeUser($restaurant, User::ROLE_CASHIER);

        $this->actingAs($cashier)
            ->withSession(['pin_verified' => true, 'pin_verified_at' => now()->timestamp])
            ->get(route('account.edit'))
            ->assertOk()
            ->assertSee('data-push-card', false)
            ->assertSee('Activar notificaciones')
            ->assertDontSee('data-push-test', false)
            ->assertDontSee('Enviar prueba');
    }

    public function test_test_endpoint_reports_failure_and_requires_configuration_and_subscription(): void
    {
        $restaurant = $this->makeRestaurant();
        $owner = $this->makeUser($restaurant, User::ROLE_OWNER);
        $session = ['pin_verified' => true, 'pin_verified_at' => now()->timestamp];

        $this->actingAs($owner)->withSession($session)
            ->postJson(route('push.test'))
            ->assertStatus(422)
            ->assertJsonPath('ok', false);

        $subscription = $this->makeSubscription($owner);

        $channel = Mockery::mock(WebPushChannel::class);
        $channel->shouldReceive('send')->once()->andThrow(new \RuntimeException('push down'));
        $this->app->instance(WebPushChannel::class, $channel);

        $this->actingAs($owner)->withSession($session)
            ->postJson(route('push.test'))
            ->assertStatus(502)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('sent', 0)
            ->assertJsonPath('failed', 0)
            ->assertJsonPath('errors', ['No se pudo completar el envío de prueba.']);

        $this->assertNull($subscription->fresh()->last_success_at);
    }
}
