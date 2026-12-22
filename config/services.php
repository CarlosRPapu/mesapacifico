<?php

return [
    'whatsapp' => [
        'provider' => env('WHATSAPP_PROVIDER', 'evolution'),
        'sales_whatsapp' => env('MESA_PACIFICO_WHATSAPP', '573000000000'),
        'auto_notify' => env('WHATSAPP_AUTO_NOTIFY', true),
        'default_country_code' => env('WHATSAPP_DEFAULT_COUNTRY_CODE', ''),
        'fallback' => env('WHATSAPP_FALLBACK'),
        'timeout' => env('WHATSAPP_TIMEOUT', 10),
        'reminder_background' => env('WHATSAPP_REMINDER_BACKGROUND', true),
        'reminder_php_binary' => env('WHATSAPP_REMINDER_PHP_BINARY'),

        // Secreto opcional para firmar los webhooks entrantes (HMAC SHA-256).
        // Si estÃ¡ vacÃ­o no se exige firma (compatibilidad); en producciÃ³n debe
        // configurarse para rechazar payloads no autenticados.
        'webhook_secret' => env('WHATSAPP_WEBHOOK_SECRET'),

        'evolution' => [
            'base_url' => env('EVOLUTION_API_URL', env('EVOLUTION_BASE_URL', 'http://localhost:8080')),
            'api_key' => env('EVOLUTION_API_KEY', env('EVOLUTION_APIKEY')),
            'instance' => env('EVOLUTION_INSTANCE'),
        ],

        'cloud_api' => [
            'api_base_url' => env('WHATSAPP_CLOUD_API_BASE_URL', 'https://graph.facebook.com'),
            'token' => env('WHATSAPP_CLOUD_API_TOKEN'),
            'phone_number_id' => env('WHATSAPP_CLOUD_API_PHONE_NUMBER_ID'),
        ],
    ],

    'ai' => [
        'provider' => env('AI_PROVIDER', 'opencode'),
        'api_key' => env('AI_API_KEY'),
        'model' => env('AI_MODEL'),
        'base_url' => env('AI_BASE_URL'),
        'timeout' => env('AI_TIMEOUT', 7),
        'connect_timeout' => env('AI_CONNECT_TIMEOUT', 3),
        'max_output_tokens' => env('AI_MAX_OUTPUT_TOKENS', 500),
        'reasoning_effort' => env('AI_REASONING_EFFORT', 'none'),
        'max_attempts' => env('AI_MAX_ATTEMPTS', 2),
        'retry_delay_ms' => env('AI_RETRY_DELAY_MS', 250),
        'conversation_ttl_minutes' => env('AI_CONVERSATION_TTL_MINUTES', 360),
        'first_contact_greeting' => env('AI_FIRST_CONTACT_GREETING', true),

        'providers' => [
            'opencode' => [
                'model' => env('OPENCODE_MODEL', 'qwen3.8-flash'),
                'base_url' => env('OPENCODE_BASE_URL', 'https://opencode.ai/inference/openai/v1'),
                'timeout' => env('OPENCODE_TIMEOUT', 7),
                'connect_timeout' => env('OPENCODE_CONNECT_TIMEOUT', 3),
            ],
            'gemini' => [
                'model' => env('GEMINI_MODEL', 'gemini-3.8-flash'),
                'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com'),
                'timeout' => env('GEMINI_TIMEOUT', 30),
                'connect_timeout' => env('GEMINI_CONNECT_TIMEOUT', 5),
            ],
        ],
    ],

    'geocoding' => [
        'enabled' => env('GEOCODING_ENABLED', true),
        'nominatim_url' => env('NOMINATIM_URL', 'https://nominatim.openstreetmap.org/search'),
        'nominatim_reverse_url' => env('NOMINATIM_REVERSE_URL', 'https://nominatim.openstreetmap.org/reverse'),
        'user_agent' => env('NOMINATIM_USER_AGENT'),
    ],
];
