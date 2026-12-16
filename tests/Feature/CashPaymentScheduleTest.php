<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CashPaymentScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.whatsapp.auto_notify' => false,
            'services.whatsapp.payment_alerts' => false,
        ]);
        Http::fake();
    }

    private function restaurant(array $config = []): Restaurant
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
            'starts_at' => '2025-01-01',
            'ends_at' => '2027-12-31',
            'status' => 'active',
        ]);

        return Restaurant::query()->create([
            'business_id' => $business->id,
            'status' => 'open',
            'delivery_paused' => false,
            'whatsapp_provider' => 'evolution',
            'whatsapp_config' => array_merge([
                'accepts_transfer' => true,
                'accepts_cash' => true,
                'cash_start_time' => '09:00',
                'cash_end_time' => '17:00',
                'timezone' => 'America/Bogota',
            ], $config),
        ]);
    }

    private function product(Restaurant $restaurant): Product
    {
        return Product::query()->create([
            'restaurant_id' => $restaurant->id,
            'category_id' => null,
            'name' => 'Pargo frito',
            'price' => 100,
            'prep_minutes' => 10,
            'available' => true,
            'is_sold_out' => false,
        ]);
    }

    private function zone(Restaurant $restaurant): Zone
    {
        return Zone::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 0,
            'estimated_minutes' => 20,
            'active' => true,
        ]);
    }

    private function at(string $time): void
    {
        $this->travelTo(Carbon::parse('2026-03-10 '.$time, 'America/Bogota'));
    }

    public function test_cash_is_allowed_inside_the_schedule_and_rejected_outside(): void
    {
        $restaurant = $this->restaurant();

        $this->at('10:30');
        $this->assertTrue($restaurant->acceptsCashNow());

        $this->at('09:00');
        $this->assertTrue($restaurant->acceptsCashNow());

        $this->at('17:00');
        $this->assertTrue($restaurant->acceptsCashNow());

        $this->at('08:59');
        $this->assertFalse($restaurant->acceptsCashNow());

        $this->at('17:01');
        $this->assertFalse($restaurant->acceptsCashNow());

        $this->at('20:00');
        $this->assertFalse($restaurant->acceptsCashNow());
        $this->assertSame('de 09:00 a 17:00', $restaurant->cashWindowLabel());
    }

    public function test_cash_without_schedule_is_available_all_day_and_disabled_cash_is_never_available(): void
    {
        $restaurant = $this->restaurant([
            'cash_start_time' => null,
            'cash_end_time' => null,
        ]);

        $this->at('03:00');
        $this->assertTrue($restaurant->acceptsCashNow());
        $this->assertNull($restaurant->cashWindowLabel());

        $disabled = $this->restaurant(['accepts_cash' => false]);

        $this->at('12:00');
        $this->assertFalse($disabled->acceptsCashNow());
    }

    public function test_web_checkout_hides_cash_outside_the_schedule(): void
    {
        $restaurant = $this->restaurant();
        $this->product($restaurant);
        $this->zone($restaurant);

        $this->at('20:00');

        $this->get(route('order.flow.delivery.show', $restaurant->id))
            ->assertOk()
            ->assertSee('Efectivo (no disponible)')
            ->assertSee('En este horario solo aceptamos transferencia')
            ->assertSee('de 09:00 a 17:00');

        $this->at('12:00');

        $this->get(route('order.flow.delivery.show', $restaurant->id))
            ->assertOk()
            ->assertSee('value="efectivo"', false)
            ->assertDontSee('Efectivo (no disponible)');
    }

    public function test_web_checkout_accepts_cash_inside_the_schedule(): void
    {
        $restaurant = $this->restaurant();
        $product = $this->product($restaurant);
        $zone = $this->zone($restaurant);

        $this->at('12:00');

        $this->postJson(route('order.flow.delivery'), [
            'restaurant_id' => $restaurant->id,
            'idempotency_key' => 'cash-inside-1',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'zone_id' => $zone->id,
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'customer_name' => 'Juan',
            'customer_phone' => '3001234567',
            'customer_address' => 'Calle Falsa 123',
            'payment_method' => 'efectivo',
        ])->assertCreated();

        $this->assertSame('efectivo', Order::query()->firstOrFail()->payment_method);
    }

    public function test_web_checkout_rejects_cash_outside_the_schedule_offering_transfer(): void
    {
        $restaurant = $this->restaurant();
        $product = $this->product($restaurant);
        $zone = $this->zone($restaurant);

        $this->at('20:00');

        $this->postJson(route('order.flow.delivery'), [
            'restaurant_id' => $restaurant->id,
            'idempotency_key' => 'cash-outside-1',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'zone_id' => $zone->id,
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'customer_name' => 'Juan',
            'customer_phone' => '3001234567',
            'customer_address' => 'Calle Falsa 123',
            'payment_method' => 'efectivo',
        ])->assertStatus(422)->assertJsonValidationErrors('payment_method');

        $this->assertSame(0, Order::count());
    }
}
