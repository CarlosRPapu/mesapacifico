<?php

namespace App\Support;

class RestaurantTheme
{
    public const DEFAULT_PALETTE = 'fuego_dorado';

    /**
     * Paletas gastronómicas curadas para el menú público.
     * Solo se exponen valores controlados; el dueño elige una llave, nunca colores libres.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function palettes(): array
    {
        return [
            'fuego_dorado' => [
                'key' => 'fuego_dorado',
                'label' => 'Fuego Dorado',
                'description' => 'Carbón cálido, dorado ámbar y un toque de brasa.',
                'mode' => 'dark',
                'preview' => ['#0e0b09', '#1a1411', '#f6b73c', '#e96b3a'],
                'vars' => [
                    '--bg-main' => '#0e0b09',
                    '--bg-card' => '#1a1411',
                    '--bg-card-2' => '#221a15',
                    '--bg-elevated' => '#2a1f18',
                    '--bg-input' => '#140f0c',
                    '--bg-header' => 'rgba(18,13,10,.94)',
                    '--dialog-bg' => '#17110e',
                    '--hero-bg' => '#24160e',
                    '--hero-bg-2' => '#110d0a',
                    '--text-main' => '#fff7ec',
                    '--text-soft' => '#ead9c5',
                    '--text-muted' => '#bda88f',
                    '--border' => 'rgba(255,205,140,.16)',
                    '--border-strong' => 'rgba(255,186,79,.38)',
                    '--accent' => '#f6b73c',
                    '--accent-strong' => '#ffd477',
                    '--accent-soft' => 'rgba(246,183,60,.16)',
                    '--accent-contrast' => '#201306',
                    '--accent-2' => '#e96b3a',
                    '--accent-2-soft' => 'rgba(233,107,58,.16)',
                    '--price' => '#ffd16d',
                    '--ok' => '#48d18b',
                    '--danger' => '#ff7c72',
                    '--halo' => 'rgba(246,183,60,.28)',
                    '--halo-2' => 'rgba(233,107,58,.18)',
                    '--shadow' => 'rgba(0,0,0,.5)',
                    '--shadow-strong' => 'rgba(0,0,0,.7)',
                    '--bevel-light' => 'rgba(255,255,255,.16)',
                    '--bevel-dark' => 'rgba(0,0,0,.5)',
                    '--gloss' => 'rgba(255,255,255,.08)',
                    '--mesh-1' => 'rgba(246,183,60,.22)',
                    '--mesh-2' => 'rgba(233,107,58,.16)',
                    '--mesh-3' => 'rgba(255,214,119,.10)',
                    '--vignette' => 'rgba(0,0,0,.58)',
                    '--grain-opacity' => '.065',
                ],
            ],
            'brasa_terracota' => [
                'key' => 'brasa_terracota',
                'label' => 'Brasa & Terracota',
                'description' => 'Cacao y grafito con terracota y cobre cálido.',
                'mode' => 'dark',
                'preview' => ['#130e0d', '#201614', '#e5643c', '#c98d5c'],
                'vars' => [
                    '--bg-main' => '#130e0d',
                    '--bg-card' => '#201614',
                    '--bg-card-2' => '#2a1c18',
                    '--bg-elevated' => '#32211c',
                    '--bg-input' => '#180f0d',
                    '--bg-header' => 'rgba(24,14,12,.94)',
                    '--dialog-bg' => '#1c1210',
                    '--hero-bg' => '#2c1712',
                    '--hero-bg-2' => '#150d0c',
                    '--text-main' => '#fff2e9',
                    '--text-soft' => '#ecd7ca',
                    '--text-muted' => '#c7aa9b',
                    '--border' => 'rgba(255,170,130,.15)',
                    '--border-strong' => 'rgba(255,140,95,.38)',
                    '--accent' => '#e5643c',
                    '--accent-strong' => '#ff8b62',
                    '--accent-soft' => 'rgba(229,100,60,.16)',
                    '--accent-contrast' => '#1e0c06',
                    '--accent-2' => '#c98d5c',
                    '--accent-2-soft' => 'rgba(201,141,92,.16)',
                    '--price' => '#ffb07a',
                    '--ok' => '#5bd49a',
                    '--danger' => '#ff8278',
                    '--halo' => 'rgba(229,100,60,.3)',
                    '--halo-2' => 'rgba(201,141,92,.15)',
                    '--shadow' => 'rgba(0,0,0,.5)',
                    '--shadow-strong' => 'rgba(0,0,0,.7)',
                    '--bevel-light' => 'rgba(255,255,255,.16)',
                    '--bevel-dark' => 'rgba(0,0,0,.5)',
                    '--gloss' => 'rgba(255,255,255,.08)',
                    '--mesh-1' => 'rgba(229,100,60,.22)',
                    '--mesh-2' => 'rgba(201,141,92,.16)',
                    '--mesh-3' => 'rgba(255,139,98,.09)',
                    '--vignette' => 'rgba(0,0,0,.58)',
                    '--grain-opacity' => '.065',
                ],
            ],
            'costa_selva' => [
                'key' => 'costa_selva',
                'label' => 'Costa & Selva',
                'description' => 'Crema y arena cálidos con verde profundo y dorado suave.',
                'mode' => 'light',
                'preview' => ['#f6efe2', '#fffaf0', '#1f6f55', '#b58a3b'],
                'vars' => [
                    '--bg-main' => '#f6efe2',
                    '--bg-card' => '#fffaf0',
                    '--bg-card-2' => '#f5ecdc',
                    '--bg-elevated' => '#efe4d2',
                    '--bg-input' => '#fffdf8',
                    '--bg-header' => 'rgba(250,244,233,.94)',
                    '--dialog-bg' => '#fffaf1',
                    '--hero-bg' => '#e8efe3',
                    '--hero-bg-2' => '#f4ead9',
                    '--text-main' => '#15352a',
                    '--text-soft' => '#28483d',
                    '--text-muted' => '#5d756b',
                    '--border' => 'rgba(29,107,82,.16)',
                    '--border-strong' => 'rgba(29,107,82,.34)',
                    '--accent' => '#1f6f55',
                    '--accent-strong' => '#145240',
                    '--accent-soft' => 'rgba(31,111,85,.12)',
                    '--accent-contrast' => '#fffdf7',
                    '--accent-2' => '#b58a3b',
                    '--accent-2-soft' => 'rgba(181,138,59,.14)',
                    '--price' => '#9b6e25',
                    '--ok' => '#1f8a61',
                    '--danger' => '#b94a42',
                    '--halo' => 'rgba(31,111,85,.18)',
                    '--halo-2' => 'rgba(181,138,59,.16)',
                    '--shadow' => 'rgba(77,58,32,.16)',
                    '--shadow-strong' => 'rgba(52,38,18,.25)',
                    '--bevel-light' => 'rgba(255,255,255,.85)',
                    '--bevel-dark' => 'rgba(52,38,18,.12)',
                    '--gloss' => 'rgba(255,255,255,.55)',
                    '--mesh-1' => 'rgba(255,246,224,.9)',
                    '--mesh-2' => 'rgba(31,111,85,.12)',
                    '--mesh-3' => 'rgba(181,138,59,.14)',
                    '--vignette' => 'rgba(83,63,35,.10)',
                    '--grain-opacity' => '.035',
                ],
            ],
            'espresso_crema' => [
                'key' => 'espresso_crema',
                'label' => 'Espresso & Crema',
                'description' => 'Marfil cálido con café tostado y ámbar suave.',
                'mode' => 'light',
                'preview' => ['#f5eee3', '#fffcf6', '#5a3624', '#c18a4b'],
                'vars' => [
                    '--bg-main' => '#f5eee3',
                    '--bg-card' => '#fffcf6',
                    '--bg-card-2' => '#f4e9d9',
                    '--bg-elevated' => '#eadbc6',
                    '--bg-input' => '#fffdfa',
                    '--bg-header' => 'rgba(248,240,229,.94)',
                    '--dialog-bg' => '#fffaf2',
                    '--hero-bg' => '#efe0cd',
                    '--hero-bg-2' => '#f7ede0',
                    '--text-main' => '#2b1b11',
                    '--text-soft' => '#483122',
                    '--text-muted' => '#7a6352',
                    '--border' => 'rgba(90,54,36,.16)',
                    '--border-strong' => 'rgba(90,54,36,.34)',
                    '--accent' => '#5a3624',
                    '--accent-strong' => '#3e2215',
                    '--accent-soft' => 'rgba(90,54,36,.12)',
                    '--accent-contrast' => '#fffaf1',
                    '--accent-2' => '#c18a4b',
                    '--accent-2-soft' => 'rgba(193,138,75,.16)',
                    '--price' => '#8a5a2b',
                    '--ok' => '#2f8a62',
                    '--danger' => '#b54b43',
                    '--halo' => 'rgba(193,138,75,.22)',
                    '--halo-2' => 'rgba(90,54,36,.12)',
                    '--shadow' => 'rgba(77,58,32,.16)',
                    '--shadow-strong' => 'rgba(52,38,18,.25)',
                    '--bevel-light' => 'rgba(255,255,255,.85)',
                    '--bevel-dark' => 'rgba(52,38,18,.12)',
                    '--gloss' => 'rgba(255,255,255,.55)',
                    '--mesh-1' => 'rgba(255,244,224,.9)',
                    '--mesh-2' => 'rgba(193,138,75,.16)',
                    '--mesh-3' => 'rgba(90,54,36,.08)',
                    '--vignette' => 'rgba(64,44,26,.10)',
                    '--grain-opacity' => '.035',
                ],
            ],
            'nocturno_esmeralda' => [
                'key' => 'nocturno_esmeralda',
                'label' => 'Nocturno Esmeralda',
                'description' => 'Carbón oscuro con verde esmeralda cálido.',
                'mode' => 'dark',
                'preview' => ['#07110f', '#0f1f1a', '#2ecb91', '#d8b26c'],
                'vars' => [
                    '--bg-main' => '#07110f',
                    '--bg-card' => '#0f1f1a',
                    '--bg-card-2' => '#132720',
                    '--bg-elevated' => '#183128',
                    '--bg-input' => '#0a1613',
                    '--bg-header' => 'rgba(9,22,18,.94)',
                    '--dialog-bg' => '#0c1a16',
                    '--hero-bg' => '#103026',
                    '--hero-bg-2' => '#081512',
                    '--text-main' => '#f0fdf7',
                    '--text-soft' => '#d4efe3',
                    '--text-muted' => '#9bbbad',
                    '--border' => 'rgba(120,230,190,.16)',
                    '--border-strong' => 'rgba(80,225,170,.38)',
                    '--accent' => '#2ecb91',
                    '--accent-strong' => '#67e8b4',
                    '--accent-soft' => 'rgba(46,203,145,.16)',
                    '--accent-contrast' => '#052016',
                    '--accent-2' => '#d8b26c',
                    '--accent-2-soft' => 'rgba(216,178,108,.14)',
                    '--price' => '#f0c878',
                    '--ok' => '#45e3a3',
                    '--danger' => '#ff7f7f',
                    '--halo' => 'rgba(46,203,145,.26)',
                    '--halo-2' => 'rgba(216,178,108,.14)',
                    '--shadow' => 'rgba(0,0,0,.5)',
                    '--shadow-strong' => 'rgba(0,0,0,.7)',
                    '--bevel-light' => 'rgba(255,255,255,.15)',
                    '--bevel-dark' => 'rgba(0,0,0,.5)',
                    '--gloss' => 'rgba(255,255,255,.07)',
                    '--mesh-1' => 'rgba(46,203,145,.20)',
                    '--mesh-2' => 'rgba(216,178,108,.12)',
                    '--mesh-3' => 'rgba(103,232,180,.08)',
                    '--vignette' => 'rgba(0,0,0,.58)',
                    '--grain-opacity' => '.065',
                ],
            ],
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function keys(): array
    {
        return array_keys(self::palettes());
    }

    public static function isValid(mixed $key): bool
    {
        return is_string($key) && array_key_exists($key, self::palettes());
    }

    public static function normalize(mixed $key): string
    {
        return self::isValid($key) ? (string) $key : self::DEFAULT_PALETTE;
    }

    /**
     * @return array<string, mixed>
     */
    public static function resolve(mixed $key): array
    {
        $palettes = self::palettes();

        return $palettes[self::normalize($key)];
    }

    /**
     * Variables CSS listas para inyectar en el layout público.
     *
     * @return array<string, string>
     */
    public static function cssVars(mixed $key): array
    {
        $palette = self::resolve($key);
        $vars = $palette['vars'];

        return array_merge($vars, [
            '--m-bg' => $vars['--bg-main'],
            '--m-surface' => $vars['--bg-card'],
            '--m-surface-2' => $vars['--bg-card-2'],
            '--m-surface-3' => $vars['--bg-elevated'],
            '--m-line' => $vars['--border'],
            '--m-line-soft' => $vars['--border'],
            '--m-text' => $vars['--text-main'],
            '--m-muted' => $vars['--text-muted'],
            '--m-teal' => $vars['--accent'],
            '--m-teal-2' => $vars['--accent-strong'],
            '--m-gold' => $vars['--price'],
            '--m-ok' => $vars['--ok'],
            '--m-danger' => $vars['--danger'],
            '--fx-cyan' => $vars['--accent'],
            '--fx-amber' => $vars['--accent-2'],
        ]);
    }
}
