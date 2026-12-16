<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;

/**
 * Repone el inventario de un pedido cancelado.
 *
 * Usa el snapshot de cada línea: los productos directos consumen su cantidad y
 * los combos reponen cada componente (cantidad de componente × cantidad de
 * combos), aunque el combo se haya editado o eliminado después.
 */
class OrderInventoryService
{
    public function restore(Order $order): void
    {
        $items = $order->items()->get();
        $requiredPerProduct = [];

        foreach ($items as $item) {
            $components = $item->comboComponents();

            if ($components !== []) {
                foreach ($components as $component) {
                    $productId = (int) ($component['product_id'] ?? 0);

                    if ($productId <= 0) {
                        continue;
                    }

                    $componentQuantity = max(1, (int) ($component['quantity'] ?? 1));
                    $requiredPerProduct[$productId] = ($requiredPerProduct[$productId] ?? 0)
                        + ($componentQuantity * max(1, (int) $item->quantity));
                }

                continue;
            }

            if ($item->product_id !== null) {
                $productId = (int) $item->product_id;
                $requiredPerProduct[$productId] = ($requiredPerProduct[$productId] ?? 0)
                    + max(1, (int) $item->quantity);
            }
        }

        if ($requiredPerProduct === []) {
            return;
        }

        $products = Product::query()
            ->where('restaurant_id', $order->restaurant_id)
            ->whereIn('id', array_keys($requiredPerProduct))
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($requiredPerProduct as $productId => $restoreQuantity) {
            $product = $products->get($productId);

            if (! $product instanceof Product || $product->stock === null) {
                continue;
            }

            $newStock = (int) $product->stock + (int) $restoreQuantity;

            $product->update([
                'stock' => $newStock,
                'is_sold_out' => false,
                'is_available' => true,
                'available' => true,
            ]);
        }
    }
}
