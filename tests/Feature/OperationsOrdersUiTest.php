<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class OperationsOrdersUiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.auto_notify' => false,
            'services.whatsapp.payment_alerts' => false,
        ]);
    }

    private function restaurant(array $attributes = []): Restaurant
    {
        $business = Business::query()->create([
            'name' => 'Negocio '.uniqid(),
            'slug' => 'negocio-'.uniqid(),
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

        return Restaurant::query()->create(array_merge([
            'business_id' => $business->id,
            'status' => 'open',
            'delivery_paused' => false,
        ], $attributes));
    }

    private function user(Restaurant $restaurant, string $role = User::ROLE_OWNER): User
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
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'delivery_reference' => 'Avenida La Playa, barrio Centro',
            'subtotal' => 52000,
            'delivery_fee' => 4000,
            'total' => 56000,
        ], $attributes));
    }

    private function actingAsUser(User $user): static
    {
        return $this->actingAs($user)->withSession([
            'pin_verified' => true,
            'pin_verified_at' => now()->timestamp,
        ]);
    }

    public function test_orders_page_shows_header_and_toolbar_controls_before_the_list(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);
        $order = $this->order($restaurant);

        $response = $this->actingAsUser($owner)->get(route('restaurant.operations.orders'));

        $response->assertOk()
            ->assertSee('Pedidos')
            ->assertSee('Pedidos activos')
            ->assertSee('service-toggle', false)
            ->assertSee('Todos')
            ->assertSee('Nuevos')
            ->assertSee('En preparación')
            ->assertSee('En camino / Listos')
            ->assertSee('Filtros de fecha y búsqueda')
            ->assertSee('Resumen del día')
            ->assertSee($order->order_number);

        $html = (string) $response->getContent();
        $orderPos = strpos($html, $order->order_number);

        // Pestañas, Filtros y Total del día viven en la barra superior, antes de los pedidos.
        $this->assertLessThan($orderPos, strpos($html, 'En camino / Listos'));
        $this->assertLessThan($orderPos, strpos($html, 'Filtros de fecha y búsqueda'));
        $this->assertLessThan($orderPos, strpos($html, 'Resumen del día'));
    }

    public function test_status_filter_only_shows_matching_orders(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);
        $pending = $this->order($restaurant, ['status' => 'pending']);
        $preparing = $this->order($restaurant, ['status' => 'preparing']);

        $this->actingAsUser($owner)
            ->get(route('restaurant.operations.orders', ['status' => 'new']))
            ->assertOk()
            ->assertSee($pending->order_number)
            ->assertDontSee($preparing->order_number);

        $this->actingAsUser($owner)
            ->get(route('restaurant.operations.orders', ['status' => 'preparing']))
            ->assertOk()
            ->assertSee($preparing->order_number)
            ->assertDontSee($pending->order_number);
    }

    public function test_owner_can_pause_and_resume_orders_including_delivery_with_one_toggle(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);

        $this->actingAsUser($owner)
            ->patch(route('restaurant.orders_pause'), ['paused' => 1])
            ->assertRedirect();

        $restaurant->refresh();
        $this->assertTrue($restaurant->ordersPaused());
        $this->assertTrue((bool) $restaurant->delivery_paused);

        $this->actingAsUser($owner)
            ->patch(route('restaurant.orders_pause'), ['paused' => 0])
            ->assertRedirect();

        $restaurant->refresh();
        $this->assertFalse($restaurant->ordersPaused());
        $this->assertFalse((bool) $restaurant->delivery_paused);
    }

    public function test_order_detail_has_clear_blocks_maps_link_and_collapsible_history(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);
        $order = $this->order($restaurant);

        $this->actingAsUser($owner)
            ->get(route('restaurant.operations.orders.show', $order))
            ->assertOk()
            ->assertSee('Siguiente paso')
            ->assertSee('Aceptar pedido')
            ->assertSee('Rechazar comprobante')
            ->assertSee('Productos y totales')
            ->assertSee('Datos de entrega')
            ->assertSee('Abrir coordenadas en Google Maps')
            ->assertSee('4.711')
            ->assertSee('-74.0721')
            ->assertSee('Avenida La Playa, barrio Centro')
            ->assertSee('$56.000')
            ->assertSee('$4.000')
            ->assertDontSee('$56.000,00')
            ->assertDontSee('$4.000,00')
            ->assertSee('<summary style="cursor:pointer;font-weight:800">Historial del pedido</summary>', false);
    }

    public function test_status_and_payment_routes_update_order(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);
        $order = $this->order($restaurant);

        $this->actingAsUser($owner)
            ->patch(route('restaurant.operations.orders.status', $order->id), ['status' => 'preparing'])
            ->assertRedirect();

        $order->refresh();
        $this->assertSame('preparing', $order->status);
        $this->assertNotNull($order->preparing_at);

        $this->actingAsUser($owner)
            ->patch(route('restaurant.operations.orders.payment', $order->id), ['decision' => 'approve'])
            ->assertRedirect();

        $order->refresh();
        $this->assertSame('paid', $order->payment_status);
        $this->assertNotNull($order->paid_at);
    }

    public function test_reject_payment_without_reason_keeps_order_pending(): void
    {
        $this->mock(\App\Services\WhatsAppNotificationService::class, function ($mock) {
            $mock->shouldReceive('send')->andReturn(['success' => true])->byDefault();
        });

        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);
        $order = $this->order($restaurant);

        $this->actingAsUser($owner)
            ->patch(route('restaurant.operations.orders.payment', $order->id), ['decision' => 'reject'])
            ->assertRedirect();

        $order->refresh();

        $this->assertSame('failed', $order->payment_status);
        $this->assertSame('pending', $order->status);
    }

    public function test_filters_and_day_total_are_collapsed_and_orders_appear_first(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);
        $order = $this->order($restaurant);

        $response = $this->actingAsUser($owner)->get(route('restaurant.operations.orders'));

        $response->assertOk();
        $html = (string) $response->getContent();

        // Los controles secundarios quedan plegados por defecto dentro de la barra.
        $this->assertMatchesRegularExpression('/<details(?![^>]*\bopen\b)[^>]*id="filtros-pedidos"/', $html);
        $this->assertMatchesRegularExpression('/<details(?![^>]*\bopen\b)[^>]*id="resumen-hoy"/', $html);

        // Pestañas, Filtros y Total del día aparecen antes que los pedidos.
        $orderPos = strpos($html, $order->order_number);
        $this->assertLessThan($orderPos, strpos($html, 'Filtrar pedidos por estado'));
        $this->assertLessThan($orderPos, strpos($html, 'id="filtros-pedidos"'));
        $this->assertLessThan($orderPos, strpos($html, 'id="resumen-hoy"'));
    }

    public function test_orders_do_not_offer_direct_acceptance_when_payment_proof_needs_validation(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);
        $order = $this->order($restaurant, [
            'payment_status' => 'pending',
            'payment_proof_path' => 'proofs/comprobante.jpg',
        ]);

        $this->actingAsUser($owner)
            ->get(route('restaurant.operations.orders'))
            ->assertOk()
            ->assertSee('Validar comprobante')
            ->assertDontSee('name="status" value="preparing"', false);

        $this->actingAsUser($owner)
            ->get(route('restaurant.operations.orders.show', $order))
            ->assertOk()
            ->assertSee('Aprobar pago')
            ->assertDontSee('Aceptar pedido');
    }

    public function test_ready_paid_order_only_offers_delivery_action(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);
        $order = $this->order($restaurant, [
            'status' => 'ready',
            'payment_status' => 'paid',
        ]);

        $this->actingAsUser($owner)
            ->get(route('restaurant.operations.orders'))
            ->assertOk()
            ->assertSee('Marcar entregado')
            ->assertDontSee('Entregado y pagado');

        $this->actingAsUser($owner)
            ->get(route('restaurant.operations.orders.show', $order))
            ->assertOk()
            ->assertSee('Marcar entregado')
            ->assertDontSee('Entregado y pagado');
    }
}
