<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\User;
use App\Services\SalesReportService;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SalesReportExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PlanSeeder::class);

        config([
            'services.whatsapp.auto_notify' => false,
            'services.whatsapp.payment_alerts' => false,
        ]);
    }

    private function tenant(): array
    {
        $business = Business::query()->create([
            'name' => 'Negocio '.uniqid(),
            'slug' => 'negocio-'.uniqid(),
            'type' => 'restaurant',
            'active' => true,
        ]);

        $plan = Plan::query()->where('slug', 'full')->firstOrFail();

        $restaurant = Restaurant::query()->create([
            'business_id' => $business->id,
            'status' => 'open',
            'delivery_paused' => false,
            'whatsapp_provider' => 'evolution',
            'whatsapp_config' => [],
            'plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
            'expires_at' => today()->addDays(30),
            'service_status' => 'active',
            'currency' => 'COP',
            'timezone' => 'America/Bogota',
            'grace_days' => 0,
        ]);

        $owner = User::query()->create([
            'business_id' => $business->id,
            'name' => 'Owner '.uniqid(),
            'email' => 'owner-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'pin_hash' => Hash::make('1234'),
            'role' => User::ROLE_OWNER,
            'active' => true,
        ]);

        return [$restaurant, $owner];
    }

    private function product(Restaurant $restaurant, Category $category, string $name, array $attributes = []): Product
    {
        return Product::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'category_id' => $category->id,
            'name' => $name,
            'price' => 20000,
            'prep_minutes' => 10,
            'available' => true,
            'is_available' => true,
            'is_sold_out' => false,
        ], $attributes));
    }

    private function order(Restaurant $restaurant, array $attributes = [], array $items = []): Order
    {
        $order = Order::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'delivery',
            'source' => 'web',
            'status' => 'delivered',
            'payment_status' => 'paid',
            'payment_method' => 'nequi',
            'customer_name' => 'Cliente Prueba',
            'customer_phone' => '3000000000',
            'customer_address' => 'Calle 1 # 2-3',
            'subtotal' => 60000,
            'discount_total' => 0,
            'delivery_fee' => 0,
            'total' => 60000,
        ], $attributes));

        foreach ($items as $item) {
            OrderItem::query()->create(array_merge([
                'order_id' => $order->id,
                'item_type' => 'product',
                'quantity' => 1,
                'unit_price' => 20000,
                'subtotal' => 20000,
                'discount_total' => 0,
            ], $item));
        }

        return $order;
    }

    private function actingAsWithPin(User $user): static
    {
        return $this->actingAs($user)->withSession([
            'pin_verified' => true,
            'pin_verified_at' => now()->timestamp,
        ]);
    }

    public function test_sales_report_service_metrics_filters_and_initial_projection(): void
    {
        [$restaurant] = $this->tenant();
        $category = Category::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Platos',
            'sort_order' => 0,
            'active' => true,
        ]);
        $sold = $this->product($restaurant, $category, 'Bandeja');
        $slow = $this->product($restaurant, $category, 'Sopa');
        $soldOut = $this->product($restaurant, $category, 'Agotado', [
            'is_sold_out' => true,
            'is_available' => false,
            'available' => false,
            'stock' => 0,
        ]);
        $this->product($restaurant, $category, 'Ensalada');

        $this->order($restaurant, [
            'order_type' => 'delivery',
            'status' => 'delivered',
            'payment_method' => 'nequi',
            'subtotal' => 60000,
            'total' => 60000,
        ], [
            ['product_id' => $sold->id, 'product_name' => $sold->name, 'quantity' => 2, 'unit_price' => 30000, 'subtotal' => 60000],
        ]);

        $this->order($restaurant, [
            'order_type' => 'dine_in',
            'restaurant_table_id' => null,
            'status' => 'paid',
            'payment_method' => 'efectivo',
            'subtotal' => 40000,
            'total' => 40000,
        ], [
            ['product_id' => $slow->id, 'product_name' => $slow->name, 'quantity' => 2, 'unit_price' => 20000, 'subtotal' => 40000],
        ]);

        $this->order($restaurant, [
            'status' => 'cancelled',
            'payment_status' => 'pending',
            'payment_method' => 'efectivo',
            'subtotal' => 30000,
            'total' => 30000,
        ]);

        $this->order($restaurant, [
            'order_type' => 'dine_in',
            'restaurant_table_id' => null,
            'status' => 'pending',
            'payment_status' => 'pending',
            'payment_method' => 'nequi',
            'subtotal' => 20000,
            'total' => 20000,
        ]);

        $service = app(SalesReportService::class);
        $from = now()->startOfDay();
        $to = now()->endOfDay();

        $report = $service->build($restaurant, $from, $to, 'all', 'all', 'today');

        $this->assertSame(100000.0, (float) $report['sales']);
        $this->assertSame(2, $report['completed_count']);
        $this->assertSame(1, $report['cancelled_count']);
        $this->assertSame(1, $report['pending_count']);
        $this->assertSame(40000.0, (float) $report['cash']['cash_total']);
        $this->assertSame(60000.0, (float) $report['cash']['digital_total']);
        $this->assertSame(0.0, (float) $report['cash']['other_total']);
        $this->assertSame($soldOut->name, $report['rotation']['sold_out'][0]);
        $this->assertSame(1, $report['rotation']['low_rotation_count']);
        $this->assertSame('Ensalada', $report['rotation']['low_rotation'][0]);
        $this->assertSame('initial', $report['projection']['confidence']);
        $this->assertSame(100000.0, (float) $report['projection']['projected']);
        $this->assertCount(4, $report['diagnostics']);
        $this->assertNotEmpty($report['recommendations']);

        $monthReport = $service->build($restaurant, now()->startOfMonth(), now()->endOfDay(), 'all', 'all', 'month');
        $this->assertSame('mes', $monthReport['projection']['scope']);
        $this->assertSame(
            round(100000 / max(1, now()->day) * now()->daysInMonth, 2),
            (float) $monthReport['projection']['projected'],
        );

        $deliveryNequi = $service->build($restaurant, $from, $to, 'delivery', 'nequi', 'today');
        $this->assertSame(60000.0, (float) $deliveryNequi['sales']);
        $this->assertSame(1, $deliveryNequi['completed_count']);
        $deliveryRow = collect($deliveryNequi['channels'])->firstWhere('key', 'delivery');
        $this->assertSame(60000.0, (float) $deliveryRow['total']);

        $takeawayCash = $service->build($restaurant, $from, $to, 'takeaway', 'efectivo', 'today');
        $this->assertSame(40000.0, (float) $takeawayCash['sales']);
        $this->assertSame(1, $takeawayCash['completed_count']);

        $empty = $service->build($restaurant, $from->copy()->subDays(10), $from->copy()->subDays(9), 'all', 'all', 'custom');
        $this->assertFalse($empty['has_sales']);
        $this->assertSame([], $empty['rotation']['low_rotation']);
        $this->assertSame('initial', $empty['projection']['confidence']);
        $this->assertNotEmpty($empty['recommendations']);
    }

    public function test_export_endpoints_return_filtered_pdf_and_csv(): void
    {
        [$restaurant, $owner] = $this->tenant();
        $category = Category::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Bebidas',
            'sort_order' => 0,
            'active' => true,
        ]);
        $product = $this->product($restaurant, $category, 'Limonada');

        $this->order($restaurant, [
            'order_number' => '=SUM(A1:A2)',
            'order_type' => 'delivery',
            'status' => 'delivered',
            'payment_method' => 'nequi',
            'subtotal' => 60000,
            'total' => 60000,
        ], [
            ['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 3, 'unit_price' => 20000, 'subtotal' => 60000],
        ]);

        $query = ['period' => 'today', 'channel' => 'delivery', 'payment_method' => 'nequi'];

        $pdf = $this->actingAsWithPin($owner)->get(route('restaurant.sales.export.pdf', $query));
        $pdf->assertOk();
        $pdf->assertHeader('content-type', 'application/pdf');
        $this->assertStringContainsString('attachment; filename="ventas-', $pdf->headers->get('content-disposition'));
        $this->assertStringContainsString('-delivery-nequi.pdf', $pdf->headers->get('content-disposition'));
        $this->assertStringStartsWith('%PDF-1.4', $pdf->getContent());
        $this->assertStringContainsString('%%EOF', $pdf->getContent());
        $this->assertStringContainsString('Limonada', $pdf->getContent());

        $csv = $this->actingAsWithPin($owner)->get(route('restaurant.sales.export.excel', $query));
        $csv->assertOk();
        $csv->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('-delivery-nequi.csv', $csv->headers->get('content-disposition'));
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv->getContent());
        $this->assertStringContainsString("Métrica;Valor\r\n", $csv->getContent());
        $this->assertStringContainsString("'=SUM(A1:A2);", $csv->getContent());
        $this->assertStringContainsString('Limonada', $csv->getContent());
    }

    public function test_sales_view_renders_and_custom_range_is_validated(): void
    {
        [$restaurant, $owner] = $this->tenant();
        $category = Category::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Bebidas',
            'sort_order' => 0,
            'active' => true,
        ]);
        $product = $this->product($restaurant, $category, 'Limonada');

        $this->order($restaurant, [
            'order_type' => 'delivery',
            'status' => 'delivered',
            'payment_method' => 'nequi',
            'subtotal' => 60000,
            'total' => 60000,
        ], [
            ['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 3, 'unit_price' => 20000, 'subtotal' => 60000],
        ]);

        $this->actingAsWithPin($owner)
            ->get(route('restaurant.sales', ['period' => 'today']))
            ->assertOk()
            ->assertSee('Diagnóstico del negocio')
            ->assertSee('Recomendaciones accionables')
            ->assertSee('sales-export-pdf', false)
            ->assertSee('sales-export-excel', false)
            ->assertSee('Limonada')
            ->assertSee('Uso del acceso y preparación');

        $this->actingAsWithPin($owner)
            ->get(route('restaurant.sales', [
                'period' => 'custom',
                'from' => now()->toDateString(),
                'to' => now()->subDay()->toDateString(),
            ]))
            ->assertSessionHasErrors('to');

        $this->actingAsWithPin($owner)
            ->get(route('restaurant.sales', [
                'period' => 'custom',
                'from' => now()->subDays(6)->toDateString(),
                'to' => now()->toDateString(),
                'channel' => 'delivery',
                'payment_method' => 'nequi',
            ]))
            ->assertOk()
            ->assertSee('Limonada')
            ->assertSee('Diagnóstico del negocio');
    }
}
