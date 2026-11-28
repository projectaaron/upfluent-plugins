<?php
/**
 * Offer model - CPT registration and CRUD helpers.
 *
 * Stores upsell/cross-sell offers as a custom post type with meta fields.
 */

namespace UpfluentUps;

defined('ABSPATH') || exit;

class Offer {

    const POST_TYPE = 'fcu_offer';

    /**
     * Meta keys for offer configuration.
     */
    const META_KEYS = [
        'offer_type',          // one of OFFER_TYPES
        'trigger_mode',        // 'all_products' | 'specific_products' | 'specific_collections'
        'trigger_products',    // array of product IDs
        'trigger_collections', // array of term IDs (for specific_collections trigger)
        'offer_products',      // array of {product_id, variation_id, label, price, image}
        'discount_type',       // 'none' | 'percentage' | 'fixed'
        'discount_value',      // numeric discount amount
        'fixed_discount_mode', // 'bundle' | 'set': a fixed bundle discount once per bundle, or once per complete set
        'discount_label',      // per-item chip, e.g. "{discount} off"
        'discount_name',       // internal label, never shown to shoppers
        'limit_discount_qty',  // int - max discounted qty per item (0 = unlimited)
        'apply_discount',      // 'always' | 'trigger_in_cart'
        'volume_mode',         // 'quantity_breaks' | 'buy_x_get_y' (volume_discount type)
        'volume_tiers',        // array of {qty, discount, label, popular}
        'volume_buy_qty',      // int - Buy X (buy_x_get_y mode)
        'volume_get_qty',      // int - get Y free (buy_x_get_y mode)
        'title',               // display title (e.g. "Frequently bought together")
        'badge_text',          // offer badge chip, e.g. "Limited offer"
        'button_text',         // e.g. "Claim Offer • {total} {compared_at}"
        'countdown_enabled',   // '1' or '0'
        'countdown_minutes',   // int - evergreen countdown length per visitor
        'countdown_cooloff_days', // int 0-365 - days the offer stays hidden after its countdown ended
        'show_quantity_picker',// '1' or '0'
        'hide_if_in_cart',     // '1' or '0'
        'preselect_items',     // '1' or '0'
        'discount_trigger_item',// '1' or '0' - does the trigger product itself get discounted? (FBT)
        'require_upsell_item', // '1' or '0' - no discount unless >=1 non-trigger item is claimed (FBT)
        // ── Post-purchase offer surface (placement = post_purchase) ──
        'pp_headline',         // big headline above the offer
        'pp_subheadline',      // supporting line under the headline
        'pp_description',      // body copy (limited HTML)
        'pp_bullets',          // array of short benefit lines
        'pp_accept_text',      // accept button label
        'pp_decline_text',     // decline link label ('' hides the link)
        'pp_timer_enabled',    // '1' or '0' - show the session countdown
        'pp_timer_seconds',    // int - countdown length, per view
        'pp_expire_action',    // 'hide' | 'stay' - what the countdown does at zero
        'placement',           // one of PLACEMENTS ('custom' = shortcode only)
        'product_position',    // 'after_content' | 'after_buy' - where a product-page offer is placed
        'priority',            // int - display order when multiple offers match
        'design',              // array - widget styling (see get_design_defaults)
    ];

    /**
     * Offer types that render and can be claimed. An offer stored with any
     * other type (the retired 'upgrade') never renders.
     */
    const OFFER_TYPES = ['frequently_bought_together', 'cross_sell', 'product_add_on', 'volume_discount'];

    /**
     * Placements an offer can have. An offer stored with any other placement
     * (the retired 'checkout') never renders.
     */
    const PLACEMENTS = ['product_page', 'post_purchase', 'custom'];

    /**
     * Can this offer be shown and claimed? Its stored type and placement must
     * be ones this version still has. Pure, unit-tested.
     *
     * @param array $offer Formatted offer.
     * @return bool
     */
    public static function is_available($offer) {
        return in_array($offer['offer_type'] ?? '', self::OFFER_TYPES, true)
            && in_array(($offer['placement'] ?? '') ?: 'product_page', self::PLACEMENTS, true);
    }

    /**
     * Register the CPT. Called on init.
     */
    public static function register_post_type() {
        register_post_type(self::POST_TYPE, [
            'labels' => [
                'name'          => __('Upsell Offers', 'upsell-cross-sell-for-fluentcart'),
                'singular_name' => __('Upsell Offer', 'upsell-cross-sell-for-fluentcart'),
            ],
            'public'       => false,
            'show_ui'      => false,
            'show_in_menu' => false,
            'supports'     => ['title'],
            'rewrite'      => false,
            'query_var'    => false,
        ]);
    }

    /**
     * Get a single offer by ID.
     *
     * @param int $offer_id
     * @return array|null
     */
    public static function get($offer_id) {
        $post = get_post($offer_id);
        if (!$post || $post->post_type !== self::POST_TYPE) {
            return null;
        }
        return self::format_offer($post);
    }

    /**
     * Get all offers.
     *
     * @param array $args Optional query overrides.
     * @return array
     */
    public static function get_all($args = []) {
        $defaults = [
            'post_type'      => self::POST_TYPE,
            'posts_per_page' => 100,
            'post_status'    => 'any',
            'orderby'        => 'menu_order',
            'order'          => 'ASC',
        ];
        $query = new \WP_Query(array_merge($defaults, $args));
        return array_map([self::class, 'format_offer'], $query->posts);
    }

    /**
     * Get offers that match a specific product.
     *
     * @param int $product_id The FluentCart product (post) ID.
     * @return array Matching offers (published only).
     */
    public static function get_offers_for_product($product_id) {
        $all = self::get_published();
        $matched = [];

        // Resolve the product's term IDs once (any fluent-products taxonomy)
        // so collection-triggered offers can match.
        $term_ids = [];
        $needs_terms = false;
        foreach ($all as $offer) {
            if (($offer['trigger_mode'] ?? '') === 'specific_collections') {
                $needs_terms = true;
                break;
            }
        }
        if ($needs_terms) {
            $term_ids = self::get_product_term_ids($product_id);
        }

        foreach ($all as $offer) {
            if (self::offer_matches_product($offer, $product_id, $term_ids)) {
                $matched[] = $offer;
            }
        }

        // Sort by priority
        usort($matched, function ($a, $b) {
            return ($a['priority'] ?? 10) - ($b['priority'] ?? 10);
        });

        return $matched;
    }

    /**
     * Get all published offers, transient-cached for frontend page views.
     *
     * Every product page render matches against this list, so avoid the
     * WP_Query + meta reads on each view. Invalidated on any offer mutation
     * via flush_cache().
     *
     * @return array
     */
    public static function get_published() {
        $cached = get_transient('fcu_published_offers');
        if (is_array($cached)) {
            return $cached;
        }
        // -1: every product-page view matches against this list, so an offer
        // past the default 100 cap must not silently stop rendering. The result
        // is transient-cached, so the unbounded query runs at most once an hour.
        $offers = self::get_all(['post_status' => 'publish', 'posts_per_page' => -1]);
        set_transient('fcu_published_offers', $offers, HOUR_IN_SECONDS);
        return $offers;
    }

    /**
     * Invalidate cached offer data. Called on every offer mutation.
     */
    public static function flush_cache() {
        delete_transient('fcu_published_offers');
    }

    /** @var array Per-request memo of product term IDs (keyed by product ID). */
    private static $term_id_memo = [];

    /**
     * All term IDs a product belongs to across every fluent-products taxonomy,
     * with the ancestors of each term: FluentCart's product categories and
     * brands are hierarchical, so an offer for a parent category also covers
     * the products filed under its sub-categories.
     *
     * The product's terms are resolved in a SINGLE query (all taxonomies at
     * once, not one per taxonomy) and memoized per request — the collections
     * trigger asks for this on every product-page view and once per cart item
     * during a claim.
     *
     * @param int $product_id
     * @return int[]
     */
    public static function get_product_term_ids($product_id) {
        $product_id = (int) $product_id;
        if ($product_id < 1) {
            return [];
        }
        if (isset(self::$term_id_memo[$product_id])) {
            return self::$term_id_memo[$product_id];
        }

        $term_ids = [];
        if (function_exists('get_object_taxonomies') && function_exists('wp_get_object_terms')) {
            $taxonomies = get_object_taxonomies('fluent-products', 'names');
            if (!empty($taxonomies)) {
                $terms = wp_get_object_terms($product_id, $taxonomies);
                if (!is_wp_error($terms) && is_array($terms)) {
                    foreach ($terms as $term) {
                        $term_ids[] = (int) $term->term_id;
                        if (!empty($term->parent) && function_exists('get_ancestors')) {
                            foreach (get_ancestors($term->term_id, $term->taxonomy, 'taxonomy') as $ancestor_id) {
                                $term_ids[] = (int) $ancestor_id;
                            }
                        }
                    }
                }
            }
        }
        return self::$term_id_memo[$product_id] = array_values(array_unique($term_ids));
    }

    /**
     * Does an offer's trigger apply to the given product?
     *
     * Pure — no DB access; unit-testable. Collections matching works off the
     * caller-provided term IDs so this stays side-effect free.
     *
     * @param array $offer            Formatted offer array.
     * @param int   $product_id
     * @param int[] $product_term_ids Term IDs the product belongs to (any taxonomy).
     * @return bool
     */
    public static function offer_matches_product($offer, $product_id, $product_term_ids = []) {
        $mode = $offer['trigger_mode'] ?? 'all_products';

        if ($mode === 'all_products') {
            return true;
        }

        if ($mode === 'specific_products') {
            $trigger_ids = $offer['trigger_products'] ?? [];
            return is_array($trigger_ids)
                && in_array((int) $product_id, array_map('intval', $trigger_ids), true);
        }

        if ($mode === 'specific_collections') {
            $collection_ids = array_map('intval', (array) ($offer['trigger_collections'] ?? []));
            $product_terms  = array_map('intval', (array) $product_term_ids);
            return !empty($collection_ids)
                && !empty(array_intersect($collection_ids, $product_terms));
        }

        return false;
    }

    /**
     * Create a new offer.
     *
     * @param array $data Offer data, unslashed. The values are slashed here,
     *                    once, right before WordPress stores them.
     * @return int|WP_Error Post ID on success.
     */
    public static function create($data) {
        $post_id = wp_insert_post([
            'post_type'   => self::POST_TYPE,
            'post_title'  => wp_slash(sanitize_text_field($data['name'] ?? __('Untitled Offer', 'upsell-cross-sell-for-fluentcart'))),
            'post_status' => (isset($data['status']) && $data['status'] === 'publish') ? 'publish' : 'draft',
            'menu_order'  => intval($data['priority'] ?? 10),
        ], true);

        if (is_wp_error($post_id)) {
            return $post_id;
        }

        self::update_meta($post_id, $data);
        self::flush_cache();
        return $post_id;
    }

    /**
     * Update an existing offer.
     *
     * @param int   $offer_id
     * @param array $data Offer data, unslashed (see create()).
     * @return int|WP_Error
     */
    public static function update($offer_id, $data) {
        $post = get_post($offer_id);
        if (!$post || $post->post_type !== self::POST_TYPE) {
            return new \WP_Error('fcu_offer_not_found', __('Offer not found.', 'upsell-cross-sell-for-fluentcart'));
        }

        $update = [
            'ID' => $offer_id,
        ];
        if (isset($data['name'])) {
            $update['post_title'] = wp_slash(sanitize_text_field($data['name']));
        }
        if (isset($data['status'])) {
            $update['post_status'] = $data['status'] === 'publish' ? 'publish' : 'draft';
        }
        if (isset($data['priority'])) {
            $update['menu_order'] = intval($data['priority']);
        }

        $result = wp_update_post($update, true);
        if (is_wp_error($result)) {
            return $result;
        }

        self::update_meta($offer_id, $data);

        // The note the upgrade routine left on a retired offer has done its
        // job once the offer is saved with a type and placement that exist.
        if (get_post_meta($offer_id, '_fcu_notice', true) !== '' && self::is_available([
            'offer_type' => get_post_meta($offer_id, '_fcu_offer_type', true) ?: self::get_default('offer_type'),
            'placement'  => get_post_meta($offer_id, '_fcu_placement', true),
        ])) {
            delete_post_meta($offer_id, '_fcu_notice');
        }

        self::flush_cache();
        return $offer_id;
    }

    /**
     * Delete an offer.
     *
     * @param int $offer_id
     * @return bool
     */
    public static function delete($offer_id) {
        $post = get_post($offer_id);
        if (!$post || $post->post_type !== self::POST_TYPE) {
            return false;
        }
        $deleted = wp_delete_post($offer_id, true) !== false;
        self::flush_cache();
        return $deleted;
    }

    /**
     * Duplicate an offer.
     *
     * @param int $offer_id
     * @return int|WP_Error New offer ID.
     */
    public static function duplicate($offer_id) {
        $offer = self::get($offer_id);
        if (!$offer) {
            return new \WP_Error('fcu_offer_not_found', __('Offer not found.', 'upsell-cross-sell-for-fluentcart'));
        }
        /* translators: %s: name of the offer that was copied */
        $offer['name']   = sprintf(__('%s (Copy)', 'upsell-cross-sell-for-fluentcart'), $offer['name']);
        $offer['status'] = 'draft';
        // A removed type or placement becomes what the editor shows for it.
        if (!in_array($offer['offer_type'] ?? '', self::OFFER_TYPES, true)) {
            $offer['offer_type'] = 'cross_sell';
        }
        if (!in_array($offer['placement'] ?? '', self::PLACEMENTS, true)) {
            $offer['placement'] = 'custom';
        }
        return self::create($offer);
    }

    /**
     * Format a WP_Post into an offer array.
     *
     * @param WP_Post $post
     * @return array
     */
    private static function format_offer($post) {
        $data = [
            'id'     => $post->ID,
            'name'   => $post->post_title,
            'status' => $post->post_status,
        ];

        foreach (self::META_KEYS as $key) {
            $raw = get_post_meta($post->ID, '_fcu_' . $key, true);
            if ($key === 'pp_bullets') {
                $data[$key] = is_array($raw) ? array_values($raw) : [];
            } elseif (in_array($key, ['trigger_products', 'trigger_collections', 'offer_products', 'volume_tiers'], true)) {
                $data[$key] = is_array($raw) ? $raw : [];
            } elseif ($key === 'design') {
                $data[$key] = self::design_with_defaults(is_array($raw) ? $raw : []);
            } elseif (in_array($key, ['limit_discount_qty', 'countdown_minutes', 'countdown_cooloff_days', 'volume_buy_qty', 'volume_get_qty', 'pp_timer_seconds'], true)) {
                $data[$key] = $raw !== '' ? absint($raw) : (int) self::get_default($key);
            } elseif (in_array($key, ['discount_value', 'priority'], true)) {
                $data[$key] = $raw !== '' ? floatval($raw) : ($key === 'priority' ? 10 : 0);
            } elseif (in_array($key, ['hide_if_in_cart', 'preselect_items', 'countdown_enabled', 'show_quantity_picker', 'discount_trigger_item', 'require_upsell_item', 'pp_timer_enabled'], true)) {
                // Flags that default ON when the meta was never saved:
                //  - preselect_items predates v1.5; legacy FBT offers must default
                //    to checked to match the template and admin intent, or their
                //    bundles render all-unchecked after upgrade.
                //  - discount_trigger_item preserves pre-existing behavior (the
                //    trigger row was always discounted).
                //  - require_upsell_item closes a discount leak: without it a
                //    shopper unchecks every upsell and still gets the bundle
                //    discount on the trigger alone. Defaulting it ON applies the
                //    fix to existing offers, which is the point.
                // Every other flag correctly defaults off when absent.
                $defaults_on = ['preselect_items', 'discount_trigger_item', 'require_upsell_item'];
                if (in_array($key, $defaults_on, true) && !metadata_exists('post', $post->ID, '_fcu_' . $key)) {
                    $data[$key] = true;
                } else {
                    $data[$key] = $raw === '1';
                }
            } elseif (in_array($key, ['offer_type', 'trigger_mode', 'discount_type', 'fixed_discount_mode', 'apply_discount', 'volume_mode', 'placement', 'product_position', 'pp_expire_action'], true)) {
                // Enum-like keys must never be empty
                $data[$key] = $raw ?: self::get_default($key);
            } else {
                // Text keys: an intentionally-blank saved value round-trips as
                // blank; the default only applies when the meta was never saved.
                if ($raw === '' && !metadata_exists('post', $post->ID, '_fcu_' . $key)) {
                    $data[$key] = self::default_copy($key, $data['offer_type']);
                } else {
                    $data[$key] = $raw;
                }
            }
        }

        // Read-only: '' | 'upgrade_removed' | 'checkout_removed', set by
        // migrate_retired() on an offer whose type or placement was removed.
        $notice         = (string) get_post_meta($post->ID, '_fcu_notice', true);
        $data['notice'] = in_array($notice, ['upgrade_removed', 'checkout_removed'], true) ? $notice : '';

        return $data;
    }

    /**
     * Bring the stored data up to UPFLUENT_UPS_DB_VERSION: create or update the
     * analytics table and run the one-time offer migrations. Runs on activation
     * and, when the stored version (option `fcu_db_version`) differs (an update
     * by replacing the files, a site of a network the plugin was activated on),
     * on an administrator's next admin request for that site.
     */
    public static function maybe_upgrade() {
        // admin_init also fires for admin-ajax.php, which shoppers' browsers call
        // on every offer page: no option lookup there.
        if (wp_doing_ajax() || get_option('fcu_db_version') === UPFLUENT_UPS_DB_VERSION) {
            return;
        }
        if (doing_action('admin_init') && !current_user_can('manage_options')) {
            return;
        }
        Analytics::create_table();
        self::migrate_retired();
        update_option('fcu_db_version', UPFLUENT_UPS_DB_VERSION, false);
    }

    /**
     * One-time data migration for the offer type and the placement removed in
     * 1.12.0. An offer stored with the 'upgrade' type becomes a draft; an offer
     * stored with the 'checkout' placement moves to 'custom' (shortcode only).
     * Each gets a `_fcu_notice` the editor shows. Nothing is deleted: the
     * stored type, the order bump ID and the FluentCart order bump all stay.
     */
    public static function migrate_retired() {
        $retired = [
            'checkout_removed' => ['_fcu_placement', 'checkout'],
            'upgrade_removed'  => ['_fcu_offer_type', 'upgrade'],
        ];
        foreach ($retired as $notice => $meta) {
            $ids = get_posts([
                'post_type'      => self::POST_TYPE,
                'post_status'    => 'any',
                'posts_per_page' => -1,
                'fields'         => 'ids',
                'meta_key'       => $meta[0], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time upgrade, the plugin's own offers only.
                'meta_value'     => $meta[1], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one-time upgrade, the plugin's own offers only.
            ]);
            foreach ($ids as $id) {
                if ($notice === 'checkout_removed') {
                    update_post_meta($id, '_fcu_placement', 'custom');
                } else {
                    wp_update_post(['ID' => $id, 'post_status' => 'draft']);
                }
                update_post_meta($id, '_fcu_notice', $notice);
            }
        }
        self::flush_cache();
    }

    /**
     * Save meta fields for an offer.
     *
     * @param int   $post_id
     * @param array $data Unslashed values.
     */
    private static function update_meta($post_id, $data) {
        $sanitizers = [
            'offer_type'           => function ($v) { return in_array($v, self::OFFER_TYPES, true) ? $v : self::get_default('offer_type'); },
            'trigger_mode'         => 'sanitize_text_field',
            'trigger_products'     => [self::class, 'sanitize_id_array'],
            'trigger_collections'  => [self::class, 'sanitize_id_array'],
            'offer_products'       => [self::class, 'sanitize_product_array'],
            'discount_type'        => 'sanitize_text_field',
            'discount_value'       => function ($v) { return max(0, floatval($v)); },
            'fixed_discount_mode'  => function ($v) { return $v === 'set' ? 'set' : 'bundle'; },
            'discount_label'       => 'sanitize_text_field',
            'discount_name'        => 'sanitize_text_field',
            'limit_discount_qty'   => 'absint',
            'apply_discount'       => function ($v) { return $v === 'trigger_in_cart' ? 'trigger_in_cart' : 'always'; },
            'volume_mode'          => function ($v) { return $v === 'buy_x_get_y' ? 'buy_x_get_y' : 'quantity_breaks'; },
            'volume_tiers'         => [self::class, 'sanitize_tiers'],
            'volume_buy_qty'       => 'absint',
            'volume_get_qty'       => 'absint',
            'title'                => 'sanitize_text_field',
            'badge_text'           => 'sanitize_text_field',
            'button_text'          => 'sanitize_text_field',
            'countdown_enabled'    => 'absint',
            'countdown_minutes'    => 'absint',
            'countdown_cooloff_days' => function ($v) { return min(365, absint($v)); },
            'show_quantity_picker' => 'absint',
            'hide_if_in_cart'      => 'absint',
            'preselect_items'      => 'absint',
            'discount_trigger_item'=> 'absint',
            'require_upsell_item'  => 'absint',
            'pp_headline'          => 'sanitize_text_field',
            'pp_subheadline'       => 'sanitize_text_field',
            'pp_description'       => function ($v) { return wp_kses_post((string) $v); },
            'pp_bullets'           => [self::class, 'sanitize_bullets'],
            'pp_accept_text'       => 'sanitize_text_field',
            'pp_decline_text'      => 'sanitize_text_field',
            'pp_timer_enabled'     => 'absint',
            'pp_timer_seconds'     => [self::class, 'sanitize_timer_seconds'],
            'pp_expire_action'     => function ($v) { return $v === 'stay' ? 'stay' : 'hide'; },
            'placement'            => function ($v) { return in_array($v, self::PLACEMENTS, true) ? $v : self::get_default('placement'); },
            'product_position'     => function ($v) { return $v === 'after_buy' ? 'after_buy' : 'after_content'; },
            'priority'             => 'intval',
            'design'               => [self::class, 'sanitize_design'],
        ];

        foreach ($sanitizers as $key => $sanitizer) {
            if (array_key_exists($key, $data)) {
                $value = is_callable($sanitizer) ? call_user_func($sanitizer, $data[$key]) : $data[$key];
                // update_post_meta() strips one level of slashes: add it here,
                // so a backslash or a quote in the value is stored as typed.
                update_post_meta($post_id, '_fcu_' . $key, wp_slash($value));
            }
        }
    }

    /**
     * Effective discount percentage for ONE line of a bundle (FBT) claim.
     *
     * Two merchant controls, both pure decisions here and enforced server-side
     * at claim time:
     *
     *  - `require_upsell_item` — the bundle discount is contingent on at least
     *    one non-trigger item riding along. Without it a shopper unchecks every
     *    upsell, claims the trigger alone, and still gets the "bundle" price.
     *  - `discount_trigger_item` — when off, the trigger product is charged full
     *    price and only the added upsell items are discounted.
     *
     * Pure — unit-tested.
     *
     * @param array $offer           Formatted offer array.
     * @param float $base_pct        The offer's discount percentage for this claim.
     * @param bool  $is_trigger_item Is this line the trigger product?
     * @param bool  $has_upsell_item Does the claim include >= 1 non-trigger item?
     * @return float Percentage 0-100.
     */
    public static function bundle_item_discount_pct($offer, $base_pct, $is_trigger_item, $has_upsell_item) {
        $pct = min(100.0, max(0.0, (float) $base_pct));
        if ($pct <= 0) {
            return 0.0;
        }

        // Whole-bundle contingency — kills the discount on every line, trigger
        // included, when nothing was actually bought together.
        if (!empty($offer['require_upsell_item']) && !$has_upsell_item) {
            return 0.0;
        }

        // The trigger row can be excluded from the discount on its own.
        if ($is_trigger_item && empty($offer['discount_trigger_item'])) {
            return 0.0;
        }

        return $pct;
    }

    /**
     * The percentage a fixed bundle discount comes to: the amount as a share
     * of one unit of every bundle row (Frontend::bundle_value()), the
     * same on every discounted unit. How many units of a line get it is
     * fixed_discount_units(). frontend.js and the admin preview use the same
     * arithmetic.
     *
     * Pure — unit-tested.
     *
     * @param array $offer      Formatted offer ('discount_value' in cents).
     * @param int   $unit_value Frontend::bundle_value(), in cents.
     * @return float 0-100.
     */
    public static function fixed_discount_pct($offer, $unit_value) {
        $amount = max(0.0, (float) ($offer['discount_value'] ?? 0));
        if ($amount <= 0 || $unit_value <= 0) {
            return 0.0;
        }
        return min(100.0, $amount / $unit_value * 100);
    }

    /**
     * How many units of each claimed line get a fixed bundle discount.
     * 'bundle' (default): one, so the amount is given once whatever the
     * quantities, and claiming the rows one at a time adds up to the same
     * amount. 'set': the number of complete sets, the smallest claimed
     * quantity, but only when the claim holds every row of the bundle; a
     * claim of some rows is one set at most.
     *
     * Pure — unit-tested.
     *
     * @param array $offer       Formatted offer.
     * @param int[] $bundle_ids  Product IDs of the bundle rows.
     * @param array $claimed_qty Product ID => claimed quantity.
     * @return int At least 1.
     */
    public static function fixed_discount_units($offer, $bundle_ids, $claimed_qty) {
        if (($offer['fixed_discount_mode'] ?? 'bundle') !== 'set' || !$bundle_ids || !$claimed_qty) {
            return 1;
        }
        foreach ($bundle_ids as $pid) {
            if (!isset($claimed_qty[(int) $pid])) {
                return 1;
            }
        }
        return max(1, (int) min($claimed_qty));
    }

    /** @var int|null Per-request memo of price_round_to(). */
    private static $round_to = null;

    /**
     * What a discounted unit price is rounded to: 100 for a currency with no
     * minor unit, otherwise 1. FluentCart 2.3.3 stores every currency ×100
     * (a ¥7,400 price is 740000), so a zero-decimal price must stay a multiple
     * of 100; it rounds its own percentage maths the same way
     * (Money::roundIfZeroDecimal()). Exported to JS as currency.round_to.
     *
     * @return int 1 or 100.
     */
    public static function price_round_to() {
        if (self::$round_to !== null) {
            return self::$round_to;
        }
        $unit = 1;
        try {
            if (method_exists('FluentCart\App\Services\Money', 'getDecimals')
                && method_exists('FluentCart\App\Helpers\Helper', 'shopConfig')) {
                $currency = (string) \FluentCart\App\Helpers\Helper::shopConfig('currency');
                if ($currency !== '' && \FluentCart\App\Services\Money::getDecimals($currency) === 0) {
                    $unit = 100;
                }
            }
        } catch (\Throwable $e) {
            $unit = 1;
        }
        return self::$round_to = $unit;
    }

    /**
     * The unit price the cart charges at a discount percentage: the variation
     * price discounted and rounded per unit (CartHandler::add_item_to_cart()
     * adds a clone at this price), to a whole currency unit where the currency
     * has no minor unit (price_round_to()). Every displayed price and total is
     * built from it, so the widget always shows what the cart will charge.
     *
     * Unit-tested.
     *
     * @param int   $price Unit price in cents.
     * @param float $pct   Discount percentage (clamped to 0-100).
     * @return int Cents.
     */
    public static function discounted_unit_price($price, $pct) {
        $price = (int) $price;
        $pct   = min(100.0, max(0.0, (float) $pct));
        if ($pct <= 0 || $price <= 0) {
            return $price;
        }
        $unit = self::price_round_to();
        return max(0, (int) (round($price * (1 - $pct / 100) / $unit) * $unit));
    }

    /**
     * Normalize the post-purchase benefit bullets: plain strings, trimmed,
     * blanks dropped, capped at 6 (past that the offer stops being scannable).
     *
     * Pure — unit-tested.
     *
     * @param mixed $value Array of strings, or a newline-separated string.
     * @return string[]
     */
    public static function sanitize_bullets($value) {
        if (is_string($value)) {
            $value = preg_split('/\r\n|\r|\n/', $value);
        }
        if (!is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $line) {
            if (is_array($line)) {
                continue;
            }
            $line = trim(wp_strip_all_tags((string) $line));
            if ($line !== '') {
                $out[] = $line;
            }
            if (count($out) >= 6) {
                break;
            }
        }
        return $out;
    }

    /**
     * Clamp the post-purchase countdown to something a shopper can actually
     * act on: at least 30s, at most an hour. 0 keeps it off.
     *
     * Pure — unit-tested.
     *
     * @param mixed $value
     * @return int Seconds.
     */
    public static function sanitize_timer_seconds($value) {
        $seconds = (int) $value;
        if ($seconds <= 0) {
            return 0;
        }
        return max(30, min(3600, $seconds));
    }

    /**
     * Clamp a discount value to its valid range for the given type.
     *
     * Pure — unit-testable.
     *
     * @param string $type  'none' | 'percentage' | 'fixed'
     * @param mixed  $value
     * @return float Percentage: 0-100. Fixed: >= 0 (cents). None: 0.
     */
    public static function sanitize_discount($type, $value) {
        $value = max(0.0, (float) $value);
        if ($type === 'percentage') {
            return min(100.0, $value);
        }
        if ($type === 'fixed') {
            return $value;
        }
        return 0.0;
    }

    /**
     * Sanitize an array of integer IDs.
     *
     * @param mixed $input
     * @return array
     */
    public static function sanitize_id_array($input) {
        if (is_string($input)) {
            $input = json_decode($input, true);
        }
        if (!is_array($input)) {
            return [];
        }
        return array_values(array_filter(array_map('absint', $input)));
    }

    /**
     * Sanitize the offer_products array. Each entry has product_id and variation_id.
     *
     * @param mixed $input
     * @return array
     */
    public static function sanitize_product_array($input) {
        if (is_string($input)) {
            $input = json_decode($input, true);
        }
        if (!is_array($input)) {
            return [];
        }
        $clean = [];
        foreach ($input as $item) {
            if (is_array($item) && !empty($item['product_id'])) {
                $image = isset($item['image']) && is_string($item['image']) ? trim($item['image']) : '';
                $clean[] = [
                    'product_id'   => absint($item['product_id']),
                    'variation_id' => absint($item['variation_id'] ?? 0),
                    'label'        => sanitize_text_field($item['label'] ?? ''),
                    // Snapshots for the admin live preview (frontend always re-reads live data)
                    'price'        => absint($item['price'] ?? 0),
                    'image'        => preg_match('#^https?://#i', $image) ? esc_url_raw($image) : '',
                ];
            } elseif (is_numeric($item)) {
                $clean[] = [
                    'product_id'   => absint($item),
                    'variation_id' => 0,
                    'label'        => '',
                    'price'        => 0,
                    'image'        => '',
                ];
            }
        }
        return $clean;
    }

    /**
     * The default shopper-facing text of a copy field, translated. The editor
     * saves a field left blank as '' and the storefront shows this instead, so
     * the text follows the site language. Text stored by earlier versions
     * (English defaults included) is shown as stored.
     *
     * How each field falls back on the storefront:
     *  - title, button_text: blank shows this default (by offer type).
     *  - pp_headline: blank shows the offer title; this default is for an
     *    offer whose headline was never saved (format_offer() fills it in).
     *  - pp_accept_text: blank shows the button text; this default is for an
     *    offer whose accept text was never saved.
     *  - pp_subheadline, pp_decline_text: blank hides the line, as in 1.x;
     *    this default is for an offer whose field was never saved, and an
     *    example for the editor.
     *  - Any other field (badge_text, discount_label, …): no default, ''.
     *
     * @param string $field      Offer field, e.g. 'title'.
     * @param string $offer_type One of OFFER_TYPES; anything else reads as
     *                           frequently bought together.
     * @return string Plain text (escape at output). '{total}' is a merge tag.
     */
    public static function default_copy(string $field, string $offer_type = ''): string {
        switch ($field) {
            case 'title':
                if ($offer_type === 'cross_sell') {
                    return __('You may also like', 'upsell-cross-sell-for-fluentcart');
                }
                if ($offer_type === 'product_add_on') {
                    return __('Goes well with', 'upsell-cross-sell-for-fluentcart');
                }
                if ($offer_type === 'volume_discount') {
                    return __('Bundle & save', 'upsell-cross-sell-for-fluentcart');
                }
                return __('Frequently bought together', 'upsell-cross-sell-for-fluentcart');
            case 'button_text':
                return $offer_type === 'volume_discount'
                    /* translators: {total} is replaced by the price; keep it as it is. */
                    ? __('Add to cart • {total}', 'upsell-cross-sell-for-fluentcart')
                    /* translators: {total} is replaced by the price; keep it as it is. */
                    : __('Claim Offer • {total}', 'upsell-cross-sell-for-fluentcart');
            case 'pp_headline':
                return __('Wait — add this to your order', 'upsell-cross-sell-for-fluentcart');
            case 'pp_subheadline':
                return __('One click and you are straight through to checkout.', 'upsell-cross-sell-for-fluentcart');
            case 'pp_accept_text':
                /* translators: {total} is replaced by the price; keep it as it is. */
                return __('Continue to checkout • {total}', 'upsell-cross-sell-for-fluentcart');
            case 'pp_decline_text':
                return __("No thanks, I'll pass", 'upsell-cross-sell-for-fluentcart');
        }
        return '';
    }

    /**
     * Default values for meta keys (copy fields: default_copy()).
     *
     * @param string $key
     * @return mixed
     */
    private static function get_default($key) {
        $defaults = [
            'offer_type'          => 'frequently_bought_together',
            'trigger_mode'        => 'all_products',
            'discount_type'       => 'none',
            'fixed_discount_mode' => 'bundle',
            'discount_label'      => '',
            'apply_discount'      => 'always',
            'limit_discount_qty'  => 0,
            'volume_mode'         => 'quantity_breaks',
            'volume_buy_qty'      => 2,
            'volume_get_qty'      => 1,
            'countdown_minutes'   => 120,
            'countdown_cooloff_days' => 7,
            'placement'           => 'product_page',
            'product_position'    => 'after_content',
            'priority'            => 10,
            'pp_timer_seconds'    => 300,
            'pp_expire_action'    => 'hide',
        ];
        return $defaults[$key] ?? '';
    }

    /**
     * Sanitize volume-discount tiers. Each: {qty ≥1, discount 0-100 (%),
     * label, popular}. Capped at 6 tiers; invalid entries dropped.
     *
     * @param mixed $input Array or JSON string from the admin.
     * @return array
     */
    public static function sanitize_tiers($input) {
        if (is_string($input)) {
            $input = json_decode($input, true);
        }
        if (!is_array($input)) {
            return [];
        }
        $clean = [];
        $seen_qty = [];
        foreach ($input as $tier) {
            if (!is_array($tier)) {
                continue;
            }
            $qty = absint($tier['qty'] ?? 0);
            // Drop qty < 1 and duplicate quantities: the storefront/charge keep
            // only the first tier for a given qty (volume_discount_pct uses a
            // strict highest-qty-wins), so a second same-qty tier would show in
            // the admin preview but never apply.
            if ($qty < 1 || isset($seen_qty[$qty])) {
                continue;
            }
            $seen_qty[$qty] = true;
            $clean[] = [
                'qty'      => $qty,
                'discount' => min(100.0, max(0.0, (float) ($tier['discount'] ?? 0))),
                'label'    => sanitize_text_field($tier['label'] ?? ''),
                'popular'  => !empty($tier['popular']),
            ];
            if (count($clean) >= 6) {
                break;
            }
        }
        return $clean;
    }

    /**
     * Resolve the volume-discount percentage for a quantity of the product.
     *
     * Pure — unit-tested. Modes:
     * - quantity_breaks: the matching tier with the highest qty wins
     *   (e.g. tiers 2→10%, 3→20%: qty 5 gets 20%).
     * - buy_x_get_y: each complete (X+Y) bundle makes Y units free; the
     *   discount is expressed as a percentage over the whole quantity
     *   (e.g. buy 2 get 1, qty 3 → 33.33%).
     *
     * @param array $offer Formatted offer.
     * @param int   $qty   Requested quantity.
     * @return float 0-100.
     */
    public static function volume_discount_pct($offer, $qty) {
        $qty = max(1, (int) $qty);

        if (($offer['volume_mode'] ?? 'quantity_breaks') === 'buy_x_get_y') {
            $buy = max(1, (int) ($offer['volume_buy_qty'] ?? 0));
            $get = max(0, (int) ($offer['volume_get_qty'] ?? 0));
            if ($get < 1) {
                return 0.0;
            }
            $bundle_size = $buy + $get;
            $free_units  = (int) floor($qty / $bundle_size) * $get;
            if ($free_units < 1) {
                return 0.0;
            }
            return round(($free_units / $qty) * 100, 4);
        }

        $best_qty = 0;
        $best_pct = 0.0;
        foreach ((array) ($offer['volume_tiers'] ?? []) as $tier) {
            if (!is_array($tier)) {
                continue;
            }
            $tier_qty = (int) ($tier['qty'] ?? 0);
            if ($tier_qty >= 1 && $qty >= $tier_qty && $tier_qty > $best_qty) {
                $best_qty = $tier_qty;
                $best_pct = min(100.0, max(0.0, (float) ($tier['discount'] ?? 0)));
            }
        }
        return $best_pct;
    }

    /**
     * Every design skin, in picker order. `minimal` is the base and the
     * default; `theme` ("Adopt theme") sets no colours and wears FluentCart's
     * own tokens. Card, Bold, Contrast and Compact were retired in 1.11.0;
     * offers saved with them render as Minimal with their own stored colours.
     */
    const TEMPLATES = ['minimal', 'glass', 'theme'];

    /**
     * Elements whose margin and padding the merchant can set. Each has a
     * `{el}_margin` and `{el}_padding` design key holding [top, right,
     * bottom, left]; a blank side keeps the stylesheet's own value.
     */
    const SPACING_ELEMENTS = ['wrap', 'head', 'badge', 'timer', 'rows', 'btn'];

    /**
     * Widget layouts. A layout rearranges the DOM; a skin only recolours it,
     * so the two are independent — any skin can be worn with any layout.
     * Only the FBT widget implements `amazon`; every other type ignores it.
     */
    const LAYOUTS = ['stacked', 'amazon'];

    /**
     * @return array slug => [label, hint]
     */
    public static function get_layout_choices() {
        return [
            'stacked' => [__('Stacked', 'upsell-cross-sell-for-fluentcart'), __('One product per row, the classic bundle list.', 'upsell-cross-sell-for-fluentcart')],
            'amazon'  => [__('Amazon style', 'upsell-cross-sell-for-fluentcart'), __('Covers in a row joined by +, a single "Buy all N" price bar, and the checklist behind a chevron. Needs product images and works best with two to four products.', 'upsell-cross-sell-for-fluentcart')],
        ];
    }

    /**
     * Human labels + one-line intent for the skin picker.
     *
     * @return array slug => [label, hint]
     */
    public static function get_template_choices() {
        return [
            'minimal' => [__('Minimal', 'upsell-cross-sell-for-fluentcart'), __('Hairline border, nothing competing with the products.', 'upsell-cross-sell-for-fluentcart')],
            'glass'   => [__('Glass', 'upsell-cross-sell-for-fluentcart'), __('Translucent, blurred panel. Needs a photo or colour behind it; on plain white it reads as a grey box.', 'upsell-cross-sell-for-fluentcart')],
            'theme'   => [__('Adopt theme', 'upsell-cross-sell-for-fluentcart'), __('Sets no colours of its own: inherits your theme and FluentCart. Colour and type settings are not used; size and spacing are.', 'upsell-cross-sell-for-fluentcart')],
        ];
    }

    /**
     * The design values a skin changes. Only the keys it actually sets —
     * everything else falls through to get_design_defaults().
     *
     * `theme` is deliberately empty: it renders with NO `--fcu-*` variables at
     * all (see Frontend::design_style_attr()), so the CSS falls back to
     * FluentCart's `--fct-*` tokens and the theme's own font.
     *
     * Pure — unit-tested.
     *
     * @param string $template
     * @return array
     */
    public static function template_presets($template) {
        // Minimal starts from FluentCart's own default tokens (product-card.css
        // and single-product.css, 2.3.3) so it matches the store out of the box.
        $presets = [
            'minimal' => [
                'bg_color' => '#ffffff', 'corner_radius' => 8, 'border_size' => 1, 'border_color' => '#d6dae1',
                'title_size' => 16, 'title_color' => '#2f3448',
                'product_title_size' => 14, 'product_title_color' => '#2f3448',
                'variant_color' => '#565865', 'price_color' => '#565865', 'sale_price_color' => '#d92d20',
                'button_color' => '#253241', 'button_text_color' => '#ffffff', 'button_radius' => 8,
                'badge_bg' => '#253241', 'badge_radius' => 4,
                'label_bg' => '#eaecf0', 'label_text_color' => '#2f3448', 'label_radius' => 4,
                'checkbox_color' => '#253241', 'checkbox_border_color' => '#253241',
            ],
            'glass' => [
                // The panel's translucency is applied in CSS via color-mix() so
                // this stays a real hex the merchant can change.
                'bg_color' => '#ffffff', 'corner_radius' => 18, 'border_size' => 1, 'border_color' => '#ffffff',
                'title_size' => 17, 'title_color' => '#10171c',
                'product_title_color' => '#10171c',
                'variant_color' => '#3f4c56', 'price_color' => '#26333d', 'sale_price_color' => '#b3261e',
                'button_color' => '#10171c', 'button_text_color' => '#ffffff', 'button_radius' => 12,
                'badge_bg' => '#10171c', 'badge_radius' => 200,
                'label_bg' => '#ffffff', 'label_text_color' => '#10171c', 'label_radius' => 200,
                'checkbox_color' => '#10171c', 'checkbox_border_color' => '#10171c',
            ],
            'theme' => [],
        ];

        return $presets[$template] ?? [];
    }

    /**
     * Widget design defaults — mirrors the reference app's Design tab.
     *
     * @return array
     */
    public static function get_design_defaults() {
        return [
            'template'             => 'minimal',
            'layout'               => 'stacked',  // 'stacked' | 'amazon' (FBT only)
            'az_start_open'        => 'closed',   // amazon layout: is the checklist open on load?
            'bg_type'              => 'single',   // 'single' | 'gradient'
            'bg_color'             => '#ffffff',
            'bg_gradient_start'    => '#ffffff',
            'bg_gradient_end'      => '#f3f4f8',
            'corner_radius'        => 8,
            'border_size'          => 1,
            'border_color'         => '#d6dae1',
            'width_mode'           => 'full',     // 'full' (100% of its container) | 'fixed'
            'width'                => 600,        // px, when width_mode = fixed
            'align'                => 'center',   // fixed width: 'left' | 'center' | 'right'
            'wrap_margin'          => ['', '', '', ''],
            'wrap_padding'         => ['', '', '', ''],
            'head_margin'          => ['', '', '', ''],
            'head_padding'         => ['', '', '', ''],
            'badge_margin'         => ['', '', '', ''],
            'badge_padding'        => ['', '', '', ''],
            'timer_margin'         => ['', '', '', ''],
            'timer_padding'        => ['', '', '', ''],
            'rows_margin'          => ['', '', '', ''],
            'rows_padding'         => ['', '', '', ''],
            'btn_margin'           => ['', '', '', ''],
            'btn_padding'          => ['', '', '', ''],
            'font'                 => 'theme',
            'title_size'           => 16,
            'title_color'          => '#2f3448',
            'product_title_size'   => 14,
            'product_title_color'  => '#2f3448',
            'variant_size'         => 14,
            'variant_color'        => '#565865',
            'price_size'           => 14,
            'price_color'          => '#565865',
            'sale_price_size'      => 14,
            'sale_price_color'     => '#d92d20',
            'button_color'         => '#253241',
            'button_text_size'     => 14,
            'button_text_color'    => '#ffffff',
            'button_radius'        => 8,
            'badge_bg'             => '#253241',
            'badge_text_size'      => 12,
            'badge_text_color'     => '#ffffff',
            'badge_border_size'    => 0,
            'badge_radius'         => 4,
            'badge_border_color'   => '#c5c8d1',
            'label_bg'             => '#eaecf0',
            'label_text_size'      => 12,
            'label_text_color'     => '#2f3448',
            'label_border_size'    => 0,
            'label_radius'         => 4,
            'label_border_color'   => '#c5c8d1',
            'check_icon_color'     => '#fafafa',
            'checkbox_color'       => '#253241',
            'checkbox_border_color'=> '#253241',
        ];
    }

    /**
     * Sanitize a design config against the known schema (whitelist).
     * Unknown keys are dropped; colors/sizes/enums validated.
     *
     * @param mixed $input Array or JSON string from the admin.
     * @return array Only the valid, known keys (merge with defaults on read).
     */
    public static function sanitize_design($input) {
        if (is_string($input)) {
            $input = json_decode($input, true);
        }
        if (!is_array($input)) {
            return [];
        }

        $defaults = self::get_default_types();
        $clean = [];
        foreach ($defaults as $key => $type) {
            if (!array_key_exists($key, $input)) {
                continue;
            }
            $value = $input[$key];
            if ($type === 'color') {
                $color = is_string($value) ? strtolower(trim($value)) : '';
                if (preg_match('/^#([0-9a-f]{3})$/', $color, $m)) {
                    // Expand shorthand #abc → #aabbcc: valid CSS, but <input
                    // type="color"> only accepts 6-digit, so the admin swatch
                    // would otherwise render black next to the real value.
                    $clean[$key] = '#' . $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2];
                } elseif (preg_match('/^#[0-9a-f]{6}$/', $color)) {
                    $clean[$key] = $color;
                }
            } elseif ($type === 'size') {
                $clean[$key] = min(200, max(0, absint($value)));
            } elseif ($type === 'width') {
                // Blank or 0 is no width: the default (600) applies, as in the preview.
                if (absint($value) > 0) {
                    $clean[$key] = min(2000, max(200, absint($value)));
                }
            } elseif ($type === 'box') {
                $clean[$key] = self::sanitize_box($value);
            } elseif (is_array($type)) { // enum
                if (in_array($value, $type, true)) {
                    $clean[$key] = $value;
                }
            }
        }
        return $clean;
    }

    /**
     * One margin or padding value: [top, right, bottom, left], each a px
     * number 0-200 or '' (blank keeps the stylesheet's value).
     *
     * Pure — unit-tested.
     *
     * @param mixed $value
     * @return array
     */
    public static function sanitize_box($value) {
        $value = is_array($value) ? array_values($value) : [];
        $box = [];
        for ($i = 0; $i < 4; $i++) {
            $side = $value[$i] ?? '';
            $box[] = ((is_int($side) && $side >= 0) || (is_string($side) && ctype_digit(trim($side))))
                ? min(200, (int) $side)
                : '';
        }
        return $box;
    }

    /**
     * Field types for the design schema (drives sanitize_design).
     *
     * @return array key => 'color' | 'size' | 'width' | 'box' | [enum values]
     */
    private static function get_default_types() {
        $types = [];
        foreach (self::get_design_defaults() as $key => $default) {
            if ($key === 'template') {
                $types[$key] = self::TEMPLATES;
            } elseif ($key === 'layout') {
                $types[$key] = self::LAYOUTS;
            } elseif ($key === 'az_start_open') {
                $types[$key] = ['closed', 'open'];
            } elseif ($key === 'bg_type') {
                $types[$key] = ['single', 'gradient'];
            } elseif ($key === 'font') {
                $types[$key] = ['theme'];
            } elseif ($key === 'width_mode') {
                $types[$key] = ['full', 'fixed'];
            } elseif ($key === 'align') {
                $types[$key] = ['left', 'center', 'right'];
            } elseif ($key === 'width') {
                $types[$key] = 'width';
            } elseif (is_array($default)) {
                $types[$key] = 'box';
            } elseif (is_int($default)) {
                $types[$key] = 'size';
            } else {
                $types[$key] = 'color';
            }
        }
        return $types;
    }

    /**
     * Merge a stored design config over the defaults.
     *
     * @param array $stored
     * @return array
     */
    public static function design_with_defaults($stored) {
        $stored = is_array($stored) ? $stored : [];

        // Resolution order: base default < skin preset < the merchant's own
        // stored value. The admin writes a skin's values into the fields when
        // it is picked, so normally the stored value IS the preset; this layer
        // keeps offers correct when they don't carry every key (legacy rows,
        // programmatic creates, and skins gaining new keys later).
        $template = isset($stored['template']) ? $stored['template'] : 'minimal';
        if (!in_array($template, self::TEMPLATES, true)) {
            $template = 'minimal';
        }
        $stored['template'] = $template;

        // Before 1.11.0 the panel's spacing was four numbers; carry them into
        // the panel's margin and padding (top and bottom only). The Adopt theme
        // skin never applied them (its editor hid them), so its offers keep
        // the stylesheet's spacing instead of values nobody saw.
        $legacy = [
            'wrap_padding' => ['spacing_inside_top', 'spacing_inside_bottom'],
            'wrap_margin'  => ['spacing_outside_top', 'spacing_outside_bottom'],
        ];
        foreach ($legacy as $key => $sides) {
            if ($template !== 'theme' && !isset($stored[$key]) && (isset($stored[$sides[0]]) || isset($stored[$sides[1]]))) {
                $stored[$key] = self::sanitize_box([$stored[$sides[0]] ?? '', '', $stored[$sides[1]] ?? '', '']);
            }
            unset($stored[$sides[0]], $stored[$sides[1]]);
        }

        return array_merge(
            self::get_design_defaults(),
            self::template_presets($template),
            $stored
        );
    }
}
