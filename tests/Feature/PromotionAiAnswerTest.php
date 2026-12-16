<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Category;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\Restaurant;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PromotionAiAnswerTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '573153403148';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.auto_notify' => false,
            'services.ai.provider' => 'gemini',
            'services.ai.api_key' => 'test-ai-key',
            'services.ai.model' => 'gemini-test',
            'services.ai.base_url' => 'https://generativelanguage.googleapis.com',
            'services.ai.timeout' => 7,
            'services.ai.connect_timeout' => 3,
            'services.ai.max_output_tokens' => 500,
            'services.ai.max_attempts' => 1,
            'services.ai.retry_delay_ms' => 0,
            'services.ai.first_contact_greeting' => false,
        ]);
    }

    private function restaurant(): Restaurant
    {
        $business = Business::query()->create([
            'name' => 'El Pacífico Promo IA',
            'slug' => 'el-pacifico-promo-ia-'.uniqid(),
            'type' => 'restaurant',
            'active' => true,
        ]);

        Subscription::query()->create([
            'business_id' => $business->id,
            'plan_name' => 'full',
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
            'whatsapp_provider' => 'evolution',
            'whatsapp' => '+5491111111111',
            'phone' => '+5491199999999',
            'whatsapp_config' => [
                'instance' => 'instPromoAi',
                'base_url' => 'https://evo-promo-ai.example',
                'api_key' => 'secret-promo-ai',
                'accepts_transfer' => true,
                'accepts_cash' => true,
            ],
        ]);
    }

    private function payload(string $text): array
    {
        return [
            'event' => 'MESSAGES_UPSERT',
            'instance' => 'instPromoAi',
            'data' => [
                'key' => [
                    'remoteJid' => self::PHONE.'@s.whatsapp.net',
                    'remoteJidAlt' => self::PHONE.'@s.whatsapp.net',
                    'senderPn' => self::PHONE.'@s.whatsapp.net',
                    'fromMe' => false,
                    'id' => 'promo-ai-1',
                ],
                'pushName' => 'Cliente Prueba',
                'messageType' => 'extendedTextMessage',
                'message' => [
                    'extendedTextMessage' => ['text' => $text],
                ],
                'instance' => 'instPromoAi',
            ],
        ];
    }

    public function test_promotion_question_is_answered_without_calling_the_ai(): void
    {
        $restaurant = $this->restaurant();
        $category = Category::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Platos fuertes',
            'sort_order' => 0,
            'active' => true,
        ]);
        $product = Product::query()->create([
            'restaurant_id' => $restaurant->id,
            'category_id' => $category->id,
            'name' => 'Pargo frito',
            'description' => '',
            'price' => 100000,
            'available' => true,
            'is_available' => true,
            'is_sold_out' => false,
            'stock' => null,
            'featured' => false,
            'prep_minutes' => 15,
            'sort_order' => 0,
        ]);
        Promotion::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Pargo 2x1',
            'discount_type' => 'percentage',
            'discount_value' => 20,
            'scope' => 'product',
            'product_id' => $product->id,
            'min_quantity' => 2,
            'active' => true,
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => 'Respuesta de IA que no debe usarse']]]]],
            ], 200),
            'https://evo-promo-ai.example/*' => Http::response(['key' => ['id' => 'mid-promo-ai']], 200),
        ]);

        $this->postJson('/webhooks/evolution/instPromoAi', $this->payload('¿Qué promociones tienen?'))
            ->assertOk()
            ->assertJsonPath('used_ai', false);

        $text = (string) collect(Http::recorded())
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), '/message/sendText/'))
            ->map(fn (array $pair) => (string) ($pair[0]['text'] ?? ''))
            ->last();

        $this->assertStringContainsString('Pargo 2x1', $text);
        $this->assertStringContainsString('20%', $text);
        $this->assertStringContainsString('2 unidades', $text);

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'generativelanguage.googleapis.com'));
    }
}
