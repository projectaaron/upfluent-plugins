<?php
/**
 * Cart Handler - AJAX endpoints for adding upsell bundles to cart
 * and tracking conversions.
 */

namespace UpfluentUps;

defined('ABSPATH') || exit;

class CartHandler {

    /** @var bool True while revalidate_cart() is changing the cart (its own changes fire the cart hooks again). */
    private static $revalidating = false;

    public function __construct() {
        // AJAX: add multiple items to cart at once (the "Claim Offer" action)
        add_action('wp_ajax_upfluent_ups_claim_offer', [$this, 'handle_claim_offer']);
        add_action('wp_ajax_nopriv_upfluent_ups_claim_offer', [$this, 'handle_claim_offer']);

        // AJAX: add a single item to cart (cross-sell "+ Add" button)
        add_action('wp_ajax_upfluent_ups_add_single_item', [$this, 'handle_add_single_item']);
        add_action('wp_ajax_nopriv_upfluent_ups_add_single_item', [$this, 'handle_add_single_item']);

        // AJAX: remove an item from cart (product add-on checkbox unchecked)
        add_action('wp_ajax_upfluent_ups_remove_item', [$this, 'handle_remove_item']);
        add_action('wp_ajax_nopriv_upfluent_ups_remove_item', [$this, 'handle_remove_item']);

        // AJAX: record an impression (fire-and-forget via sendBeacon)
        add_action('wp_ajax_upfluent_ups_impression', [$this, 'handle_impression']);
        add_action('wp_ajax_nopriv_upfluent_ups_impression', [$this, 'handle_impression']);

        // AJAX: the visitor's cart state for widgets rendered into cached pages
        add_action('wp_ajax_upfluent_ups_cart_state', [$this, 'handle_cart_state']);
        add_action('wp_ajax_nopriv_upfluent_ups_cart_state', [$this, 'handle_cart_state']);

        // AJAX: fresh nonce for pages served from a cache after the printed one expired
        add_action('wp_ajax_upfluent_ups_nonce', [$this, 'handle_nonce']);
        add_action('wp_ajax_nopriv_upfluent_ups_nonce', [$this, 'handle_nonce']);

        // Track conversion on successful order payment
        add_action('fluent_cart/order_paid', [$this, 'track_order_conversion']);

        // An offer price is earned by what is in the cart: check it again when
        // the shopper removes a line (Cart::removeItem(), payload 'cart',
        // 'variation_id', 'extra_args', 'removed_item') and before an order is
        // placed (CheckoutApi::placeOrder(), filter value true or WP_Error,
        // then the posted checkout data). Both read in FluentCart 2.3.3.
        add_action('fluent_cart/cart/item_removed', [$this, 'revalidate_after_removal']);
        add_filter('fluent_cart/checkout/validate_before_process', [$this, 'revalidate_before_checkout'], 10, 2);
    }

    /**
     * Hand out a current upfluent_ups_nonce. Product pages are page-cached, so the nonce
     * printed into them outlives its 12-24h validity; frontend.js fetches this
     * (uncached) when a cart request comes back 403 and retries once.
     */
    public function handle_nonce() {
        nocache_headers();
        wp_send_json_success(['nonce' => wp_create_nonce('upfluent_ups_nonce')]);
    }

    /**
     * The visitor's own cart state, for widgets whose HTML is cart-independent
     * (product pages are page-cached): the cart's variation IDs, for "In your
     * cart" rows and "Hide products already in cart"; which offer added each
     * line, so an add-on box only removes its own line; each line's quantity,
     * for a ticked add-on's quantity field; and which of the posted offers have
     * a trigger product in the cart, for "Only if trigger in cart".
     * frontend.js asks once per page view. The add handlers still check all of
     * it on the server.
     *
     * Workaround: no nonce on this action. It only reads the caller's own cart,
     * and the nonce printed into cached pages goes stale (same reason as
     * handle_impression()). FluentCart has no cache-safe cart-state endpoint for
     * add-ons. Can go when it offers one. Checked 2.3.3.
     */
    public function handle_cart_state() {
        nocache_headers();

        // At most 20 offers. The cart's products are resolved once, in one
        // query, and shared by every offer below.
        $offers        = [];
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only view of the visitor's own cart on page-cached product pages (Workaround above).
        $posted        = isset($_POST['offers']) ? sanitize_text_field(wp_unslash($_POST['offers'])) : '';
        $ids           = array_slice(array_filter(array_map('absint', explode(',', $posted))), 0, 20);
        $cart_products = Frontend::get_cart_product_ids();
        foreach (array_unique($ids) as $offer_id) {
            $offer = Offer::get($offer_id);
            if ($offer && $offer['status'] === 'publish' && Frontend::offer_trigger_in_cart($offer, $cart_products)) {
                $offers[] = $offer_id;
            }
        }

        wp_send_json_success([
            'variation_ids'   => Frontend::get_cart_variation_ids(),
            'offer_lines'     => (object) self::cart_offer_lines(Frontend::get_cart_items()),
            'quantities'      => (object) self::cart_quantities(Frontend::get_cart_items()),
            'trigger_in_cart' => $offers,
        ]);
    }

    /**
     * Handle "Claim Offer" - adds selected products to the cart (FBT bundle).
     *
     * Expected POST data:
     *   offer_id: int
     *   items: JSON array of {variation_id: int, product_id: int, quantity: int}
     */
    public function handle_claim_offer() {
        check_ajax_referer('upfluent_ups_nonce', 'nonce');

        $offer_id   = absint($_POST['offer_id'] ?? 0);
        $trigger_id = absint($_POST['trigger_id'] ?? 0);
        // JSON text; anything else (an array posted as items[]) is refused below.
        // Each value in it is read with absint() where it is used.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON, decoded here; see above.
        $raw_items  = isset($_POST['items']) ? wp_unslash($_POST['items']) : '[]';
        $items      = is_string($raw_items) ? json_decode($raw_items, true) : null;

        if (!$offer_id || empty($items) || !is_array($items)) {
            wp_send_json_error(['message' => __('Invalid request.', 'upsell-cross-sell-for-fluentcart')], 400);
        }
        $items = array_values(array_filter($items, 'is_array'));

        $offer = Offer::get($offer_id);
        if (!$offer || $offer['status'] !== 'publish' || !Offer::is_available($offer)) {
            wp_send_json_error(['message' => __('This offer is no longer available.', 'upsell-cross-sell-for-fluentcart')], 404);
        }

        // Only bundles (FBT, also used by post-purchase) and volume tiers are
        // claimed as a set. Cross-sell and add-on items go through
        // handle_add_single_item(), which never applies a fixed discount.
        if (!in_array($offer['offer_type'], ['frequently_bought_together', 'volume_discount'], true)) {
            wp_send_json_error(['message' => __('This offer does not apply to that product.', 'upsell-cross-sell-for-fluentcart')], 400);
        }

        $is_volume = $offer['offer_type'] === 'volume_discount';

        // The client's trigger_id is only ever used after verifying the offer
        // actually targets that product (never trusted raw).
        $trigger_id = $this->validated_trigger_id($offer, $trigger_id);

        // Volume offers sell quantities of the trigger product only
        if ($is_volume && !$trigger_id) {
            wp_send_json_error(['message' => __('This offer does not apply to that product.', 'upsell-cross-sell-for-fluentcart')], 400);
        }

        // Which products the claim may hold (validated by product, not
        // variation), and which of them the offer suggests adding.
        $claimable          = self::claimable_products($offer, $trigger_id);
        $valid_product_ids  = $claimable['valid'];
        $upsell_product_ids = $claimable['upsell'];

        // Resolve every claimed variation in ONE query. The owning product comes
        // from the DB — a client-supplied product_id is never trusted.
        $variations = $this->resolve_item_variations($items);

        // First pass: keep only items that really belong to this offer and that
        // the cart will take as a new line. The bundle rules and the fixed
        // discount below must run on the items that will ACTUALLY be added, or
        // a bogus line could satisfy the gate.
        $cart_vids     = Frontend::get_cart_variation_ids(true);
        $valid_items   = [];
        $errors        = [];
        $seen          = [];
        $seen_products = [];

        foreach ($items as $item) {
            $variation_id = absint($item['variation_id'] ?? 0);
            if (!$variation_id || isset($seen[$variation_id])) {
                continue;
            }
            $seen[$variation_id] = true;

            $variation  = $variations[$variation_id] ?? null;
            $product_id = $variation ? (int) ($variation->post_id ?? 0) : 0;

            // One line per product: the bundle prices one unit of each row,
            // so a second variation of a product would earn a second share.
            if (!$product_id || !in_array($product_id, $valid_product_ids, true) || isset($seen_products[$product_id])) {
                $errors[] = __('One item is not part of this offer.', 'upsell-cross-sell-for-fluentcart');
                continue;
            }
            $seen_products[$product_id] = true;

            $action = self::cart_add_action($offer['offer_type'], in_array($variation_id, $cart_vids, true));
            if ($action === 'skip') {
                $errors[] = self::in_cart_message($product_id);
                continue;
            }

            $valid_items[] = [
                'variation_id' => $variation_id,
                'product_id'   => $product_id,
                'quantity'     => self::offer_quantity($offer, $item['quantity'] ?? 1, self::sold_individually($variation)),
                'variation'    => $variation,
                'replace'      => $action === 'replace',
            ];
        }

        // Classify each line: an item is an UPSELL when the offer suggests that
        // product and it isn't the trigger being viewed. Anything else is the
        // trigger row. Defining it positively (rather than "not the trigger_id")
        // keeps it correct when trigger_id is absent or forged — a claim for the
        // trigger product alone can never look like an upsell.
        $has_upsell_item = false;
        foreach ($valid_items as $i => $vi) {
            $is_upsell = in_array($vi['product_id'], $upsell_product_ids, true)
                && !($trigger_id && $vi['product_id'] === $trigger_id);
            $valid_items[$i]['is_trigger'] = !$is_upsell;
            if ($is_upsell) {
                $has_upsell_item = true;
            }
        }

        // Calculate per-item discount percentage (for percentage or fixed).
        // Volume offers compute per-item below from the tier config instead.
        $discount_pct = 0;
        $fixed_units  = 0;
        if (!$is_volume) {
            if ($offer['discount_type'] === 'percentage' && $offer['discount_value'] > 0) {
                $discount_pct = min(100, (float) $offer['discount_value']);
            } elseif ($offer['discount_type'] === 'fixed' && $offer['discount_value'] > 0 && $valid_items) {
                // A fixed amount is its share of one unit of every bundle row,
                // never of the claimed lines: against those, claiming one item
                // at a time would make each one free. fixed_discount_units()
                // decides how many units of each line get it.
                $rows    = Frontend::bundle_products($offer, $trigger_id);
                $claimed = [];
                $qty     = [];
                foreach ($valid_items as $vi) {
                    $claimed[] = ['product_id' => $vi['product_id'], 'price' => (int) ($vi['variation']->item_price ?? 0)];
                    $qty[$vi['product_id']] = $vi['quantity'];
                }
                $discount_pct = Offer::fixed_discount_pct($offer, Frontend::bundle_value($rows, $claimed));
                $fixed_units  = Offer::fixed_discount_units($offer, array_column($rows, 'product_id'), $qty);
            }

            // "Only if trigger product is in cart": the trigger counts as
            // present when it's already in the cart OR among the claimed items.
            if (($offer['apply_discount'] ?? 'always') === 'trigger_in_cart' && $discount_pct > 0) {
                if (!$this->trigger_present($offer, $valid_items)) {
                    $discount_pct = 0;
                }
            }
        }

        $max_discounted = max(0, (int) ($offer['limit_discount_qty'] ?? 0));
        if ($fixed_units) {
            $max_discounted = $max_discounted ? min($max_discounted, $fixed_units) : $fixed_units;
        }
        $is_bundle      = $offer['offer_type'] === 'frequently_bought_together';

        $added = 0;
        $added_variation_ids = [];

        foreach ($valid_items as $vi) {
            $variation_id = $vi['variation_id'];
            $quantity     = $vi['quantity'];

            if ($is_volume) {
                // Volume: the discount is derived server-side from the tier config
                // for the requested quantity — the client's tier data is ignored.
                $item_pct = Offer::volume_discount_pct($offer, $quantity);
            } elseif ($is_bundle) {
                // Bundle rules: the discount can be made contingent on a real
                // upsell riding along, and the trigger row can be excluded.
                $item_pct = Offer::bundle_item_discount_pct(
                    $offer,
                    $discount_pct,
                    !empty($vi['is_trigger']),
                    $has_upsell_item
                );
            } else {
                $item_pct = $discount_pct;
            }

            $result = $this->add_item_to_cart($variation_id, $quantity, $offer_id, $item_pct, $max_discounted, $vi['variation'], $vi['replace'], $is_bundle && !empty($vi['is_trigger']));
            if ($result === true) {
                $added++;
                $added_variation_ids[] = $variation_id;
            } else {
                $errors[] = $result;
            }
        }

        if ($added === 0) {
            $msg = !empty($errors) ? implode(' ', $errors) : __('Could not add the items to your cart.', 'upsell-cross-sell-for-fluentcart');
            wp_send_json_error([
                'message' => $msg,
                'errors'  => $errors,
            ], 400);
        }

        wp_send_json_success([
            /* translators: %d: number of items added */
            'message'        => sprintf(_n('%d item added to your cart.', '%d items added to your cart.', $added, 'upsell-cross-sell-for-fluentcart'), $added),
            'added'          => $added,
            'errors'         => $errors,
            'offer_id'       => $offer_id,
            'variation_ids'  => $added_variation_ids,
        ]);
    }

    /**
     * Handle adding a single item to cart (cross-sell "+ Add" button, add-on
     * tick, and a new quantity on a ticked add-on).
     *
     * Expected POST data:
     *   offer_id: int
     *   variation_id: int
     *   quantity: int (default 1)
     *   replace: 1 to replace the line this offer added at the new quantity
     */
    public function handle_add_single_item() {
        check_ajax_referer('upfluent_ups_nonce', 'nonce');

        $offer_id     = absint($_POST['offer_id'] ?? 0);
        $variation_id = absint($_POST['variation_id'] ?? 0);

        if (!$offer_id || !$variation_id) {
            wp_send_json_error(['message' => __('Invalid request.', 'upsell-cross-sell-for-fluentcart')], 400);
        }

        $offer = Offer::get($offer_id);
        if (!$offer || $offer['status'] !== 'publish' || !Offer::is_available($offer)) {
            wp_send_json_error(['message' => __('This offer is no longer available.', 'upsell-cross-sell-for-fluentcart')], 404);
        }

        // Only cross-sells and add-ons add one item at a time. Bundles and
        // volume tiers are claimed as a set (handle_claim_offer()).
        if (!in_array($offer['offer_type'], ['cross_sell', 'product_add_on'], true)) {
            wp_send_json_error(['message' => __('This offer does not apply to that product.', 'upsell-cross-sell-for-fluentcart')], 400);
        }

        $variation = $this->validate_item_for_offer($offer, $variation_id);
        if (!$variation) {
            wp_send_json_error(['message' => __('This product is not part of this offer.', 'upsell-cross-sell-for-fluentcart')], 400);
        }

        $quantity = self::offer_quantity($offer, absint($_POST['quantity'] ?? 1), self::sold_individually($variation));

        // A new quantity replaces the line only when this offer added it
        // (addByVariation() 'replace' removes it without the item_removed
        // event, so revalidate_cart() does not run). A line the shopper or
        // another offer added is left alone, as for any add.
        // FluentCart's 'replace' removes the variation's first line, so a
        // variation on more than one line is never replaced.
        $cart_vids = Frontend::get_cart_variation_ids(true);
        $in_cart   = in_array($variation_id, $cart_vids, true);
        $replace   = $in_cart && absint($_POST['replace'] ?? 0) === 1
            && count(array_keys($cart_vids, $variation_id, true)) === 1
            && (self::cart_offer_lines(Frontend::get_cart_items())[$variation_id] ?? 0) === $offer_id;
        if (!$replace && self::cart_add_action($offer['offer_type'], $in_cart) === 'skip') {
            wp_send_json_error(['message' => self::in_cart_message((int) $variation->post_id)], 400);
        }

        // Single adds honour percentage discounts only; a fixed amount is a
        // bundle price (handle_claim_offer()).
        $discount_pct = 0;
        if ($offer['discount_type'] === 'percentage' && $offer['discount_value'] > 0) {
            $discount_pct = min(100, (float) $offer['discount_value']);
        }

        // "Only if trigger product is in cart" gating
        if (($offer['apply_discount'] ?? 'always') === 'trigger_in_cart' && $discount_pct > 0) {
            if (!$this->trigger_present($offer, [])) {
                $discount_pct = 0;
            }
        }

        $max_discounted = max(0, (int) ($offer['limit_discount_qty'] ?? 0));

        $result = $this->add_item_to_cart($variation_id, $quantity, $offer_id, $discount_pct, $max_discounted, $variation, $replace);
        if ($result !== true) {
            wp_send_json_error(['message' => $result], 400);
        }

        wp_send_json_success([
            'message'       => __('Added to your cart.', 'upsell-cross-sell-for-fluentcart'),
            'added'         => 1,
            'offer_id'      => $offer_id,
            'variation_ids' => [$variation_id],
        ]);
    }

    /**
     * What an offer add does when the variation is (or isn't) already in the
     * cart. FluentCart merges an add into the existing line of the same
     * variation and keeps one unit price for the sum (Cart::addByVariation(),
     * 2.3.3), so a merged line is always mispriced for part of its units. An
     * offer add therefore never merges (owner decision, 2026-11-26): a volume
     * tier replaces the line with the quantity the shopper chose; every other
     * type leaves the line alone and says so.
     *
     * Pure — unit-tested.
     *
     * @param string $offer_type
     * @param bool   $in_cart Is the variation already in the cart?
     * @return string 'add' | 'replace' | 'skip'
     */
    public static function cart_add_action($offer_type, $in_cart) {
        if (!$in_cart) {
            return 'add';
        }
        return $offer_type === 'volume_discount' ? 'replace' : 'skip';
    }

    /**
     * Shopper message for an item the offer leaves alone because it is
     * already in the cart.
     *
     * @param int $product_id
     * @return string
     */
    private static function in_cart_message($product_id) {
        // Shown with textContent: decode the entities get_the_title() adds (&#038;, &#8211;).
        $title = html_entity_decode(get_the_title((int) $product_id), ENT_QUOTES, 'UTF-8');
        /* translators: %s: product name */
        return sprintf(__('%s is already in your cart.', 'upsell-cross-sell-for-fluentcart'), $title);
    }

    /**
     * Which offer added each cart line: variation ID => offer ID, for lines
     * carrying our promotion_id (FluentCart Pro's order-bump lines carry a
     * promotion_type and are left out). Pure — unit-tested.
     *
     * @param array $cart_items The Cart model's cart_data.
     * @return array<int,int>
     */
    public static function cart_offer_lines($cart_items) {
        $lines = [];
        foreach ((array) $cart_items as $item) {
            $variation_id = (int) ($item['object_id'] ?? 0);
            $offer_id     = self::item_offer_id((object) ['other_info' => $item['other_info'] ?? []]);
            if ($variation_id && $offer_id) {
                $lines[$variation_id] = $offer_id;
            }
        }
        return $lines;
    }

    /**
     * Each cart line's quantity: variation ID => quantity. Pure — unit-tested.
     *
     * @param array $cart_items The Cart model's cart_data.
     * @return array<int,int>
     */
    public static function cart_quantities($cart_items) {
        $quantities = [];
        foreach ((array) $cart_items as $item) {
            $variation_id = (int) ($item['object_id'] ?? 0);
            if ($variation_id) {
                $quantities[$variation_id] = (int) ($item['quantity'] ?? 0);
            }
        }
        return $quantities;
    }

    /**
     * The products a bundle or volume claim may hold, and which of them the
     * offer suggests adding ("upsell" for the bundle rules).
     *
     * Besides the offer products a bundle may hold ONE trigger product: the
     * verified product the widget rendered for. Never every trigger product
     * of the offer, or one crafted claim would discount them all; and never
     * an arbitrary product, even for an all-products offer.
     *
     * What makes an item an upsell is that the offer lists it, deliberately
     * not "anything that isn't the trigger": a request that leaves trigger_id
     * out would otherwise make every line look like an upsell and walk
     * through the "require an added item" rule.
     *
     * Pure — unit-tested.
     *
     * @param array $offer      Formatted offer.
     * @param int   $trigger_id Verified trigger product (validated_trigger_id()), or 0.
     * @return array ['valid' => int[], 'upsell' => int[]]
     */
    public static function claimable_products($offer, $trigger_id) {
        $trigger_id = (int) $trigger_id;
        if (($offer['offer_type'] ?? '') === 'volume_discount') {
            $ids = $trigger_id ? [$trigger_id] : [];
            return ['valid' => $ids, 'upsell' => $ids];
        }

        $upsell = [];
        foreach ((array) ($offer['offer_products'] ?? []) as $product) {
            $product_id = (int) ($product['product_id'] ?? 0);
            if ($product_id) {
                $upsell[] = $product_id;
            }
        }
        $upsell = array_values(array_unique($upsell));
        $valid  = $upsell;
        if ($trigger_id && ($offer['offer_type'] ?? '') === 'frequently_bought_together') {
            $valid[] = $trigger_id;
        }
        return ['valid' => array_values(array_unique($valid)), 'upsell' => $upsell];
    }

    /**
     * The quantity an offer add may put in the cart. FluentCart sells a
     * sold-individually product one per order (CartResource::update(), 2.3.3:
     * the model itself does not enforce it), and an offer without the quantity
     * picker sells one of each item; a volume tier is a quantity by nature.
     *
     * Pure — unit-tested.
     *
     * @param array $offer             Formatted offer.
     * @param mixed $requested         Quantity from the request.
     * @param bool  $sold_individually Is the product sold one per order?
     * @return int At least 1.
     */
    public static function offer_quantity($offer, $requested, $sold_individually) {
        if ($sold_individually) {
            return 1;
        }
        if (($offer['offer_type'] ?? '') !== 'volume_discount' && empty($offer['show_quantity_picker'])) {
            return 1;
        }
        return max(1, absint($requested));
    }

    /**
     * Is this variation's product sold one per order?
     *
     * @param mixed $variation ProductVariation model.
     * @return bool
     */
    private static function sold_individually($variation) {
        try {
            return is_object($variation) && method_exists($variation, 'soldIndividually') && $variation->soldIndividually();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Validate a single-item add against an offer: the variation's product
     * must be one of the offer's products.
     *
     * @param array $offer        Formatted offer.
     * @param int   $variation_id
     * @return object|null The variation when it belongs to the offer.
     */
    private function validate_item_for_offer($offer, $variation_id) {
        $variation = $this->resolve_item_variations([['variation_id' => $variation_id]])[(int) $variation_id] ?? null;
        if (!$variation) {
            return null;
        }

        // The variation's owning product comes from the database — the client's
        // product_id is never trusted, otherwise a request could pair a listed
        // product_id with any variation_id and take the discount on it.
        $valid_product_ids = array_map(function ($p) {
            return (int) ($p['product_id'] ?? 0);
        }, $offer['offer_products']);

        return in_array((int) $variation->post_id, $valid_product_ids, true) ? $variation : null;
    }

    /**
     * Verify a client-supplied trigger product ID against the offer's actual
     * trigger configuration. Returns the ID when the offer really targets
     * that product, 0 otherwise — so downstream code never acts on a forged
     * product context.
     *
     * @param array $offer
     * @param int   $trigger_id
     * @return int
     */
    private function validated_trigger_id($offer, $trigger_id) {
        $trigger_id = absint($trigger_id);
        if (!$trigger_id) {
            return 0;
        }
        return $this->product_matches_offer_trigger($offer, $trigger_id) ? $trigger_id : 0;
    }

    /**
     * Does the offer's trigger config target this product? Resolves the
     * product's term IDs for collection triggers.
     *
     * @param array $offer
     * @param int   $product_id
     * @return bool
     */
    private function product_matches_offer_trigger($offer, $product_id) {
        $product_id = (int) $product_id;
        if (!$product_id) {
            return false;
        }

        $term_ids = [];
        if (($offer['trigger_mode'] ?? '') === 'specific_collections') {
            $term_ids = Offer::get_product_term_ids($product_id);
        }

        return Offer::offer_matches_product($offer, $product_id, $term_ids);
    }

    /**
     * Is the offer's trigger effectively present — a product the offer
     * actually targets is already in the cart, or among the items being
     * claimed right now? Identity is established server-side: each candidate
     * product is tested against the offer's trigger config, never against a
     * client-supplied ID.
     *
     * @param array $offer
     * @param array $items Items being claimed (each may carry product_id).
     * @return bool
     */
    private function trigger_present($offer, $items) {
        if (!class_exists('FluentCart\App\Models\ProductVariation')) {
            return false;
        }

        // Collect candidate variation IDs from the items being claimed AND the
        // real cart. The client-supplied product_id on a claim item is NEVER
        // trusted — a bare product_id (or one paired with variation_id 0, which
        // the add-loop skips) must not satisfy the gate. Each candidate's owning
        // product is resolved from its variation in the DB, so trigger presence
        // is only established by a real, addable qualifying variation.
        $variation_ids = [];
        foreach ((array) $items as $item) {
            $vid = is_array($item) ? absint($item['variation_id'] ?? 0) : 0;
            if ($vid) {
                $variation_ids[] = $vid;
            }
        }

        // Real cart contents (shared reader; also used for hide_if_in_cart).
        if (class_exists(Frontend::class)) {
            $variation_ids = array_merge($variation_ids, Frontend::get_cart_variation_ids());
        }

        if (empty($variation_ids)) {
            return false;
        }

        try {
            $variations = \FluentCart\App\Models\ProductVariation::query()
                ->whereIn('id', array_values(array_unique($variation_ids)))
                ->get();
            foreach ($variations as $variation) {
                $pid = (int) ($variation->post_id ?? 0);
                if ($pid && $this->product_matches_offer_trigger($offer, $pid)) {
                    return true;
                }
            }
            return false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Effective discount percentage when only $limit of $quantity units are
     * discounted: the same total saving spread across the one cart line.
     * Pure — unit-tested.
     *
     * @param float $pct      Configured discount percentage.
     * @param int   $quantity Requested quantity.
     * @param int   $limit    Max discounted units (0 = unlimited).
     * @return float
     */
    public static function effective_discount_pct($pct, $quantity, $limit) {
        $pct      = min(100.0, max(0.0, (float) $pct));
        $quantity = max(1, (int) $quantity);
        $limit    = max(0, (int) $limit);
        if ($pct <= 0 || $limit === 0 || $quantity <= $limit) {
            return $pct;
        }
        return round($pct * ($limit / $quantity), 4);
    }

    /**
     * Add a single item to the FluentCart cart with optional discount. The
     * caller has decided (cart_add_action()) that the variation is not in the
     * cart, or that this add replaces its line.
     *
     * @param int   $variation_id
     * @param int   $quantity
     * @param int   $offer_id
     * @param float $discount_pct   Discount percentage to apply (0-100).
     * @param int   $max_discounted Max discounted qty per item (0 = unlimited).
     * @param mixed $variation      Pre-resolved variation record, when the caller
     *                              already loaded it (avoids a repeat query).
     * @param bool  $replace        Replace the variation's existing cart line.
     * @param bool  $is_trigger     The trigger row of a bundle (fcu_trigger,
     *                              read by failed_offer_lines()).
     * @return true|string True on success, error message on failure.
     */
    private function add_item_to_cart($variation_id, $quantity, $offer_id, $discount_pct = 0, $max_discounted = 0, $variation = null, $replace = false, $is_trigger = false) {
        $failed = __('Could not add the item to your cart.', 'upsell-cross-sell-for-fluentcart');

        if (!class_exists('FluentCart\App\Models\ProductVariation') ||
            !class_exists('FluentCart\App\Helpers\CartHelper')) {
            return $failed;
        }

        try {
            if (!$variation) {
                $variation = \FluentCart\App\Models\ProductVariation::query()
                    ->where('id', $variation_id)
                    ->first();
            }
            if (!$variation) {
                return __('One item is no longer available.', 'upsell-cross-sell-for-fluentcart');
            }

            $sold_individually = self::sold_individually($variation);
            if ($sold_individually) {
                $quantity = 1;
            }
            $discount_pct = self::effective_discount_pct($discount_pct, $quantity, $max_discounted);

            // Same rules FluentCart applies to its own add-to-cart: active
            // variation of a published product, quantity allowed.
            $can_purchase = $variation->canPurchase($quantity);
            if (is_wp_error($can_purchase)) {
                return $can_purchase->get_error_message();
            }
            // The discounted clone's price would carry into renewals.
            if ($variation->payment_type === 'subscription') {
                return __('Subscription products cannot be added from an offer.', 'upsell-cross-sell-for-fluentcart');
            }

            // A replaced line goes before the add, so it still leaves one.
            if ($sold_individually && !$replace
                && in_array((int) $variation_id, Frontend::get_cart_variation_ids(true), true)) {
                return __('This item can only be purchased once and is already in your cart.', 'upsell-cross-sell-for-fluentcart');
            }

            // Workaround: FluentCart has no add-to-cart call that takes a
            // discounted price, so the variation is cloned with the discounted
            // item_price and added with the other_info keys Pro's order bumps
            // use (checked on 2.3.3): promotion_id (Cart::refreshStalePrices()
            // never re-prices a line carrying it), is_locked (DiscountService
            // skips coupons on it) and promo_price_original (CartItemRenderer
            // shows it struck through). Can go when core takes a price
            // argument (candidate: fluent_cart/cart/item_price).
            $cart_variation = clone $variation;
            $cart_variation->item_price = Offer::discounted_unit_price($variation->item_price, $discount_pct);

            $cart = $this->get_cart();
            if (!$cart) {
                return __('Could not open your cart.', 'upsell-cross-sell-for-fluentcart');
            }

            // A discounted line is locked against coupons, as Pro's order bumps
            // do; a full-price line stays open to the store's coupons.
            $other_info = ['promotion_id' => $offer_id];
            if ($discount_pct > 0) {
                $other_info['is_locked']            = 'yes';
                $other_info['promo_price_original'] = (int) $variation->item_price;
            }
            if ($is_trigger) {
                $other_info['fcu_trigger'] = 'yes';
            }

            // `replace` makes addByVariation() remove the variation's line and
            // add a fresh one (Cart.php, 2.3.3), so the new quantity and price
            // never merge into the old line.
            $config = [
                'quantity'   => $quantity,
                'other_info' => $other_info,
            ];
            if ($replace) {
                $config['replace'] = true;
            }

            $result = $cart->addByVariation($cart_variation, $config);

            if (is_wp_error($result)) {
                return $result->get_error_message();
            }

            return true;
        } catch (\Throwable $e) {
            return $failed;
        }
    }

    /**
     * The shopper's cart, existing one first. CartHelper::getCart($hash = null,
     * $create = false) returns null when there is none (API ref §2.2); only then
     * ask for a new one. Never pass $create for a cart that exists: that replaced
     * the cart and dropped earlier widget adds (fixed in 1.8.0).
     *
     * @return mixed|null Cart object, or null when unavailable.
     */
    private function get_cart() {
        if (!class_exists('FluentCart\App\Helpers\CartHelper')) {
            return null;
        }
        try {
            $cart = \FluentCart\App\Helpers\CartHelper::getCart();
            if ($cart) {
                return $cart;
            }
            // No cart yet — now it's safe to ask for one to be created.
            return \FluentCart\App\Helpers\CartHelper::getCart(null, true);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Resolve every claimed item's variation in ONE query, keyed by variation
     * ID. Gives the caller the authoritative owning product for each line —
     * the client-supplied product_id is never trusted.
     *
     * @param array $items Items from the POST data.
     * @return array variation_id => variation record
     */
    private function resolve_item_variations($items) {
        $ids = [];
        foreach ((array) $items as $item) {
            $vid = is_array($item) ? absint($item['variation_id'] ?? 0) : 0;
            if ($vid) {
                $ids[$vid] = true;
            }
        }

        if (empty($ids) || !class_exists('FluentCart\App\Models\ProductVariation')) {
            return [];
        }

        try {
            $rows = \FluentCart\App\Models\ProductVariation::query()
                ->whereIn('id', array_keys($ids))
                ->get();
            $map = [];
            foreach ($rows as $row) {
                $map[(int) $row->id] = $row;
            }
            return $map;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * fluent_cart/cart/item_removed: the shopper took a line out of the cart.
     *
     * @param array $data 'cart' (the Cart model the line was removed from),
     *                    'variation_id', 'extra_args', 'removed_item'.
     */
    public function revalidate_after_removal($data) {
        self::revalidate_cart(is_array($data) ? ($data['cart'] ?? null) : null);
    }

    /**
     * fluent_cart/checkout/validate_before_process: last check before an order
     * is placed, for what no cart event reports (the offer was unpublished or
     * changed since the claim). CheckoutApi::placeOrder() has read the cart's
     * lines before this filter runs, so when a line had to change the order is
     * refused with a message, as FluentCart does itself when a catalogue price
     * changed (Cart::refreshStalePrices()): the shopper never pays a price
     * the page did not show.
     *
     * @param true|\WP_Error $validation
     * @param array          $data Posted checkout data (not used).
     * @return true|\WP_Error
     */
    public function revalidate_before_checkout($validation, $data = []) {
        if (is_wp_error($validation)) {
            return $validation;
        }
        try {
            $cart = method_exists('FluentCart\App\Helpers\CartHelper', 'getCart')
                ? \FluentCart\App\Helpers\CartHelper::getCart()
                : null;
        } catch (\Throwable $e) {
            $cart = null;
        }
        if (self::revalidate_cart($cart) > 0) {
            return new \WP_Error(
                'fcu_offer_changed',
                __('An offer price in your cart no longer applies, so your cart was updated. Please reload the page, review your order and place it again.', 'upsell-cross-sell-for-fluentcart')
            );
        }
        return $validation;
    }

    /**
     * Give every cart line whose offer price no longer holds its catalogue
     * price back (failed_offer_lines() decides which).
     *
     * The line is rebuilt the way FluentCart rebuilds a promotional line when
     * the shopper changes its quantity: Cart::addByVariation() with `by_input`
     * and no promotion in the config replaces the line in place with a fresh
     * one from the catalogue variation, without the offer's other_info keys
     * (Cart.php, 2.3.3). A line whose variation no longer exists is removed,
     * as CartResource::update() does. A cart tied to an existing payment
     * (pay-for-order link, renewal) is left as agreed, like
     * Cart::refreshStalePrices() leaves it.
     *
     * @param mixed $cart FluentCart Cart model.
     * @return int Lines changed.
     */
    public static function revalidate_cart($cart) {
        if (self::$revalidating || !is_object($cart)
            || !method_exists($cart, 'addByVariation') || !method_exists($cart, 'removeItem')) {
            return 0;
        }

        $changed = 0;
        self::$revalidating = true;
        try {
            $checkout_data = (array) $cart->checkout_data;
            if (($checkout_data['is_locked'] ?? '') === 'yes'
                || (((array) ($checkout_data['renew_data'] ?? []))['is_renewal'] ?? '') === 'yes') {
                return 0;
            }

            $lines      = [];
            $quantities = [];
            $has_offer  = false;
            foreach ((array) $cart->cart_data as $item) {
                if (!is_array($item) || !empty($item['is_custom'])) {
                    continue;
                }
                $line = self::cart_line($item);
                if (!$line['variation_id']) {
                    continue;
                }
                $lines[] = $line;
                $quantities[$line['variation_id']] = max(1, (int) ($item['quantity'] ?? 1));
                $has_offer = $has_offer || ($line['offer_id'] && $line['discounted']);
            }
            if (!$has_offer) {
                return 0;
            }
            $lines = self::with_line_products($lines);

            $offers        = [];
            $product_terms = [];
            foreach ($lines as $line) {
                $offer_id = $line['offer_id'];
                if ($offer_id && !array_key_exists($offer_id, $offers)) {
                    $offers[$offer_id] = Offer::get($offer_id);
                }
            }
            foreach ($offers as $offer) {
                if ($offer && ($offer['trigger_mode'] ?? '') === 'specific_collections') {
                    foreach ($lines as $line) {
                        $product_terms[$line['product_id']] = Offer::get_product_term_ids($line['product_id']);
                    }
                    break;
                }
            }

            $failed = self::failed_offer_lines($lines, $offers, $product_terms);
            if (!$failed || !class_exists('FluentCart\App\Models\ProductVariation')) {
                return 0;
            }

            $variations = [];
            foreach (\FluentCart\App\Models\ProductVariation::query()->whereIn('id', $failed)->with('product')->get() as $variation) {
                $variations[(int) $variation->id] = $variation;
            }
            foreach ($failed as $variation_id) {
                $result = isset($variations[$variation_id])
                    ? $cart->addByVariation($variations[$variation_id], ['quantity' => $quantities[$variation_id], 'by_input' => true])
                    : $cart->removeItem($variation_id);
                if (!is_wp_error($result)) {
                    $changed++;
                }
            }
        } catch (\Throwable $e) {
            // The cart stays as FluentCart has it; checkout runs this again.
            return $changed;
        } finally {
            self::$revalidating = false;
        }
        return $changed;
    }

    /**
     * Fill in the product of every line that does not carry one. FluentCart
     * 2.3.3 stores it on the line (`post_id`,
     * CartHelper::generateCartItemFromVariation()); a line without it is
     * resolved from its variation, all in one query.
     *
     * @param array $lines cart_line() rows.
     * @return array
     */
    private static function with_line_products($lines) {
        $missing = [];
        foreach ($lines as $line) {
            if (!$line['product_id']) {
                $missing[] = $line['variation_id'];
            }
        }
        if (!$missing || !class_exists('FluentCart\App\Models\ProductVariation')) {
            return $lines;
        }
        $owners = [];
        foreach (\FluentCart\App\Models\ProductVariation::query()->whereIn('id', $missing)->get() as $variation) {
            $owners[(int) $variation->id] = (int) ($variation->post_id ?? 0);
        }
        foreach ($lines as $i => $line) {
            if (!$line['product_id']) {
                $lines[$i]['product_id'] = $owners[$line['variation_id']] ?? 0;
            }
        }
        return $lines;
    }

    /**
     * One cart line as failed_offer_lines() reads it. A line counts as
     * discounted when it carries the keys add_item_to_cart() writes with a
     * discount. Pure — unit-tested.
     *
     * @param array $item A cart_data item.
     * @return array ['variation_id', 'product_id', 'offer_id' (0: not from an offer), 'discounted',
     *               'is_trigger' (the trigger row of a bundle claim)]
     */
    public static function cart_line($item) {
        $other_info = $item['other_info'] ?? [];
        if (is_string($other_info)) {
            $other_info = json_decode($other_info, true) ?: [];
        }
        $other_info = (array) $other_info;
        return [
            'variation_id' => (int) ($item['object_id'] ?? 0),
            'product_id'   => (int) ($item['post_id'] ?? 0),
            'offer_id'     => self::item_offer_id((object) ['other_info' => $other_info]),
            'discounted'   => isset($other_info['promo_price_original']) || ($other_info['is_locked'] ?? '') === 'yes',
            'is_trigger'   => ($other_info['fcu_trigger'] ?? '') === 'yes',
        ];
    }

    /**
     * Which discounted offer lines of a cart no longer qualify for their
     * price. The same rules the add applied, read against the cart as it is
     * now:
     *
     *  - the offer must still exist, be published and of a type and placement
     *    this version has;
     *  - "Only if trigger product is in cart": a product the offer targets
     *    must be in the cart. For a bundle its own lines count (the trigger
     *    row is claimed with it); for a single add it must be another line;
     *  - a bundle with "require an added item": the cart must still hold a
     *    product the offer suggests, on any line but a bundle's trigger row
     *    (FluentCart rebuilds a line without its offer keys when the shopper
     *    changes its quantity, and the items are still bought together).
     *
     * Editing an offer's discount after a claim does not re-price its lines.
     *
     * A volume line's price depends on its quantity alone, and FluentCart
     * rebuilds the line at the catalogue price when the quantity changes.
     *
     * Pure — unit-tested.
     *
     * @param array $lines         cart_line() rows for the whole cart.
     * @param array $offers        Offer ID => formatted offer, or null when gone.
     * @param array $product_terms Product ID => term IDs, for collection triggers.
     * @return int[] Variation IDs of the lines to give their catalogue price back.
     */
    public static function failed_offer_lines($lines, $offers, $product_terms = []) {
        $failed = [];
        foreach ((array) $lines as $index => $line) {
            $offer_id = (int) ($line['offer_id'] ?? 0);
            if (!$offer_id || empty($line['discounted'])) {
                continue;
            }

            $offer = $offers[$offer_id] ?? null;
            if (!is_array($offer) || ($offer['status'] ?? '') !== 'publish' || !Offer::is_available($offer)) {
                $failed[] = (int) $line['variation_id'];
                continue;
            }
            if ($offer['offer_type'] === 'volume_discount') {
                continue;
            }
            $is_bundle = $offer['offer_type'] === 'frequently_bought_together';

            if (($offer['apply_discount'] ?? 'always') === 'trigger_in_cart') {
                $trigger_present = false;
                foreach ($lines as $other_index => $other) {
                    $product_id = (int) ($other['product_id'] ?? 0);
                    if ((!$is_bundle && $other_index === $index) || !$product_id) {
                        continue;
                    }
                    if (Offer::offer_matches_product($offer, $product_id, $product_terms[$product_id] ?? [])) {
                        $trigger_present = true;
                        break;
                    }
                }
                if (!$trigger_present) {
                    $failed[] = (int) $line['variation_id'];
                    continue;
                }
            }

            if ($is_bundle && !empty($offer['require_upsell_item'])) {
                $suggested     = array_map('intval', array_column((array) ($offer['offer_products'] ?? []), 'product_id'));
                $cart_products = [];
                foreach ($lines as $other) {
                    if (empty($other['is_trigger'])) {
                        $cart_products[] = (int) ($other['product_id'] ?? 0);
                    }
                }
                if (!array_intersect($suggested, $cart_products)) {
                    $failed[] = (int) $line['variation_id'];
                }
            }
        }
        return array_values(array_unique($failed));
    }

    /**
     * Handle removing an item from the cart (product add-on checkbox
     * unchecked). Only a line this offer added is removed: a line the shopper
     * added outside the offer stays, and the widget keeps its box disabled.
     */
    public function handle_remove_item() {
        check_ajax_referer('upfluent_ups_nonce', 'nonce');

        $offer_id     = absint($_POST['offer_id'] ?? 0);
        $variation_id = absint($_POST['variation_id'] ?? 0);
        if (!$offer_id || !$variation_id) {
            wp_send_json_error(['message' => __('Invalid request.', 'upsell-cross-sell-for-fluentcart')], 400);
        }

        try {
            $items = Frontend::get_cart_items(true);
            if (!in_array($variation_id, Frontend::get_cart_variation_ids(), true)) {
                wp_send_json_success(['removed' => $variation_id]);
            }

            $lines = self::cart_offer_lines($items);
            if (($lines[$variation_id] ?? 0) !== $offer_id) {
                wp_send_json_error(['message' => __('This item was added to your cart outside this offer. You can remove it from the cart.', 'upsell-cross-sell-for-fluentcart')], 400);
            }

            $cart = $this->get_cart();
            if (!$cart) {
                wp_send_json_error(['message' => __('Could not open your cart.', 'upsell-cross-sell-for-fluentcart')], 400);
            }

            // Cart::removeItem($variationId, $extraArgs = [], $triggerEvent = true)
            // returns the cart, or a WP_Error when the cart is locked (2.3.3).
            $result = $cart->removeItem($variation_id);
            if (is_wp_error($result)) {
                wp_send_json_error(['message' => $result->get_error_message()], 400);
            }
            wp_send_json_success(['removed' => $variation_id]);
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => __('Could not update your cart.', 'upsell-cross-sell-for-fluentcart')], 400);
        }
    }

    /**
     * Handle impression tracking (called via sendBeacon).
     *
     * Workaround: no nonce on this action. Page caches outlive the 12-24h nonce
     * life (a hard nonce check silently killed analytics for cached visitors)
     * and FluentCart offers no cache-safe token. Instead the offer must exist
     * and be published, and writes are rate-limited to 1 per IP per offer per
     * hour. Can go if impressions move behind a FluentCart-owned endpoint.
     * Checked 2.3.3.
     */
    public function handle_impression() {
        // Read raw POST body (sendBeacon sends as an application/json blob).
        $raw  = file_get_contents('php://input');
        $data = json_decode($raw, true);

        // Accept a batch (offer_ids[]) or a single offer_id (back-compat).
        $offer_ids = [];
        if (is_array($data)) {
            if (isset($data['offer_ids']) && is_array($data['offer_ids'])) {
                $offer_ids = array_map('absint', $data['offer_ids']);
            } elseif (isset($data['offer_id'])) {
                $offer_ids[] = absint($data['offer_id']);
            }
        }
        $offer_ids = array_slice(array_values(array_filter(array_unique($offer_ids))), 0, 20);

        if (!empty($offer_ids)) {
            // Cloudflare/proxy-aware, so visitors don't share one bucket behind a CDN.
            $ip = '';
            try {
                if (method_exists('FluentCart\App\Helpers\AddressHelper', 'getIpAddress')) {
                    $ip = (string) \FluentCart\App\Helpers\AddressHelper::getIpAddress();
                }
            } catch (\Throwable $e) {
                $ip = '';
            }
            if ($ip === '') {
                $ip = sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? ''));
            }
            foreach ($offer_ids as $offer_id) {
                // Cheap published check — avoid loading the whole offer (every
                // meta key and the design merge) just to read the status.
                $post = get_post($offer_id);
                if (!$post || $post->post_type !== Offer::POST_TYPE || $post->post_status !== 'publish') {
                    continue;
                }

                // Rate limit: 1 impression per IP per offer per hour. The IP is
                // kept only as a salted hash in this transient's name.
                $key = 'fcu_imp_' . wp_hash($ip . '_' . $offer_id);
                if (false === get_transient($key)) {
                    set_transient($key, 1, HOUR_IN_SECONDS);
                    Analytics::record_impression($offer_id);
                }
            }
        }

        // Return 204 No Content for beacon requests.
        status_header(204);
        exit;
    }

    /**
     * Track conversion when an order is paid.
     *
     * Order-item metadata (promotion_id) is the source of truth: an offer
     * only converts when the paid order actually contains one of its items.
     *
     * @param array $data Hook data with 'order', 'customer', 'transaction'.
     */
    public function track_order_conversion($data) {
        $order = $data['order'] ?? null;
        if (!$order) {
            return;
        }

        foreach (self::get_offer_ids_from_order($order) as $offer_id) {
            $offer_id = absint($offer_id);
            if ($offer_id > 0) {
                $revenue = self::calculate_offer_revenue($order, $offer_id);
                Analytics::record_conversion($offer_id, $revenue);
            }
        }
    }

    /**
     * The offer ID an order item was added by, or 0.
     *
     * FluentCart Pro's order bumps write the same `promotion_id` key, plus
     * `promotion_type = 'order_bump'`; our lines never set a type, so typed
     * lines are not ours.
     *
     * @param object $item Order item.
     * @return int
     */
    private static function item_offer_id($item) {
        $other_info = $item->other_info ?? [];
        if (is_string($other_info)) {
            $other_info = json_decode($other_info, true) ?: [];
        }
        if (!empty($other_info['promotion_type'])) {
            return 0;
        }
        return (int) ($other_info['promotion_id'] ?? 0);
    }

    /**
     * Extract offer IDs from order item metadata.
     *
     * Public static for unit testing.
     *
     * @param mixed $order
     * @return array
     */
    public static function get_offer_ids_from_order($order) {
        $ids = [];
        if (is_object($order) && isset($order->order_items)) {
            foreach ($order->order_items as $item) {
                $offer_id = self::item_offer_id($item);
                if ($offer_id && get_post_type($offer_id) === 'fcu_offer') {
                    $ids[] = $offer_id;
                }
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * Calculate revenue attributable to an offer from an order.
     *
     * Public static for unit testing.
     *
     * @param mixed $order
     * @param int   $offer_id
     * @return int Revenue in cents.
     */
    public static function calculate_offer_revenue($order, $offer_id) {
        $revenue = 0;
        if (is_object($order) && isset($order->order_items)) {
            foreach ($order->order_items as $item) {
                if (self::item_offer_id($item) === (int) $offer_id) {
                    $revenue += (int) ($item->line_total ?? 0);
                }
            }
        }
        return $revenue;
    }
}
