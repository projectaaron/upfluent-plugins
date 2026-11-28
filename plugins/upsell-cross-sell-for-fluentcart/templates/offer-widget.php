<?php
/**
 * Template: Frequently Bought Together widget (product page & shortcode).
 *
 * Available variables:
 *   $offer            - Offer config array
 *   $products         - Array of loaded offer product data (each has 'variants' array;
 *                       'sold_individually' when the quantity picker is on)
 *   $trigger_product  - Trigger product data (the current product) or null
 *   $pricing          - {total, original_total, discount, has_discount}
 *   $context          - 'product_page' | 'shortcode'
 *
 * Markup from the Frontend helpers is escaped late with wp_kses() against
 * Frontend::kses_allowed().
 */

defined('ABSPATH') || exit;

// Included from Frontend::render_offer_widget(): these variables are local to that method, not globals.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

$offer_id      = (int) $offer['id'];
$widget_title  = \UpfluentUps\Frontend::copy_text($offer, 'title');
$allowed_html  = \UpfluentUps\Frontend::kses_allowed();
$preselect     = $offer['preselect_items'] ?? true;
$has_discount  = $pricing['has_discount'];
$show_qty      = !empty($offer['show_quantity_picker']);
$discount_chip = \UpfluentUps\Frontend::discount_label_text($offer);

// Combine trigger + offer products for rendering
$all_products = [];
if ($trigger_product) {
    $all_products[] = $trigger_product;
}
$all_products = array_merge($all_products, $products);

// Build button text with merge tags
$button_tpl  = \UpfluentUps\Frontend::copy_text($offer, 'button_text');
$button_text = str_replace('{total}', \UpfluentUps\Frontend::format_price($pricing['total']), $button_tpl);
$button_text = str_replace('{compared_at}', $has_discount ? \UpfluentUps\Frontend::format_price($pricing['original_total']) : '', $button_text);

// Layout is independent of the skin: `amazon` rearranges the DOM into a cover
// strip + a single "Buy all N" bar + a collapsible checklist. Every product
// card below is rendered identically in both layouts so the checkbox, variant
// and pricing JS keeps working untouched.
$layout     = \UpfluentUps\Frontend::design_layout($offer);
$is_amazon  = $layout === 'amazon' && !empty($all_products);
// With nothing preselected the shopper has to tick items, so the checklist
// starts open.
$az_open    = !$preselect || (\UpfluentUps\Offer::design_with_defaults($offer['design'] ?? [])['az_start_open'] ?? 'closed') === 'open';
$list_id    = 'fcu-az-list-' . $offer_id;
?>
<div class="fcu-widget fcu-widget--frequently_bought_together <?php echo esc_attr(\UpfluentUps\Frontend::design_template_class($offer)); ?> <?php echo esc_attr(\UpfluentUps\Frontend::design_layout_class($offer)); ?>"
     style="<?php echo esc_attr($design_style ?? ''); ?>"
     data-fcu-offer="<?php echo esc_attr($offer_id); ?>"
     data-fcu-context="<?php echo esc_attr($context); ?>"
     data-fcu-trigger="<?php echo esc_attr((int) ($trigger_product_id ?? 0)); ?>"
     data-fcu-discount-type="<?php echo esc_attr($offer['discount_type'] ?? 'none'); ?>"
     data-fcu-discount-value="<?php echo esc_attr((float) ($offer['discount_value'] ?? 0)); ?>"
     data-fcu-fixed-mode="<?php echo ($offer['fixed_discount_mode'] ?? 'bundle') === 'set' ? 'set' : 'bundle'; ?>"
     data-fcu-limit-qty="<?php echo esc_attr((int) ($offer['limit_discount_qty'] ?? 0)); ?>"
     data-fcu-discount-trigger="<?php echo empty($offer['discount_trigger_item']) ? '0' : '1'; ?>"
     data-fcu-require-upsell="<?php echo empty($offer['require_upsell_item']) ? '0' : '1'; ?>"
     data-fcu-btn-template="<?php echo esc_attr($button_tpl); ?>"
     <?php if (!empty($offer['hide_if_in_cart'])) : ?>data-fcu-hide-in-cart="1"<?php endif; ?>
     <?php if (!empty($cart_gate)) : ?>data-fcu-gate="closed"<?php endif; ?>
     data-fcu-type="fbt">

    <div class="fcu-widget__header">
        <h3 class="fcu-widget__title"><?php echo esc_html($widget_title); ?></h3>
        <?php echo wp_kses(\UpfluentUps\Frontend::widget_badge_html($offer), $allowed_html); ?>
    </div>

    <?php echo wp_kses(\UpfluentUps\Frontend::widget_countdown_html($offer), $allowed_html); ?>

    <?php if ($is_amazon) : ?>
    <div class="fcu-az-panel">
        <?php // Each "+" travels with the tile after it, so a wrapped strip never
              // starts a line with one; a row hidden by frontend.js
              // (hideCartItems()) takes its cover, its "+" and its name along. ?>
        <div class="fcu-az-strip">
            <?php foreach ($all_products as $i => $product) :
                $tile_image = \UpfluentUps\Frontend::tile_image_url($product);
            ?>
                <span class="fcu-az-item" data-fcu-az-tile="<?php echo esc_attr($i); ?>">
                    <?php if ($i > 0) : ?>
                        <span class="fcu-az-plus" aria-hidden="true">+</span>
                    <?php endif; ?>
                    <span class="fcu-az-tile">
                        <?php if ($tile_image) : ?>
                            <img class="fcu-az-img" src="<?php echo esc_url($tile_image); ?>" alt="" loading="lazy">
                        <?php else : ?>
                            <span class="fcu-az-img fcu-az-img--placeholder"></span>
                        <?php endif; ?>
                    </span>
                </span>
            <?php endforeach; ?>
        </div>

        <?php // What the bar adds, by name, while the checklist is closed. ?>
        <ul class="fcu-az-names">
            <?php foreach ($all_products as $i => $product) : ?>
                <li data-fcu-az-name="<?php echo esc_attr($i); ?>"><?php echo esc_html($product['title']); ?></li>
            <?php endforeach; ?>
        </ul>

        <div class="fcu-az-bar">
            <button class="fcu-az-buy" type="button" data-fcu-claim="<?php echo esc_attr($offer_id); ?>">
                <?php
                    $az_one  = __('Buy this item:', 'upsell-cross-sell-for-fluentcart');
                    $az_none = __('Select an item below', 'upsell-cross-sell-for-fluentcart');

                    // The label describes what clicking BUYS, so it counts the
                    // rows that render checked — not the bundle size. The JS
                    // mirror then only ever tracks the shopper, with no
                    // server-vs-client flash on an offer that preselects
                    // nothing.
                    $az_checked = 0;
                    foreach ($all_products as $p) {
                        if ($preselect || !empty($p['is_trigger'])) { $az_checked++; }
                    }

                    // The wording for every count the bar can show (2 up to
                    // the bundle size), each in its plural form, so the JS
                    // mirror never builds one from English.
                    $az_many = [];
                    for ($n = 2, $max = count($all_products); $n <= $max; $n++) {
                        /* translators: %d: number of selected products in the bundle (2 or more) */
                        $az_many[$n] = sprintf(_n('Buy %d item:', 'Buy all %d:', $n, 'upsell-cross-sell-for-fluentcart'), $n);
                    }
                ?>
                <span class="fcu-az-buy__label"
                      data-fcu-az-label
                      data-fcu-az-one="<?php echo esc_attr($az_one); ?>"
                      data-fcu-az-many="<?php echo esc_attr(wp_json_encode((object) $az_many)); ?>"
                      data-fcu-az-none="<?php echo esc_attr($az_none); ?>"><?php
                    if ($az_checked > 1) {
                        echo esc_html($az_many[$az_checked]);
                    } else {
                        echo esc_html($az_checked === 1 ? $az_one : $az_none);
                    }
                ?></span>
                <span class="fcu-az-price" data-fcu-az-price>
                    <span data-fcu-az-total><?php echo wp_kses(\UpfluentUps\Frontend::price_superscript_html($pricing['total']), $allowed_html); ?></span>
                    <span class="fcu-az-compared" data-fcu-az-compared<?php echo $has_discount ? '' : ' style="display:none"'; ?>>
                        <span class="fcu-visually-hidden"><?php esc_html_e('Original price:', 'upsell-cross-sell-for-fluentcart'); ?></span>
                        <s data-fcu-amount><?php echo esc_html(\UpfluentUps\Frontend::format_price($pricing['original_total'])); ?></s>
                    </span>
                </span>
            </button>
            <?php
                $az_show = __('Show the items in this bundle', 'upsell-cross-sell-for-fluentcart');
                $az_hide = __('Hide the items in this bundle', 'upsell-cross-sell-for-fluentcart');
            ?>
            <button class="fcu-az-toggle" type="button"
                    aria-expanded="<?php echo $az_open ? 'true' : 'false'; ?>"
                    aria-controls="<?php echo esc_attr($list_id); ?>"
                    data-fcu-az-toggle
                    data-fcu-az-show="<?php echo esc_attr($az_show); ?>"
                    data-fcu-az-hide="<?php echo esc_attr($az_hide); ?>"
                    aria-label="<?php echo esc_attr($az_open ? $az_hide : $az_show); ?>">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M6 9l6 6 6-6"/></svg>
            </button>
        </div>

        <div class="fcu-az-list" id="<?php echo esc_attr($list_id); ?>" <?php echo $az_open ? '' : 'hidden'; ?>>
    <?php endif; ?>

    <div class="fcu-widget__products">
        <?php foreach ($all_products as $index => $product) :
            $is_trigger = !empty($product['is_trigger']);
            $vid        = (int) $product['variation_id'];
            $pid        = (int) $product['product_id'];
            $price      = (int) $product['price'];
            $check_id   = wp_unique_id('fcu-check-');
            $select     = \UpfluentUps\Frontend::variant_select_html($product);

            // Per-unit discounted price, rounded the way the cart charges it
            $disc_price = \UpfluentUps\Offer::discounted_unit_price($price, $has_discount ? $pricing['pct'] : 0);
        ?>
        <?php // A row, not one label around everything: the checkbox, the cover
              // and the name toggle the row; the variant menu and the quantity
              // are controls of their own, with their own names. ?>
        <div class="fcu-product-card"
             data-variation-id="<?php echo esc_attr($vid); ?>"
             data-variation-ids="<?php echo esc_attr(\UpfluentUps\Frontend::variation_ids_attr($product)); ?>"
             data-product-id="<?php echo esc_attr($pid); ?>"
             data-is-trigger="<?php echo $is_trigger ? '1' : '0'; ?>"
             data-price="<?php echo esc_attr($price); ?>"
             data-disc-price="<?php echo esc_attr($disc_price); ?>">
            <?php // The trigger row is the product being viewed — it's always part
                  // of the bundle, so it stays checked and can't be turned off.
                  // Not `disabled`, which browsers paint grey whatever the
                  // accent colour: frontend.js cancels its clicks instead. ?>
            <input type="checkbox"
                   id="<?php echo esc_attr($check_id); ?>"
                   class="fcu-product-check<?php echo $is_trigger ? ' fcu-product-check--locked' : ''; ?>"
                   value="<?php echo esc_attr($vid); ?>"
                   <?php checked($preselect || $is_trigger); ?>
                   <?php if ($is_trigger) : ?>aria-disabled="true" tabindex="-1" aria-label="<?php
                       /* translators: %s: product name */
                       echo esc_attr(sprintf(__('%s (included)', 'upsell-cross-sell-for-fluentcart'), $product['title']));
                   ?>"<?php endif; ?>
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
                <?php if ($is_trigger) : ?>
                    <span class="fcu-product-card__trigger-label"><?php esc_html_e('This product', 'upsell-cross-sell-for-fluentcart'); ?></span>
                <?php endif; ?>

                <?php if ($select !== '') : ?>
                    <?php echo wp_kses($select, $allowed_html); ?>
                <?php elseif ($product['var_title'] && $product['var_title'] !== $product['title']) : ?>
                    <div class="fcu-product-card__variant"><?php echo esc_html($product['var_title']); ?></div>
                <?php endif; ?>

                <div class="fcu-product-card__price">
                    <?php echo wp_kses(\UpfluentUps\Frontend::price_html($price, $disc_price, $discount_chip), $allowed_html); ?>
                </div>
                <span class="fcu-product-card__state" data-fcu-in-cart hidden><?php esc_html_e('In your cart', 'upsell-cross-sell-for-fluentcart'); ?></span>
            </div>

            <?php // A product sold one per order gets no quantity field (the claim adds 1). ?>
            <?php if ($show_qty && empty($product['sold_individually'])) : ?>
                <input type="number" class="fcu-qty-input" value="1" min="1" max="99" aria-label="<?php
                    /* translators: %s: product name */
                    echo esc_attr(sprintf(__('Quantity for %s', 'upsell-cross-sell-for-fluentcart'), $product['title']));
                ?>">
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>

    <?php if ($is_amazon) : ?>
        </div><!-- /.fcu-az-list -->
    </div><!-- /.fcu-az-panel -->
    <?php endif; ?>

    <?php // The saving in words, kept current by frontend.js updateTotal(). ?>
    <p class="fcu-widget__saving" data-fcu-saving<?php echo $has_discount ? '' : ' hidden'; ?>><?php
        /* translators: %s: amount saved */
        echo esc_html(sprintf(__('You save %s', 'upsell-cross-sell-for-fluentcart'), \UpfluentUps\Frontend::format_price($pricing['discount'])));
    ?></p>

    <?php if (!empty($offer['require_upsell_item']) && $trigger_product) : ?>
        <p class="fcu-widget__hint" hidden><?php esc_html_e('Select at least one more product to get the bundle discount.', 'upsell-cross-sell-for-fluentcart'); ?></p>
    <?php endif; ?>

    <?php if (!$is_amazon) : ?>
    <button class="fcu-widget__btn" type="button" data-fcu-claim="<?php echo esc_attr($offer_id); ?>">
        <span class="fcu-widget__btn-text"><?php echo esc_html($button_text); ?></span>
        <?php if ($has_discount) : ?>
            <span class="fcu-widget__btn-compared"><span class="fcu-visually-hidden"><?php esc_html_e('Original price:', 'upsell-cross-sell-for-fluentcart'); ?></span> <span data-fcu-amount><?php echo esc_html(\UpfluentUps\Frontend::format_price($pricing['original_total'])); ?></span></span>
        <?php endif; ?>
    </button>
    <?php endif; ?>

    <p class="fcu-widget__status" role="status"></p>
</div>
