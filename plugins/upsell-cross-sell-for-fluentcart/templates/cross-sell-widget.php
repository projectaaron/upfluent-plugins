<?php
/**
 * Template: Cross-sell slider widget ("You may also like").
 *
 * A horizontally scrolling row of products (swipe, scroll-snap; the arrows
 * scroll by one view). Each product has its own variant selector and
 * "Add to cart" button.
 *
 * Available variables:
 *   $offer    - Offer config array
 *   $products - Array of loaded product data (each has 'variants' array)
 *   $pricing  - {total, original_total, discount, has_discount, pct}
 *   $context  - 'product_page' | 'shortcode'
 *
 * Markup from the Frontend helpers is escaped late with wp_kses() against
 * Frontend::kses_allowed().
 */

defined('ABSPATH') || exit;

// Included from Frontend::render_offer_widget(): these variables are local to that method, not globals.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

$offer_id     = (int) $offer['id'];
$widget_title = \UpfluentUps\Frontend::copy_text($offer, 'title');
$allowed_html = \UpfluentUps\Frontend::kses_allowed();
$count    = count($products);
$discount_chip = \UpfluentUps\Frontend::discount_label_text($offer);
// Cross-sell items are added individually and handle_add_single_item honors
// percentage discounts only — never display a fixed discount the cart won't
// apply (mirrors add-on-widget.php).
$has_discount = $pricing['has_discount'] && ($offer['discount_type'] ?? '') === 'percentage';
if ($count === 0) {
    return;
}
?>
<div class="fcu-widget fcu-widget--cross_sell <?php echo esc_attr(\UpfluentUps\Frontend::design_template_class($offer)); ?>"
     style="<?php echo esc_attr($design_style ?? ''); ?>"
     data-fcu-offer="<?php echo esc_attr($offer_id); ?>"
     data-fcu-context="<?php echo esc_attr($context); ?>"
     data-fcu-trigger="<?php echo esc_attr((int) ($trigger_product_id ?? 0)); ?>"
     data-fcu-discount-type="<?php echo esc_attr($offer['discount_type'] ?? 'none'); ?>"
     data-fcu-discount-value="<?php echo esc_attr((float) ($offer['discount_value'] ?? 0)); ?>"
     <?php if (!empty($offer['hide_if_in_cart'])) : ?>data-fcu-hide-in-cart="1"<?php endif; ?>
     <?php if (!empty($cart_gate)) : ?>data-fcu-gate="closed"<?php endif; ?>
     data-fcu-type="cross_sell">

    <div class="fcu-slider__header">
        <h3 class="fcu-widget__title"><?php echo esc_html($widget_title); ?><?php echo wp_kses(\UpfluentUps\Frontend::widget_badge_html($offer), $allowed_html); ?></h3>
        <?php if ($count > 1) : ?>
            <div class="fcu-slider__nav">
                <button type="button" class="fcu-slider__arrow fcu-slider__arrow--prev" data-fcu-slider="prev" aria-label="<?php esc_attr_e('Previous', 'upsell-cross-sell-for-fluentcart'); ?>">&lsaquo;</button>
                <button type="button" class="fcu-slider__arrow fcu-slider__arrow--next" data-fcu-slider="next" aria-label="<?php esc_attr_e('Next', 'upsell-cross-sell-for-fluentcart'); ?>">&rsaquo;</button>
            </div>
        <?php endif; ?>
    </div>

    <?php echo wp_kses(\UpfluentUps\Frontend::widget_countdown_html($offer), $allowed_html); ?>

    <div class="fcu-slider__track">
      <div class="fcu-slider__slides">
        <?php foreach ($products as $product) :
            $vid    = (int) $product['variation_id'];
            $pid    = (int) $product['product_id'];
            $price  = (int) $product['price'];
            $select = \UpfluentUps\Frontend::variant_select_html($product);

            // Per-unit discounted price, rounded the way the cart charges it
            $disc_price = \UpfluentUps\Offer::discounted_unit_price($price, $has_discount ? $pricing['pct'] : 0);
        ?>
        <div class="fcu-slider__slide"
             data-variation-id="<?php echo esc_attr($vid); ?>"
             data-variation-ids="<?php echo esc_attr(\UpfluentUps\Frontend::variation_ids_attr($product)); ?>"
             data-product-id="<?php echo esc_attr($pid); ?>"
             data-price="<?php echo esc_attr($price); ?>"
             data-disc-price="<?php echo esc_attr($disc_price); ?>">

            <div class="fcu-cs-card">
                <?php if ($product['image']) : ?>
                    <img class="fcu-cs-card__img" src="<?php echo esc_url($product['image']); ?>" alt="" loading="lazy" width="80" height="80">
                <?php else : ?>
                    <div class="fcu-cs-card__img fcu-cs-card__img--placeholder"></div>
                <?php endif; ?>

                <div class="fcu-cs-card__info">
                    <div class="fcu-cs-card__name"><?php echo esc_html($product['title']); ?></div>

                    <?php if ($select !== '') : ?>
                        <?php echo wp_kses($select, $allowed_html); ?>
                    <?php elseif ($product['var_title'] && $product['var_title'] !== $product['title']) : ?>
                        <div class="fcu-cs-card__variant"><?php echo esc_html($product['var_title']); ?></div>
                    <?php endif; ?>

                    <div class="fcu-cs-card__price">
                        <?php echo wp_kses(\UpfluentUps\Frontend::price_html($price, $disc_price, $discount_chip), $allowed_html); ?>
                    </div>
                </div>

                <?php // The visible words start the button's name (voice control users
                      // say what they see); the product follows for screen readers. ?>
                <button type="button" class="fcu-cs-card__add-btn"
                        data-fcu-add-single="<?php echo esc_attr($offer_id); ?>"
                        data-variation-id="<?php echo esc_attr($vid); ?>"
                        data-product-id="<?php echo esc_attr($pid); ?>">
                    <span class="fcu-cs-card__add-label"><?php esc_html_e('Add to cart', 'upsell-cross-sell-for-fluentcart'); ?></span><span class="fcu-visually-hidden">: <?php echo esc_html($product['title']); ?></span>
                </button>
            </div>
        </div>
        <?php endforeach; ?>
      </div>
    </div>

    <p class="fcu-widget__status" role="status"></p>
</div>
