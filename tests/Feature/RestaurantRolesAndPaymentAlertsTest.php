<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\PaymentValidator;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RestaurantRolesAndPaymentAlertsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.whatsapp.auto_notify' => false,
            'services.whatsapp.payment_alerts' => true,
        ]);
    }

    private function restaurant(array $attributes = []): Restaurant
    {
        $business = Business::query()->create([
            'name' => 'Negocio '.uniqid(),
            'slug' => 'negocio-'.uniqid(),
            'active' => true,
        ]);

        return Restaurant::query()->create(array_merge([
            'business_id' => $business->id,
            'status' => 'open',
            'delivery_paused' => false,
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
            ],
        ], $attributes));
    }

    private function user(Restaurant $restaurant, string $role): User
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

    private function order(Restaurant $restaurant, array $attributes = []): Order
    {
        return Order::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'delivery',
            'source' => 'web',
            'status' => 'pending',
            'payment_status' => 'pending',
            'customer_name' => 'Juan',
            'customer_phone' => '5491100000000',
            'customer_address' => 'Calle Falsa 123',
            'notes' => 'Pedido generado. Pago: transferencia',
            'subtotal' => 150,
            'delivery_fee' => 0,
            'total' => 150,
        ], $attributes));
    }

    private function actingAsUser(User $user): static
    {
        return $this->actingAs($user)->withSession([
            'pin_verified' => true,
            'pin_verified_at' => now()->timestamp,
        ]);
    }

    public function test_cashier_can_validate_payment_and_advance_pending_order(): void
    {
        $restaurant = $this->restaurant();
        $cashier = $this->user($restaurant, 'cashier');
        $order = $this->order($restaurant);

        $this->actingAsUser($cashier)
            ->patch(route('restaurant.operations.orders.payment', $order->id), ['decision' => 'approve'])
            ->assertRedirect();

        $order->refresh();

        $this->assertSame('paid', $order->payment_status);
        $this->assertNotNull($order->paid_at);
        $this->assertSame('preparing', $order->status);
        $this->assertNotNull($order->preparing_at);
        $this->assertDatabaseHas('order_status_histories', [
            'order_id' => $order->id,
            'user_id' => $cashier->id,
            'status' => 'preparing',
        ]);
        $this->assertStringContainsString('Pago validado', (string) $order->histories()->first()?->note);
    }

    public function test_cashier_can_reject_payment_without_advancing_order(): void
    {
        $restaurant = $this->restaurant();
        $cashier = $this->user($restaurant, 'cashier');
        $order = $this->order($restaurant);

        $this->actingAsUser($cashier)
            ->patch(route('restaurant.operations.orders.payment', $order->id), ['decision' => 'reject', 'note' => 'Comprobante ilegible'])
            ->assertRedirect();

        $order->refresh();

        $this->assertSame('failed', $order->payment_status);
        $this->assertSame('pending', $order->status);
        $this->assertStringContainsString('Pago rechazado', (string) $order->histories()->first()?->note);
    }

    public function test_operational_and_payment_roles_are_restricted_from_sensitive_areas(): void
    {
        $restaurant = $this->restaurant();
        $order = $this->order($restaurant);

        foreach (['kitchen', 'delivery', 'cashier', 'waiter'] as $role) {
            $user = $this->user($restaurant, $role);
            $session = fn () => $this->actingAsUser($user);

            // Ninguno de estos roles puede validar pagos salvo caja/owner.
            if ($role !== 'cashier') {
                $session()->patch(route('restaurant.operations.orders.payment', $order->id), ['decision' => 'approve'])
                    ->assertForbidden();
            }

            // Configuración general, cuentas bancarias y gestión de usuarios: solo owner.
            $session()->get(route('restaurant.more'))->assertForbidden();
            $session()->post(route('restaurant.payment_validators.store'), ['phone' => '5491111111111'])->assertForbidden();
            $session()->post(route('restaurant.staff.store'), [])->assertForbidden();
            $session()->put(route('restaurant.whatsapp.update'), ['whatsapp_provider' => 'evolution'])->assertForbidden();

            // Menú: caja y mesero pueden consultarlo; cocina y domiciliario no.
            if (in_array($role, ['cashier', 'waiter'], true)) {
                $session()->get(route('restaurant.products'))->assertOk();
            } else {
                $session()->get(route('restaurant.products'))->assertForbidden();
            }
        }
    }

    public function test_owner_can_configure_and_toggle_payment_validators_scoped_to_restaurant(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, 'owner');

        $this->actingAsUser($owner)
            ->post(route('restaurant.payment_validators.store'), [
                'name' => 'Encargado de caja',
                'phone' => '+5491111111111',
            ])
            ->assertRedirect();

        $validator = PaymentValidator::query()->where('restaurant_id', $restaurant->id)->firstOrFail();
        $this->assertSame('+5491111111111', $validator->phone);
        $this->assertTrue($validator->active);

        $this->actingAsUser($owner)
            ->patch(route('restaurant.payment_validators.update', $validator), ['active' => 0])
            ->assertRedirect();

        $this->assertFalse($validator->refresh()->active);

        $otherRestaurant = $this->restaurant();
        $otherValidator = PaymentValidator::query()->create([
            'restaurant_id' => $otherRestaurant->id,
            'name' => 'Ajeno',
            'phone' => '+5492222222222',
            'active' => true,
        ]);

        // El dueño no puede modificar números de otro restaurante.
        $this->actingAsUser($owner)
            ->patch(route('restaurant.payment_validators.update', $otherValidator), ['active' => 0])
            ->assertNotFound();

        $this->actingAsUser($owner)
            ->delete(route('restaurant.payment_validators.destroy', $otherValidator))
            ->assertNotFound();

        $this->assertTrue($otherValidator->refresh()->active);
    }

    public function test_payment_alert_is_sent_to_active_validators_on_order_creation(): void
    {
        Http::fake([
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-payment-alert']], 201),
        ]);

        $restaurant = $this->restaurant();

        PaymentValidator::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Caja activa',
            'phone' => '+5491111111111',
            'active' => true,
        ]);

        PaymentValidator::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Caja inactiva',
            'phone' => '+5492222222222',
            'active' => false,
        ]);

        $otherRestaurant = $this->restaurant();
        PaymentValidator::query()->create([
            'restaurant_id' => $otherRestaurant->id,
            'name' => 'Otro restaurante',
            'phone' => '+5493333333333',
            'active' => true,
        ]);

        $order = $this->order($restaurant, ['notes' => 'Pedido generado. Pago: transferencia', 'total' => 450]);

        Http::assertSent(function (Request $request) use ($order) {
            return $request->url() === 'https://evo-a.example/message/sendText/instA'
                && $request['number'] === '5491111111111'
                && str_contains((string) $request['text'], $order->order_number)
                && str_contains((string) $request['text'], 'Canal: Web')
                && str_contains((string) $request['text'], 'transferencia')
                && str_contains((string) $request['text'], '/app/operacion/pedidos/'.$order->id);
        });

        Http::assertNotSent(fn (Request $request) => $request['number'] === '5492222222222');
        Http::assertNotSent(fn (Request $request) => $request['number'] === '5493333333333');
    }

    public function test_payment_alert_includes_whatsapp_channel_for_whatsapp_orders(): void
    {
        Http::fake([
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-payment-alert-wa']], 201),
        ]);

        $restaurant = $this->restaurant();
        PaymentValidator::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Caja',
            'phone' => '5491111111111',
            'active' => true,
        ]);

        $order = $this->order($restaurant, [
            'source' => 'whatsapp',
            'order_type' => 'dine_in',
            'customer_address' => null,
            'notes' => 'Pedido generado por WhatsApp. Pago: transferencia',
        ]);

        Http::assertSent(function (Request $request) use ($order) {
            return str_contains((string) $request['text'], 'Canal: WhatsApp')
                && str_contains((string) $request['text'], $order->order_number);
        });
    }
}
