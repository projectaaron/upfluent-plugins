<?php
/**
 * Template: Product add-on widget ("Goes well with").
 *
 * A checkbox list of recommended products: checking a box adds the item to
 * the cart immediately; unchecking removes it (when the cart supports it).
 *
 * Available variables:
 *   $offer            - Offer config array
 *   $products         - Array of loaded product data (each has 'variants';
 *                       'sold_individually' when the quantity picker is on)
 *   $trigger_product  - Current product data or null
 *   $pricing          - {total, original_total, discount, has_discount, pct}
 *   $context          - 'product_page' | 'shortcode'
 *   $design_style     - CSS custom-property string for the widget root
 *
 * Markup from the Frontend helpers is escaped late with wp_kses() against
 * Frontend::kses_allowed().
 */

defined('ABSPATH') || exit;

// Included from Frontend::render_offer_widget(): these variables are local to that method, not globals.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

$offer_id       = (int) $offer['id'];
$widget_title   = \UpfluentUps\Frontend::copy_text($offer, 'title');
$allowed_html   = \UpfluentUps\Frontend::kses_allowed();
// Fixed discounts are never applied to individually-added items
// (handle_add_single_item is percentage-only), so never display them here.
$has_discount   = $pricing['has_discount'] && ($offer['discount_type'] ?? '') === 'percentage';
$show_qty       = !empty($offer['show_quantity_picker']);
// Checkboxes mirror cart state: nothing is in the cart at render time,
// so boxes always start unchecked (preselect_items doesn't apply here).
$discount_chip  = \UpfluentUps\Frontend::discount_label_text($offer);

if (empty($products)) {
    return;
}
?>
<div class="fcu-widget fcu-widget--product_add_on <?php echo esc_attr(\UpfluentUps\Frontend::design_template_class($offer)); ?>"
     style="<?php echo esc_attr($design_style ?? ''); ?>"
     data-fcu-offer="<?php echo esc_attr($offer_id); ?>"
     data-fcu-context="<?php echo esc_attr($context); ?>"
     data-fcu-trigger="<?php echo esc_attr((int) ($trigger_product_id ?? 0)); ?>"
     data-fcu-discount-type="<?php echo esc_attr($offer['discount_type'] ?? 'none'); ?>"
     data-fcu-discount-value="<?php echo esc_attr((float) ($offer['discount_value'] ?? 0)); ?>"
     data-fcu-limit-qty="<?php echo esc_attr((int) ($offer['limit_discount_qty'] ?? 0)); ?>"
     <?php if (!empty($offer['hide_if_in_cart'])) : ?>data-fcu-hide-in-cart="1"<?php endif; ?>
     <?php if (!empty($cart_gate)) : ?>data-fcu-gate="closed"<?php endif; ?>
     data-fcu-type="product_add_on">

    <div class="fcu-widget__header">
        <h3 class="fcu-widget__title"><?php echo esc_html($widget_title); ?></h3>
        <?php echo wp_kses(\UpfluentUps\Frontend::widget_badge_html($offer), $allowed_html); ?>
    </div>

    <?php // A tick changes the cart at once: say so before the first one. ?>
    <p class="fcu-widget__hint fcu-addon-hint"><?php esc_html_e('Tick an item to add it to your cart.', 'upsell-cross-sell-for-fluentcart'); ?></p>

    <?php echo wp_kses(\UpfluentUps\Frontend::widget_countdown_html($offer), $allowed_html); ?>

    <div class="fcu-widget__products">
        <?php foreach ($products as $product) :
            $vid      = (int) $product['variation_id'];
            $pid      = (int) $product['product_id'];
            $price    = (int) $product['price'];
            $select   = \UpfluentUps\Frontend::variant_select_html($product);
            $check_id = wp_unique_id('fcu-check-');

            $disc_price = \UpfluentUps\Offer::discounted_unit_price($price, $has_discount ? $pricing['pct'] : 0);
        ?>
        <?php // Only the checkbox, the cover and the name toggle the row (and so
              // the cart): a tap on the quantity or the variant menu never does. ?>
        <div class="fcu-product-card fcu-addon-card"
             data-variation-id="<?php echo esc_attr($vid); ?>"
             data-variation-ids="<?php echo esc_attr(\UpfluentUps\Frontend::variation_ids_attr($product)); ?>"
             data-product-id="<?php echo esc_attr($pid); ?>"
             data-price="<?php echo esc_attr($price); ?>"
             data-disc-price="<?php echo esc_attr($disc_price); ?>">
            <input type="checkbox"
                   id="<?php echo esc_attr($check_id); ?>"
                   class="fcu-product-check fcu-addon-check"
                   value="<?php echo esc_attr($vid); ?>"
                   data-product-id="<?php echo esc_attr($pid); ?>">

            <label class="fcu-product-card__cover" for="<?php echo esc_attr($check_id); ?>">
                <?php if ($product['image']) : ?>
                    <img class="fcu-product-card__img" src="<?php echo esc_url($product['image']); ?>" alt="" loading="lazy" width="64" height="64">
                <?php else : ?>
                    <span class="fcu-product-card__img fcu-product-card__img--placeholder"></span>
                <?php endif; ?>
            </label>

            <div class="fcu-product-card__info">
                <label class="fcu-product-card__name" for="<?php echo esc_attr($check_id); ?>"><?php echo esc_html($product['title']); ?></label>

                <?php if ($select !== '') : ?>
                    <?php echo wp_kses($select, $allowed_html); ?>
                <?php elseif ($product['var_title'] && $product['var_title'] !== $product['title']) : ?>
                    <div class="fcu-product-card__variant"><?php echo esc_html($product['var_title']); ?></div>
                <?php endif; ?>

                <div class="fcu-product-card__price">
                    <?php echo wp_kses(\UpfluentUps\Frontend::price_html($price, $disc_price, $discount_chip), $allowed_html); ?>
                </div>
                <span class="fcu-addon-card__state" data-fcu-in-cart hidden><?php esc_html_e('In your cart', 'upsell-cross-sell-for-fluentcart'); ?></span>
            </div>

            <?php // A product sold one per order gets no quantity field (the add is 1).
                  // Changing it on a ticked row updates the cart line (frontend.js). ?>
            <?php if ($show_qty && empty($product['sold_individually'])) : ?>
                <input type="number" class="fcu-qty-input" value="1" min="1" max="99" aria-label="<?php
                    /* translators: %s: product name */
                    echo esc_attr(sprintf(__('Quantity for %s', 'upsell-cross-sell-for-fluentcart'), $product['title']));
                ?>">
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>

    <p class="fcu-widget__status" role="status"></p>
</div>
