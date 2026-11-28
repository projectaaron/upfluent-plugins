<?php
/**
 * Frontend rendering - displays upsell widgets on product pages,
 * handles shortcode output, and injects post-purchase offers.
 */

namespace UpfluentUps;

defined('ABSPATH') || exit;

class Frontend {

    /** Shortcode tags: the documented one, and the name before 2.0.0 (kept for pages that use it). */
    const SHORTCODES = ['upfluent_ups_offers', 'fluentcart_upsell'];

    /** @var bool Has the plugin booted (FluentCart loaded and new enough)? */
    private static $active = false;

    /** @var array Where each offer was printed for a product: "product:offer" => scopes (see render_scope_taken()). */
    private static $rendered_for = [];

    /** @var int[] The the_content passes now running, innermost last. */
    private static $content_passes = [];

    /** @var int Number of the_content passes started in this request. */
    private static $content_pass_count = 0;

    /** @var bool Has upfluentUpsData been attached to the script? */
    private static $localized = false;

    /** @var array Per-request memo of is_sold_individually(), keyed by product ID. */
    private static $sold_individually = [];

    /** @var array|null Store currency format for client-side rendering (get_currency_config). */
    private static $currency_config = null;

    /** @var array Per-request memo of get_product_data() results, keyed "pid:vid". */
    private static $product_data_memo = [];

    /** @var array Per-request batch of active variations, keyed by product_id. */
    private static $variation_batch = [];

    public function __construct() {
        self::$active = true;

        // Product page, below the description. FluentCart fires this from its
        // the_content filter on single product pages (TemplateActions, 2.3.3)
        // and passes the product ID.
        add_action('fluent_cart/product/after_product_content', [$this, 'render_product_page_offers'], 30);
        // Product page, below the Buy Now / Add To Cart buttons. Fired by
        // ProductRenderer::renderPurchaseButtons() with the render gate's
        // context: ['product' => Product, 'variant', 'scope'] (2.3.3).
        add_action('fluent_cart/product/single/after_actions_block', [$this, 'render_after_buy_offers'], 30);

        // Which the_content pass is running, for the render dedupe.
        add_filter('the_content', [self::class, 'content_pass_start'], 0);
        add_filter('the_content', [self::class, 'content_pass_end'], PHP_INT_MAX);

        // Post-purchase: below the thank-you receipt (payload ['order' => Order, ...]).
        add_action('fluent_cart/after_receipt', [$this, 'render_post_purchase_offers']);

        // Enqueue frontend assets conditionally
        add_action('wp_enqueue_scripts', [$this, 'maybe_enqueue_assets']);
    }

    /**
     * Register the shortcode tags. Called on init whether or not FluentCart is
     * active, so a page never prints the raw tag; shortcode() renders nothing
     * until the plugin has booted.
     */
    public static function register_shortcodes() {
        foreach (self::SHORTCODES as $tag) {
            add_shortcode($tag, [self::class, 'shortcode']);
        }
    }

    /**
     * Shortcode handler.
     *
     *   [upfluent_ups_offers]                  Universal placement: renders whichever
     *                                          offers match the product the shopper is
     *                                          currently viewing. Drop this once into a
     *                                          product-page template and every product
     *                                          gets its own offers.
     *   [upfluent_ups_offers product_id="456"] Same, but pinned to one product.
     *   [upfluent_ups_offers id="123"]         One specific offer.
     *
     * Extra attributes for the two product forms:
     *   placement="product_page|post_purchase|custom|any"  (default product_page;
     *               custom = offers set to Custom placement, shown only by shortcode)
     *   force="1"   Render even where the automatic placement already printed the
     *               offer on this page, which would otherwise suppress it here.
     *
     * [fluentcart_upsell] is the same shortcode under its name before 2.0.0.
     *
     * @param array|string $atts    Shortcode attributes.
     * @param string       $content Unused.
     * @param string       $tag     The tag used on the page.
     * @return string Rendered HTML.
     */
    public static function shortcode($atts, $content = '', $tag = '') {
        if (!self::$active) {
            return '';
        }

        $atts = shortcode_atts([
            'id'         => 0,               // Offer ID (direct)
            'product_id' => 0,               // Pin to a product (default: current product)
            'placement'  => 'product_page',  // Placement to render, or 'any'
            'force'      => 0,               // Bypass the render dedupe
        ], $atts, in_array($tag, self::SHORTCODES, true) ? $tag : self::SHORTCODES[0]);

        $offer_id = absint($atts['id']);

        if ($offer_id) {
            $offer = Offer::get($offer_id);
            if (!$offer || $offer['status'] !== 'publish') {
                return '';
            }
            // Resolve page context so bundle and volume offers know their
            // trigger product even when placed via shortcode.
            $context_product_id = (int) (self::get_current_product_id() ?: 0);
            ob_start();
            self::render_offer_widget($offer, 'shortcode', $context_product_id);
            return ob_get_clean();
        }

        // No explicit product: resolve whatever product is being viewed, so a
        // single shortcode in the product template serves the whole catalog.
        $product_id = absint($atts['product_id']);
        if (!$product_id) {
            $product_id = (int) (self::get_current_product_id() ?: 0);
        }
        if (!$product_id) {
            return '';
        }

        $placement = sanitize_key($atts['placement']);
        if ($placement === '') {
            $placement = 'product_page';
        }

        $force = filter_var($atts['force'], FILTER_VALIDATE_BOOLEAN);

        return self::render_product_offers($product_id, $placement, 'shortcode', $force);
    }

    /**
     * Register the assets on every front-end page (cheap), and enqueue them in
     * <head> on a single product page that will render a product-page widget,
     * so the CSS isn't printed late in the footer (unstyled flash, layout
     * shift). Everywhere else render_offer_widget() enqueues on demand. No
     * FluentCart call is made here: the lookup rides the cached published
     * offers and in-memory matching.
     */
    public function maybe_enqueue_assets() {
        self::register_assets();

        try {
            if (!is_singular('fluent-products')) {
                return;
            }
            $product_id = self::get_current_product_id();
            if (!$product_id) {
                return;
            }
            foreach (Offer::get_offers_for_product($product_id) as $offer) {
                if (($offer['placement'] ?? '') === 'product_page' && Offer::is_available($offer)) {
                    self::enqueue_assets();
                    break;
                }
            }
        } catch (\Throwable $e) {
            // Non-fatal: render_offer_widget() will still enqueue on demand.
        }
    }

    /**
     * Register the stylesheet and the script, once. Also called from
     * enqueue_assets(), because a block theme renders the page content before
     * wp_enqueue_scripts runs.
     */
    private static function register_assets() {
        if (!wp_style_is('upfluent-ups-frontend', 'registered')) {
            wp_register_style('upfluent-ups-frontend', UPFLUENT_UPS_URL . 'assets/css/frontend.css', [], UPFLUENT_UPS_VERSION);
        }
        if (!wp_script_is('upfluent-ups-frontend', 'registered')) {
            wp_register_script('upfluent-ups-frontend', UPFLUENT_UPS_URL . 'assets/js/frontend.js', [], UPFLUENT_UPS_VERSION, true);
        }
    }

    /**
     * Enqueue the widget assets and attach upfluentUpsData to the script. The data is
     * only built here, when a widget really is on the page, so a page without
     * offers runs none of the FluentCart calls behind it.
     */
    public static function enqueue_assets() {
        self::register_assets();
        wp_enqueue_style('upfluent-ups-frontend');
        wp_enqueue_script('upfluent-ups-frontend');

        if (!self::$localized) {
            self::$localized = true;
            wp_localize_script('upfluent-ups-frontend', 'upfluentUpsData', self::script_data());
        }
    }

    /**
     * The upfluentUpsData object for frontend.js. Everything read from FluentCart sits
     * in one try block: if a helper is renamed or removed in a later FluentCart
     * the widget loses a link or the store's number format, never the page.
     *
     * @return array
     */
    private static function script_data() {
        try {
            $currency = self::get_currency_config();
            $urls     = self::store_urls();
        } catch (\Throwable $e) {
            $currency = self::plain_currency_config();
            $urls     = ['checkout' => '', 'cart' => ''];
        }

        return [
            'ajaxUrl'     => admin_url('admin-ajax.php'),
            'nonce'       => wp_create_nonce('upfluent_ups_nonce'),
            'currency'    => $currency,
            // Post-purchase offers send the shopper here after the add.
            'checkoutUrl' => $urls['checkout'],
            'cartUrl'     => $urls['cart'],
            'loggedIn'    => is_user_logged_in(),
            'i18n'        => [
                'added'       => __('Added to your cart.', 'upsell-cross-sell-for-fluentcart'),
                'removed'     => __('Removed from your cart.', 'upsell-cross-sell-for-fluentcart'),
                'updated'     => __('Quantity updated in your cart.', 'upsell-cross-sell-for-fluentcart'),
                'partial'     => __('Some items could not be added:', 'upsell-cross-sell-for-fluentcart'),
                'failed'      => __('Could not update your cart.', 'upsell-cross-sell-for-fluentcart'),
                'unreachable' => __('Could not reach the store. Please reload the page and try again.', 'upsell-cross-sell-for-fluentcart'),
                'redirecting' => __('Added. Taking you to checkout.', 'upsell-cross-sell-for-fluentcart'),
                /* translators: %s: amount saved */
                'youSave'     => __('You save %s', 'upsell-cross-sell-for-fluentcart'),
                'checkout'    => __('Continue to checkout', 'upsell-cross-sell-for-fluentcart'),
                'inCart'      => __('In your cart', 'upsell-cross-sell-for-fluentcart'),
                'offerEnded'  => __('This offer has ended.', 'upsell-cross-sell-for-fluentcart'),
                'selectItem'  => __('Select an item', 'upsell-cross-sell-for-fluentcart'),
                'allInCart'   => __('All of these are in your cart.', 'upsell-cross-sell-for-fluentcart'),
                'viewCart'    => __('View cart', 'upsell-cross-sell-for-fluentcart'),
            ],
        ];
    }

    /**
     * The store's checkout and cart page URLs from FluentCart's settings
     * (StoreSettings::getCheckoutPage() / getCartPage(), 2.3.3; each returns
     * '' when no page is set). fluentCartUtil()->getCheckoutUrl() is a fixed
     * site_url('/checkout'), so it is only the fallback for the checkout.
     *
     * @return array ['checkout' => url|'', 'cart' => url|'']
     */
    private static function store_urls() {
        $urls = ['checkout' => '', 'cart' => ''];
        try {
            if (class_exists('FluentCart\Api\StoreSettings')) {
                $settings = new \FluentCart\Api\StoreSettings();
                if (method_exists($settings, 'getCheckoutPage')) {
                    $urls['checkout'] = (string) $settings->getCheckoutPage();
                }
                if (method_exists($settings, 'getCartPage')) {
                    $urls['cart'] = (string) $settings->getCartPage();
                }
            }
            if ($urls['checkout'] === '' && function_exists('fluentCartUtil')) {
                $util = fluentCartUtil();
                if (is_object($util) && method_exists($util, 'getCheckoutUrl')) {
                    $urls['checkout'] = (string) $util->getCheckoutUrl();
                }
            }
        } catch (\Throwable $e) {
            // Keep what was read: frontend.js shows no link for an empty URL.
        }
        return array_map('esc_url_raw', $urls);
    }

    /**
     * Number format used when FluentCart's formatter cannot be read.
     *
     * @return array
     */
    private static function plain_currency_config() {
        return ['prefix' => '', 'suffix' => '', 'thou_sep' => ',', 'dec_sep' => '.', 'decimals' => 2, 'divisor' => 100, 'round_to' => 1];
    }

    /**
     * Currency formatting config for client-side price rendering, matching
     * the PHP format_price() behavior.
     *
     * @return array
     */
    public static function get_currency_config() {
        if (self::$currency_config !== null) {
            return self::$currency_config;
        }

        // Workaround: FluentCart formats prices in PHP (Helper::toDecimal) but
        // publishes no currency config for third-party JS, and its shopConfig()
        // keys ('currency_separator', 'decimal_points') don't map one-to-one
        // onto what toDecimal() prints. So the store's format is read off
        // toDecimal()'s own output for a fixed sample: 100000000, printed as
        // 1,000,000.00, or as 1,000,000 for a zero-decimal currency (2.3.3
        // stores every currency ×100 and always divides by 100, so `divisor`
        // is 100 there; the pattern still accepts an undivided 100,000,000).
        // Can go when FluentCart exposes its currency format to JS.
        $config = self::plain_currency_config();
        try {
            if (!method_exists('FluentCart\App\Helpers\Helper', 'toDecimal')) {
                return self::$currency_config = $config;
            }
            $sample = 100000000;
            $number = html_entity_decode((string) \FluentCart\App\Helpers\Helper::toDecimal($sample, false), ENT_QUOTES, 'UTF-8');
            $full   = self::format_price($sample);

            if (preg_match('/^(1|100)(\D?)000\g{2}000(?:(\D)(0+))?$/u', $number, $m)) {
                $config['thou_sep'] = $m[2];
                $config['dec_sep']  = $m[3] ?? '';
                $config['decimals'] = isset($m[4]) ? strlen($m[4]) : 0;
                $config['divisor']  = $m[1] === '100' ? 1 : 100;
            }
            $at = strpos($full, $number);
            if ($at !== false) {
                $config['prefix'] = substr($full, 0, $at);
                $config['suffix'] = substr($full, $at + strlen($number));
            }
            $config['round_to'] = Offer::price_round_to();
        } catch (\Throwable $e) {
            $config = self::plain_currency_config();
        }

        self::$currency_config = $config;
        return $config;
    }

    /**
     * Render the "below the description" offers on a single product page.
     *
     * @param mixed $product_id The product ID FluentCart passes with the action.
     */
    public function render_product_page_offers($product_id = 0) {
        $product_id = is_numeric($product_id) && (int) $product_id > 0 ? (int) $product_id : self::get_current_product_id();
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the widget templates escape every value late; wp_kses_post() would strip the widget's inputs and buttons.
        echo self::render_product_offers($product_id, 'product_page', 'product_page', false, 'after_content');
    }

    /**
     * Render the "below the Add to Cart buttons" offers. The product comes
     * from the gate context, not the page: the buy section is also rendered by
     * FluentCart's Buy Section block and page-builder elements.
     *
     * @param mixed $context ['product' => Product model, 'variant', 'scope'].
     */
    public function render_after_buy_offers($context = []) {
        // A buy section fetched by AJAX (the quick-view modal) lands in a page
        // that has not loaded the widget's script and stylesheet.
        if (wp_doing_ajax()) {
            return;
        }
        $product    = is_array($context) ? ($context['product'] ?? null) : null;
        $product_id = is_object($product) ? (int) ($product->ID ?? 0) : 0;
        $html       = self::render_product_offers($product_id, 'product_page', 'product_page', false, 'after_buy');
        if ($html === '') {
            return;
        }
        // FluentCart prints this hook inside its two-column button grid
        // (.fct-product-buttons-wrap, single-product.css 2.3.3): span the row.
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the widget templates escape every value late; wp_kses_post() would strip the widget's inputs and buttons.
        echo '<div class="fcu-placement fcu-placement--after-buy">' . $html . '</div>';
    }

    /**
     * the_content filter, first in line: a new pass starts.
     *
     * @param string $content
     * @return string Unchanged.
     */
    public static function content_pass_start($content) {
        self::$content_passes[] = ++self::$content_pass_count;
        return $content;
    }

    /**
     * the_content filter, last in line: the pass is over.
     *
     * @param string $content
     * @return string Unchanged.
     */
    public static function content_pass_end($content) {
        array_pop(self::$content_passes);
        return $content;
    }

    /**
     * Has an offer already been printed where it would be printed now?
     *
     * A "scope" is one run of the_content (its pass number), or 0 for output
     * made outside it (a shortcode or block in the page template). An offer
     * prints once per scope. Output at template level and output inside the
     * content exclude each other, whichever came first, so a shortcode in the
     * template and the automatic placement never both show. A second
     * the_content pass prints the offer again: FluentCart fires its
     * product-content hook on every pass, and a pass run only to build an
     * excerpt or a description must not use up the widget.
     * Pure — unit-tested.
     *
     * @param int[] $seen  Scopes the offer was printed in so far.
     * @param int   $scope The scope printing now.
     * @return bool
     */
    public static function render_scope_taken($seen, $scope) {
        $seen  = array_map('intval', (array) $seen);
        $scope = (int) $scope;
        if (empty($seen)) {
            return false;
        }
        return $scope === 0 || in_array(0, $seen, true) || in_array($scope, $seen, true);
    }

    /**
     * Should an offer render for the requested placement? Pure — unit-tested.
     *
     * 'any' renders every matching offer regardless of its configured
     * placement; anything else is an exact match. An offer with no stored
     * placement is treated as 'product_page' (the default), so pre-placement
     * offers keep rendering where they always did.
     *
     * @param string $offer_placement   The offer's configured placement.
     * @param string $requested         Requested placement, or 'any'.
     * @return bool
     */
    public static function placement_matches($offer_placement, $requested) {
        $offer_placement = (string) $offer_placement !== '' ? (string) $offer_placement : 'product_page';
        return $requested === 'any' || $offer_placement === (string) $requested;
    }

    /**
     * Render every published offer whose trigger matches a product, as a
     * string. Shared by the product-page hooks and the shortcode so both
     * honor the same dedupe and placement rules.
     *
     * Dedupe: each offer prints once for a product in one place (see
     * render_scope_taken()). Pass $force to bypass that and render regardless
     * (for a shortcode that must show next to the automatic placement).
     *
     * @param int|null $product_id
     * @param string   $placement  Placement to render, or 'any'.
     * @param string   $context    Render context passed to the widget.
     * @param bool     $force      Skip the dedupe.
     * @param string   $position   Only offers with this product_position
     *                             ('after_content' | 'after_buy'); '' for all.
     * @return string Rendered HTML ('' when nothing matches).
     */
    public static function render_product_offers($product_id, $placement = 'product_page', $context = 'product_page', $force = false, $position = '') {
        $product_id = (int) $product_id;
        if ($product_id < 1) {
            return '';
        }

        // Nothing printed while <head> or an excerpt is being built reaches the
        // page, so it must not count as the offer's one render.
        if (!$force && (doing_action('wp_head') || doing_filter('get_the_excerpt'))) {
            return '';
        }
        $scope = self::$content_passes ? (int) end(self::$content_passes) : 0;

        // Record our own buffer depth so a throw unwinds only what we opened,
        // never a buffer the caller (or WordPress) already had open.
        $outer_level = ob_get_level();
        ob_start();
        try {
            foreach (Offer::get_offers_for_product($product_id) as $offer) {
                if (!self::placement_matches($offer['placement'] ?? '', $placement)) {
                    continue;
                }
                if ($position !== '' && (($offer['product_position'] ?? '') ?: 'after_content') !== $position) {
                    continue;
                }
                if (!$force) {
                    $key = $product_id . ':' . (int) $offer['id'];
                    if (self::render_scope_taken(self::$rendered_for[$key] ?? [], $scope)) {
                        continue;
                    }
                    self::$rendered_for[$key][] = $scope;
                }
                self::render_offer_widget($offer, $context, $product_id);
            }
            return (string) ob_get_clean();
        } catch (\Throwable $e) {
            // Never let a widget failure take down the product page.
            while (ob_get_level() > $outer_level) {
                ob_end_clean();
            }
            return '';
        }
    }

    /**
     * Render post-purchase offers on the thank-you/receipt page.
     *
     * @param array $data fluent_cart/after_receipt payload: 'order' (Order model), 'is_first_time', 'order_operation'.
     */
    public function render_post_purchase_offers($data) {
        try {
            $order = is_array($data) ? ($data['order'] ?? null) : null;
            if (!is_object($order)) {
                return;
            }

            // Get product IDs from the order to find matching offers
            $product_ids = $this->get_order_product_ids($order);
            if (empty($product_ids)) {
                return;
            }

            $rendered = [];
            foreach ($product_ids as $pid) {
                $offers = Offer::get_offers_for_product($pid);
                foreach ($offers as $offer) {
                    if ($offer['placement'] !== 'post_purchase') {
                        continue;
                    }
                    if (in_array($offer['id'], $rendered, true)) {
                        continue;
                    }
                    // Volume tiers sell more of the purchased product, so they
                    // need it as the trigger. Every other type lists its offer
                    // products, without the ones this order already holds.
                    $tid = $offer['offer_type'] === 'volume_discount' ? $pid : 0;
                    self::render_offer_widget($offer, 'post_purchase', $tid, $product_ids);
                    $rendered[] = $offer['id'];
                }
            }
        } catch (\Throwable $e) {
            // Never let an offer break the receipt page.
        }
    }

    /**
     * Render a single offer widget. Used by hooks, shortcodes, and templates.
     *
     * @param array  $offer               Offer data array.
     * @param string $context             'product_page' | 'post_purchase' | 'shortcode'
     * @param int    $trigger_product_id  Current product ID (for FBT trigger product).
     * @param int[]  $exclude_product_ids Products to leave out of the listed
     *                                    offer products (post-purchase: the
     *                                    ones the order already holds).
     */
    public static function render_offer_widget($offer, $context = 'product_page', $trigger_product_id = 0, $exclude_product_ids = []) {
        // A type or placement this version no longer has never renders.
        if (!Offer::is_available($offer)) {
            return;
        }

        $offer['title'] = self::effective_title($offer);

        // Volume discounts apply to the current product itself — no offer
        // products list; the widget sells quantity tiers of the trigger.
        if ($offer['offer_type'] === 'volume_discount') {
            // FluentCart sells a sold-individually product one per order
            // (CartResource::update(), 2.3.3): it has no quantity tiers.
            if (!$trigger_product_id || self::is_sold_individually($trigger_product_id)) {
                return;
            }
            $product = self::get_product_data($trigger_product_id);
            if (!$product) {
                return;
            }
            $products = [$product];
        } else {
            $products = $offer['offer_type'] === 'frequently_bought_together'
                ? self::bundle_products($offer, $trigger_product_id)
                : self::load_offer_products($offer);
            // A fixed amount is a share of the whole bundle, rows the order
            // already holds included, as the claim prices it.
            $unit_value = self::bundle_value($products, []);
            $products   = self::exclude_products($products, $exclude_product_ids);

            // The quantity field is left out for a product sold one per order.
            if (!empty($offer['show_quantity_picker'])) {
                foreach ($products as $i => $row) {
                    $products[$i]['sold_individually'] = self::is_sold_individually($row['product_id']);
                }
            }
        }
        if (empty($products)) {
            return;
        }

        self::enqueue_assets();

        $all_products    = $products;
        $trigger_product = null;
        if (!empty($products[0]['is_trigger'])) {
            $trigger_product = array_shift($products);
        }

        // The HTML never depends on the cart, so page caches can serve it to
        // everyone. A cart-gated discount renders at full price; frontend.js
        // shows it once the visitor's cart (upfluent_ups_cart_state) holds a trigger.
        $cart_gate = self::needs_cart_gate($offer, (bool) $trigger_product);
        $pricing   = self::calculate_offer_pricing(
            $all_products,
            $cart_gate ? array_merge($offer, ['discount_type' => 'none']) : $offer,
            $unit_value ?? null
        );

        $design_style = self::design_style_attr($offer);

        if ($offer['offer_type'] === 'cross_sell') {
            $template = UPFLUENT_UPS_DIR . 'templates/cross-sell-widget.php';
        } elseif ($offer['offer_type'] === 'product_add_on') {
            $template = UPFLUENT_UPS_DIR . 'templates/add-on-widget.php';
        } elseif ($offer['offer_type'] === 'volume_discount') {
            $template = UPFLUENT_UPS_DIR . 'templates/volume-widget.php';
        } elseif ($context === 'post_purchase') {
            $template = UPFLUENT_UPS_DIR . 'templates/post-purchase-widget.php';
        } else {
            $template = UPFLUENT_UPS_DIR . 'templates/offer-widget.php';
        }

        $template = apply_filters('upfluent_ups_widget_template', $template, $offer, $context);
        // The name before 2.0.0, still applied so existing theme code keeps working.
        $template = apply_filters('fcu_widget_template', $template, $offer, $context); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- legacy name of upfluent_ups_widget_template, kept for compatibility.

        // Validate template path is within allowed directories
        $real_path = realpath($template);
        if (!$real_path) {
            return;
        }
        $allowed_dirs = array_filter([
            realpath(UPFLUENT_UPS_DIR),
            realpath(get_stylesheet_directory()),
            realpath(get_template_directory()),
        ]);
        $is_safe = false;
        foreach ($allowed_dirs as $dir) {
            if ($dir && strpos($real_path, $dir) === 0) {
                $is_safe = true;
                break;
            }
        }

        if ($is_safe) {
            include $template;
        }
    }

    /**
     * Remove any entries for the given product from a loaded-products list.
     * Pure — unit-tested.
     *
     * @param array $products   Loaded product data arrays.
     * @param int   $product_id Product to exclude.
     * @return array Re-indexed.
     */
    public static function exclude_product($products, $product_id) {
        $product_id = (int) $product_id;
        return array_values(array_filter((array) $products, function ($p) use ($product_id) {
            return (int) ($p['product_id'] ?? 0) !== $product_id;
        }));
    }

    /**
     * Remove every entry for the given products from a loaded-products list.
     * Pure — unit-tested.
     *
     * @param array $products    Loaded product data arrays.
     * @param int[] $product_ids Products to exclude.
     * @return array Re-indexed.
     */
    public static function exclude_products($products, $product_ids) {
        foreach ((array) $product_ids as $product_id) {
            $products = self::exclude_product($products, $product_id);
        }
        return array_values((array) $products);
    }

    /**
     * Is the product sold one per order (FluentCart's "sold individually",
     * Product::soldIndividually() through its variation, 2.3.3)? Memoised.
     *
     * @param int $product_id
     * @return bool
     */
    public static function is_sold_individually($product_id) {
        $product_id = (int) $product_id;
        if (isset(self::$sold_individually[$product_id])) {
            return self::$sold_individually[$product_id];
        }
        $sold = false;
        try {
            foreach (self::get_active_variations($product_id) as $variation) {
                $sold = is_object($variation) && method_exists($variation, 'soldIndividually') && $variation->soldIndividually();
                break;
            }
        } catch (\Throwable $e) {
            $sold = false;
        }
        return self::$sold_individually[$product_id] = (bool) $sold;
    }

    /**
     * The rows of a bundle (FBT) widget: the product being viewed as the
     * trigger row (when the offer targets it), then the offer products without
     * it. Empty when nothing is left to add. The claim handler prices a fixed
     * discount against these same rows (bundle_value()).
     *
     * @param array $offer
     * @param int   $trigger_product_id Verified trigger product, or 0.
     * @return array Loaded product data arrays; the trigger row has 'is_trigger'.
     */
    public static function bundle_products($offer, $trigger_product_id = 0) {
        $products = self::load_offer_products($offer);
        $trigger  = $trigger_product_id ? self::get_product_data($trigger_product_id) : null;
        if (!$trigger) {
            return $products;
        }

        // Drop the trigger from the offer products so it never appears twice.
        $products = self::exclude_product($products, $trigger_product_id);
        if (empty($products)) {
            return [];
        }
        $trigger['is_trigger'] = true;
        return array_merge([$trigger], $products);
    }

    /**
     * What a fixed bundle discount is a share of: one unit of every row of
     * the bundle, a claimed product at the price of its claimed variation,
     * every other row at the price the widget shows for it (plus any claimed
     * line the widget doesn't list). Quantities never count here; they are
     * Offer::fixed_discount_units(). frontend.js mirrors it in
     * fixedDiscountPct().
     * Pure — unit-tested.
     *
     * @param array $rows    bundle_products() rows ('product_id', 'price').
     * @param array $claimed Claimed lines ('product_id', 'price' = unit cents).
     * @return int Cents.
     */
    public static function bundle_value($rows, $claimed) {
        $prices = [];
        foreach ((array) $rows as $row) {
            $prices[(int) ($row['product_id'] ?? 0)] = (int) ($row['price'] ?? 0);
        }
        foreach ((array) $claimed as $line) {
            $prices[(int) ($line['product_id'] ?? 0)] = (int) ($line['price'] ?? 0);
        }
        return (int) array_sum($prices);
    }

    /**
     * Load product details for offer items, including all variants.
     *
     * @param array $offer
     * @return array
     */
    public static function load_offer_products($offer) {
        $offer_products = $offer['offer_products'] ?? [];
        self::prime_product_caches(array_column($offer_products, 'product_id'));
        $loaded = [];
        foreach ($offer_products as $item) {
            $product_id   = $item['product_id'] ?? 0;
            $variation_id = $item['variation_id'] ?? 0;

            if (!$product_id) {
                continue;
            }

            $product_data = self::get_product_data($product_id, $variation_id);
            if ($product_data) {
                $loaded[] = $product_data;
            }
        }

        return $loaded;
    }

    /**
     * The lines of the FluentCart cart (the Cart model's `cart_data`; each
     * item's `object_id` is its variation ID), read once per request.
     * FluentCart 2.3.3 has no Cart::getItems().
     *
     * @param bool $refresh Re-read after this request changed the cart.
     * @return array[]
     */
    public static function get_cart_items($refresh = false) {
        static $items = null;
        if ($items !== null && !$refresh) {
            return $items;
        }
        $items = [];
        try {
            if (method_exists('FluentCart\App\Helpers\CartHelper', 'getCart')) {
                $cart = \FluentCart\App\Helpers\CartHelper::getCart();
                if ($cart) {
                    $items = array_values(array_filter((array) $cart->cart_data, 'is_array'));
                }
            }
        } catch (\Throwable $e) {
            // An unreadable cart reads as an empty one.
            $items = [];
        }
        return $items;
    }

    /**
     * Variation IDs currently in the cart. Also used by CartHandler's
     * trigger-presence, in-cart and sold-individually checks.
     *
     * @param bool $refresh Re-read after this request changed the cart.
     * @return int[]
     */
    public static function get_cart_variation_ids($refresh = false) {
        $ids = [];
        foreach (self::get_cart_items($refresh) as $item) {
            $object_id = (int) ($item['object_id'] ?? 0);
            if ($object_id) {
                $ids[] = $object_id;
            }
        }
        return $ids;
    }

    /**
     * The products in the cart, resolved from its variations in one query and
     * memoised per request.
     *
     * @return int[]
     */
    public static function get_cart_product_ids() {
        static $ids = null;
        if ($ids !== null) {
            return $ids;
        }
        $ids  = [];
        $vids = self::get_cart_variation_ids();
        if (empty($vids) || !class_exists('FluentCart\App\Models\ProductVariation')) {
            return $ids;
        }
        try {
            $variations = \FluentCart\App\Models\ProductVariation::query()
                ->whereIn('id', array_values(array_unique($vids)))
                ->get();
            foreach ($variations as $v) {
                $pid = (int) ($v->post_id ?? 0);
                if ($pid) {
                    $ids[] = $pid;
                }
            }
        } catch (\Throwable $e) {
            return $ids;
        }
        return $ids = array_values(array_unique($ids));
    }

    /**
     * Is a product the offer targets currently in the cart? Read by the
     * upfluent_ups_cart_state action for "Only if trigger in cart". Mirrors the cart
     * handler's trigger-presence check — test each cart product against the
     * offer's trigger config — so the DISPLAY of a trigger_in_cart discount
     * matches what the cart will actually apply.
     *
     * @param array      $offer
     * @param int[]|null $cart_product_ids Products in the cart (default: read them).
     * @return bool
     */
    public static function offer_trigger_in_cart($offer, $cart_product_ids = null) {
        $cart_product_ids = $cart_product_ids === null ? self::get_cart_product_ids() : (array) $cart_product_ids;
        foreach ($cart_product_ids as $pid) {
            $terms = ($offer['trigger_mode'] ?? '') === 'specific_collections'
                ? Offer::get_product_term_ids($pid)
                : [];
            if (Offer::offer_matches_product($offer, (int) $pid, $terms)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Does the offer's discount depend on the visitor's cart? Only for
     * apply_discount=trigger_in_cart, on the single-add types (cross-sell /
     * add-on) and on a bundle rendered without a trigger row (a
     * shortcode off a product page, or post-purchase), whose claim carries no
     * trigger. A bundle with a trigger row submits it with the claim, so its
     * gate passes at claim time; volume tiers ignore the setting.
     * Pure — unit-tested.
     *
     * @param array $offer
     * @param bool  $has_trigger_row Does the widget list the trigger product?
     * @return bool
     */
    public static function needs_cart_gate($offer, $has_trigger_row = false) {
        if (($offer['apply_discount'] ?? 'always') !== 'trigger_in_cart') {
            return false;
        }
        $type = $offer['offer_type'] ?? '';
        if (in_array($type, ['cross_sell', 'product_add_on'], true)) {
            return true;
        }
        return $type === 'frequently_bought_together' && !$has_trigger_row;
    }

    /**
     * Warm the per-request caches for a set of products so a widget render
     * costs a handful of queries instead of ~5 per product:
     *   - post objects + postmeta (incl. _thumbnail_id) in ~2 queries
     *   - the featured-image attachments those thumbnails point at
     *   - every product's active variations in ONE query, grouped by product
     *
     * @param int[] $product_ids
     */
    private static function prime_product_caches(array $product_ids) {
        $product_ids = array_values(array_unique(array_filter(array_map('intval', $product_ids))));
        if (empty($product_ids)) {
            return;
        }

        if (function_exists('_prime_post_caches')) {
            _prime_post_caches($product_ids, false, true);

            // Prime the featured-image attachments too, so resolve_product_image()'s
            // wp_get_attachment_image_url() calls are cache hits (thumbnail IDs are
            // now in the meta cache from the prime above).
            $thumb_ids = [];
            foreach ($product_ids as $pid) {
                $tid = (int) get_post_thumbnail_id($pid);
                if ($tid) {
                    $thumb_ids[] = $tid;
                }
            }
            if (!empty($thumb_ids)) {
                _prime_post_caches($thumb_ids, false, true);
            }
        }

        // Batch-load active variations for all not-yet-primed products at once.
        $missing = array_values(array_diff($product_ids, array_keys(self::$variation_batch)));
        if (empty($missing) || !class_exists('FluentCart\App\Models\ProductVariation')) {
            return;
        }
        try {
            $rows = \FluentCart\App\Models\ProductVariation::query()
                ->whereIn('post_id', $missing)
                ->where('item_status', 'active')
                ->get();
            foreach ($missing as $pid) {
                self::$variation_batch[$pid] = []; // mark primed (empty unless filled below)
            }
            foreach ($rows as $v) {
                $pid = (int) ($v->post_id ?? 0);
                if ($pid && isset(self::$variation_batch[$pid])) {
                    self::$variation_batch[$pid][] = $v;
                }
            }
        } catch (\Throwable $e) {
            // Leave un-primed; get_active_variations() falls back to a per-product query.
        }
    }

    /**
     * Active variations for a product — from the per-request batch when it was
     * primed, otherwise a single query. Returns an iterable of variation records.
     *
     * @param int $product_id
     * @return iterable
     */
    private static function get_active_variations($product_id) {
        $product_id = (int) $product_id;
        if (array_key_exists($product_id, self::$variation_batch)) {
            return self::$variation_batch[$product_id];
        }
        if (!class_exists('FluentCart\App\Models\ProductVariation')) {
            return [];
        }
        try {
            return \FluentCart\App\Models\ProductVariation::query()
                ->where('post_id', $product_id)
                ->where('item_status', 'active')
                ->get();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Get product data from FluentCart including ALL variants for dropdown.
     *
     * @param int $product_id
     * @param int $variation_id Default variation to select.
     * @return array|null
     */
    private static function get_product_data($product_id, $variation_id = 0) {
        $product_id = (int) $product_id;

        // Per-request memo: the same product (with the same default variation) is
        // often needed more than once per page — e.g. an FBT and a volume offer
        // sharing a trigger, or the same recommendation across two widgets.
        $memo_key = $product_id . ':' . (int) $variation_id;
        if (array_key_exists($memo_key, self::$product_data_memo)) {
            return self::$product_data_memo[$memo_key];
        }

        // FluentCart products are stored as wp_posts (post_type 'fluent-products')
        $post = get_post($product_id);
        if (!self::is_purchasable_post($post)) {
            return self::$product_data_memo[$memo_key] = null;
        }

        $price       = 0;
        $var_title   = '';
        $variants    = [];
        $var_image   = '';

        if (class_exists('FluentCart\App\Models\ProductVariation')) {
            try {
                $all_vars = self::get_active_variations($product_id);

                foreach ($all_vars as $v) {
                    if (($v->stock_status ?? '') === 'out-of-stock') {
                        continue;
                    }
                    if (($v->payment_type ?? 'one-time') === 'subscription') {
                        continue;
                    }
                    $variants[] = [
                        'id'    => (int) $v->id,
                        'title' => $v->variation_title ?? '',
                        'price' => (int) ($v->item_price ?? 0),
                    ];
                    // Variations can carry their own thumbnail/media
                    if ($var_image === '') {
                        $var_image = self::extract_media_url($v->thumbnail ?? null)
                            ?: self::extract_media_url($v->media ?? null);
                    }
                }

                $found = false;
                if ($variation_id) {
                    foreach ($variants as $v) {
                        if ($v['id'] === (int) $variation_id) {
                            $price     = $v['price'];
                            $var_title = $v['title'];
                            $found     = true;
                            break;
                        }
                    }
                }

                // Fall back to the first variant only when the requested one
                // wasn't found — a legitimately free (price 0) variant must not
                // be mistaken for "not found" and silently swapped out.
                if (!$found && !empty($variants)) {
                    $variation_id = $variants[0]['id'];
                    $price        = $variants[0]['price'];
                    $var_title    = $variants[0]['title'];
                }
            } catch (\Throwable $e) {
                // Variation lookup failed; continue with price = 0
            }
        }

        if (empty($variants)) {
            return self::$product_data_memo[$memo_key] = null;
        }

        $price = (int) $price;

        $image = self::resolve_product_image($product_id, $var_image);

        return self::$product_data_memo[$memo_key] = [
            'product_id'   => $product_id,
            'variation_id' => $variation_id,
            'title'        => $post->post_title ?: get_the_title($product_id),
            'var_title'    => $var_title,
            'price'        => $price,
            'image'        => $image,
            'variants'     => $variants,
        ];
    }

    /**
     * Can the shopper buy from this product post? FluentCart's own rule
     * (ProductVariation::canPurchase(), 2.3.3): the product is published or
     * private. A draft or trashed product is never offered, since the claim
     * would refuse it. Pure — unit-tested.
     *
     * @param mixed $post WP_Post or null.
     * @return bool
     */
    public static function is_purchasable_post($post) {
        return is_object($post) && in_array($post->post_status ?? '', ['publish', 'private'], true);
    }

    /**
     * Resolve a product's display image. FluentCart products don't reliably
     * use WP featured images, so this tries, in order:
     *   1. The WP featured image (when set)
     *   2. FluentCart's Product model `thumbnail` attribute
     *   3. The first variation's thumbnail/media (passed in by the caller)
     *
     * @param int    $product_id
     * @param string $var_image  URL from variation media, may be ''.
     * @return string URL or ''.
     */
    public static function resolve_product_image($product_id, $var_image = '') {
        $thumb_id = get_post_thumbnail_id($product_id);
        if ($thumb_id) {
            $url = wp_get_attachment_image_url($thumb_id, 'thumbnail');
            if ($url) {
                return $url;
            }
        }

        if (class_exists('FluentCart\App\Models\Product')) {
            try {
                $product = \FluentCart\App\Models\Product::query()
                    ->where('ID', $product_id)
                    ->first();
                if ($product) {
                    $url = self::extract_media_url($product->thumbnail ?? null);
                    if ($url) {
                        return $url;
                    }
                }
            } catch (\Throwable $e) {
                // Fall through to the variation image
            }
        }

        return (string) $var_image;
    }

    /**
     * The cover for an Amazon-style tile: the featured image at WordPress's
     * uncropped `medium` size (the rows' `thumbnail` is a hard 150×150 crop,
     * which cuts book covers), else the row's own image.
     *
     * @param array $product Loaded product data.
     * @return string URL or ''.
     */
    public static function tile_image_url($product) {
        $thumb_id = (int) get_post_thumbnail_id((int) ($product['product_id'] ?? 0));
        $url      = $thumb_id ? wp_get_attachment_image_url($thumb_id, 'medium') : '';
        return $url ?: (string) ($product['image'] ?? '');
    }

    /**
     * Extract a usable image URL from FluentCart media data, which may be a
     * plain URL string, a media object/array with common URL keys, or an
     * array of such items. Pure — unit-tested.
     *
     * @param mixed $media
     * @return string URL or ''.
     */
    public static function extract_media_url($media) {
        if (is_string($media)) {
            $trimmed = trim($media);
            // ORM may hand back media as a raw JSON string
            if ($trimmed !== '' && ($trimmed[0] === '[' || $trimmed[0] === '{')) {
                $decoded = json_decode($trimmed, true);
                return is_array($decoded) ? self::extract_media_url($decoded) : '';
            }
            return preg_match('#^https?://#i', $media) ? $media : '';
        }

        if (is_object($media)) {
            $media = (array) $media;
        }

        if (is_array($media)) {
            // Media object: look for common URL keys
            foreach (['url', 'src', 'source_url', 'image', 'thumbnail', 'full_url'] as $key) {
                if (!empty($media[$key]) && is_string($media[$key])) {
                    $url = self::extract_media_url($media[$key]);
                    if ($url) {
                        return $url;
                    }
                }
            }
            // List of media items: use the first that resolves
            foreach ($media as $item) {
                if (is_array($item) || is_object($item) || is_string($item)) {
                    $url = self::extract_media_url($item);
                    if ($url) {
                        return $url;
                    }
                }
            }
        }

        return '';
    }

    /**
     * Widget title with cross-type default healing: offers created before
     * per-type titles existed stored the FBT default regardless of type, so
     * a title equal to a DIFFERENT type's default is treated as unset (the
     * template then applies its own default). Pure — unit-tested.
     *
     * @param array $offer
     * @return string
     */
    public static function effective_title($offer) {
        $defaults = [
            'frequently_bought_together' => 'Frequently bought together',
            'cross_sell'                 => 'You may also like',
            'product_add_on'             => 'Goes well with',
            'volume_discount'            => 'Bundle & save',
        ];

        $title = trim((string) ($offer['title'] ?? ''));
        $type  = $offer['offer_type'] ?? '';

        // The defaults of the removed "Upgrade path" type: unset for every
        // type, so the template default applies.
        if (in_array($title, ['Upgrade your plan', 'Upgrade to'], true)) {
            return '';
        }

        if ($title !== ''
            && in_array($title, $defaults, true)
            && $title !== ($defaults[$type] ?? null)) {
            return '';
        }
        return $title;
    }

    /**
     * An offer's shopper-facing text: what the merchant wrote, or, when the
     * field is blank, the translated default for the offer's type
     * (Offer::default_copy(); a stored '' means "use the default").
     *
     * @param array  $offer
     * @param string $field 'title', 'button_text', 'pp_headline', 'pp_subheadline', 'pp_accept_text', 'pp_decline_text'.
     * @return string Plain text (escape at output).
     */
    public static function copy_text($offer, $field) {
        $text = trim((string) ($offer[$field] ?? ''));
        if ($text !== '' || !method_exists(Offer::class, 'default_copy')) {
            return $text;
        }
        return (string) Offer::default_copy($field, (string) ($offer['offer_type'] ?? ''));
    }

    /**
     * Build the inline style attribute value carrying the offer's design
     * config as CSS custom properties. Values are sanitized upstream
     * (Offer::sanitize_design) and re-validated defensively here.
     *
     * @param array $offer
     * @return string e.g. "--fcu-bg:#ffffff;--fcu-radius:8px;…"
     */
    public static function design_style_attr($offer) {
        $d = Offer::design_with_defaults($offer['design'] ?? []);

        // Size and spacing apply to every skin.
        $style = self::layout_style_vars($d);

        // "Adopt theme" emits no colour or type variables. Every rule in
        // frontend.css is written var(--fcu-x, var(--fct-y, #fallback)), so
        // withholding them is precisely what makes the widget inherit
        // FluentCart's tokens and the theme's font.
        if (($d['template'] ?? '') === 'theme') {
            return $style;
        }

        $bg = $d['bg_type'] === 'gradient'
            ? 'linear-gradient(180deg, ' . $d['bg_gradient_start'] . ', ' . $d['bg_gradient_end'] . ')'
            : $d['bg_color'];

        $vars = [
            '--fcu-bg'              => $bg,
            '--fcu-radius'          => $d['corner_radius'] . 'px',
            '--fcu-border'          => $d['border_size'] . 'px solid ' . $d['border_color'],
            // Consumed on its own by the volume-tier border (frontend.css), which
            // otherwise always fell back to a hardcoded color.
            '--fcu-border-color'    => $d['border_color'],
            '--fcu-title-size'      => $d['title_size'] . 'px',
            '--fcu-title-color'     => $d['title_color'],
            '--fcu-ptitle-size'     => $d['product_title_size'] . 'px',
            '--fcu-ptitle-color'    => $d['product_title_color'],
            '--fcu-variant-size'    => $d['variant_size'] . 'px',
            '--fcu-variant-color'   => $d['variant_color'],
            '--fcu-price-size'      => $d['price_size'] . 'px',
            '--fcu-price-color'     => $d['price_color'],
            '--fcu-sale-size'       => $d['sale_price_size'] . 'px',
            '--fcu-sale-color'      => $d['sale_price_color'],
            '--fcu-btn-bg'          => $d['button_color'],
            '--fcu-btn-size'        => $d['button_text_size'] . 'px',
            '--fcu-btn-color'       => $d['button_text_color'],
            '--fcu-btn-radius'      => $d['button_radius'] . 'px',
            '--fcu-badge-bg'        => $d['badge_bg'],
            '--fcu-badge-size'      => $d['badge_text_size'] . 'px',
            '--fcu-badge-color'     => $d['badge_text_color'],
            '--fcu-badge-border'    => $d['badge_border_size'] . 'px solid ' . $d['badge_border_color'],
            '--fcu-badge-radius'    => $d['badge_radius'] . 'px',
            '--fcu-label-bg'        => $d['label_bg'],
            '--fcu-label-size'      => $d['label_text_size'] . 'px',
            '--fcu-label-color'     => $d['label_text_color'],
            '--fcu-label-border'    => $d['label_border_size'] . 'px solid ' . $d['label_border_color'],
            '--fcu-label-radius'    => $d['label_radius'] . 'px',
            '--fcu-checkbox-color'  => $d['checkbox_color'],
        ];

        foreach ($vars as $name => $value) {
            // Defense in depth: values come from a whitelist sanitizer, but
            // never allow style-breaking characters through.
            $style .= $name . ':' . str_replace([';', '"', '}'], '', (string) $value) . ';';
        }
        return $style;
    }

    /**
     * Width and the merchant's margins and paddings as CSS custom properties,
     * one per side that was set (`--fcu-rows-pt:8px`); a blank side emits
     * nothing, so the stylesheet's own value (and its phone rules) applies.
     *
     * @param array $d Resolved design (Offer::design_with_defaults()).
     * @return string
     */
    public static function layout_style_vars($d) {
        $vars = [];
        $sides = ['t', 'r', 'b', 'l'];
        foreach (Offer::SPACING_ELEMENTS as $el) {
            foreach (['margin' => 'm', 'padding' => 'p'] as $prop => $p) {
                foreach (Offer::sanitize_box($d[$el . '_' . $prop] ?? []) as $i => $value) {
                    if ($value !== '') {
                        $vars['--fcu-' . $el . '-' . $p . $sides[$i]] = $value . 'px';
                    }
                }
            }
        }

        // A fixed width is aligned with its side margins (auto pushes, 0 holds
        // the edge, so a surface whose own default is centred still aligns),
        // unless the merchant set that side's margin.
        if (($d['width_mode'] ?? 'full') === 'fixed') {
            $vars['--fcu-max-width'] = (int) $d['width'] . 'px';
            $margins = [
                'left'   => ['r' => 'auto', 'l' => '0'],
                'center' => ['r' => 'auto', 'l' => 'auto'],
                'right'  => ['r' => '0', 'l' => 'auto'],
            ][$d['align'] ?? 'center'] ?? ['r' => 'auto', 'l' => 'auto'];
            foreach ($margins as $side => $value) {
                if (!isset($vars['--fcu-wrap-m' . $side])) {
                    $vars['--fcu-wrap-m' . $side] = $value;
                }
            }
        }
        $style = '';
        foreach ($vars as $name => $value) {
            $style .= $name . ':' . $value . ';';
        }
        return $style;
    }

    /**
     * Skin class for the widget root, e.g. `fcu-widget--skin-glass`.
     *
     * Skins are mostly CSS variables; Glass's backdrop blur is the one thing
     * the variable set cannot express, and this class is the hook for it.
     *
     * @param array $offer
     * @return string
     */
    public static function design_template_class($offer) {
        $d = Offer::design_with_defaults($offer['design'] ?? []);
        $template = $d['template'] ?? 'minimal';
        if (!in_array($template, Offer::TEMPLATES, true)) {
            $template = 'minimal';
        }
        return 'fcu-widget--skin-' . $template;
    }

    /**
     * Layout class for the widget root, e.g. `fcu-widget--layout-amazon`.
     * Independent of the skin class — any skin can be worn with any layout.
     *
     * @param array $offer
     * @return string
     */
    public static function design_layout_class($offer) {
        return 'fcu-widget--layout-' . self::design_layout($offer);
    }

    /**
     * The offer's layout slug, validated. Templates call this to decide which
     * arrangement to render.
     *
     * @param array $offer
     * @return string
     */
    public static function design_layout($offer) {
        $d = Offer::design_with_defaults($offer['design'] ?? []);
        $layout = $d['layout'] ?? 'stacked';
        return in_array($layout, Offer::LAYOUTS, true) ? $layout : 'stacked';
    }

    /**
     * The markup the widget helpers return (price_html(), variant_select_html(),
     * price_superscript_html(), widget_badge_html(), widget_countdown_html()),
     * for the wp_kses() call each template wraps them in, so every value is
     * escaped late against one allow-list.
     *
     * @return array wp_kses() allowed HTML.
     */
    public static function kses_allowed() {
        $common = ['class' => true, 'hidden' => true, 'aria-hidden' => true, 'data-*' => true];
        return [
            'div'    => $common,
            'span'   => $common,
            'b'      => $common,
            'small'  => $common,
            'sup'    => $common,
            'select' => $common + ['aria-label' => true],
            'option' => ['value' => true, 'selected' => true, 'data-*' => true],
        ];
    }

    /**
     * A formatted price with the fractional digits raised, Amazon-style:
     * `$46.77` becomes `$46<span class="fcu-visually-hidden">.</span><sup>77</sup>`.
     * The separator stays in the text, so screen readers and copy read "$46.77".
     *
     * Splits on the store's own decimal separator and keeps whatever follows
     * the cents intact, so a trailing-symbol currency ("46,77 €") still reads
     * correctly. Currencies configured with zero decimals have nothing to
     * raise and pass through untouched.
     *
     * @param int $cents
     * @return string Escaped HTML.
     */
    public static function price_superscript_html($cents) {
        $formatted = esc_html(self::format_price($cents));
        $sep = self::get_currency_config()['dec_sep'];
        if ($sep === '') {
            return $formatted;
        }

        // Require a digit on the left so a separator inside a currency symbol
        // can never be mistaken for the decimal point.
        $pattern = '/(\d)' . preg_quote($sep, '/') . '(\d+)/u';
        $raised = preg_replace($pattern, '$1<span class="fcu-visually-hidden">' . esc_html($sep) . '</span><sup>$2</sup>', $formatted, 1);

        return $raised === null ? $formatted : $raised;
    }

    /**
     * Offer badge chip HTML ('' when no badge text is set).
     *
     * @param array $offer
     * @return string Safe HTML.
     */
    public static function widget_badge_html($offer) {
        $text = trim((string) ($offer['badge_text'] ?? ''));
        if ($text === '') {
            return '';
        }
        return '<span class="fcu-offer-badge">' . esc_html($text) . '</span>';
    }

    /**
     * Countdown timer row HTML ('' when disabled). The ticking is done by
     * frontend.js (evergreen per visitor via localStorage). Days show only
     * for a countdown of a day or more. `data-fcu-cooloff` is the number of
     * days the offer stays hidden after the countdown ended, before a new one
     * may start (0: at once).
     *
     * @param array $offer
     * @return string Safe HTML.
     */
    public static function widget_countdown_html($offer) {
        if (empty($offer['countdown_enabled'])) {
            return '';
        }
        $minutes = max(1, (int) ($offer['countdown_minutes'] ?? 120));
        $cooloff = min(365, max(0, (int) ($offer['countdown_cooloff_days'] ?? 7)));
        $units   = ['hrs' => __('Hrs', 'upsell-cross-sell-for-fluentcart'), 'mins' => __('Mins', 'upsell-cross-sell-for-fluentcart'), 'secs' => __('Secs', 'upsell-cross-sell-for-fluentcart')];
        if ($minutes >= 1440) {
            $units = ['days' => __('Days', 'upsell-cross-sell-for-fluentcart')] + $units;
        }
        $html  = '<div class="fcu-countdown" data-fcu-countdown="' . esc_attr($minutes) . '" data-fcu-cooloff="' . esc_attr($cooloff) . '">';
        $html .= '<span class="fcu-countdown__title">' . esc_html__('Hurry Up!', 'upsell-cross-sell-for-fluentcart') . '</span> ';
        $html .= '<span class="fcu-countdown__subtitle">' . esc_html__('Limited-time offer ends in:', 'upsell-cross-sell-for-fluentcart') . '</span> ';
        $html .= '<span class="fcu-countdown__digits">';
        foreach ($units as $unit => $label) {
            $html .= '<span class="fcu-countdown__unit"><b data-fcu-cd-' . $unit . '>00</b><small>' . esc_html($label) . '</small></span>';
        }
        $html .= '</span></div>';
        return $html;
    }

    /**
     * Per-item discount chip text, e.g. "10% off" / "$5.00 off".
     * Replaces {discount} in the configured label; '' when not applicable.
     *
     * @param array $offer
     * @return string Plain text (escape at output).
     */
    public static function discount_label_text($offer) {
        $label = trim((string) ($offer['discount_label'] ?? ''));
        if ($label === '' || ($offer['discount_type'] ?? 'none') === 'none' || (float) ($offer['discount_value'] ?? 0) <= 0) {
            return '';
        }
        $amount = $offer['discount_type'] === 'percentage'
            ? rtrim(rtrim(number_format((float) $offer['discount_value'], 2, '.', ''), '0'), '.') . '%'
            : self::format_price((int) $offer['discount_value']);
        return str_replace('{discount}', $amount, $label);
    }

    /**
     * Calculate pricing for an offer bundle the way the claim charges it: the
     * offer's percentage (a fixed amount becomes its percentage of one unit of
     * every bundle row, as handle_claim_offer() does) applied and rounded per
     * unit, every row at quantity 1.
     * Unit-tested.
     *
     * @param array    $products   Loaded product data.
     * @param array    $offer      Offer config.
     * @param int|null $unit_value bundle_value() of the whole bundle when
     *                             $products leaves rows out; null: $products.
     * @return array {total, original_total, discount, has_discount, pct}
     */
    public static function calculate_offer_pricing($products, $offer, $unit_value = null) {
        $original_total = 0;
        foreach ($products as $p) {
            $original_total += (int) $p['price'];
        }

        $value = (float) ($offer['discount_value'] ?? 0);
        $pct   = 0.0;
        if ($value > 0 && $offer['discount_type'] === 'percentage') {
            $pct = min(100.0, $value);
        } elseif ($value > 0 && $offer['discount_type'] === 'fixed') {
            // discount_value stored in cents
            $pct = Offer::fixed_discount_pct($offer, $unit_value === null ? $original_total : (int) $unit_value);
        }

        $total = 0;
        foreach ($products as $p) {
            $total += Offer::discounted_unit_price($p['price'], $pct);
        }

        return [
            'total'          => $total,
            'original_total' => $original_total,
            'discount'       => $original_total - $total,
            'has_discount'   => $total < $original_total,
            'pct'            => $pct,
        ];
    }

    /**
     * Price markup for a product row: the price, the struck original (named
     * for screen readers, which do not read a strike-through) and the
     * discount chip. All of it always renders (hidden when not discounted) so
     * frontend.js can re-price the row on variant, tick and cart changes.
     *
     * @param int    $price Unit price in cents.
     * @param int    $disc  Discounted unit price in cents.
     * @param string $chip  Discount chip text ('' for none).
     * @return string Escaped HTML.
     */
    public static function price_html($price, $disc, $chip = '') {
        $on    = $disc < $price;
        $html  = '<span class="fcu-price' . ($on ? ' fcu-price--sale' : '') . '" data-fcu-price>' . esc_html(self::format_price($on ? $disc : $price)) . '</span>';
        $html .= ' <span class="fcu-visually-hidden" data-fcu-price-was-label' . ($on ? '' : ' hidden') . '>' . esc_html__('Original price:', 'upsell-cross-sell-for-fluentcart') . '</span>';
        $html .= ' <span class="fcu-price fcu-price--original" data-fcu-price-was' . ($on ? '' : ' hidden') . '>' . esc_html(self::format_price($price)) . '</span>';
        if ($chip !== '') {
            $html .= ' <span class="fcu-discount-label"' . ($on ? '' : ' hidden') . '>' . esc_html($chip) . '</span>';
        }
        return $html;
    }

    /**
     * Variant dropdown for a product with more than one variant ('' otherwise),
     * labelled for screen readers with the product name.
     *
     * @param array  $product     Loaded product data (with 'variants').
     * @param string $extra_class Additional class, e.g. 'fcu-volume-variant'.
     * @return string Escaped HTML.
     */
    public static function variant_select_html($product, $extra_class = '') {
        $variants = $product['variants'] ?? [];
        if (count($variants) < 2) {
            return '';
        }
        /* translators: %s: product name */
        $label = sprintf(__('Option for %s', 'upsell-cross-sell-for-fluentcart'), $product['title']);
        $html  = '<select class="' . esc_attr(trim('fcu-variant-select ' . $extra_class)) . '" aria-label="' . esc_attr($label) . '">';
        foreach ($variants as $v) {
            $html .= '<option value="' . esc_attr($v['id']) . '" data-price="' . esc_attr($v['price']) . '"'
                . ((int) $v['id'] === (int) $product['variation_id'] ? ' selected' : '') . '>'
                . esc_html($v['title'] !== '' ? $v['title'] : __('Default', 'upsell-cross-sell-for-fluentcart')) . '</option>';
        }
        return $html . '</select>';
    }

    /**
     * Every variation ID of a product, comma-separated, for the cart check in
     * frontend.js ("Hide products already in cart": any variant counts).
     *
     * @param array $product Loaded product data.
     * @return string
     */
    public static function variation_ids_attr($product) {
        $ids = array_map('intval', array_column($product['variants'] ?? [], 'id'));
        $ids[] = (int) ($product['variation_id'] ?? 0);
        return implode(',', array_unique(array_filter($ids)));
    }

    /**
     * Volume tiers as the widget shows them: the quantity name ("3 items", or
     * "Buy 2, get 1 free"), the merchant's tier label (dropped when it only
     * repeats the "Most popular" tag) and totals priced exactly as the claim
     * charges them (tier discount and limit_discount_qty, rounded per unit).
     * The tag of a highlighted row says only what is true: "Most popular" on
     * the tier the merchant marked, "Best value" on Buy X get Y (the one
     * discounted row, so it is the best value by construction).
     * Pure — unit-tested.
     *
     * @param array $offer
     * @param int   $price Unit price in cents.
     * @return array[] Each: qty, name, label, sub, popular, tag (its text), chip (show the % chip),
     *                 pct (tier %), charge_pct (after the limit), original, total, save.
     */
    public static function volume_tiers($offer, $price) {
        $single = [
            'qty' => 1, 'name' => __('Single', 'upsell-cross-sell-for-fluentcart'), 'label' => '',
            'sub' => __('Standard price', 'upsell-cross-sell-for-fluentcart'), 'popular' => false, 'tag' => '', 'chip' => false,
        ];
        $rows = [];

        if (($offer['volume_mode'] ?? 'quantity_breaks') === 'buy_x_get_y') {
            $buy    = max(1, (int) ($offer['volume_buy_qty'] ?? 0));
            $get    = max(1, (int) ($offer['volume_get_qty'] ?? 0));
            $rows[] = $single;
            $rows[] = [
                'qty'     => $buy + $get,
                /* translators: 1: quantity to buy, 2: quantity free */
                'name'    => sprintf(__('Buy %1$d, get %2$d free', 'upsell-cross-sell-for-fluentcart'), $buy, $get),
                'label'   => '',
                'sub'     => '',
                'popular' => true,
                'tag'     => __('Best value', 'upsell-cross-sell-for-fluentcart'),
                'chip'    => false,
            ];
        } else {
            $configured = array_filter((array) ($offer['volume_tiers'] ?? []), 'is_array');
            if (!in_array(1, array_map('intval', array_column($configured, 'qty')), true)) {
                $rows[] = $single;
            }
            $popular_tag = __('Most popular', 'upsell-cross-sell-for-fluentcart');
            foreach ($configured as $tier) {
                $qty     = max(1, (int) ($tier['qty'] ?? 1));
                $popular = !empty($tier['popular']);
                $label   = trim((string) ($tier['label'] ?? ''));
                if ($popular && strcasecmp($label, $popular_tag) === 0) {
                    $label = '';
                }
                $rows[] = [
                    'qty'     => $qty,
                    /* translators: %d: number of items in the tier */
                    'name'    => sprintf(_n('%d item', '%d items', $qty, 'upsell-cross-sell-for-fluentcart'), $qty),
                    'label'   => $label,
                    'sub'     => '',
                    'popular' => $popular,
                    'tag'     => $popular ? $popular_tag : '',
                    'chip'    => true,
                ];
            }
        }

        $limit = max(0, (int) ($offer['limit_discount_qty'] ?? 0));
        foreach ($rows as $i => $row) {
            $pct        = Offer::volume_discount_pct($offer, $row['qty']);
            $charge_pct = CartHandler::effective_discount_pct($pct, $row['qty'], $limit);
            $original   = (int) $price * $row['qty'];
            $total      = Offer::discounted_unit_price($price, $charge_pct) * $row['qty'];
            $rows[$i] += [
                'pct'        => $pct,
                'charge_pct' => $charge_pct,
                'original'   => $original,
                'total'      => $total,
                'save'       => $original - $total,
            ];
        }
        return $rows;
    }

    /**
     * Format price from cents to display string.
     *
     * @param int $cents
     * @return string
     */
    public static function format_price($cents) {
        // FluentCart's own formatter (store currency, symbol position,
        // separators, zero-decimal currencies). It returns the symbol as an
        // HTML entity (&#36;), so decode: callers escape on output.
        try {
            if (method_exists('FluentCart\App\Helpers\Helper', 'toDecimal')) {
                $formatted = \FluentCart\App\Helpers\Helper::toDecimal(abs((int) $cents));
                return html_entity_decode((string) $formatted, ENT_QUOTES, 'UTF-8');
            }
        } catch (\Throwable $e) {
            // Fall through to the plain number below.
        }
        return number_format(abs((int) $cents) / 100, 2, '.', ',');
    }

    /**
     * Get the current FluentCart product ID from the page context.
     *
     * Public static so the shortcode handler can resolve the product being
     * viewed.
     *
     * @return int|null
     */
    public static function get_current_product_id() {
        global $post;
        if ($post && $post->post_type === 'fluent-products') {
            return $post->ID;
        }
        return null;
    }

    /**
     * Extract product IDs from a FluentCart order.
     *
     * @param mixed $order
     * @return array
     */
    private function get_order_product_ids($order) {
        $ids = [];
        if (is_object($order) && isset($order->order_items)) {
            foreach ($order->order_items as $item) {
                $pid = $item->post_id ?? 0;
                if ($pid) {
                    $ids[] = (int) $pid;
                }
            }
        }
        return array_unique($ids);
    }
}
