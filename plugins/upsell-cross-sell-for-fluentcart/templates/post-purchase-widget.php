<?php
/**
 * Template: Post-purchase offer widget (thank-you page).
 *
 * Available variables:
 *   $offer    - Offer config array
 *   $products - Array of loaded product data
 *   $pricing  - {total, original_total, discount, has_discount, pct}
 *   $context  - 'post_purchase'
 *
 * Markup from the Frontend helpers is escaped late with wp_kses() against
 * Frontend::kses_allowed().
 *
 * The order is ALREADY PAID by the time this renders, so declining, letting
 * the timer run out, or closing the tab are all safe no-ops — there is nothing
 * to unwind. Accepting adds the offered items to the cart and continues to
 * checkout (a new order).
 */

defined('ABSPATH') || exit;

// Included from Frontend::render_offer_widget(): these variables are local to that method, not globals.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

$offer_id     = (int) $offer['id'];
$has_discount = $pricing['has_discount'];
$allowed_html = \UpfluentUps\Frontend::kses_allowed();

// A blank sub-headline or decline text hides that line, as in 1.x; the
// headline and accept text fall back to the translated defaults.
$headline    = trim((string) ($offer['pp_headline'] ?? ''));
$subheadline = trim((string) ($offer['pp_subheadline'] ?? ''));
$description = $offer['pp_description'] ?? '';
$bullets     = is_array($offer['pp_bullets'] ?? null) ? $offer['pp_bullets'] : [];
$decline     = trim((string) ($offer['pp_decline_text'] ?? ''));

// Fall back to the generic offer title when no post-purchase headline is set,
// so offers created before this surface existed still read sensibly.
if ($headline === '') {
    $headline = trim((string) ($offer['title'] ?? '')) ?: \UpfluentUps\Frontend::copy_text($offer, 'pp_headline');
}

$timer_on      = !empty($offer['pp_timer_enabled']);
$timer_seconds = (int) ($offer['pp_timer_seconds'] ?? 0);
$expire_action = ($offer['pp_expire_action'] ?? 'hide') === 'stay' ? 'stay' : 'hide';

$accept_tpl  = trim((string) ($offer['pp_accept_text'] ?? '')) ?: (trim((string) ($offer['button_text'] ?? '')) ?: \UpfluentUps\Frontend::copy_text($offer, 'pp_accept_text'));
$accept_text = str_replace('{total}', \UpfluentUps\Frontend::format_price($pricing['total']), $accept_tpl);
$accept_text = str_replace('{compared_at}', $has_discount ? \UpfluentUps\Frontend::format_price($pricing['original_total']) : '', $accept_text);
?>
<div class="fcu-widget fcu-widget--post-purchase <?php echo esc_attr(\UpfluentUps\Frontend::design_template_class($offer)); ?>"
     style="<?php echo esc_attr($design_style ?? ''); ?>"
     data-fcu-offer="<?php echo esc_attr($offer_id); ?>"
     data-fcu-trigger="<?php echo esc_attr((int) ($trigger_product_id ?? 0)); ?>"
     data-fcu-context="post_purchase"
     data-fcu-btn-template="<?php echo esc_attr($accept_tpl); ?>"
     data-fcu-fixed-mode="<?php echo ($offer['fixed_discount_mode'] ?? 'bundle') === 'set' ? 'set' : 'bundle'; ?>"
     <?php if (!empty($cart_gate)) : ?>data-fcu-gate="closed"<?php endif; ?>
     <?php if ($timer_on && $timer_seconds > 0) : ?>
     data-fcu-pp-timer="<?php echo esc_attr($timer_seconds); ?>"
     data-fcu-pp-expire="<?php echo esc_attr($expire_action); ?>"
     <?php endif; ?>
     data-fcu-type="post_purchase">

    <div class="fcu-pp-head">
        <div class="fcu-pp-head__text">
            <h3 class="fcu-widget__title fcu-pp-headline"><?php echo esc_html($headline); ?></h3>
            <?php if ($subheadline !== '') : ?>
                <p class="fcu-pp-sub"><?php echo esc_html($subheadline); ?></p>
            <?php endif; ?>
        </div>
        <div class="fcu-pp-head__meta">
            <?php echo wp_kses(\UpfluentUps\Frontend::widget_badge_html($offer), $allowed_html); ?>
            <?php if ($has_discount) : ?>
                <span class="fcu-widget__badge"><?php
                    if ($offer['discount_type'] === 'percentage') {
                        /* translators: %s: discount percentage, e.g. "10" (the % sign follows) */
                        printf(esc_html__('Save %s%%', 'upsell-cross-sell-for-fluentcart'), esc_html($offer['discount_value']));
                    } else {
                        /* translators: %s: amount saved */
                        printf(esc_html__('Save %s', 'upsell-cross-sell-for-fluentcart'), esc_html(\UpfluentUps\Frontend::format_price($pricing['discount'])));
                    }
                ?></span>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($timer_on && $timer_seconds > 0) : ?>
        <?php // A timer, so screen readers can read the time left (not announced every second). ?>
        <p class="fcu-pp-timer" role="timer">
            <span class="fcu-pp-timer__label"><?php esc_html_e('This offer expires in', 'upsell-cross-sell-for-fluentcart'); ?></span>
            <span class="fcu-pp-timer__clock" data-fcu-pp-clock>&mdash;:&mdash;</span>
        </p>
    <?php endif; ?>

    <?php if ($description !== '') : ?>
        <div class="fcu-pp-desc"><?php echo wp_kses_post(wpautop($description)); ?></div>
    <?php endif; ?>

    <?php if (!empty($bullets)) : ?>
        <ul class="fcu-pp-bullets">
            <?php foreach ($bullets as $bullet) : ?>
                <li><?php echo esc_html($bullet); ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <div class="fcu-widget__products">
        <?php foreach ($products as $product) :
            $price      = (int) $product['price'];
            $disc_price = \UpfluentUps\Offer::discounted_unit_price($price, $has_discount ? $pricing['pct'] : 0);
        ?>
        <div class="fcu-product-card fcu-product-card--compact"
             data-variation-id="<?php echo esc_attr((int) $product['variation_id']); ?>"
             data-product-id="<?php echo esc_attr((int) $product['product_id']); ?>"
             data-price="<?php echo esc_attr($price); ?>"
             data-disc-price="<?php echo esc_attr($disc_price); ?>">
            <?php if ($product['image']) : ?>
                <img class="fcu-product-card__img" src="<?php echo esc_url($product['image']); ?>" alt="" loading="lazy" width="48" height="48">
            <?php endif; ?>

            <div class="fcu-product-card__info">
                <div class="fcu-product-card__name"><?php echo esc_html($product['title']); ?></div>
                <div class="fcu-product-card__price">
                    <?php echo wp_kses(\UpfluentUps\Frontend::price_html($price, $disc_price), $allowed_html); ?>
                </div>
                <span class="fcu-product-card__state" data-fcu-in-cart hidden><?php esc_html_e('In your cart', 'upsell-cross-sell-for-fluentcart'); ?></span>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <button class="fcu-widget__btn fcu-widget__btn--post-purchase" type="button" data-fcu-claim="<?php echo esc_attr($offer_id); ?>">
        <span class="fcu-widget__btn-text"><?php echo esc_html($accept_text); ?></span>
    </button>

    <?php if ($decline !== '') : ?>
        <button type="button" class="fcu-pp-decline" data-fcu-pp-decline><?php echo esc_html($decline); ?></button>
    <?php endif; ?>

    <p class="fcu-widget__status" role="status"></p>

    <p class="fcu-widget__note"><?php esc_html_e('Your order is already confirmed. These items are paid for in a new order at checkout.', 'upsell-cross-sell-for-fluentcart'); ?></p>
</div>
