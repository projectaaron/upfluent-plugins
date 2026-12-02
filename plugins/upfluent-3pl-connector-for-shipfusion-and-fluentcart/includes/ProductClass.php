<?php

namespace UpfluentSf;

use FluentCart\App\Helpers\Helper;
use FluentCart\App\Models\ProductDetail;
use FluentCart\App\Models\ProductVariation;
use FluentCart\App\Models\ShippingClass;

defined('ABSPATH') || exit;

/**
 * The "ShipFusion" shipping class: created once, then kept matching the
 * products ShipFusion stocks. A product is in it when one of its SKUs is in
 * the ShipFusion inventory of the chosen warehouses; a bundle when all of its
 * parts are. Products in another shipping class are never touched, so a
 * store can still move a product out by hand.
 *
 * The class costs nothing (fixed, 0) and has no zones of its own, so
 * FluentCart's checkout charges exactly what it charged before
 * (CartHelper::calculateShippingByProfile, FluentCart 2.3.3).
 */
class ProductClass
{
    const OPTION = 'upfluent_sf_shipping_class';

    /** Creates the class the first time FluentCart loads with this plugin. */
    public static function ensure(): void
    {
        // add_option is the atomic claim: only one request creates the class.
        if (get_option(self::OPTION, null) !== null || !add_option(self::OPTION, 0, '', true)) {
            return;
        }
        try {
            // Reuse a free "ShipFusion" class (left by an earlier install); never one with a cost.
            $class = ShippingClass::query()->where('name', 'ShipFusion')->where('type', 'fixed')->where('cost', 0)->where('per_item', 0)->first()
                ?: ShippingClass::query()->create([
                    'name'     => 'ShipFusion',
                    'cost'     => 0,
                    'type'     => 'fixed',
                    'per_item' => 0,
                ]);
        } catch (\Throwable $e) {
            $class = null;
        }
        if (!$class || !(int) $class->id) {
            // Let a later request try again.
            delete_option(self::OPTION);
            Log::warning(__('The "ShipFusion" shipping class could not be created; it is tried again on the next page load.', 'upfluent-3pl-connector-for-shipfusion-and-fluentcart'));
            return;
        }
        update_option(self::OPTION, (int) $class->id, true);
        OrderPayload::existingClasses(true);
    }

    /** The class ID, or 0 when it was deleted. */
    public static function id(): int
    {
        $id = (int) get_option(self::OPTION, 0);
        return $id && ShippingClass::query()->find($id) ? $id : 0;
    }

    /**
     * Puts the products ShipFusion stocks in the class and takes out the
     * ones it no longer stocks (an archived SKU). The first time products are
     * added, the class becomes the "Products ShipFusion ships" choice, unless
     * the store already chose classes.
     *
     * @param array<string,int> $ready SKU => ready quantity (Stock::readyBySku).
     * @return int Products moved in or out.
     */
    public static function sync(array $ready): int
    {
        $id = self::id();
        if (!$id || !$ready) {
            // An empty inventory answer is never read as "stocks nothing".
            return 0;
        }
        $class = (string) $id;

        $stocked = [];
        $bundles = [];
        foreach (ProductVariation::query()->where('fulfillment_type', 'physical')->get() as $variation) {
            $post = (int) $variation->post_id;
            $sku  = trim((string) $variation->sku) ?: trim((string) $variation->variation_identifier);
            if ($sku !== '' && isset($ready[$sku])) {
                $stocked[$post] = true;
            } elseif (Helper::isBundleItem($variation->other_info)) {
                $bundles[$post][] = array_map('intval', (array) ($variation->other_info['bundle_child_ids'] ?? []));
            }
        }
        foreach ($bundles as $post => $sets) {
            if (isset($stocked[$post])) {
                continue;
            }
            foreach ($sets as $children) {
                $all = (bool) $children;
                foreach ($children as $child_id) {
                    $child = ProductVariation::query()->find($child_id);
                    $all   = $all && $child && isset($stocked[(int) $child->post_id]);
                }
                if ($all) {
                    $stocked[$post] = true;
                    break;
                }
            }
        }

        // A product can point at a class that was deleted; that counts as no class.
        $classes = OrderPayload::existingClasses(true);
        $moved   = 0;
        $elsewhere = []; // class ID => stocked products sitting in another class
        foreach (ProductDetail::query()->get() as $detail) {
            $info    = is_array($detail->other_info) ? $detail->other_info : [];
            $current = (string) ($info['shipping_class'] ?? '');
            $want    = isset($stocked[(int) $detail->post_id]);
            if ($want && $current !== $class && in_array($current, $classes, true)) {
                $elsewhere[$current] = ($elsewhere[$current] ?? 0) + 1;
            }
            if ($want && !in_array($current, $classes, true)) {
                $info['shipping_class'] = $id;
            } elseif (!$want && $current === $class) {
                $info['shipping_class'] = '';
            } else {
                continue;
            }
            // Same write as FluentCart's own updateShippingClass / removeShippingClass.
            $detail->update(['other_info' => $info]);
            $moved++;
        }

        if ($stocked && !get_option('upfluent_sf_classes_chosen') && !Settings::get('shipping_classes')) {
            // Products ShipFusion stocks that already have another class (a surcharge
            // class, say) are chosen with it, so none of them stops being sent.
            Settings::update(['shipping_classes' => array_merge([$class], array_map('strval', array_keys($elsewhere)))]);
        } else {
            $chosen = (array) Settings::get('shipping_classes');
            $left   = 0;
            foreach ($elsewhere as $other => $count) {
                if ($chosen && !in_array((string) $other, $chosen, true)) {
                    $left += $count;
                }
            }
            if ($left && !get_transient('upfluent_sf_class_warned')) {
                // Once a day, not on every stock sync.
                set_transient('upfluent_sf_class_warned', 1, DAY_IN_SECONDS);
                /* translators: %d: number of products */
                Log::warning(sprintf(_n('%d product ShipFusion stocks has a shipping class that is not under "Products ShipFusion ships", so its orders are not sent to ShipFusion.', '%d products ShipFusion stocks have a shipping class that is not under "Products ShipFusion ships", so their orders are not sent to ShipFusion.', $left, 'upfluent-3pl-connector-for-shipfusion-and-fluentcart'), $left));
            }
        }
        if ($stocked) {
            update_option('upfluent_sf_classes_chosen', 1, false);
        }
        if ($moved) {
            /* translators: %d: number of products */
            Log::info(sprintf(_n('%d product moved in or out of the ShipFusion shipping class to match the ShipFusion inventory.', '%d products moved in or out of the ShipFusion shipping class to match the ShipFusion inventory.', $moved, 'upfluent-3pl-connector-for-shipfusion-and-fluentcart'), $moved));
        }
        return $moved;
    }
}
