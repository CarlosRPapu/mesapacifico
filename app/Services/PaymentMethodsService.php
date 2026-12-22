<?php

namespace App\Services;

use App\Models\Restaurant;
use Illuminate\Validation\ValidationException;

/**
 * Configuración de medios de pago por restaurante.
 *
 * Los datos viven en la columna JSON `whatsapp_config` para no requerir una
 * tabla adicional y poder evolucionar por restaurante. El resto del sistema
 * (checkout web, panel del restaurante y agente de WhatsApp) consume este
 * servicio como única fuente de verdad.
 */
class PaymentMethodsService
{
    public const EFECTIVO = 'efectivo';

    public const NEQUI = 'nequi';

    public const DAVIPLATA = 'daviplata';

    public const BRE_B = 'bre_b';

    public const TRANSFERENCIA = 'transferencia';

    /**
     * Catálogo ordenado de medios de pago admitidos.
     *
     * @var array<string, array{label: string, digital: bool, entidad: string, numero_label: string}>
     */
    public const CATALOG = [
        self::EFECTIVO => ['label' => 'Efectivo', 'digital' => false, 'entidad' => '', 'numero_label' => 'Número / Cuenta'],
        self::NEQUI => ['label' => 'Nequi', 'digital' => true, 'entidad' => 'Nequi', 'numero_label' => 'Número / Celular'],
        self::DAVIPLATA => ['label' => 'Daviplata', 'digital' => true, 'entidad' => 'Daviplata', 'numero_label' => 'Número / Celular'],
        self::BRE_B => ['label' => 'Llave Bre-B', 'digital' => true, 'entidad' => 'Bre-B', 'numero_label' => 'Número / Cuenta'],
        self::TRANSFERENCIA => ['label' => 'Transferencia bancaria', 'digital' => true, 'entidad' => '', 'numero_label' => 'Número / Cuenta'],
    ];

    /**
     * @return array<int, string>
     */
    public function keys(): array
    {
        return array_keys(self::CATALOG);
    }

    public function isDigital(string $key): bool
    {
        return (bool) (self::CATALOG[$key]['digital'] ?? false);
    }

    public function label(string $key): string
    {
        return (string) (self::CATALOG[$key]['label'] ?? ucfirst($key));
    }

    /**
     * Configuración normalizada de todos los medios (habilitados o no).
     *
     * @return array<string, array{enabled: bool, titular: string, entidad: string, llave: string, numero: string, instruccion: string}>
     */
    public function rawConfig(Restaurant $restaurant): array
    {
        $config = is_array($restaurant->whatsapp_config) ? $restaurant->whatsapp_config : [];
        $stored = $config['payment_methods_config'] ?? null;

        if (is_array($stored) && $stored !== []) {
            $out = [];

            foreach (self::CATALOG as $key => $meta) {
                $row = is_array($stored[$key] ?? null) ? $stored[$key] : [];

                $out[$key] = [
                    'enabled' => (bool) ($row['enabled'] ?? false),
                    'titular' => trim((string) ($row['titular'] ?? '')),
                    'entidad' => trim((string) ($row['entidad'] ?? '')) ?: $meta['entidad'],
                    'llave' => trim((string) ($row['llave'] ?? '')),
                    'numero' => trim((string) ($row['numero'] ?? '')),
                    'instruccion' => trim((string) ($row['instruccion'] ?? '')),
                ];
            }

            return $out;
        }

        return $this->legacyConfig($config);
    }

    /**
     * Compatibilidad con instalaciones antiguas que solo tenían
     * accepts_cash / accepts_transfer y datos planos de transferencia.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, array{enabled: bool, titular: string, entidad: string, llave: string, numero: string, instruccion: string}>
     */
    private function legacyConfig(array $config): array
    {
        $configured = $config['payment_methods'] ?? [];
        $configured = is_array($configured) ? $configured : (is_string($configured) ? preg_split('/[,|]/', $configured) : []);
        $configured = array_values(array_filter(array_map(
            fn ($value) => is_scalar($value) ? strtolower(trim((string) $value)) : '',
            $configured ?: []
        )));

        $acceptsCash = array_key_exists('accepts_cash', $config)
            ? (bool) $config['accepts_cash']
            : ($configured === [] || in_array(self::EFECTIVO, $configured, true));

        $digitalLegacy = array_intersect($configured, [self::TRANSFERENCIA, self::NEQUI, self::DAVIPLATA, self::BRE_B]);
        $acceptsTransfer = array_key_exists('accepts_transfer', $config)
            ? (bool) $config['accepts_transfer']
            : ($configured === [] || $digitalLegacy !== []);

        $first = fn (array $keys): string => $this->firstConfigString($config, $keys);

        $out = [];

        foreach (self::CATALOG as $key => $meta) {
            $out[$key] = [
                'enabled' => false,
                'titular' => '',
                'entidad' => $meta['entidad'],
                'llave' => '',
                'numero' => '',
                'instruccion' => '',
            ];
        }

        $out[self::EFECTIVO]['enabled'] = $acceptsCash;

        if ($acceptsTransfer) {
            $out[self::TRANSFERENCIA]['enabled'] = true;
            $out[self::TRANSFERENCIA]['titular'] = $first(['account_holder', 'account_holder_name', 'payment_holder', 'holder_name', 'titular']);
            $out[self::TRANSFERENCIA]['entidad'] = $first(['bank_name', 'payment_bank', 'bank', 'banco']) ?: '';
            $out[self::TRANSFERENCIA]['llave'] = $first(['payment_alias', 'transfer_alias', 'account_alias', 'alias']);
            $out[self::TRANSFERENCIA]['numero'] = $first(['payment_cbu', 'transfer_cbu', 'account_cbu', 'payment_cvu', 'transfer_cvu', 'cbu', 'cvu']);
        }

        foreach ([self::NEQUI, self::DAVIPLATA, self::BRE_B] as $digitalKey) {
            if (in_array($digitalKey, $configured, true)) {
                $out[$digitalKey]['enabled'] = true;
            }
        }

        return $out;
    }

    public function isEnabled(Restaurant $restaurant, string $key): bool
    {
        $config = $this->rawConfig($restaurant);

        return (bool) ($config[$key]['enabled'] ?? false);
    }

    public function proofRequired(Restaurant $restaurant): bool
    {
        if (! $restaurant->paymentProofAlertsEnabled()) {
            return false;
        }

        $config = is_array($restaurant->whatsapp_config) ? $restaurant->whatsapp_config : [];

        return (bool) ($config['payment_proof_required'] ?? false);
    }

    /**
     * Medios habilitados listos para el checkout y el agente de WhatsApp.
     *
     * @return array<int, array<string, mixed>>
     */
    public function enabled(Restaurant $restaurant): array
    {
        $config = $this->rawConfig($restaurant);
        $methods = [];

        foreach (self::CATALOG as $key => $meta) {
            $row = $config[$key] ?? null;

            if (! is_array($row) || ! ($row['enabled'] ?? false)) {
                continue;
            }

            if ($key === self::EFECTIVO && ! $restaurant->acceptsCashNow()) {
                continue;
            }

            $methods[] = [
                'key' => $key,
                'label' => $meta['label'],
                'digital' => $meta['digital'],
                'titular' => $row['titular'],
                'entidad' => $row['entidad'],
                'llave' => $row['llave'],
                'numero' => $row['numero'],
                'instruccion' => $row['instruccion'],
                'llave_label' => 'Llave / Alias',
                'numero_label' => $meta['numero_label'],
            ];
        }

        return $methods;
    }

    /**
     * @return array<int, string>
     */
    public function enabledKeys(Restaurant $restaurant): array
    {
        return array_map(fn (array $method): string => $method['key'], $this->enabled($restaurant));
    }

    public function method(Restaurant $restaurant, string $key): ?array
    {
        foreach ($this->enabled($restaurant) as $method) {
            if ($method['key'] === $key) {
                return $method;
            }
        }

        return null;
    }

    /**
     * Valida la configuración enviada desde el panel del restaurante.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, array{enabled: bool, titular: string, entidad: string, llave: string, numero: string, instruccion: string}>
     */
    public function validateConfig(array $input): array
    {
        $selected = $input['payment_methods'] ?? [];
        $selected = is_array($selected) ? $selected : [$selected];
        $selected = array_values(array_filter(array_map(
            fn ($value) => is_string($value) ? strtolower(trim($value)) : '',
            $selected
        )));
        $selected = array_values(array_intersect($selected, $this->keys()));

        if ($selected === []) {
            throw ValidationException::withMessages([
                'payment_methods' => 'Activa al menos un medio de pago para que tus clientes puedan pagar.',
            ]);
        }

        $details = is_array($input['payment_details'] ?? null) ? $input['payment_details'] : [];
        $config = [];

        foreach (self::CATALOG as $key => $meta) {
            $row = is_array($details[$key] ?? null) ? $details[$key] : [];

            $config[$key] = [
                'enabled' => in_array($key, $selected, true),
                'titular' => $this->limit(trim((string) ($row['titular'] ?? '')), 120),
                'entidad' => $this->limit(trim((string) ($row['entidad'] ?? '')), 120) ?: $meta['entidad'],
                'llave' => $this->limit(trim((string) ($row['llave'] ?? '')), 80),
                'numero' => $this->limit(trim((string) ($row['numero'] ?? '')), 80),
                'instruccion' => $this->limit(trim((string) ($row['instruccion'] ?? '')), 300),
            ];
        }

        $errors = [];

        foreach ($selected as $key) {
            if (! $this->isDigital($key)) {
                continue;
            }

            $label = $this->label($key);
            $row = $config[$key];

            if ($row['titular'] === '') {
                $errors['payment_details.'.$key.'.titular'] = 'Escribe el titular de '.$label.'. Es obligatorio para los medios digitales.';
            }

            if ($row['llave'] === '' && $row['numero'] === '') {
                $errors['payment_details.'.$key.'.numero'] = 'Indica la llave o el número/cuenta de '.$label.'. Es obligatorio para los medios digitales.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $config;
    }

    /**
     * Guarda la configuración y sincroniza las llaves heredadas para que el
     * agente de WhatsApp y los avisos sigan funcionando.
     *
     * @param  array<string, mixed>  $input
     */
    public function persist(Restaurant $restaurant, array $input): void
    {
        $methodsConfig = $this->validateConfig($input);

        $config = is_array($restaurant->whatsapp_config) ? $restaurant->whatsapp_config : [];

        $enabled = array_keys(array_filter($methodsConfig, fn (array $row): bool => (bool) $row['enabled']));
        $digitalEnabled = array_values(array_filter($enabled, fn (string $key): bool => $this->isDigital($key)));

        $config['payment_methods_config'] = $methodsConfig;
        $config['payment_methods'] = $enabled;
        $config['accepts_cash'] = in_array(self::EFECTIVO, $enabled, true);
        $config['accepts_transfer'] = $digitalEnabled !== [];
        $config['payment_proof_required'] = (bool) ($input['payment_proof_required'] ?? false);

        $transfer = $methodsConfig[self::TRANSFERENCIA];
        $config['account_holder'] = $transfer['titular'] ?: null;
        $config['bank_name'] = $transfer['entidad'] ?: null;
        $config['payment_alias'] = $transfer['llave'] ?: null;
        $config['payment_cbu'] = $transfer['numero'] ?: null;

        $config = array_filter($config, fn ($value) => $value !== null);

        $restaurant->update(['whatsapp_config' => $config]);
    }

    /**
     * Líneas de datos de la cuenta para WhatsApp, con terminología colombiana.
     *
     * @return array<int, string>
     */
    public function accountLines(Restaurant $restaurant, string $key): array
    {
        $method = $this->method($restaurant, $key);

        if ($method === null || ! $method['digital']) {
            return [];
        }

        $lines = [];

        if ($method['titular'] !== '') {
            $lines[] = 'Titular: '.$method['titular'];
        }

        if ($method['entidad'] !== '') {
            $lines[] = 'Entidad / Billetera: '.$method['entidad'];
        }

        if ($method['llave'] !== '') {
            $lines[] = 'Llave / Alias: '.$method['llave'];
        }

        if ($method['numero'] !== '') {
            $lines[] = $method['numero_label'].': '.$method['numero'];
        }

        if ($method['instruccion'] !== '') {
            $lines[] = $method['instruccion'];
        }

        return $lines;
    }

    private function limit(string $value, int $max): string
    {
        return mb_substr($value, 0, $max);
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<int, string>  $keys
     */
    private function firstConfigString(array $config, array $keys): string
    {
        foreach ($keys as $key) {
            $value = $config[$key] ?? null;

            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return '';
    }
}
