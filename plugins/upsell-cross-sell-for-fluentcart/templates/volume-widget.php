<?php
/**
 * Template: Volume discount widget ("Bundle & save").
 *
 * Quantity tiers of the CURRENT product (Single / 2 items / …) with a tier
 * discount, "You save" line, and the tag of a highlighted tier ("Most
 * popular" / "Best value") — or a single Buy X get Y free card. The claim
 * button adds the selected quantity; the discount is recomputed and
 * validated server-side. Not rendered for a product sold one per order
 * (Frontend::render_offer_widget()).
 *
 * Available variables:
 *   $offer        - Offer config array
 *   $products     - [0 => current product data (with 'variants')]
 *   $pricing      - unused here (tier math in Frontend::volume_tiers())
 *   $context      - 'product_page' | 'shortcode'
 *   $design_style - CSS custom-property string for the widget root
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
$title_id     = wp_unique_id('fcu-title-');
$product      = $products[0] ?? null;
if (!$product) {
    return;
}

$vid   = (int) $product['variation_id'];
$pid   = (int) $product['product_id'];
$price = (int) $product['price'];
$tiers = \UpfluentUps\Frontend::volume_tiers($offer, $price);

if (count($tiers) < 2) {
    return; // nothing to bundle
}

$button_tpl  = \UpfluentUps\Frontend::copy_text($offer, 'button_text');
$button_text = str_replace(
    ['{total}', '{compared_at}'],
    [\UpfluentUps\Frontend::format_price($tiers[0]['total']), $tiers[0]['save'] > 0 ? \UpfluentUps\Frontend::format_price($tiers[0]['original']) : ''],
    $button_tpl
);
?>
<div class="fcu-widget fcu-widget--volume_discount <?php echo esc_attr(\UpfluentUps\Frontend::design_template_class($offer)); ?>"
     style="<?php echo esc_attr($design_style ?? ''); ?>"
     data-fcu-offer="<?php echo esc_attr($offer_id); ?>"
     data-fcu-context="<?php echo esc_attr($context); ?>"
     data-fcu-trigger="<?php echo esc_attr((int) ($trigger_product_id ?? 0)); ?>"
     data-fcu-btn-template="<?php echo esc_attr($button_tpl); ?>"
     data-fcu-type="volume_discount">

    <div class="fcu-widget__header">
        <h3 class="fcu-widget__title" id="<?php echo esc_attr($title_id); ?>"><?php echo esc_html($widget_title); ?></h3>
        <?php echo wp_kses(\UpfluentUps\Frontend::widget_badge_html($offer), $allowed_html); ?>
    </div>

    <?php echo wp_kses(\UpfluentUps\Frontend::widget_countdown_html($offer), $allowed_html); ?>

    <?php echo wp_kses(\UpfluentUps\Frontend::variant_select_html($product, 'fcu-volume-variant'), $allowed_html); ?>

    <div class="fcu-volume-tiers"
         role="radiogroup"
         aria-labelledby="<?php echo esc_attr($title_id); ?>"
         data-variation-id="<?php echo esc_attr($vid); ?>"
         data-product-id="<?php echo esc_attr($pid); ?>"
         data-price="<?php echo esc_attr($price); ?>">
        <?php foreach ($tiers as $index => $tier) : ?>
        <label class="fcu-volume-tier<?php echo $tier['popular'] ? ' fcu-volume-tier--popular' : ''; ?>">
            <?php if ($tier['popular'] && $tier['tag'] !== '') : ?>
                <span class="fcu-volume-tier__tag"><?php echo esc_html($tier['tag']); ?></span>
            <?php endif; ?>
            <input type="radio"
                   name="fcu-volume-<?php echo esc_attr($offer_id); ?>"
                   class="fcu-volume-radio"
                   value="<?php echo esc_attr($tier['qty']); ?>"
                   data-discount="<?php echo esc_attr($tier['charge_pct']); ?>"
                   <?php checked($index, 0); ?>>
            <span class="fcu-volume-tier__info">
                <span class="fcu-volume-tier__name">
                    <?php echo esc_html($tier['name']); ?>
                    <?php if ($tier['label'] !== '') : ?>
                        <span class="fcu-volume-tier__label"><?php echo esc_html($tier['label']); ?></span>
                    <?php endif; ?>
                    <?php if ($tier['chip'] && $tier['pct'] > 0) : ?>
                        <span class="fcu-discount-label"><?php
                            /* translators: %s: discount percentage, e.g. "20%" */
                            echo esc_html(sprintf(__('%s off', 'upsell-cross-sell-for-fluentcart'), rtrim(rtrim(number_format($tier['pct'], 2, '.', ''), '0'), '.') . '%'));
                        ?></span>
                    <?php endif; ?>
                </span>
                <span class="fcu-volume-tier__sub">
                    <?php if ($tier['sub']) : ?>
                        <?php echo esc_html($tier['sub']); ?>
                    <?php elseif ($tier['save'] > 0) : ?>
                        <?php
                        /* translators: %s: amount saved */
                        printf(esc_html__('You save %s', 'upsell-cross-sell-for-fluentcart'), esc_html(\UpfluentUps\Frontend::format_price($tier['save'])));
                        ?>
                    <?php endif; ?>
                </span>
            </span>
            <span class="fcu-volume-tier__price">
                <?php echo wp_kses(\UpfluentUps\Frontend::price_html($tier['original'], $tier['total']), $allowed_html); ?>
            </span>
        </label>
        <?php endforeach; ?>
    </div>

    <button class="fcu-widget__btn" type="button" data-fcu-volume-claim="<?php echo esc_attr($offer_id); ?>">
        <span class="fcu-widget__btn-text"><?php echo esc_html($button_text); ?></span>
    </button>

    <p class="fcu-widget__status" role="status"></p>
</div>
