<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReviewInvitationTest extends TestCase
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

    private function deliveredOrder(?string $reviewUrl, string $status = 'delivered'): Order
    {
        $business = Business::query()->create([
            'name' => 'Café Luna',
            'slug' => 'cafe-luna-'.uniqid(),
            'type' => 'restaurant',
            'google_review_url' => $reviewUrl,
            'active' => true,
        ]);

        $restaurant = Restaurant::query()->create([
            'business_id' => $business->id,
            'status' => 'open',
            'delivery_paused' => false,
        ]);

        return Order::query()->create([
            'restaurant_id' => $restaurant->id,
            'tracking_token' => 'track-'.uniqid(),
            'order_number' => 'P-'.strtoupper(uniqid()),
            'order_type' => 'delivery',
            'source' => 'web',
            'status' => $status,
            'payment_status' => 'paid',
            'customer_name' => 'Juan',
            'customer_phone' => '3001234567',
            'customer_address' => 'Calle 1',
            'subtotal' => 100,
            'delivery_fee' => 0,
            'total' => 100,
        ]);
    }

    public function test_completed_order_shows_review_invitation_when_url_is_configured(): void
    {
        $order = $this->deliveredOrder('https://g.page/r/cafe-luna/review');

        $this->get(route('public.order.track', $order->tracking_token))
            ->assertOk()
            ->assertSee('Calificar en Google')
            ->assertSee('https://g.page/r/cafe-luna/review')
            ->assertSee('review-invite', false);
    }

    public function test_completed_order_hides_review_invitation_when_url_is_missing(): void
    {
        $order = $this->deliveredOrder(null);

        $this->get(route('public.order.track', $order->tracking_token))
            ->assertOk()
            ->assertDontSee('Calificar en Google')
            ->assertDontSee('review-invite', false);
    }

    public function test_paid_order_also_shows_review_invitation(): void
    {
        $order = $this->deliveredOrder('https://g.page/r/cafe-luna/review', 'paid');

        $this->get(route('public.order.track', $order->tracking_token))
            ->assertOk()
            ->assertSee('Calificar en Google');
    }
}
