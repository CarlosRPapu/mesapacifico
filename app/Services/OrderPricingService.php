<?php

namespace App\Services;

use App\Models\Combo;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\Restaurant;
use Illuminate\Support\Collection;

/**
 * Fuente única de precios para la web y WhatsApp.
 *
 * Recibe líneas con product_id/quantity y calcula precio unitario, subtotal,
 * la mejor promoción aplicable, el descuento y el total. No descuenta stock ni
 * crea pedidos: eso sigue siendo responsabilidad de OrderCreationService.
 */
class OrderPricingService
{
    public function activePromotions(Restaurant $restaurant, ?\DateTimeInterface $at = null): Collection
    {
        return Promotion::query()
            ->with(['category:id,name', 'product:id,name'])
            ->where('restaurant_id', $restaurant->id)
            ->where('active', true)
            ->orderBy('id')
            ->get()
            ->each(fn (Promotion $promotion) => $promotion->setRelation('restaurant', $restaurant))
            ->filter(fn (Promotion $promotion): bool => $promotion->isCurrentlyActive($at))
            ->values();
    }

    public function promotionForProduct(Product $product, Collection $promotions): ?Promotion
    {
        $best = null;
        $bestSavings = 0.0;

        foreach ($promotions as $promotion) {
            if (! $promotion instanceof Promotion || ! $promotion->appliesToProduct($product)) {
                continue;
            }

            $savings = $promotion->estimatedSavingsFor($product);

            if ($savings <= 0) {
                continue;
            }

            if ($best === null || $savings > $bestSavings) {
                $best = $promotion;
                $bestSavings = $savings;
            }
        }

        return $best;
    }

    public function promotionSummary(Product $product, Collection $promotions): ?array
    {
        $promotion = $this->promotionForProduct($product, $promotions);

        if (! $promotion instanceof Promotion) {
            return null;
        }

        return [
            'id' => (int) $promotion->id,
            'label' => (string) $promotion->name,
            'discount_type' => (string) $promotion->discount_type,
            'discount_value' => (float) $promotion->discount_value,
            'discount_label' => $promotion->discountLabel(),
            'scope' => (string) $promotion->scope,
            'min_quantity' => max(1, (int) $promotion->min_quantity),
            'estimated_savings' => $promotion->estimatedSavingsFor($product),
        ];
    }

    /**
     * @param  array<int, array{product_id?: int|string|null, combo_id?: int|string|null, quantity: int|string, notes?: ?string}>  $items
     * @param  array<int, Product>|Collection<int, Product>  $products
     * @return array{
     *     lines: array<int, array{product_id: ?int, combo_id: ?int, item_type: string, product_name: string, unit_price: float, quantity: int, subtotal: float, discount_total: float, total: float, notes: ?string, metadata: ?array}>,
     *     subtotal: float,
     *     discount_total: float,
     *     delivery_fee: float,
     *     total: float,
     *     promotion_id: ?int,
     *     promotion_label: ?string,
     *     promotion: ?array,
     *     near_miss: ?array
     * }
     */
    public function price(
        Restaurant $restaurant,
        array $items,
        array|Collection $products = [],
        float $deliveryFee = 0.0,
        ?\DateTimeInterface $at = null,
    ): array {
        $productMap = $this->productMap($products);

        $productIds = collect($items)
            ->pluck('product_id')
            ->filter(fn ($id) => $id !== null && (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($productMap === [] && $productIds->isNotEmpty()) {
            $productMap = Product::query()
                ->where('restaurant_id', $restaurant->id)
                ->whereIn('id', $productIds)
                ->get()
                ->keyBy('id')
                ->all();
        }

        $comboMap = $this->comboMap($restaurant, $items);

        $lines = [];
        $lineProducts = [];

        foreach ($items as $item) {
            $quantity = max(1, (int) ($item['quantity'] ?? 1));
            $notes = isset($item['notes']) ? trim((string) $item['notes']) : null;
            $comboId = (int) ($item['combo_id'] ?? 0);

            if ($comboId > 0) {
                $combo = $comboMap[$comboId] ?? null;

                if (! $combo instanceof Combo) {
                    continue;
                }

                $unitPrice = round((float) $combo->price, 2);
                $subtotal = round($unitPrice * $quantity, 2);
                $components = $combo->componentSnapshot();

                $lines[] = [
                    'product_id' => null,
                    'combo_id' => (int) $combo->id,
                    'item_type' => 'combo',
                    'product_name' => (string) $combo->name,
                    'unit_price' => $unitPrice,
                    'quantity' => $quantity,
                    'subtotal' => $subtotal,
                    'discount_total' => 0.0,
                    'total' => $subtotal,
                    'notes' => $notes !== '' ? $notes : null,
                    'metadata' => [
                        'type' => 'combo',
                        'combo_id' => (int) $combo->id,
                        'combo_name' => (string) $combo->name,
                        'components' => $components,
                    ],
                ];
                $lineProducts[] = null;

                continue;
            }

            $productId = (int) ($item['product_id'] ?? 0);
            $product = $productMap[$productId] ?? null;

            if (! $product instanceof Product) {
                continue;
            }

            $unitPrice = round((float) $product->price, 2);
            $subtotal = round($unitPrice * $quantity, 2);

            $lines[] = [
                'product_id' => (int) $product->id,
                'combo_id' => null,
                'item_type' => 'product',
                'product_name' => (string) $product->name,
                'unit_price' => $unitPrice,
                'quantity' => $quantity,
                'subtotal' => $subtotal,
                'discount_total' => 0.0,
                'total' => $subtotal,
                'notes' => $notes !== '' ? $notes : null,
                'metadata' => null,
            ];
            $lineProducts[] = $product;
        }

        $subtotal = round(array_sum(array_column($lines, 'subtotal')), 2);
        $deliveryFee = round(max(0.0, $deliveryFee), 2);

        if ($lines === []) {
            return [
                'lines' => [],
                'subtotal' => 0.0,
                'discount_total' => 0.0,
                'delivery_fee' => $deliveryFee,
                'total' => $deliveryFee,
                'promotion_id' => null,
                'promotion_label' => null,
                'promotion' => null,
                'near_miss' => null,
            ];
        }

        $promotions = $this->activePromotions($restaurant, $at);
        $best = null;
        $bestDiscount = 0.0;
        $bestIndexes = [];
        $near = null;

        foreach ($promotions as $promotion) {
            $eligibleIndexes = [];
            $eligibleQuantity = 0;
            $eligibleSubtotal = 0.0;

            foreach ($lines as $index => $line) {
                $product = $lineProducts[$index] ?? null;

                if (! $product instanceof Product || ! $promotion->appliesToProduct($product)) {
                    continue;
                }

                $eligibleIndexes[] = $index;
                $eligibleQuantity += (int) $line['quantity'];
                $eligibleSubtotal += (float) $line['subtotal'];
            }

            if ($eligibleQuantity < 1) {
                continue;
            }

            $minimum = max(1, (int) $promotion->min_quantity);

            if ($eligibleQuantity < $minimum) {
                $remaining = $minimum - $eligibleQuantity;
                $average = $eligibleSubtotal / max(1, $eligibleQuantity);
                $projectedSubtotal = round($eligibleSubtotal + ($remaining * $average), 2);
                $potential = $promotion->discountFor($projectedSubtotal, $minimum);

                if ($potential > 0 && ($near === null || $potential > (float) $near['estimated_savings'])) {
                    $near = [
                        'promotion_id' => (int) $promotion->id,
                        'label' => (string) $promotion->name,
                        'remaining_quantity' => $remaining,
                        'estimated_savings' => $potential,
                    ];
                }

                continue;
            }

            $discount = $promotion->discountFor(round($eligibleSubtotal, 2), $eligibleQuantity);

            if ($discount > $bestDiscount) {
                $best = $promotion;
                $bestDiscount = $discount;
                $bestIndexes = $eligibleIndexes;
            }
        }

        if ($best instanceof Promotion && $bestDiscount > 0) {
            $this->allocateDiscount($lines, $bestIndexes, $bestDiscount);
            $discountTotal = round(array_sum(array_column($lines, 'discount_total')), 2);
            $promotion = [
                'id' => (int) $best->id,
                'label' => (string) $best->name,
                'discount_type' => (string) $best->discount_type,
                'discount_value' => (float) $best->discount_value,
                'scope' => (string) $best->scope,
                'min_quantity' => max(1, (int) $best->min_quantity),
            ];
            $near = null;
        } else {
            $discountTotal = 0.0;
            $promotion = null;
        }

        return [
            'lines' => $lines,
            'subtotal' => $subtotal,
            'discount_total' => $discountTotal,
            'delivery_fee' => $deliveryFee,
            'total' => round(max(0.0, $subtotal - $discountTotal + $deliveryFee), 2),
            'promotion_id' => $promotion['id'] ?? null,
            'promotion_label' => $promotion['label'] ?? null,
            'promotion' => $promotion,
            'near_miss' => $near,
        ];
    }

    /**
     * Carga los combos referenciados por las líneas del pedido. No filtra por
     * isOrderable(): la validación de disponibilidad ocurre al crear el pedido.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, Combo>
     */
    private function comboMap(Restaurant $restaurant, array $items): array
    {
        $comboIds = collect($items)
            ->pluck('combo_id')
            ->filter(fn ($id) => $id !== null && (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($comboIds->isEmpty()) {
            return [];
        }

        return Combo::query()
            ->with(['items.product'])
            ->where('restaurant_id', $restaurant->id)
            ->whereIn('id', $comboIds)
            ->get()
            ->keyBy('id')
            ->all();
    }

    /**
     * @param  array<int, Product>|Collection<int, Product>  $products
     * @return array<int, Product>
     */
    private function productMap(array|Collection $products): array
    {
        $map = [];

        foreach ($products as $key => $product) {
            if (! $product instanceof Product) {
                continue;
            }

            $map[(int) $product->id] = $product;

            if (is_int($key)) {
                $map[$key] = $product;
            }
        }

        return $map;
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<int, int>  $indexes
     */
    private function allocateDiscount(array &$lines, array $indexes, float $discount): void
    {
        $eligibleSubtotal = 0.0;

        foreach ($indexes as $index) {
            $eligibleSubtotal += (float) $lines[$index]['subtotal'];
        }

        if ($eligibleSubtotal <= 0) {
            return;
        }

        $allocated = 0.0;
        $last = count($indexes) - 1;

        foreach ($indexes as $position => $index) {
            $lineDiscount = $position === $last
                ? round($discount - $allocated, 2)
                : round($discount * ((float) $lines[$index]['subtotal'] / $eligibleSubtotal), 2);

            $lineDiscount = max(0.0, min((float) $lines[$index]['subtotal'], $lineDiscount));
            $lines[$index]['discount_total'] = $lineDiscount;
            $lines[$index]['total'] = round((float) $lines[$index]['subtotal'] - $lineDiscount, 2);
            $allocated += $lineDiscount;
        }
    }
}
