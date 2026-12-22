<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EvolutionAiWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        config([
            'services.whatsapp.auto_notify' => false,
            'services.ai.provider' => 'gemini',
            'services.ai.api_key' => 'test-ai-key',
            'services.ai.model' => 'gemini-test',
            'services.ai.base_url' => 'https://generativelanguage.googleapis.com',
            'services.ai.timeout' => 7,
            'services.ai.connect_timeout' => 3,
            'services.ai.max_output_tokens' => 500,
            'services.ai.max_attempts' => 2,
            'services.ai.retry_delay_ms' => 0,
            'services.ai.first_contact_greeting' => false,
        ]);
    }

    private function restaurant(array $attributes = []): Restaurant
    {
        $business = Business::query()->create([
            'name' => $attributes['business_name'] ?? 'Negocio '.uniqid(),
            'slug' => $attributes['slug'] ?? 'negocio-'.uniqid(),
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

        unset($attributes['business_name'], $attributes['slug']);

        return Restaurant::query()->create(array_merge([
            'business_id' => $business->id,
            'status' => 'open',
            'delivery_paused' => false,
            'whatsapp_provider' => 'evolution',
            'whatsapp' => '+5491111111111',
            'phone' => '+5491199999999',
            'whatsapp_config' => [],
        ], $attributes));
    }

    private function product(Restaurant $restaurant, string $name, float $price): void
    {
        Product::query()->create([
            'restaurant_id' => $restaurant->id,
            'category_id' => null,
            'name' => $name,
            'description' => '',
            'price' => $price,
            'available' => true,
            'is_sold_out' => false,
            'stock' => null,
            'featured' => false,
            'prep_minutes' => 0,
            'sort_order' => 0,
        ]);
    }

    private function zone(Restaurant $restaurant, string $name = 'Centro', float $fee = 2500): Zone
    {
        return Zone::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => $name,
            'delivery_fee' => $fee,
            'estimated_minutes' => 20,
            'active' => true,
        ]);
    }

    private function payload(string $instance, string $id = 'msg-1', ?string $text = 'Hola', bool $fromMe = false, string $event = 'messages.upsert'): array
    {
        return [
            'event' => $event,
            'instance' => $instance,
            'data' => [
                'key' => [
                    'remoteJid' => '5491100000000@s.whatsapp.net',
                    'fromMe' => $fromMe,
                    'id' => $id,
                ],
                'messageType' => 'conversation',
                'message' => $text === null ? [] : ['conversation' => $text],
                'pushName' => 'Cliente',
            ],
        ];
    }

    private function fakeGemini(string $reply = 'Respuesta de la IA'): array
    {
        return [
            'candidates' => [
                ['content' => ['parts' => [['text' => $reply]]]],
            ],
        ];
    }

    /**
     * Payload real de Evolution API v2.3.8 para MESSAGES_UPSERT.
     */
    private function realPayload(
        string $instance = 'pacifico_main',
        string $text = 'Hola, quiero hacer un pedido',
        array $keyOverrides = [],
        bool $fromMe = false,
    ): array {
        return [
            'event' => 'MESSAGES_UPSERT',
            'instance' => $instance,
            'data' => [
                'key' => array_merge([
                    'remoteJid' => '142988487446682@lid',
                    'remoteJidAlt' => '573153403148@s.whatsapp.net',
                    'senderPn' => '573153403148@s.whatsapp.net',
                    'fromMe' => $fromMe,
                    'id' => '3EB0C767D8C0F1A2B3C4',
                ], $keyOverrides),
                'pushName' => 'Cliente Prueba',
                'messageType' => 'extendedTextMessage',
                'message' => [
                    'extendedTextMessage' => [
                        'text' => $text,
                    ],
                ],
                'messageTimestamp' => 1760000000,
                'instanceId' => 'instance-uuid-123',
                'source' => 'android',
                'instance' => $instance,
            ],
        ];
    }

    public function test_webhook_answers_with_real_v238_payload_and_prefers_instance_name(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response($this->fakeGemini('Claro, te ayudo con tu pedido.'), 200),
            'https://evo-pacifico.example/*' => Http::response(['key' => ['id' => 'mid-pacifico']], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'el-pacifico',
            'whatsapp_config' => [
                'instance_name' => 'pacifico_main',
                'instance' => 'restaurante_prueba',
                'base_url' => 'https://evo-pacifico.example',
                'api_key' => 'secret-pacifico',
            ],
        ]);

        $this->postJson('/webhooks/evolution/pacifico_main', $this->realPayload())
            ->assertOk()
            ->assertJsonPath('restaurant_id', $restaurant->id)
            ->assertJsonPath('instance', 'pacifico_main')
            ->assertJsonPath('replied', true)
            ->assertJsonPath('used_ai', true);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://evo-pacifico.example/message/sendText/pacifico_main'
            && $request['number'] === '573153403148'
            && str_contains((string) $request['text'], 'inteligencia artificial')
            && str_ends_with((string) $request['text'], 'Claro, te ayudo con tu pedido.'));

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'restaurante_prueba'));
    }

    public function test_webhook_uses_event_instance_instead_of_stale_configured_instance(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'generativelanguage.googleapis.com')) {
                return Http::response($this->fakeGemini('Hola, recibido.'), 200);
            }

            if (str_contains($request->url(), '/message/sendText/')) {
                if (str_contains($request->url(), '/message/sendText/pacifico_main')) {
                    return Http::response([
                        'status' => 404,
                        'error' => 'Not Found',
                        'response' => ['message' => 'The "pacifico_main" instance does not exist.'],
                    ], 404);
                }

                return Http::response(['key' => ['id' => 'mid-event-instance']], 200);
            }

            return Http::response([], 200);
        });

        $restaurant = $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'el-pacifico-event-instance',
            'whatsapp_config' => [
                'instance_name' => 'pacifico_main',
                'instance' => 'restaurante_prueba',
                'base_url' => 'https://evo-pacifico.example',
                'api_key' => 'secret-pacifico',
            ],
        ]);

        $this->postJson('/webhooks/evolution/pacifico_main', $this->realPayload('restaurante_prueba', 'Hola, ¿están abiertos?'))
            ->assertOk()
            ->assertJsonPath('restaurant_id', $restaurant->id)
            ->assertJsonPath('replied', true);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://evo-pacifico.example/message/sendText/restaurante_prueba');
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/message/sendText/pacifico_main'));
    }

    public function test_webhook_falls_back_to_alternate_configured_instance_when_outbound_instance_returns_404(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'generativelanguage.googleapis.com')) {
                return Http::response($this->fakeGemini('Pedido confirmado.'), 200);
            }

            if (str_contains($request->url(), '/message/sendText/')) {
                if (str_contains($request->url(), '/message/sendText/pacifico_main')) {
                    return Http::response([
                        'status' => 404,
                        'error' => 'Not Found',
                        'response' => ['message' => 'The "pacifico_main" instance does not exist.'],
                    ], 404);
                }

                return Http::response(['key' => ['id' => 'mid-fallback-instance']], 200);
            }

            return Http::response([], 200);
        });

        $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'el-pacifico-instance-fallback',
            'whatsapp_config' => [
                'instance_name' => 'pacifico_main',
                'instance' => 'restaurante_prueba',
                'base_url' => 'https://evo-pacifico.example',
                'api_key' => 'secret-pacifico',
            ],
        ]);

        $this->postJson('/webhooks/evolution/pacifico_main', $this->realPayload('pacifico_main', 'Hola'))
            ->assertOk()
            ->assertJsonPath('replied', true);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://evo-pacifico.example/message/sendText/pacifico_main');
        Http::assertSent(fn (Request $request) => $request->url() === 'https://evo-pacifico.example/message/sendText/restaurante_prueba');
    }

    public function test_webhook_uses_fallback_when_gemini_returns_503(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-pacifico.example/*' => Http::response(['key' => ['id' => 'mid-503']], 200),
        ]);

        $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'el-pacifico-503',
            'whatsapp_config' => [
                'instance_name' => 'pacifico_main',
                'base_url' => 'https://evo-pacifico.example',
                'api_key' => 'secret-pacifico',
            ],
        ]);

        $this->postJson('/webhooks/evolution/pacifico_main', $this->realPayload('pacifico_main', 'Hola', [
            'remoteJid' => '573153403148@s.whatsapp.net',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))
            ->assertOk()
            ->assertJsonPath('used_ai', false)
            ->assertJsonPath('replied', true);

        $geminiRequests = collect(Http::recorded())
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), 'generativelanguage.googleapis.com'))
            ->count();

        // Un intento inicial + un reintento automático antes del respaldo.
        $this->assertSame(2, $geminiRequests);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://evo-pacifico.example/message/sendText/pacifico_main'
            && str_contains((string) $request['text'], 'atención directa'));
    }

    public function test_webhook_uses_fallback_when_gemini_times_out(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'generativelanguage.googleapis.com')) {
                throw new ConnectionException('cURL error 28: Operation timed out after 30000 milliseconds');
            }

            return Http::response(['key' => ['id' => 'mid-timeout']], 200);
        });

        $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'el-pacifico-timeout',
            'whatsapp_config' => [
                'instance_name' => 'pacifico_main',
                'base_url' => 'https://evo-pacifico.example',
                'api_key' => 'secret-pacifico',
            ],
        ]);

        $this->postJson('/webhooks/evolution/pacifico_main', $this->realPayload('pacifico_main', 'Hola', [
            'remoteJid' => '573153403148@s.whatsapp.net',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))
            ->assertOk()
            ->assertJsonPath('used_ai', false)
            ->assertJsonPath('replied', true);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://evo-pacifico.example/message/sendText/pacifico_main'
            && str_contains((string) $request['text'], 'atención directa'));
    }

    public function test_webhook_uses_opencode_qwen_model_for_ai_response(): void
    {
        Http::fake([
            'https://opencode.ai/inference/openai/v1/chat/completions' => Http::response([
                'choices' => [
                    ['message' => ['content' => 'Respuesta de Qwen3.']],
                ],
            ], 200),
            'https://evo-pacifico.example/*' => Http::response(['key' => ['id' => 'mid-opencode']], 200),
        ]);

        config([
            'services.ai.provider' => 'opencode',
            'services.ai.api_key' => 'test-opencode-key',
            'services.ai.model' => 'qwen3.8-flash',
            'services.ai.base_url' => 'https://opencode.ai/inference/openai/v1',
            'services.ai.timeout' => 7,
            'services.ai.connect_timeout' => 3,
            'services.ai.max_output_tokens' => 500,
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'el-pacifico-opencode',
            'whatsapp_config' => [
                'instance_name' => 'pacifico_main',
                'base_url' => 'https://evo-pacifico.example',
                'api_key' => 'secret-pacifico',
            ],
        ]);

        $this->postJson('/webhooks/evolution/pacifico_main', $this->realPayload('pacifico_main', '¿Qué platos tienen?', [
            'remoteJid' => '573153403148@s.whatsapp.net',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))
            ->assertOk()
            ->assertJsonPath('restaurant_id', $restaurant->id)
            ->assertJsonPath('replied', true)
            ->assertJsonPath('used_ai', true)
            ->assertJsonPath('provider', 'opencode')
            ->assertJsonPath('model', 'qwen3.8-flash');

        Http::assertSent(function (Request $request) {
            if ($request->url() !== 'https://opencode.ai/inference/openai/v1/chat/completions') {
                return false;
            }

            $messages = (array) data_get($request->data(), 'messages', []);

            return $request->header('Authorization')[0] === 'Bearer test-opencode-key'
                && $request['model'] === 'qwen3.8-flash'
                && $request['max_tokens'] === 500
                && $request['reasoning_effort'] === 'none'
                && ($messages[0]['role'] ?? null) === 'system'
                && ($messages[1]['role'] ?? null) === 'user'
                && str_contains((string) ($messages[1]['content'] ?? ''), 'El Pacífico')
                && str_contains((string) ($messages[1]['content'] ?? ''), '¿Qué platos tienen?');
        });

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'generativelanguage.googleapis.com'));
    }

    public function test_webhook_uses_fallback_when_opencode_times_out(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'opencode.ai/inference/openai/v1/chat/completions')) {
                throw new ConnectionException('cURL error 28: Operation timed out after 7000 milliseconds');
            }

            return Http::response(['key' => ['id' => 'mid-opencode-timeout']], 200);
        });

        config([
            'services.ai.provider' => 'opencode',
            'services.ai.api_key' => 'test-opencode-key',
            'services.ai.model' => 'qwen3.8-flash',
            'services.ai.base_url' => 'https://opencode.ai/inference/openai/v1',
            'services.ai.timeout' => 7,
            'services.ai.connect_timeout' => 3,
        ]);

        $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'el-pacifico-opencode-timeout',
            'whatsapp_config' => [
                'instance_name' => 'pacifico_main',
                'base_url' => 'https://evo-pacifico.example',
                'api_key' => 'secret-pacifico',
            ],
        ]);

        $this->postJson('/webhooks/evolution/pacifico_main', $this->realPayload('pacifico_main', 'Hola', [
            'remoteJid' => '573153403148@s.whatsapp.net',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))
            ->assertOk()
            ->assertJsonPath('used_ai', false)
            ->assertJsonPath('provider', 'opencode')
            ->assertJsonPath('model', 'qwen3.8-flash')
            ->assertJsonPath('replied', true);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://evo-pacifico.example/message/sendText/pacifico_main'
            && str_contains((string) $request['text'], 'atención directa'));
    }

    public function test_webhook_sends_directly_to_lid_when_remote_jid_alt_and_sender_pn_are_null(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response($this->fakeGemini('Te ayudo con tu pedido.'), 200),
            'https://evo-pacifico.example/*' => Http::response(['key' => ['id' => 'mid-lid']], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'el-pacifico-lid',
            'whatsapp_config' => [
                'instance_name' => 'pacifico_main',
                'base_url' => 'https://evo-pacifico.example',
                'api_key' => 'secret-pacifico',
            ],
        ]);

        $payload = $this->realPayload('pacifico_main', 'Hola desde @lid', [
            'remoteJid' => '142988487446682@lid',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]);

        $this->postJson('/webhooks/evolution/pacifico_main', $payload)
            ->assertOk()
            ->assertJsonPath('restaurant_id', $restaurant->id)
            ->assertJsonPath('replied', true);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://evo-pacifico.example/message/sendText/pacifico_main'
            && $request['number'] === '142988487446682@lid'
            && str_contains((string) $request['text'], 'inteligencia artificial')
            && str_ends_with((string) $request['text'], 'Te ayudo con tu pedido.'));

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/chat/findContacts/'));
    }

    public function test_webhook_tries_to_resolve_lid_through_evolution_contacts_when_direct_lid_fails(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'generativelanguage.googleapis.com')) {
                return Http::response($this->fakeGemini('Pedido recibido.'), 200);
            }

            if (str_contains($request->url(), '/chat/findContacts/')) {
                return Http::response([
                    'contacts' => [
                        ['remoteJid' => '573153403148@s.whatsapp.net'],
                    ],
                ], 200);
            }

            if (str_contains($request->url(), '/message/sendText/')) {
                $number = (string) ($request['number'] ?? '');

                if (str_ends_with($number, '@lid')) {
                    return Http::response([
                        'status' => 400,
                        'error' => 'Bad Request',
                        'response' => [
                            'message' => [
                                ['jid' => $number, 'exists' => false],
                            ],
                        ],
                    ], 400);
                }

                return Http::response(['key' => ['id' => 'mid-resolved']], 200);
            }

            return Http::response([], 200);
        });

        $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'el-pacifico-resolve-lid',
            'whatsapp_config' => [
                'instance_name' => 'pacifico_main',
                'base_url' => 'https://evo-pacifico.example',
                'api_key' => 'secret-pacifico',
            ],
        ]);

        $payload = $this->realPayload('pacifico_main', '¿Me confirmas?', [
            'remoteJid' => '142988487446682@lid',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]);

        $this->postJson('/webhooks/evolution/pacifico_main', $payload)
            ->assertOk()
            ->assertJsonPath('replied', true);

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/chat/findContacts/pacifico_main')
            && $request['where']['remoteJid'] === '142988487446682@lid');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://evo-pacifico.example/message/sendText/pacifico_main'
            && $request['number'] === '142988487446682@lid');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://evo-pacifico.example/message/sendText/pacifico_main'
            && $request['number'] === '573153403148@s.whatsapp.net');
    }

    public function test_webhook_uses_payload_instance_and_sender_pn_when_route_does_not_match(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response($this->fakeGemini('Recibido.'), 200),
            'https://evo-pacifico.example/*' => Http::response(['key' => ['id' => 'mid-pn']], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'el-pacifico-pn',
            'whatsapp_config' => [
                'instance_name' => 'pacifico_main',
                'base_url' => 'https://evo-pacifico.example',
                'api_key' => 'secret-pacifico',
            ],
        ]);

        $payload = $this->realPayload('pacifico_main', '¿Tienen domicilio?', [
            'remoteJid' => '142988487446682@lid',
            'remoteJidAlt' => null,
            'senderPn' => '573153403148@s.whatsapp.net',
        ]);

        $this->postJson('/webhooks/evolution/instancia_antigua', $payload)
            ->assertOk()
            ->assertJsonPath('restaurant_id', $restaurant->id)
            ->assertJsonPath('instance', 'pacifico_main')
            ->assertJsonPath('replied', true);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://evo-pacifico.example/message/sendText/pacifico_main'
            && $request['number'] === '573153403148');
    }

    public function test_webhook_ignores_group_and_from_me_with_real_v238_payload(): void
    {
        Http::fake();

        $this->restaurant([
            'whatsapp_config' => [
                'instance_name' => 'pacifico_main',
                'base_url' => 'https://evo-pacifico.example',
            ],
        ]);

        $groupPayload = $this->realPayload('pacifico_main', 'Hola grupo', [
            'remoteJid' => '120363000000000000@g.us',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]);

        $this->postJson('/webhooks/evolution/pacifico_main', $groupPayload)
            ->assertOk()
            ->assertJson(['ignored' => 'non_text_or_empty']);

        $this->postJson('/webhooks/evolution/pacifico_main', $this->realPayload('pacifico_main', 'Mensaje propio', [], true))
            ->assertOk()
            ->assertJson(['ignored' => 'from_me']);

        Http::assertNothingSent();
    }

    public function test_webhook_answers_with_ai_using_only_that_restaurant_context(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response($this->fakeGemini('La pizza cuesta 100.'), 200),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-1']], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'Pizzería Central',
            'slug' => 'pizzeria-central',
            'address' => 'Av. Siempre Viva 123',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'payment_alias' => 'pizza.alias',
                'accepts_transfer' => true,
            ],
        ]);

        Zone::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 25,
            'estimated_minutes' => 20,
            'active' => true,
        ]);

        $this->product($restaurant, 'Pizza Mía', 100);

        $other = $this->restaurant(['whatsapp_config' => ['instance' => 'instOther']]);
        $this->product($other, 'Secreto Ajeno', 999);

        $this->postJson('/webhooks/evolution/instA', $this->payload('instA', 'msg-1', '¿Cuánto cuesta la pizza?'))
            ->assertOk()
            ->assertJsonPath('used_ai', true)
            ->assertJsonPath('replied', true)
            ->assertJsonPath('restaurant_id', $restaurant->id);

        Http::assertSent(function (Request $request) use ($restaurant) {
            if (! str_contains($request->url(), 'generativelanguage.googleapis.com')) {
                return false;
            }

            $body = (string) data_get($request->data(), 'contents.0.parts.0.text', '');

            return str_contains($body, 'Pizzería Central')
                && str_contains($body, 'Pizza Mía')
                && str_contains($body, 'Centro')
                && str_contains($body, 'pizza.alias')
                && str_contains($body, '/pedidos/delivery/'.$restaurant->id)
                && ! str_contains($body, 'Secreto Ajeno');
        });

        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://evo-a.example/message/sendText/instA'
                && $request['number'] === '5491100000000'
                && str_contains((string) $request['text'], 'inteligencia artificial')
                && str_ends_with((string) $request['text'], 'La pizza cuesta 100.');
        });
    }

    public function test_webhook_isolates_restaurants_by_instance(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response($this->fakeGemini('Listo.'), 200),
            'https://evo-b.example/*' => Http::response(['key' => ['id' => 'mid-b']], 200),
        ]);

        $restaurantA = $this->restaurant([
            'business_name' => 'Negocio A',
            'slug' => 'negocio-a',
            'whatsapp_config' => ['instance' => 'instA', 'base_url' => 'https://evo-a.example'],
        ]);
        $this->product($restaurantA, 'Producto Solo A', 10);

        $restaurantB = $this->restaurant([
            'business_name' => 'Negocio B',
            'slug' => 'negocio-b',
            'whatsapp_config' => ['instance' => 'instB', 'base_url' => 'https://evo-b.example'],
        ]);
        $this->product($restaurantB, 'Producto Solo B', 20);

        $this->postJson('/webhooks/evolution/instB', $this->payload('instB', 'msg-b', '¿Qué tienen?'))
            ->assertOk()
            ->assertJsonPath('restaurant_id', $restaurantB->id);

        Http::assertSent(function (Request $request) {
            if (! str_contains($request->url(), 'generativelanguage.googleapis.com')) {
                return false;
            }

            $body = (string) data_get($request->data(), 'contents.0.parts.0.text', '');

            return str_contains($body, 'Negocio B')
                && str_contains($body, 'Producto Solo B')
                && ! str_contains($body, 'Negocio A')
                && ! str_contains($body, 'Producto Solo A');
        });
    }

    public function test_webhook_ignores_own_empty_and_non_message_events(): void
    {
        Http::fake();

        $this->restaurant(['whatsapp_config' => ['instance' => 'instA']]);

        $this->postJson('/webhooks/evolution/instA', $this->payload('instA', 'm1', 'Hola', true))
            ->assertOk()->assertJson(['ignored' => 'from_me']);

        $this->postJson('/webhooks/evolution/instA', $this->payload('instA', 'm2', null))
            ->assertOk()->assertJson(['ignored' => 'non_text_or_empty']);

        $this->postJson('/webhooks/evolution/instA', $this->payload('instA', 'm3', 'Hola', false, 'connection.update'))
            ->assertOk()->assertJson(['ignored' => 'non_message_event']);

        Http::assertNothingSent();
    }

    public function test_webhook_uses_friendly_fallback_when_ai_key_is_missing(): void
    {
        config(['services.ai.api_key' => '']);

        Http::fake([
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-fallback']], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'Café Respaldo',
            'slug' => 'cafe-respaldo',
            'whatsapp_config' => ['instance' => 'instA', 'base_url' => 'https://evo-a.example'],
        ]);

        $this->postJson('/webhooks/evolution/instA', $this->payload('instA', 'm-fallback', '¿Abren hoy?'))
            ->assertOk()
            ->assertJsonPath('used_ai', false)
            ->assertJsonPath('replied', true)
            ->assertJsonPath('restaurant_id', $restaurant->id);

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'generativelanguage.googleapis.com'));

        Http::assertSent(function (Request $request) use ($restaurant) {
            $text = (string) $request['text'];

            return $request->url() === 'https://evo-a.example/message/sendText/instA'
                && str_contains(mb_strtolower($text), 'escríbenos directamente')
                && str_contains($text, '/pedidos/delivery/'.$restaurant->id);
        });
    }

    public function test_webhook_uses_fallback_when_ai_returns_rate_limit(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'quota'], 429),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-429']], 200),
        ]);

        $this->restaurant([
            'business_name' => 'Negocio Límite',
            'slug' => 'negocio-limite',
            'whatsapp_config' => ['instance' => 'instA', 'base_url' => 'https://evo-a.example'],
        ]);

        $this->postJson('/webhooks/evolution/instA', $this->payload('instA', 'm-429', 'Hola'))
            ->assertOk()
            ->assertJsonPath('used_ai', false);

        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://evo-a.example/message/sendText/instA'
                && str_contains((string) $request['text'], 'atención directa');
        });
    }

    public function test_webhook_returns_not_found_for_unknown_instance(): void
    {
        Http::fake();

        $this->postJson('/webhooks/evolution/unknown-instance', $this->payload('unknown-instance'))
            ->assertStatus(404)
            ->assertJson(['ok' => false, 'error' => 'unknown_instance']);

        Http::assertNothingSent();
    }

    public function test_whatsapp_ai_creates_multiturn_order_after_client_leaves_and_returns(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response($this->fakeGemini('Seguimos con tu pedido.'), 200),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-order']], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'Pizzería Central',
            'slug' => 'pizzeria-central-wa-order',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'payment_alias' => 'pizza.alias',
                'accepts_transfer' => true,
                'accepts_cash' => true,
            ],
        ]);

        Zone::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 25,
            'estimated_minutes' => 20,
            'active' => true,
        ]);

        $this->product($restaurant, 'Pizza Mía', 100);

        $send = fn (string $text, string $id) => $this->postJson(
            '/webhooks/evolution/instA',
            $this->realPayload('instA', $text, ['id' => $id]),
        )->assertOk();

        $send('Hola, quiero hacer un pedido', 'order-1');
        $this->assertSame(0, Order::count());

        $send('Quiero 2 pizzas', 'order-2');
        $this->assertSame(0, Order::count());

        // El cliente sale del chat y vuelve un par de horas después.
        $this->travel(2)->hours();

        $send('Es para domicilio en la zona Centro, me llamo Juan, mi teléfono es 3001234567 y mi dirección es Calle 123', 'order-3');
        $this->assertSame(0, Order::count());

        // Al indicar el medio de pago se muestra el resumen; con "Sí" se crea.
        $send('Pago en efectivo', 'order-4');
        $this->assertSame(0, Order::count());

        $response = $send('Sí', 'order-5');

        $order = Order::query()->first();

        $this->assertNotNull($order);
        $this->assertSame('delivery', $order->order_type);
        $this->assertSame('whatsapp', $order->source);
        $this->assertSame(2, (int) $order->items()->firstOrFail()->quantity);
        $this->assertSame('Pizza Mía', $order->items()->firstOrFail()->product_name);
        $this->assertEqualsWithDelta(200.0, (float) $order->subtotal, 0.01);
        $this->assertEqualsWithDelta(25.0, (float) $order->delivery_fee, 0.01);
        $this->assertEqualsWithDelta(225.0, (float) $order->total, 0.01);
        $this->assertStringContainsString('efectivo', (string) $order->notes);

        $response->assertJsonPath('order_id', $order->id)
            ->assertJsonPath('order_number', $order->order_number);

        $this->assertLessThan(8000, (int) $response->json('elapsed_ms'));

        $sentTexts = collect(Http::recorded())
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), '/message/sendText/instA'))
            ->map(fn (array $pair) => (string) ($pair[0]['text'] ?? ''))
            ->values();

        $this->assertTrue($sentTexts->contains(fn (string $text) => str_contains($text, $order->order_number)));
    }

    public function test_whatsapp_ai_keeps_draft_isolated_per_recipient(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response($this->fakeGemini('Ok.'), 200),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-isolation']], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'Pizzería Central',
            'slug' => 'pizzeria-central-wa-isolation',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
            ],
        ]);

        $this->product($restaurant, 'Pizza Mía', 100);

        $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', 'Quiero 2 pizzas', [
            'id' => 'iso-1',
            'senderPn' => '573000000001@s.whatsapp.net',
            'remoteJidAlt' => '573000000001@s.whatsapp.net',
        ]))->assertOk();

        // Otro cliente escribe: no debe heredar el borrador del primero.
        $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', 'Si, confirmo', [
            'id' => 'iso-2',
            'senderPn' => '573000000002@s.whatsapp.net',
            'remoteJidAlt' => '573000000002@s.whatsapp.net',
        ]))->assertOk();

        $this->assertSame(0, Order::count());
    }

    /**
     * Verifica que todo mensaje saliente por WhatsApp sea apto para el cliente:
     * sin instrucciones internas filtradas y sin varias preguntas amontonadas.
     */
    private function assertSafeOutgoingTexts(): void
    {
        $texts = collect(Http::recorded())
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), '/message/sendText/'))
            ->map(fn (array $pair) => (string) ($pair[0]['text'] ?? ''))
            ->values();

        $this->assertNotEmpty($texts, 'No se envió ningún mensaje por WhatsApp.');

        $forbidden = [
            'pide al cliente',
            'no inventes',
            'presenta el resumen',
            'zonas disponibles',
            'siguiente paso',
            'pregunta si',
            'pregunta la',
            'confirma al cliente',
            'informa al cliente',
        ];

        foreach ($texts as $text) {
            $lower = function_exists('mb_strtolower') ? mb_strtolower($text) : strtolower($text);

            foreach ($forbidden as $phrase) {
                $this->assertStringNotContainsString($phrase, $lower, 'El mensaje filtra instrucciones internas: '.$text);
            }

            // Los "?" de una URL (por ejemplo el enlace firmado al mini mapa)
            // no son preguntas: solo cuentan los seguidos de espacio o fin.
            preg_match_all('/\?(?=\s|$)/u', $lower, $questionMarks);
            $this->assertLessThanOrEqual(1, count($questionMarks[0]), 'El mensaje amontona preguntas en un turno: '.$text);
        }
    }

    public function test_whatsapp_fallback_does_not_leak_internal_instructions_or_stack_questions(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-safe-fallback']], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'Pizzería Central',
            'slug' => 'pizzeria-safe-fallback',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'accepts_transfer' => true,
                'accepts_cash' => true,
            ],
        ]);

        Zone::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 4000,
            'estimated_minutes' => 20,
            'active' => true,
        ]);

        $this->product($restaurant, 'Pizza Mía', 100);

        $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', 'Quiero 2 pizzas', [
            'id' => 'safe-fallback-1',
            'remoteJid' => '573153403148@s.whatsapp.net',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))
            ->assertOk()
            ->assertJsonPath('used_ai', false)
            ->assertJsonPath('replied', true);

        $this->assertSafeOutgoingTexts();
    }

    public function test_whatsapp_sanitizes_ai_output_that_echoes_internal_instructions(): void
    {
        $leakyReply = 'Estoy tomando tu pedido. Pide al cliente que indique los platos y cantidades del menú real. '
            .'No inventes platos ni precios. ¿Querés domicilio? ¿Y cómo pagás?';

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response($this->fakeGemini($leakyReply), 200),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-leaky-ai']], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'Pizzería Central',
            'slug' => 'pizzeria-leaky-ai',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'accepts_transfer' => true,
                'accepts_cash' => true,
            ],
        ]);

        Zone::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 4000,
            'estimated_minutes' => 20,
            'active' => true,
        ]);

        $this->product($restaurant, 'Pizza Mía', 100);

        $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', 'Quiero 2 pizzas', [
            'id' => 'leaky-ai-1',
            'remoteJid' => '573153403148@s.whatsapp.net',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))
            ->assertOk()
            ->assertJsonPath('replied', true);

        $this->assertSafeOutgoingTexts();
    }

    public function test_delivery_order_requires_real_shipping_data_before_summary_and_creation(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-shipping']], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'Pizzería Central',
            'slug' => 'pizzeria-shipping-data',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'accepts_transfer' => true,
                'accepts_cash' => true,
            ],
        ]);

        Zone::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 25,
            'estimated_minutes' => 20,
            'active' => true,
        ]);

        $this->product($restaurant, 'Pizza Mía', 100);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', $text, [
            'id' => $id,
            'remoteJid' => '573153403148@s.whatsapp.net',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk();

        $send('Quiero 2 pizzas para domicilio en Centro', 'shipping-1');

        $this->assertSame(0, Order::count());

        // Mientras falten datos no debe mostrarse un resumen final.
        $this->assertFalse($this->outgoingTexts()->contains(
            fn (string $text) => str_contains(strtolower($text), 'resumen de tu pedido')
        ));

        $send('Me llamo Juan', 'shipping-2');
        $this->assertSame(0, Order::count());

        $send('Mi dirección es Calle 123, barrio La Paz, referencia casa verde', 'shipping-3');
        $this->assertSame(0, Order::count());

        $beforeSummary = $this->outgoingTexts();

        $this->assertFalse($beforeSummary->contains(
            fn (string $text) => str_contains(strtolower($text), 'resumen de tu pedido')
        ));
        $this->assertFalse($beforeSummary->contains(
            fn (string $text) => str_contains(strtolower($text), 'calle 123')
        ));

        // Al indicar el pago se muestra el resumen; con "Sí" se crea el pedido.
        $send('Pago en efectivo', 'shipping-4');

        $this->assertSame(0, Order::count());

        $send('Sí', 'shipping-5');

        $order = Order::query()->firstOrFail();

        $this->assertSame('delivery', $order->order_type);
        $this->assertSame('Juan', $order->customer_name);
        $this->assertSame('573153403148', $order->customer_phone);
        $this->assertStringContainsString('calle 123', strtolower((string) $order->customer_address));
        $this->assertStringContainsString('barrio la paz', strtolower((string) $order->customer_address));
        $this->assertEqualsWithDelta(25.0, (float) $order->delivery_fee, 0.01);
        $this->assertEqualsWithDelta(225.0, (float) $order->total, 0.01);
    }

    public function test_delivery_order_never_fills_customer_phone_with_lid(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-lid-phone']], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'Pizzería Central',
            'slug' => 'pizzeria-lid-phone',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'accepts_transfer' => true,
                'accepts_cash' => true,
            ],
        ]);

        Zone::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 25,
            'estimated_minutes' => 20,
            'active' => true,
        ]);

        $this->product($restaurant, 'Pizza Mía', 100);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', $text, [
            'id' => $id,
            'remoteJid' => '142988487446682@lid',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk();

        $send('Quiero 2 pizzas para domicilio en Centro', 'lid-1');
        $send('Me llamo Juan', 'lid-2');
        $send('Mi dirección es Calle 123, barrio La Paz', 'lid-3');

        // Sin un número real, el flujo avanza pero no crea el pedido todavía.
        $this->assertSame(0, Order::count());

        $texts = $this->outgoingTexts();

        $this->assertFalse($texts->contains(
            fn (string $text) => str_contains(strtolower($text), '@lid')
        ));
        $this->assertTrue($texts->contains(
            fn (string $text) => str_contains(strtolower($text), 'dirección')
        ));

        $send('Mi teléfono es 3001234567', 'lid-4');
        $send('Pago en efectivo', 'lid-5');
        $send('Si, confirmo', 'lid-6');

        $order = Order::query()->firstOrFail();

        $this->assertSame('3001234567', $order->customer_phone);
        $this->assertStringNotContainsString('@lid', (string) $order->customer_phone);
    }

    public function test_address_answer_only_updates_address_without_mutating_items_or_reasking_name(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-address-only']], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'Pizzería Central',
            'slug' => 'pizzeria-address-only',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'accepts_transfer' => true,
                'accepts_cash' => true,
            ],
        ]);

        Zone::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 25,
            'estimated_minutes' => 20,
            'active' => true,
        ]);

        $this->product($restaurant, 'Pargo frito', 100);
        // Alias "playa" aparece dentro de la dirección para comprobar que no
        // se interpreta como un plato nuevo.
        $this->product($restaurant, 'Playa', 50);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', $text, [
            'id' => $id,
            'remoteJid' => '573153403148@s.whatsapp.net',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk();

        $send('Quiero 1 pargo frito para domicilio en Centro', 'address-1');
        $send('Carlos Alberto', 'address-2');
        $send('Av/ la playa tres cruces', 'address-3');
        $send('Carlos Alberto', 'address-3b');

        $this->assertSame(0, Order::count());

        $afterAddress = (string) $this->outgoingTexts()->last();
        $afterAddressLower = strtolower($afterAddress);

        $this->assertStringNotContainsString('Anoté', $afterAddress);
        $this->assertStringNotContainsString('¿A nombre de quién', $afterAddress);
        $this->assertStringContainsString('pagar', $afterAddressLower);
        $this->assertStringContainsString('transferencia', $afterAddressLower);
        $this->assertStringContainsString('efectivo', $afterAddressLower);

        // El pago muestra el resumen y con "Sí" se crea el pedido.
        $send('Pago en efectivo', 'address-4');
        $this->assertSame(0, Order::count());

        $send('Sí', 'address-4b');

        $order = Order::query()->firstOrFail();

        $this->assertSame('Carlos Alberto', $order->customer_name);
        $this->assertStringContainsString('playa tres cruces', strtolower((string) $order->customer_address));
        $this->assertSame(1, $order->items()->count());
        $this->assertSame('Pargo frito', $order->items()->firstOrFail()->product_name);
        $this->assertSame(1, (int) $order->items()->firstOrFail()->quantity);
        $this->assertEqualsWithDelta(125.0, (float) $order->total, 0.01);
    }

    public function test_address_with_local_word_keeps_delivery_and_does_not_add_products(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-address-local']], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'Pizzería Central',
            'slug' => 'pizzeria-address-local',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'accepts_transfer' => true,
                'accepts_cash' => true,
            ],
        ]);

        Zone::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 25,
            'estimated_minutes' => 20,
            'active' => true,
        ]);

        $this->product($restaurant, 'Pargo frito', 100);
        $this->product($restaurant, 'Playa', 50);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', $text, [
            'id' => $id,
            'remoteJid' => '573153403148@s.whatsapp.net',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk();

        $send('Quiero 1 pargo frito para domicilio en Centro', 'address-local-1');
        $send('Carlos Alberto', 'address-local-2');
        $send('Av/ la playa tres cruces, local 5', 'address-local-3');
        $send('Carlos Alberto', 'address-local-3b');

        $afterAddress = (string) $this->outgoingTexts()->last();

        $this->assertStringNotContainsString('Anoté', $afterAddress);
        $this->assertStringContainsString('pagar', strtolower($afterAddress));

        $send('Pago en efectivo', 'address-local-4');
        $send('Si, confirmo', 'address-local-5');

        $order = Order::query()->firstOrFail();

        $this->assertSame('delivery', $order->order_type);
        $this->assertStringContainsString('local 5', strtolower((string) $order->customer_address));
        $this->assertSame(1, $order->items()->count());
        $this->assertSame('Pargo frito', $order->items()->firstOrFail()->product_name);
    }

    public function test_payment_method_is_asked_and_never_assumed_as_transfer(): void
    {
        Http::fake([
            // Si el flujo dejara responder a la IA en este punto, este texto
            // reproduciría el error de asumir transferencia.
            'https://generativelanguage.googleapis.com/*' => Http::response($this->fakeGemini('¿Confirmás pago por transferencia?'), 200),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-payment-question']], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'Pizzería Central',
            'slug' => 'pizzeria-payment-question',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'accepts_transfer' => true,
                'accepts_cash' => true,
            ],
        ]);

        Zone::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 25,
            'estimated_minutes' => 20,
            'active' => true,
        ]);

        $this->product($restaurant, 'Pargo frito', 100);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', $text, [
            'id' => $id,
            'remoteJid' => '573153403148@s.whatsapp.net',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk();

        $send('Quiero 1 pargo frito para domicilio en Centro', 'payment-1');
        $send('Carlos Alberto', 'payment-2');
        $send('Av/ la playa tres cruces', 'payment-3');
        $send('Carlos Alberto', 'payment-3b');

        $this->assertSame(0, Order::count());

        $paymentQuestion = (string) $this->outgoingTexts()->last();
        $paymentQuestionLower = strtolower($paymentQuestion);

        $this->assertStringNotContainsString('confirmás pago por transferencia', $paymentQuestionLower);
        $this->assertStringContainsString('prefieres pagar', $paymentQuestionLower);
        $this->assertStringContainsString('transferencia', $paymentQuestionLower);
        $this->assertStringContainsString('efectivo', $paymentQuestionLower);

        $send('Pago en efectivo', 'payment-4');

        $summary = (string) $this->outgoingTexts()->last();

        $this->assertStringContainsString('Pago por Efectivo', $summary);

        $send('Si, confirmo', 'payment-5');

        $order = Order::query()->firstOrFail();

        $this->assertStringContainsString('efectivo', strtolower((string) $order->notes));
    }

    public function test_no_after_adding_item_advances_and_order_can_be_completed_without_generic_fallback(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-no-flow']], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'pacifico-no-flow',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'accepts_cash' => true,
            ],
        ]);

        $this->product($restaurant, 'Pargo frito', 32000);
        $this->zone($restaurant);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', $text, [
            'id' => $id,
            'remoteJid' => '142988487446682@lid',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk();

        // Un plato suelto después de que el asistente pidió el pedido debe
        // agregarse igual, aunque el cliente no escriba "quiero".
        $send('Pargo frito', 'no-flow-1');

        $afterItem = (string) $this->outgoingTexts()->last();

        $this->assertStringNotContainsString('asistente automático no está disponible', $afterItem);
        $this->assertTrue($this->asksForCustomerData($afterItem), 'Debe pedir el siguiente dato del cliente: '.$afterItem);

        $send('1', 'no-flow-2');

        $afterQuantity = (string) $this->outgoingTexts()->last();

        $this->assertStringNotContainsString('asistente automático no está disponible', $afterQuantity);
        $this->assertTrue($this->asksForCustomerData($afterQuantity), 'Debe pedir el siguiente dato del cliente: '.$afterQuantity);

        $send('No', 'no-flow-3');

        $afterNo = (string) $this->outgoingTexts()->last();

        $this->assertStringNotContainsString('asistente automático no está disponible', $afterNo);
        $this->assertTrue($this->asksForCustomerData($afterNo), 'Debe pedir el siguiente dato del cliente: '.$afterNo);

        $send('Calle 123', 'no-flow-3b');
        $send('Carlos Alberto', 'no-flow-4');
        $send('3001234567', 'no-flow-5');
        // El pago muestra el resumen y con "Sí" se crea el pedido.
        $send('Pago en efectivo', 'no-flow-6');
        $send('Sí', 'no-flow-7');

        $order = Order::query()->firstOrFail();

        $this->assertSame('Carlos Alberto', $order->customer_name);
        $this->assertSame('delivery', $order->order_type);
        $this->assertSame(1, $order->items()->count());
        $this->assertSame('Pargo frito', $order->items()->firstOrFail()->product_name);
        $this->assertSame(1, (int) $order->items()->firstOrFail()->quantity);

        foreach ($this->outgoingTexts() as $text) {
            $this->assertStringNotContainsString('asistente automático no está disponible', $text);
        }
    }

    public function test_fallback_menu_url_uses_configured_app_url_instead_of_request_host(): void
    {
        config(['app.url' => 'https://menu.example.test']);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-url']], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'pacifico-url',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
            ],
        ]);

        $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', 'Hola', [
            'id' => 'url-1',
            'remoteJid' => '142988487446682@lid',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk();

        $fallback = (string) $this->outgoingTexts()->last();

        $this->assertStringContainsString('asistente automático no está disponible', $fallback);
        $this->assertStringContainsString('https://menu.example.test/pedidos/delivery/'.$restaurant->id, $fallback);
        $this->assertStringNotContainsString('host.docker.internal', $fallback);
    }

    public function test_human_takeover_pauses_assistant_for_five_minutes_and_then_resumes(): void
    {
        $botMessageIds = [];

        Http::fake(function (Request $request) use (&$botMessageIds) {
            if (str_contains($request->url(), 'generativelanguage.googleapis.com')) {
                return Http::response($this->fakeGemini('Respuesta del bot.'), 200);
            }

            if (str_contains($request->url(), '/message/sendText/')) {
                $messageId = 'bot-'.(count($botMessageIds) + 1);
                $botMessageIds[] = $messageId;

                return Http::response(['key' => ['id' => $messageId]], 201);
            }

            return Http::response([], 200);
        });

        $restaurant = $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'pacifico-human-takeover',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
            ],
        ]);

        $send = fn (string $text, string $id, bool $fromMe = false) => $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', $text, [
            'id' => $id,
            'remoteJid' => '142988487446682@lid',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ], $fromMe))->assertOk();

        $send('Hola', 'customer-1');

        $this->assertCount(1, $this->outgoingTexts());
        $this->assertSame('bot-1', $botMessageIds[0] ?? null);

        // El eco del mensaje que envió el propio bot no debe pausar el asistente.
        $send('Mensaje enviado por el bot', 'bot-1', true)
            ->assertJson(['ignored' => 'from_me_bot']);

        $send('¿Seguimos?', 'customer-2');

        $this->assertCount(2, $this->outgoingTexts());

        // Un mensaje humano del restaurante pausa el asistente por 5 minutos.
        $send('Hola, soy el vendedor', 'human-1', true)
            ->assertJson([
                'ignored' => 'from_me',
                'human_takeover' => true,
            ]);

        $send('Cliente durante la pausa', 'customer-3')
            ->assertJson(['ignored' => 'human_takeover_active']);

        $this->assertCount(2, $this->outgoingTexts());

        $this->travel(301)->seconds();

        $send('Cliente después de la pausa', 'customer-4')
            ->assertJson(['replied' => true]);

        $this->assertCount(3, $this->outgoingTexts());
    }

    public function test_human_payment_confirmation_updates_order_and_resume_uses_real_status(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response($this->fakeGemini('Ok.'), 200),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-human-payment']], 201),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'pacifico-human-payment',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'accepts_cash' => true,
            ],
        ]);

        $this->product($restaurant, 'Pargo frito', 32000);
        $this->zone($restaurant);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', $text, [
            'id' => $id,
            'remoteJid' => '142988487446682@lid',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk();

        $send('Quiero 1 Pargo frito para domicilio en Centro, mi dirección es Calle 123', 'payment-human-1');
        $send('Carlos Alberto', 'payment-human-2');
        $send('3001234567', 'payment-human-3');
        $send('Pago en efectivo', 'payment-human-4');
        $send('Sí', 'payment-human-5');

        $order = Order::query()->firstOrFail();

        $this->assertSame('pending', $order->payment_status);

        $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', 'Pago confirmado', [
            'id' => 'human-payment-confirmed',
            'remoteJid' => '142988487446682@lid',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ], true))->assertOk()->assertJson([
            'ignored' => 'from_me',
            'human_takeover' => true,
            'payment_synced' => true,
        ]);

        $order->refresh();

        $this->assertSame('paid', $order->payment_status);
        $this->assertNotNull($order->paid_at);

        $order->update(['status' => 'preparing']);
        $this->travel(301)->seconds();

        $send('¿Cómo va mi pedido?', 'payment-human-6');

        $status = (string) $this->outgoingTexts()->last();

        $this->assertStringContainsString($order->order_number, $status);
        $this->assertStringContainsString('En preparación', $status);
        $this->assertStringContainsString('Pago: confirmado', $status);
        $this->assertStringNotContainsString('Pago: pendiente', $status);
    }

    public function test_payment_methods_are_presented_before_confirmation_and_receipt_is_accepted(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-payment-flow']], 201),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'pacifico-payment-flow',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'accepts_transfer' => true,
                'accepts_cash' => true,
                'payment_alias' => 'pacifico.alias',
                'payment_cbu' => '0000003100012345678901',
                'account_holder' => 'El Pacífico SAS',
                'bank_name' => 'Bancolombia',
            ],
        ]);

        $this->product($restaurant, 'Pargo frito', 32000);
        $this->zone($restaurant);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', $text, [
            'id' => $id,
            'remoteJid' => '142988487446682@lid',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk();

        $send('Quiero 1 Pargo frito para domicilio en Centro, mi dirección es Calle 123', 'payment-flow-1');
        $send('Carlos Alberto', 'payment-flow-2');
        $send('3001234567', 'payment-flow-3');

        $paymentQuestion = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('transferencia', $paymentQuestion);
        $this->assertStringContainsString('efectivo', $paymentQuestion);
        $this->assertStringContainsString('comprobante', $paymentQuestion);

        $send('Transferencia', 'payment-flow-4');

        $summary = (string) $this->outgoingTexts()->last();
        $summaryLower = strtolower($summary);

        $this->assertStringContainsString('RESUMEN DE TU PEDIDO', $summary);
        $this->assertStringContainsString('Pago por transferencia', $summary);
        $this->assertStringContainsString('Titular: El Pacífico SAS', $summary);
        $this->assertStringContainsString('Entidad / Billetera: Bancolombia', $summary);
        $this->assertStringContainsString('Llave / Alias: pacifico.alias', $summary);
        $this->assertStringContainsString('Cuenta: 0000003100012345678901', $summary);
        $this->assertStringContainsString('comprobante', $summaryLower);
        $this->assertStringNotContainsString('¿Confirmás', $summary);
        $this->assertSame(1, substr_count($summaryLower, 'resumen de tu pedido'));
        $this->assertSame(0, Order::count());

        $send('Comprobante 12345', 'payment-flow-5');

        $order = Order::query()->firstOrFail();
        $confirmation = (string) $this->outgoingTexts()->last();

        $this->assertSame('pending', $order->status);
        $this->assertSame('pending', $order->payment_status);
        $this->assertStringContainsString('espera de validación', $confirmation);
        $this->assertStringContainsString($order->order_number, $confirmation);
        $this->assertStringContainsString('Total:', $confirmation);
        $this->assertStringNotContainsString('?', $confirmation);
        $this->assertStringNotContainsString('RESUMEN DE TU PEDIDO', $confirmation);
        $this->assertStringContainsString('Comprobante: 12345', (string) $order->notes);
    }

    public function test_image_receipt_creates_order_after_summary(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-image-receipt']], 201),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'pacifico-image-receipt',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'accepts_transfer' => true,
                'accepts_cash' => true,
                'payment_alias' => 'pacifico.alias',
                'payment_cbu' => '0000003100012345678901',
                'account_holder' => 'El Pacífico SAS',
                'bank_name' => 'Bancolombia',
            ],
        ]);

        $this->product($restaurant, 'Pargo frito', 32000);
        $this->zone($restaurant);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', $text, [
            'id' => $id,
            'remoteJid' => '142988487446682@lid',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk();

        $send('Quiero 1 Pargo frito para domicilio en Centro, mi dirección es Calle 123', 'image-receipt-1');
        $send('Carlos Alberto', 'image-receipt-2');
        $send('3001234567', 'image-receipt-3');
        $send('Transferencia', 'image-receipt-4');

        $this->assertSame(0, Order::count());

        // Imagen sin texto: debe detectarse como comprobante de pago.
        $this->postJson('/webhooks/evolution/instA', [
            'event' => 'messages.upsert',
            'instance' => 'instA',
            'data' => [
                'key' => [
                    'remoteJid' => '142988487446682@lid',
                    'remoteJidAlt' => null,
                    'senderPn' => null,
                    'fromMe' => false,
                    'id' => 'image-receipt-5',
                ],
                'messageType' => 'imageMessage',
                'message' => [
                    'imageMessage' => [
                        'mimetype' => 'image/jpeg',
                        'url' => 'https://example.test/comprobante.jpg',
                    ],
                ],
                'pushName' => 'Cliente',
            ],
        ])->assertOk();

        $order = Order::query()->firstOrFail();
        $confirmation = (string) $this->outgoingTexts()->last();

        $this->assertSame('pending', $order->status);
        $this->assertSame('pending', $order->payment_status);
        $this->assertStringContainsString('espera de validación', $confirmation);
        $this->assertStringContainsString($order->order_number, $confirmation);
        $this->assertStringNotContainsString('asistente automático no está disponible', $confirmation);
    }

    public function test_image_receipt_with_unrelated_caption_is_stored_and_creates_order(): void
    {
        Storage::fake('local');

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-a.example/chat/getBase64FromMediaMessage/*' => Http::response([
                'base64' => base64_encode('fake-receipt-binary'),
                'mimetype' => 'image/jpeg',
            ], 200),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-image-caption']], 201),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'pacifico-image-caption',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'accepts_transfer' => true,
                'accepts_cash' => true,
                'payment_alias' => 'pacifico.alias',
                'payment_cbu' => '0000003100012345678901',
                'account_holder' => 'El Pacífico SAS',
                'bank_name' => 'Bancolombia',
            ],
        ]);

        $this->product($restaurant, 'Pargo frito', 32000);
        $this->zone($restaurant);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', $text, [
            'id' => $id,
            'remoteJid' => '142988487446682@lid',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk();

        $send('Quiero 1 Pargo frito para domicilio en Centro, mi dirección es Calle 123', 'image-caption-1');
        $send('Carlos Alberto', 'image-caption-2');
        $send('3001234567', 'image-caption-3');
        $send('Transferencia', 'image-caption-4');

        $this->assertSame(0, Order::count());

        // La imagen trae un caption que no habla de pago ("Alarma desactivada").
        // Aun así debe registrarse como comprobante y crear el pedido.
        $this->postJson('/webhooks/evolution/instA', [
            'event' => 'messages.upsert',
            'instance' => 'instA',
            'data' => [
                'key' => [
                    'remoteJid' => '142988487446682@lid',
                    'remoteJidAlt' => null,
                    'senderPn' => null,
                    'fromMe' => false,
                    'id' => 'image-caption-5',
                ],
                'messageType' => 'imageMessage',
                'message' => [
                    'imageMessage' => [
                        'mimetype' => 'image/jpeg',
                        'caption' => 'Alarma desactivada',
                        'url' => 'https://mmg.whatsapp.net/fake-encrypted',
                    ],
                ],
                'pushName' => 'Cliente',
            ],
        ])->assertOk();

        $order = Order::query()->firstOrFail();
        $confirmation = (string) $this->outgoingTexts()->last();

        $this->assertSame(1, $order->items()->count());
        $this->assertSame('Pargo frito', $order->items()->firstOrFail()->product_name);
        $this->assertSame('pending', $order->payment_status);
        $this->assertStringContainsString('Comprobante image recibido', (string) $order->notes);
        $this->assertStringNotContainsString('alarma', strtolower((string) $order->notes));
        $this->assertStringNotContainsString('alarma', strtolower((string) $order->customer_address));
        $this->assertNotEmpty(Storage::disk('local')->allFiles('payment-proofs/'.$restaurant->id));
        $this->assertStringContainsString('espera de validación', $confirmation);
        $this->assertStringNotContainsString('No se pudo crear el pedido', $confirmation);
    }

    public function test_ya_transferi_while_awaiting_receipt_registers_order_and_explains_proof(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-ya-transfers']], 201),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'pacifico-ya-transfers',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'accepts_transfer' => true,
                'accepts_cash' => true,
                'payment_alias' => 'pacifico.alias',
                'account_holder' => 'El Pacífico SAS',
                'bank_name' => 'Bancolombia',
            ],
        ]);

        $this->product($restaurant, 'Pargo frito', 32000);
        $this->zone($restaurant);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', $text, [
            'id' => $id,
            'remoteJid' => '142988487446682@lid',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk();

        $send('Quiero 1 Pargo frito para domicilio en Centro, mi dirección es Calle 123', 'ya-transfers-1');
        $send('Carlos Alberto', 'ya-transfers-2');
        $send('3001234567', 'ya-transfers-3');
        $send('Transferencia', 'ya-transfers-4');

        $this->assertSame(0, Order::count());

        // Confirma la transferencia sin adjuntar imagen: el pedido se registra
        // y se le indica claramente que puede enviar la foto del comprobante.
        $send('Ya transferí', 'ya-transfers-5');

        $order = Order::query()->firstOrFail();
        $confirmation = (string) $this->outgoingTexts()->last();
        $confirmationLower = strtolower($confirmation);

        $this->assertSame(1, Order::count());
        $this->assertSame('pending', $order->payment_status);
        $this->assertStringContainsString('espera de validación', $confirmationLower);
        $this->assertStringContainsString('foto o captura del comprobante', $confirmationLower);
        $this->assertStringContainsString('validación del pago', $confirmationLower);
        $this->assertStringNotContainsString('no se pudo crear el pedido', $confirmationLower);
        $this->assertNotSame('', trim($confirmation));
    }

    public function test_top_level_key_from_me_activates_human_takeover(): void
    {
        Http::fake();

        $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'pacifico-top-level-from-me',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
            ],
        ]);

        $this->postJson('/webhooks/evolution/instA', [
            'event' => 'messages.upsert',
            'instance' => 'instA',
            'key' => [
                'remoteJid' => '142988487446682@lid',
                'fromMe' => true,
                'id' => 'top-level-human-1',
            ],
            'messageType' => 'conversation',
            'message' => ['conversation' => 'Pago confirmado'],
        ])->assertOk()->assertJson([
            'ignored' => 'from_me',
            'human_takeover' => true,
        ]);

        $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', 'Hola', [
            'id' => 'top-level-customer-1',
            'remoteJid' => '142988487446682@lid',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk()->assertJson(['ignored' => 'human_takeover_active']);

        Http::assertNothingSent();
    }

    public function test_human_takeover_matches_lid_and_phone_aliases_from_from_me_payload(): void
    {
        Http::fake();

        $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'pacifico-lid-alias-takeover',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
            ],
        ]);

        // En producción el fromMe puede traer el teléfono en remoteJid y el
        // LID del cliente en remoteJidAlt. Hay que pausar ambos alias.
        $this->postJson('/webhooks/evolution/instA', [
            'event' => 'messages.upsert',
            'instance' => 'instA',
            'data' => [
                'key' => [
                    'remoteJid' => '573241848185@s.whatsapp.net',
                    'remoteJidAlt' => '142988487446682@lid',
                    'fromMe' => true,
                    'id' => 'lid-alias-human-1',
                ],
                'messageType' => 'conversation',
                'message' => ['conversation' => 'Pago confirmado'],
            ],
        ])->assertOk()->assertJson([
            'ignored' => 'from_me',
            'human_takeover' => true,
        ]);

        $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', 'Hola', [
            'id' => 'lid-alias-customer-1',
            'remoteJid' => '142988487446682@lid',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk()->assertJson(['ignored' => 'human_takeover_active']);

        Http::assertNothingSent();
    }

    public function test_human_takeover_matches_completed_order_phone_when_from_me_has_no_lid(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-phone-alias']], 201),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'pacifico-phone-alias-takeover',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'accepts_cash' => true,
            ],
        ]);

        $this->product($restaurant, 'Pargo frito', 32000);
        $this->zone($restaurant);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', $text, [
            'id' => $id,
            'remoteJid' => '142988487446682@lid',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk();

        $send('Quiero 1 Pargo frito para domicilio en Centro, mi dirección es Calle 123', 'phone-alias-1');
        $send('Carlos Alberto', 'phone-alias-2');
        $send('3241848185', 'phone-alias-3');
        $send('Pago en efectivo', 'phone-alias-4');
        $send('Sí', 'phone-alias-5');

        $this->assertSame(1, Order::count());
        $sentBeforeHuman = $this->outgoingTexts()->count();

        // Producción: el fromMe trae solo el teléfono; el cliente escribe por LID.
        $this->postJson('/webhooks/evolution/instA', [
            'event' => 'messages.upsert',
            'instance' => 'instA',
            'data' => [
                'key' => [
                    'remoteJid' => '573241848185@s.whatsapp.net',
                    'fromMe' => true,
                    'id' => 'phone-alias-human-1',
                ],
                'messageType' => 'conversation',
                'message' => ['conversation' => 'Pago confirmado'],
            ],
        ])->assertOk()->assertJson([
            'ignored' => 'from_me',
            'human_takeover' => true,
        ]);

        $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', 'Hola', [
            'id' => 'phone-alias-customer-1',
            'remoteJid' => '142988487446682@lid',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk()->assertJson(['ignored' => 'human_takeover_active']);

        $this->assertSame($sentBeforeHuman, $this->outgoingTexts()->count());
    }

    public function test_acknowledgements_after_order_do_not_repeat_validation_or_create_loops(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-after-order']], 201),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'pacifico-after-order',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'accepts_cash' => true,
            ],
        ]);

        $this->product($restaurant, 'Pargo frito', 32000);
        $this->zone($restaurant);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', $text, [
            'id' => $id,
            'remoteJid' => '142988487446682@lid',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk();

        $send('Quiero 1 Pargo frito para domicilio en Centro, mi dirección es Calle 123', 'after-order-1');
        $send('Carlos Alberto', 'after-order-2');
        $send('3001234567', 'after-order-3');
        $send('Pago en efectivo', 'after-order-4');
        $send('Sí', 'after-order-5');

        $this->assertSame(1, Order::count());

        foreach (['Okey', 'Listo', 'Gracias', 'Pago confirmado'] as $index => $text) {
            $send($text, 'after-order-ack-'.$index);

            $reply = (string) $this->outgoingTexts()->last();

            $this->assertLessThan(160, mb_strlen($reply));
            $this->assertStringNotContainsString('RESUMEN DE TU PEDIDO', $reply);
            $this->assertStringNotContainsString('¿Confirmás', $reply);
            $this->assertStringNotContainsString('espera de validación', $reply);
            $this->assertStringNotContainsString('Pago: pendiente', $reply);
        }

        $this->assertSame(1, Order::count());
    }

    public function test_cash_delivery_order_offers_change_and_never_asks_for_transfer_proof(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-cash-change']], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'Pizzería Central',
            'slug' => 'pizzeria-cash-change',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'accepts_transfer' => false,
                'accepts_cash' => true,
                'payment_alias' => 'no.debe.aparecer',
                'payment_cbu' => '0000000000000000000000',
            ],
        ]);

        Zone::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 25,
            'estimated_minutes' => 20,
            'active' => true,
        ]);

        $this->product($restaurant, 'Pizza Mía', 100);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', $text, [
            'id' => $id,
            'remoteJid' => '573153403148@s.whatsapp.net',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk();

        $send('Quiero 2 pizzas para domicilio en Centro', 'cash-1');
        $send('Me llamo Juan', 'cash-2');
        $send('Mi dirección es Calle 123', 'cash-3');

        $this->assertSame(0, Order::count());

        // El pago en efectivo, con el monto para el cambio, cierra el pedido
        // en ese mismo mensaje sin pedir un "SI" adicional.
        $send('Pago en efectivo con 50.000', 'cash-4');

        $confirmation = (string) $this->outgoingTexts()->last();
        $confirmationLower = strtolower($confirmation);

        $this->assertStringContainsString('Pago por Efectivo', $confirmation);
        $this->assertStringContainsString('cambio', $confirmationLower);
        $this->assertStringNotContainsString('alias', $confirmationLower);
        $this->assertStringNotContainsString('cbu', $confirmationLower);
        $this->assertSafeOutgoingTexts();

        $this->assertSame(0, Order::count());

        $send('Sí', 'cash-5');

        $order = Order::query()->firstOrFail();

        $this->assertSame('delivery', $order->order_type);
        $this->assertSame('pending', $order->payment_status);
        $this->assertStringContainsString('efectivo', strtolower((string) $order->notes));
        $this->assertStringContainsString('50000', (string) $order->notes);
    }

    public function test_customer_can_remove_items_and_switch_order_type_before_confirming(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-edit-draft']], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'Pizzería Central',
            'slug' => 'pizzeria-edit-draft',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'accepts_transfer' => false,
                'accepts_cash' => true,
            ],
        ]);

        Zone::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 25,
            'estimated_minutes' => 20,
            'active' => true,
        ]);

        $this->product($restaurant, 'Pizza Mía', 100);
        $this->product($restaurant, 'Jugo Natural', 50);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', $text, [
            'id' => $id,
            'remoteJid' => '573153403148@s.whatsapp.net',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk();

        $send('Quiero 2 pizzas para domicilio en Centro', 'edit-1');
        $send('Me llamo Juan', 'edit-2');
        $send('Mi dirección es Calle 123', 'edit-3');

        $this->assertSame(0, Order::count());

        $send('Cambia las pizzas a 3', 'edit-4b');

        $afterQuantityChange = (string) $this->outgoingTexts()->last();

        $this->assertStringContainsString('3 x Pizza Mía', $afterQuantityChange);
        $this->assertSame(0, Order::count());

        $send('Quita la pizza', 'edit-5');

        $afterRemove = strtolower((string) $this->outgoingTexts()->last());

        $this->assertSame(0, Order::count());
        $this->assertStringNotContainsString('2 x pizza', $afterRemove);
        $this->assertTrue(
            str_contains($afterRemove, 'plato') || str_contains($afterRemove, 'menu'),
            'Debe volver a pedir los platos que faltan: '.$afterRemove
        );

        $send('Agrega 1 jugo', 'edit-6');

        $afterAdd = (string) $this->outgoingTexts()->last();

        $this->assertStringContainsString('Jugo Natural', $afterAdd);

        $send('Cambiar a retiro', 'edit-7');

        $this->assertSame(0, Order::count());

        // El canal solo opera a domicilio: el cambio a retiro se ignora y el
        // pedido se mantiene como domicilio con la tarifa de la zona.
        $send('Pago en efectivo', 'edit-8');
        $send('Sí', 'edit-9');

        $order = Order::query()->firstOrFail();

        $this->assertSame('delivery', $order->order_type);
        $this->assertSame(1, $order->items()->count());
        $this->assertSame('Jugo Natural', $order->items()->firstOrFail()->product_name);
        $this->assertEqualsWithDelta(25.0, (float) $order->delivery_fee, 0.01);
        $this->assertEqualsWithDelta(75.0, (float) $order->total, 0.01);
    }

    public function test_status_query_without_code_finds_latest_active_order_by_phone(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-status-phone']], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'pacifico-status-phone',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'accepts_cash' => true,
            ],
        ]);

        $this->product($restaurant, 'Pargo frito', 32000);
        $this->zone($restaurant);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', $text, [
            'id' => $id,
            'remoteJid' => '573153403148@s.whatsapp.net',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk();

        $send('Quiero 1 Pargo frito para domicilio en Centro, mi dirección es Calle 123', 'status-1');
        $send('Carlos Alberto', 'status-2');
        $send('Pago en efectivo', 'status-3');
        $send('Si, confirmo', 'status-4');

        $order = Order::query()->firstOrFail();

        $this->assertSame('573153403148', $order->customer_phone);

        // Simula una conversación nueva: sin el código guardado en la memoria
        // de la conversación, el estado debe resolverse por el teléfono.
        Cache::flush();

        $send('¿Cómo va mi pedido?', 'status-5');

        $reply = (string) $this->outgoingTexts()->last();

        $this->assertStringContainsString($order->order_number, $reply);
        $this->assertStringContainsString('En espera', $reply);
        $this->assertStringContainsString('Seguimiento:', $reply);
    }

    public function test_restaurant_without_cash_offers_transfer_instead_of_failing_or_looping(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-cash-unavailable']], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'Pizzería Central',
            'slug' => 'pizzeria-cash-unavailable',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'accepts_transfer' => true,
                'accepts_cash' => false,
                'payment_alias' => 'pacifico.alias',
                'account_holder' => 'El Pacífico',
                'bank_name' => 'Nequi',
            ],
        ]);

        $this->product($restaurant, 'Pargo frito', 100);
        $this->zone($restaurant);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', $text, [
            'id' => $id,
            'remoteJid' => '573153403148@s.whatsapp.net',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk();

        $send('Quiero 1 pargo frito para domicilio en Centro, mi dirección es Calle 123', 'cash-unavailable-1');
        $send('Carlos Alberto', 'cash-unavailable-2');
        $send('3001234567', 'cash-unavailable-3');

        $this->assertSame(0, Order::count());

        // Intenta pagar en efectivo: no debe crearse el pedido ni caer en el
        // error genérico. Debe explicar y ofrecer la transferencia real.
        $send('Pago en efectivo', 'cash-unavailable-4');

        $cashReply = (string) $this->outgoingTexts()->last();
        $cashReplyLower = strtolower($cashReply);

        $this->assertSame(0, Order::count());
        $this->assertStringNotContainsString('no se pudo crear el pedido', $cashReplyLower);
        $this->assertStringContainsString('no recibe pagos en efectivo', $cashReplyLower);
        $this->assertStringContainsString('transferencia', $cashReplyLower);
        $this->assertStringContainsString('pacifico.alias', $cashReplyLower);
        $this->assertStringContainsString('cancelar', $cashReplyLower);
        $this->assertSafeOutgoingTexts();

        // Al elegir transferencia avanza al resumen con los datos de la cuenta
        // (no vuelve a repetir el bloqueo del efectivo).
        $send('Transferencia', 'cash-unavailable-5');

        $summary = (string) $this->outgoingTexts()->last();

        $this->assertSame(0, Order::count());
        $this->assertStringContainsString('Pago por transferencia', $summary);
        $this->assertStringContainsString('pacifico.alias', $summary);
        $this->assertStringNotContainsString('no recibe pagos en efectivo', strtolower($summary));

        // Y el flujo puede completarse con el comprobante.
        $send('Ya transferi, comprobante ABC123', 'cash-unavailable-6');

        $order = Order::query()->firstOrFail();

        $this->assertStringContainsString('transferencia', strtolower((string) $order->notes));
        $this->assertStringContainsString('abc123', strtolower((string) $order->notes));
    }

    public function test_cash_outside_schedule_offers_transfer_with_available_hours(): void
    {
        $this->travelTo(Carbon::parse('2026-03-10 20:00:00', 'America/Bogota'));

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-cash-schedule']], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'Pizzería Central',
            'slug' => 'pizzeria-cash-schedule',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'accepts_transfer' => true,
                'accepts_cash' => true,
                'cash_start_time' => '09:00',
                'cash_end_time' => '17:00',
                'timezone' => 'America/Bogota',
                'payment_alias' => 'pacifico.alias',
                'account_holder' => 'El Pacífico',
                'bank_name' => 'Nequi',
            ],
        ]);

        $this->product($restaurant, 'Pargo frito', 100);
        $this->zone($restaurant);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', $text, [
            'id' => $id,
            'remoteJid' => '573153403148@s.whatsapp.net',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk();

        $send('Quiero 1 pargo frito para domicilio en Centro, mi dirección es Calle 123', 'cash-schedule-1');
        $send('Carlos Alberto', 'cash-schedule-2');
        $send('3001234567', 'cash-schedule-3');

        $send('Pago en efectivo', 'cash-schedule-4');

        $reply = (string) $this->outgoingTexts()->last();
        $replyLower = strtolower($reply);

        $this->assertSame(0, Order::count());
        $this->assertStringNotContainsString('no se pudo crear el pedido', $replyLower);
        $this->assertStringContainsString('solo recibimos pagos por transferencia', $replyLower);
        $this->assertStringContainsString('de 09:00 a 17:00', $replyLower);
        $this->assertStringContainsString('transferencia', $replyLower);
        $this->assertStringContainsString('pacifico.alias', $replyLower);

        $send('Transferencia', 'cash-schedule-5');

        $summary = (string) $this->outgoingTexts()->last();

        $this->assertSame(0, Order::count());
        $this->assertStringContainsString('Pago por transferencia', $summary);
        $this->assertStringContainsString('pacifico.alias', $summary);
        $this->assertSafeOutgoingTexts();
    }

    public function test_cash_order_saves_amount_paid_without_requiring_receipt(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-cash-amount']], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'pacifico-cash-amount',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'accepts_transfer' => false,
                'accepts_cash' => true,
            ],
        ]);

        $this->product($restaurant, 'Pargo frito', 100);
        $this->zone($restaurant);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', $text, [
            'id' => $id,
            'remoteJid' => '573153403148@s.whatsapp.net',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk();

        $send('Quiero 1 pargo frito para domicilio en Centro, mi dirección es Calle 123', 'cash-amount-1');
        $send('Carlos Alberto', 'cash-amount-2');
        $send('3001234567', 'cash-amount-3');
        // El pago en efectivo indica cómo abona ("50mil") y muestra el resumen;
        // con "Sí" se crea el pedido.
        $send('Pago en efectivo, abono con 50mil', 'cash-amount-4');
        $send('Sí', 'cash-amount-5');

        $order = Order::query()->firstOrFail();

        $this->assertSame('pending', $order->payment_status);
        $this->assertStringContainsString('efectivo', strtolower((string) $order->notes));
        $this->assertStringContainsString('50000', (string) $order->notes);
        $this->assertSafeOutgoingTexts();
    }

    public function test_mas_jugo_natural_adds_another_unit_while_other_data_is_pending(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-tmp']], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'pacifico-tmp',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'accepts_transfer' => false,
                'accepts_cash' => true,
            ],
        ]);

        $this->product($restaurant, 'Jugo Natural', 50);
        $this->product($restaurant, 'Arroz marinero', 80);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', $text, [
            'id' => $id,
            'remoteJid' => '573153403148@s.whatsapp.net',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk();

        $send('Quiero 1 jugo natural', 'tmp-1');
        $this->assertStringContainsString('1 x Jugo Natural', (string) $this->outgoingTexts()->last());

        // Con el nombre pendiente, "más jugo natural" debe sumar otra unidad y
        // no perderse como si fuera la respuesta al nombre.
        $send('Más jugo natural', 'tmp-2');
        $this->assertStringContainsString('2 x Jugo Natural', (string) $this->outgoingTexts()->last());

        // La forma corta ("más jugo") también debe reconocer el producto.
        $send('Más jugo', 'tmp-3');
        $this->assertStringContainsString('3 x Jugo Natural', (string) $this->outgoingTexts()->last());

        $this->assertSame(0, Order::count());
    }

    public function test_first_contact_welcome_discloses_that_the_customer_is_talking_to_ai(): void
    {
        config(['services.ai.first_contact_greeting' => true]);
        Http::fake();

        $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'pacifico-ai-disclosure-welcome',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
            ],
        ]);

        $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', 'Hola', [
            'id' => 'disclosure-welcome-1',
            'remoteJid' => '573153403148@s.whatsapp.net',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk()->assertJsonPath('replied', true);

        $text = (string) $this->outgoingTexts()->last();

        $this->assertStringContainsString('asistente virtual', $text);
        $this->assertStringContainsString('inteligencia artificial', $text);
        $this->assertStringContainsString('respuestas son automáticas', $text);
        $this->assertStringNotContainsString('asistente automático', $text);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/chat/sendPresence/'));
    }

    public function test_first_ai_reply_discloses_ai_and_sends_typing_before_generating_the_answer(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response($this->fakeGemini('La pizza cuesta 100.'), 200),
            'https://evo-a.example/*' => Http::response(['key' => ['id' => 'mid-ai']], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'Pizzería Central',
            'slug' => 'pizzeria-central-disclosure',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
            ],
        ]);
        $this->product($restaurant, 'Pizza Mía', 100);

        $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', '¿Cuánto cuesta la pizza?', [
            'id' => 'disclosure-ai-1',
            'remoteJid' => '573153403148@s.whatsapp.net',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk()->assertJsonPath('used_ai', true)->assertJsonPath('replied', true);

        $recorded = Http::recorded();
        $presenceIndex = $recorded->search(fn (array $pair) => str_contains($pair[0]->url(), '/chat/sendPresence/instA'));
        $aiIndex = $recorded->search(fn (array $pair) => str_contains($pair[0]->url(), 'generativelanguage.googleapis.com'));
        $sendIndex = $recorded->search(fn (array $pair) => str_contains($pair[0]->url(), '/message/sendText/instA'));

        $this->assertIsInt($presenceIndex);
        $this->assertIsInt($aiIndex);
        $this->assertIsInt($sendIndex);
        $this->assertLessThan($aiIndex, $presenceIndex);
        $this->assertLessThan($sendIndex, $aiIndex);

        $presenceRequest = $recorded[$presenceIndex][0];
        $this->assertSame('573153403148', $presenceRequest['number']);
        $this->assertSame('composing', $presenceRequest['presence']);
        $this->assertSame(2000, $presenceRequest['delay']);

        $text = (string) $this->outgoingTexts()->last();
        $this->assertStringStartsWith('🤖 Soy un asistente virtual con inteligencia artificial (IA).', $text);
        $this->assertStringContainsString('Mis respuestas son automáticas.', $text);
        $this->assertStringEndsWith('La pizza cuesta 100.', $text);
        $this->assertStringNotContainsString('asistente automático', $text);
    }

    public function test_ai_disclosure_is_shown_only_on_the_first_assistant_reply(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response($this->fakeGemini('Tenemos pizza artesanal.'), 200),
            'https://evo-a.example/*' => Http::response(['status' => 'success'], 200),
        ]);

        $restaurant = $this->restaurant([
            'business_name' => 'Pizzería Central',
            'slug' => 'pizzeria-central-disclosure-once',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
            ],
        ]);
        $this->product($restaurant, 'Pizza Mía', 100);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instA', $this->realPayload('instA', $text, [
            'id' => $id,
            'remoteJid' => '573153403148@s.whatsapp.net',
            'remoteJidAlt' => null,
            'senderPn' => null,
        ]))->assertOk()->assertJsonPath('used_ai', true);

        $send('¿Cuánto cuesta la pizza?', 'disclosure-once-1');
        $send('¿Qué recomendación tienes?', 'disclosure-once-2');

        $texts = $this->outgoingTexts();
        $this->assertCount(2, $texts);
        $this->assertStringContainsString('inteligencia artificial', (string) $texts[0]);
        $this->assertStringNotContainsString('inteligencia artificial', (string) $texts[1]);
        $this->assertSame(2, Http::recorded(fn (Request $request) => str_contains($request->url(), '/chat/sendPresence/instA'))->count());
    }

    private function asksForCustomerData(string $text): bool
    {
        $text = strtolower($text);

        foreach (['nombre', 'contacto', 'teléfono', 'telefono', 'dirección', 'direccion', 'zona', 'pagar'] as $needle) {
            if (str_contains($text, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function outgoingTexts(): Collection
    {
        return collect(Http::recorded())
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), '/message/sendText/'))
            ->map(fn (array $pair) => (string) ($pair[0]['text'] ?? ''))
            ->values();
    }
}
