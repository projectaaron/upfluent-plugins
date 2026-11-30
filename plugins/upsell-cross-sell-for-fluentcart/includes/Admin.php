<?php
/**
 * Admin page - offer management with stats, and AJAX handlers.
 *
 * Renders a single-page admin interface using Alpine.js for reactivity.
 */

namespace UpfluentUps;

defined('ABSPATH') || exit;

class Admin {

    /** Timeframes (days) for the stats on the offers list. */
    const STATS_DAYS = [7, 30, 90, 365];

    public function __construct() {
        // Use late priority so FluentCart's menu is already registered
        add_action('admin_menu', [$this, 'add_menu_page'], 99);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        add_filter('admin_body_class', [$this, 'admin_body_class']);
        add_filter('plugin_action_links_' . plugin_basename(UPFLUENT_UPS_FILE), [$this, 'plugin_action_links']);

        // AJAX handlers for offer CRUD
        add_action('wp_ajax_upfluent_ups_get_offers', [$this, 'ajax_get_offers']);
        add_action('wp_ajax_upfluent_ups_get_offer', [$this, 'ajax_get_offer']);
        add_action('wp_ajax_upfluent_ups_save_offer', [$this, 'ajax_save_offer']);
        add_action('wp_ajax_upfluent_ups_delete_offer', [$this, 'ajax_delete_offer']);
        add_action('wp_ajax_upfluent_ups_duplicate_offer', [$this, 'ajax_duplicate_offer']);
        add_action('wp_ajax_upfluent_ups_search_products', [$this, 'ajax_search_products']);
        add_action('wp_ajax_upfluent_ups_get_collections', [$this, 'ajax_get_collections']);
    }

    /**
     * Register admin menu as a submenu under FluentCart.
     *
     * FluentCart's Vue SPA uses hash-based routing (admin.php?page=fluent-cart#/path)
     * and only intercepts pages where page=fluent-cart. Our submenu has its own
     * slug (upfluent-ups), so WordPress routes to admin.php?page=upfluent-ups which
     * renders independently of the Vue app.
     */
    public function add_menu_page() {
        add_submenu_page(
            'fluent-cart',
            __('Upsell Offers', 'upsell-cross-sell-for-fluentcart'),
            __('Upsell Offers', 'upsell-cross-sell-for-fluentcart'),
            'manage_options',
            'upfluent-ups',
            [$this, 'render_page']
        );
    }

    /**
     * An "Offers" link first on the plugin's row of the Plugins screen, so
     * the screen is one click away after activation.
     *
     * @param string[] $links
     * @return string[]
     */
    public function plugin_action_links($links) {
        array_unshift($links, sprintf(
            '<a href="%s">%s</a>',
            esc_url(admin_url('admin.php?page=upfluent-ups')),
            esc_html__('Offers', 'upsell-cross-sell-for-fluentcart')
        ));
        return $links;
    }

    /**
     * Tag our screen with a class we control.
     *
     * The stylesheet repaints the WordPress admin canvas to Fluent's tinted
     * page colour, which has to be done from an ancestor of #wpcontent — i.e.
     * <body>. Adding our own class beats keying off the hook-derived one,
     * whose exact spelling is WordPress's business and changes with the parent
     * menu slug.
     *
     * @param string $classes
     * @return string
     */
    public function admin_body_class($classes) {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen && strpos((string) $screen->id, 'upfluent-ups') !== false) {
            $classes .= ' fcu-admin-page';
        }
        return $classes;
    }

    /**
     * Enqueue admin assets only on our page.
     *
     * @param string $hook
     */
    public function enqueue_assets($hook) {
        if (strpos($hook, 'upfluent-ups') === false) {
            return;
        }

        // FluentCart's own admin look: the stylesheet, menu script and top bar
        // that FluentCart loads on its classic (non-app) screens, product
        // brands and categories (FluentProducts::customizeTaxonomyScreen(),
        // FluentCart 2.3.3). FluentCart's renderAdminMenu() honours its own
        // `fluent_cart/show_admin_top_bar` filter, so a portal that hides the
        // bar hides it here too.
        if (class_exists('\\FluentCart\\App\\Vite')) {
            \FluentCart\App\Vite::enqueueStyle('fluent_cart_admin_app_css', 'styles/tailwind/style.css');
            \FluentCart\App\Vite::enqueueScript('fluent_cart_admin_global_js', 'admin/global.js');
            // The top bar's light/dark button, and the stored mode, come from
            // this script (MenuHandler::enqueueDarkModeToggleForTaxonomy()).
            \FluentCart\App\Vite::enqueueScript('fluent_cart_dark_mode_toggle', 'admin/dark-mode-toggle.js', [], FLUENTCART_VERSION, true);
            add_action('in_admin_header', [$this, 'render_fluentcart_menu']);
        }

        // The live preview renders the storefront's own widget markup, so it
        // is styled by the storefront's own stylesheet (skins included).
        wp_enqueue_style(
            'upfluent-ups-frontend',
            UPFLUENT_UPS_URL . 'assets/css/frontend.css',
            [],
            UPFLUENT_UPS_VERSION
        );

        wp_enqueue_style(
            'upfluent-ups-admin',
            UPFLUENT_UPS_URL . 'assets/css/admin.css',
            ['upfluent-ups-frontend'],
            UPFLUENT_UPS_VERSION
        );

        // Our admin app defines upfluentUpsApp() - must load before Alpine processes x-data
        wp_enqueue_script(
            'upfluent-ups-admin',
            UPFLUENT_UPS_URL . 'assets/js/admin.js',
            [],
            UPFLUENT_UPS_VERSION,
            true
        );

        // Alpine.js bundled locally (no CDN dependency inside wp-admin);
        // deferred so it runs after admin.js defines upfluentUpsApp()
        wp_enqueue_script(
            'upfluent-ups-alpinejs',
            UPFLUENT_UPS_URL . 'assets/js/vendor/alpinejs-3.14.3.min.js',
            ['upfluent-ups-admin'],
            '3.14.3',
            true
        );
        wp_script_add_data('upfluent-ups-alpinejs', 'defer', true);

        $counts = self::count_labels();
        wp_localize_script('upfluent-ups-admin', 'upfluentUpsAdmin', [
            'ajaxUrl'        => admin_url('admin-ajax.php'),
            'nonce'          => wp_create_nonce('upfluent_ups_admin_nonce'),
            'currency'       => Frontend::get_currency_config(),
            'designDefaults' => Offer::get_design_defaults(),
            'spacingElements' => Offer::SPACING_ELEMENTS,
            'templatePresets' => array_map([Offer::class, 'template_presets'], array_combine(Offer::TEMPLATES, Offer::TEMPLATES)),
            'templateHints'  => array_map(function ($m) { return $m[1]; }, Offer::get_template_choices()),
            'layoutHints'    => array_map(function ($m) { return $m[1]; }, Offer::get_layout_choices()),
            'strings' => [
                'confirmDelete' => __('Delete this offer? This cannot be undone.', 'upsell-cross-sell-for-fluentcart'),
                'saved'         => __('Offer saved.', 'upsell-cross-sell-for-fluentcart'),
                'savedDraft'    => __('Draft saved. Publish it to show it in your store.', 'upsell-cross-sell-for-fluentcart'),
                'published'     => __('Offer saved and published.', 'upsell-cross-sell-for-fluentcart'),
                'unpublished'   => __('Offer saved and unpublished.', 'upsell-cross-sell-for-fluentcart'),
                'duplicated'    => __('Offer duplicated. You are now editing the copy.', 'upsell-cross-sell-for-fluentcart'),
                'deleted'       => __('Offer deleted.', 'upsell-cross-sell-for-fluentcart'),
                'copied'        => __('Shortcode copied.', 'upsell-cross-sell-for-fluentcart'),
                'copyShortcode' => __('Copy shortcode', 'upsell-cross-sell-for-fluentcart'),
                'newOffer'      => __('New Offer', 'upsell-cross-sell-for-fluentcart'),
                'statusPublished' => __('Published', 'upsell-cross-sell-for-fluentcart'),
                'statusDraft'   => __('Draft', 'upsell-cross-sell-for-fluentcart'),
                'errorGeneric'  => __('An error occurred.', 'upsell-cross-sell-for-fluentcart'),
                'requestFailed' => __('The request failed. Check your connection and try again; your changes are still in the form.', 'upsell-cross-sell-for-fluentcart'),
                /* translators: %d: number of days */
                'pastDays'      => __('Last %d days', 'upsell-cross-sell-for-fluentcart'),
                'confirmDiscard'     => __('You have unsaved changes. Leave this offer without saving them?', 'upsell-cross-sell-for-fluentcart'),
                'confirmDuplicate'   => __('You have unsaved changes. Duplicate copies the last saved version and opens the copy, so the unsaved changes will be lost. Continue?', 'upsell-cross-sell-for-fluentcart'),
                'confirmTemplate'    => __('Switching to this style replaces every Design setting with its own, and your changes to this offer’s design will be lost. Continue?', 'upsell-cross-sell-for-fluentcart'),
                'confirmResetDesign' => __('Reset the colors, text sizes, borders and corners of this design to the style’s own? Layout, width and spacing stay as they are.', 'upsell-cross-sell-for-fluentcart'),
                'designReset'        => __('Design reset to the style. Save the offer to keep it.', 'upsell-cross-sell-for-fluentcart'),
                'selectProducts'     => __('Select products…', 'upsell-cross-sell-for-fluentcart'),
                'selectCollections'  => __('Select categories or brands…', 'upsell-cross-sell-for-fluentcart'),
                /* translators: %d: number of selected products, categories or brands */
                'selectedCount'      => __('%d selected', 'upsell-cross-sell-for-fluentcart'),
                /* translators: %s: name of a product, category or brand */
                'removeItem'         => __('Remove %s', 'upsell-cross-sell-for-fluentcart'),
                /* translators: %d: position of a quantity tier in the list, starting at 1 */
                'removeTier'         => __('Remove tier %d', 'upsell-cross-sell-for-fluentcart'),
                /* translators: %d: position of a quantity tier in the list, starting at 1 */
                'tierQty'            => __('Quantity, tier %d', 'upsell-cross-sell-for-fluentcart'),
                /* translators: %d: position of a quantity tier in the list, starting at 1 */
                'tierDiscount'       => __('Discount percentage, tier %d', 'upsell-cross-sell-for-fluentcart'),
                /* translators: %d: position of a quantity tier in the list, starting at 1 */
                'tierLabel'          => __('Label, tier %d', 'upsell-cross-sell-for-fluentcart'),
                /* translators: %d: position of a quantity tier in the list, starting at 1 */
                'tierPopular'        => __('Mark tier %d as most popular', 'upsell-cross-sell-for-fluentcart'),
                /* translators: 1: a quantity, e.g. 3; 2: an amount of money, e.g. $5.00 */
                'fixedExample'       => __('Example: a shopper who buys %1$d of each product saves %2$s in total.', 'upsell-cross-sell-for-fluentcart'),
                'badgeExample'       => __('e.g. Limited offer', 'upsell-cross-sell-for-fluentcart'),
                'discountLabelExample' => __('{discount} off', 'upsell-cross-sell-for-fluentcart'),
                // The live preview's own words, as the storefront prints them.
                'thankYouPage'       => __('Thank-you page', 'upsell-cross-sell-for-fluentcart'),
                'productPage'        => __('Product page', 'upsell-cross-sell-for-fluentcart'),
                'completeOrder'      => __('Complete your order', 'upsell-cross-sell-for-fluentcart'),
                /* translators: %d: 1 or 2, a sample product in the preview */
                'sampleProduct'      => __('Recommended product #%d', 'upsell-cross-sell-for-fluentcart'),
                'productViewed'      => __('Product being viewed', 'upsell-cross-sell-for-fluentcart'),
                'single'             => __('Single', 'upsell-cross-sell-for-fluentcart'),
                'standardPrice'      => __('Standard price', 'upsell-cross-sell-for-fluentcart'),
                'mostPopular'        => __('Most popular', 'upsell-cross-sell-for-fluentcart'),
                /* translators: 1: quantity to buy, 2: quantity free */
                'buyXGetY'           => __('Buy %1$d, get %2$d free', 'upsell-cross-sell-for-fluentcart'),
                // "%d items" and "Buy all %d:" in the plural form of each count.
                'itemsByQty'         => $counts['items'],
                /* translators: %s: discount percentage, e.g. "20%" */
                'pctOff'             => __('%s off', 'upsell-cross-sell-for-fluentcart'),
                /* translators: %s: amount saved */
                'youSave'            => __('You save %s', 'upsell-cross-sell-for-fluentcart'),
                /* translators: %s: discount percentage */
                'savePct'            => __('Save %s%%', 'upsell-cross-sell-for-fluentcart'),
                /* translators: %s: amount saved */
                'saveAmount'         => __('Save %s', 'upsell-cross-sell-for-fluentcart'),
                'buyAllByCount'      => $counts['buy_all'],
                'buyOne'             => __('Buy this item:', 'upsell-cross-sell-for-fluentcart'),
                'selectBelow'        => __('Select an item below', 'upsell-cross-sell-for-fluentcart'),
            ],
            // The default shopper copy a blank field stands for (U13).
            'defaultCopy'    => self::default_copy_map(),
            // Why an offer cannot be published as it stands (offer_errors()).
            'validation'     => self::validation_messages(),
            // Products the storefront leaves out (product_flag()), as shown on picker rows and chips.
            'flagLabels'     => [
                'draft'        => __('Not published: not shown', 'upsell-cross-sell-for-fluentcart'),
                'subscription' => __('Subscription: not offered', 'upsell-cross-sell-for-fluentcart'),
                'out_of_stock' => __('Out of stock: not shown', 'upsell-cross-sell-for-fluentcart'),
                'unavailable'  => __('No active variation: not shown', 'upsell-cross-sell-for-fluentcart'),
            ],
            'placementLabels' => [
                'product_page'  => __('Product page', 'upsell-cross-sell-for-fluentcart'),
                'post_purchase' => __('Post-purchase', 'upsell-cross-sell-for-fluentcart'),
                'custom'        => __('Custom (shortcode)', 'upsell-cross-sell-for-fluentcart'),
            ],
            'offerTypeLabels' => [
                'frequently_bought_together' => __('Frequently bought together', 'upsell-cross-sell-for-fluentcart'),
                'cross_sell'                 => __('Cross-sell', 'upsell-cross-sell-for-fluentcart'),
                'product_add_on'             => __('Product add-on', 'upsell-cross-sell-for-fluentcart'),
                'volume_discount'            => __('Volume discount', 'upsell-cross-sell-for-fluentcart'),
                'upgrade'                    => __('Upgrade path (removed)', 'upsell-cross-sell-for-fluentcart'),
            ],
            // Offers the 1.12.0 upgrade retired (Offer's `notice`): the
            // short mark for the list and the note the editor shows.
            'retiredNotices' => [
                'upgrade_removed' => [
                    'label' => __('Type removed', 'upsell-cross-sell-for-fluentcart'),
                    'text'  => __('This offer used the Upgrade path type, which was removed because FluentCart has upgrade paths built in. Choose another offer type and publish it again, or delete it.', 'upsell-cross-sell-for-fluentcart'),
                ],
                'checkout_removed' => [
                    'label' => __('Placement changed', 'upsell-cross-sell-for-fluentcart'),
                    'text'  => __('This offer used the Checkout placement, which was removed. FluentCart Pro\'s own order bumps do this job. It now shows only where you place its shortcode; choose another placement if you want it shown automatically.', 'upsell-cross-sell-for-fluentcart'),
                ],
            ],
        ]);
    }

    /** The highest quantity the editor's tier and quantity fields take. */
    const MAX_QTY = 99;

    /**
     * The preview's count labels in the plural form of each count from 1 to
     * MAX_QTY, so a language with several plural forms reads as the
     * storefront does: a tier's quantity name (Frontend::volume_tiers()) and
     * the Amazon bar's "Buy all %d:" (templates/offer-widget.php). Each is a
     * template; the preview puts the count in place of %d.
     *
     * @return array{items: array<int, string>, buy_all: array<int, string>}
     */
    public static function count_labels() {
        $labels = ['items' => [], 'buy_all' => []];
        for ($n = 1; $n <= self::MAX_QTY; $n++) {
            /* translators: %d: number of items in the tier */
            $labels['items'][$n] = _n('%d item', '%d items', $n, 'upsell-cross-sell-for-fluentcart');
            /* translators: %d: number of selected products in the bundle (2 or more) */
            $labels['buy_all'][$n] = _n('Buy %d item:', 'Buy all %d:', $n, 'upsell-cross-sell-for-fluentcart');
        }
        return $labels;
    }

    /** FluentCart's top bar, rendered the way its own classic screens do. */
    public function render_fluentcart_menu() {
        ?>
        <div style="margin-inline-start: -20px;" class="fc_taxonomy_menu" id="fct_admin_menu_holder">
            <?php do_action('fluent_cart/admin_menu'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- FluentCart's own action that prints its top bar. ?>
        </div>
        <?php
    }

    /**
     * The offer types the editor offers, in its order: name and a one-line
     * description of what the shopper sees.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function offer_type_choices() {
        return [
            'cross_sell'                 => [
                __('Cross-sell', 'upsell-cross-sell-for-fluentcart'),
                __('A row of other products, each with its own Add button.', 'upsell-cross-sell-for-fluentcart'),
            ],
            'frequently_bought_together' => [
                __('Frequently bought together', 'upsell-cross-sell-for-fluentcart'),
                __('A bundle: the product being viewed plus the products you choose, added with one button.', 'upsell-cross-sell-for-fluentcart'),
            ],
            'volume_discount'            => [
                __('Volume discount', 'upsell-cross-sell-for-fluentcart'),
                __('A lower price for buying more of the product being viewed.', 'upsell-cross-sell-for-fluentcart'),
            ],
            'product_add_on'             => [
                __('Product add-on', 'upsell-cross-sell-for-fluentcart'),
                __('Extras the shopper ticks to add to the cart, such as gift wrap.', 'upsell-cross-sell-for-fluentcart'),
            ],
        ];
    }

    /**
     * The editor's tabs, in order (admin.js tabKey() moves between them).
     *
     * @return array<string, string>
     */
    private static function editor_tabs() {
        return [
            'setup'  => __('Setup', 'upsell-cross-sell-for-fluentcart'),
            'offer'  => __('Products and discount', 'upsell-cross-sell-for-fluentcart'),
            'text'   => __('Text', 'upsell-cross-sell-for-fluentcart'),
            'design' => __('Design', 'upsell-cross-sell-for-fluentcart'),
        ];
    }

    /** Open a tab panel: the tabpanel the tab button of that key controls. */
    private function open_tab_panel($key) {
        ?>
        <div x-show="tab === '<?php echo esc_attr($key); ?>'" class="fcu-tab-panel" role="tabpanel"
             id="<?php echo esc_attr('fcu-panel-' . $key); ?>" aria-labelledby="<?php echo esc_attr('fcu-tab-' . $key); ?>">
        <?php
    }

    /** The "Continue" button at the end of a tab panel. */
    private function render_continue($to) {
        ?>
        <div class="fcu-continue-row">
            <button type="button" class="button" @click="goToTab('<?php echo esc_attr($to); ?>')"><?php
                /* translators: %s: name of the next tab, e.g. Text */
                echo esc_html(sprintf(__('Continue to %s', 'upsell-cross-sell-for-fluentcart'), self::editor_tabs()[$to]));
            ?></button>
        </div>
        <?php
    }

    /**
     * The message under a field that stops the offer from being saved
     * (admin.js fieldError()); the field points at it with aria-describedby.
     */
    private function render_field_error($field) {
        ?>
        <p class="fcu-field-error" id="<?php echo esc_attr('fcu-error-' . $field); ?>" x-show="fieldError('<?php echo esc_attr($field); ?>')" x-text="fieldError('<?php echo esc_attr($field); ?>')"></p>
        <?php
    }

    /**
     * Render the admin page shell (Alpine.js takes over).
     */
    public function render_page() {
        $types = self::offer_type_choices();
        echo UpdatesCard::html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in UpdatesCard::html()
        ?>
        <div id="fcu-app" class="wrap fcu-wrap" x-data="upfluentUpsApp()">

            <div class="fcu-header">
                <h1>
                    <template x-if="view === 'list'">
                        <span><?php esc_html_e('Upsell & Cross-Sell Offers', 'upsell-cross-sell-for-fluentcart'); ?></span>
                    </template>
                    <template x-if="view === 'edit'">
                        <span>
                            <a href="#" @click.prevent="backToList()" class="fcu-back" aria-label="<?php esc_attr_e('Back to all offers', 'upsell-cross-sell-for-fluentcart'); ?>">&larr;</a>
                            <span x-text="offerHeading()"></span>
                            <span class="fcu-badge" :class="currentOffer.status === 'publish' ? 'fcu-badge--published' : 'fcu-badge--draft'"
                                  x-text="statusLabel(currentOffer.status)"></span>
                        </span>
                    </template>
                </h1>
                <div class="fcu-header-actions">
                    <template x-if="view === 'list'">
                        <div class="fcu-btn-group">
                            <select class="fcu-date-select" x-show="offers.length" x-model="statsDays" @change="loadOffers()" aria-label="<?php esc_attr_e('Timeframe', 'upsell-cross-sell-for-fluentcart'); ?>">
                                <?php foreach (self::STATS_DAYS as $days) : ?>
                                    <option value="<?php echo esc_attr($days); ?>"><?php
                                        /* translators: %d: number of days */
                                        echo esc_html(sprintf(__('Last %d days', 'upsell-cross-sell-for-fluentcart'), $days));
                                    ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button class="button button-primary" @click="createOffer()"><?php esc_html_e('Create Offer', 'upsell-cross-sell-for-fluentcart'); ?></button>
                        </div>
                    </template>
                    <template x-if="view === 'edit' && currentOffer.id">
                        <div class="fcu-btn-group">
                            <button type="button" class="button fcu-btn--danger" @click="deleteOffer(currentOffer.id)"><?php esc_html_e('Delete', 'upsell-cross-sell-for-fluentcart'); ?></button>
                            <button type="button" class="button" @click="duplicateOffer(currentOffer.id)" :disabled="saving"><?php esc_html_e('Duplicate', 'upsell-cross-sell-for-fluentcart'); ?></button>
                            <?php // Unpublish saves the form as it stands as a draft; a draft publishes from the save bar. ?>
                            <button type="button" class="button" x-show="currentOffer.status === 'publish'" @click="saveOffer('draft')" :disabled="saving"><?php esc_html_e('Unpublish', 'upsell-cross-sell-for-fluentcart'); ?></button>
                        </div>
                    </template>
                </div>
            </div>

            <!-- Loading -->
            <div x-show="loading" class="fcu-loading"><?php esc_html_e('Loading...', 'upsell-cross-sell-for-fluentcart'); ?></div>

            <!-- Notices (the editor shows them beside its Save button instead) -->
            <div x-show="view !== 'edit'">
                <?php $this->render_notices(); ?>
            </div>

            <!-- OFFERS LIST VIEW: totals for the chosen timeframe, then every offer with its own numbers -->
            <template x-if="view === 'list' && !loading">
                <div>
                    <?php // A list that failed to load is not an empty store. ?>
                    <div class="fcu-load-error" x-show="loadError">
                        <p><?php esc_html_e('The offers could not be loaded.', 'upsell-cross-sell-for-fluentcart'); ?></p>
                        <button type="button" class="button" @click="loadOffers()"><?php esc_html_e('Try again', 'upsell-cross-sell-for-fluentcart'); ?></button>
                    </div>

                    <?php // First run: what an offer is, and a way into the editor per type. ?>
                    <template x-if="!loadError && offers.length === 0">
                        <div class="fcu-empty-state">
                            <h2><?php esc_html_e('Create your first offer', 'upsell-cross-sell-for-fluentcart'); ?></h2>
                            <p><?php esc_html_e('An offer suggests more products to your shoppers, with a discount if you like: on product pages, on the thank-you page, or wherever you place its shortcode. Choose a type to start:', 'upsell-cross-sell-for-fluentcart'); ?></p>
                            <div class="fcu-type-cards">
                                <?php foreach ($types as $type => $meta) : ?>
                                    <button type="button" class="fcu-type-card" @click="createOffer('<?php echo esc_attr($type); ?>')">
                                        <span class="fcu-type-card__name"><?php echo esc_html($meta[0]); ?></span>
                                        <span class="fcu-type-card__desc"><?php echo esc_html($meta[1]); ?></span>
                                    </button>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </template>

                    <template x-if="offers.length > 0">
                    <div>
                    <div class="fcu-stats-row">
                        <div class="fcu-stat-card">
                            <div class="fcu-stat-label"><?php esc_html_e('Impressions', 'upsell-cross-sell-for-fluentcart'); ?></div>
                            <div class="fcu-stat-value" x-text="(globalStats.impressions || 0).toLocaleString()"></div>
                            <div class="fcu-stat-period" x-text="statsPeriod()"></div>
                        </div>
                        <div class="fcu-stat-card">
                            <div class="fcu-stat-label"><?php esc_html_e('Conversions', 'upsell-cross-sell-for-fluentcart'); ?></div>
                            <div class="fcu-stat-value" x-text="(globalStats.conversions || 0).toLocaleString()"></div>
                            <div class="fcu-stat-period" x-text="statsPeriod()"></div>
                        </div>
                        <div class="fcu-stat-card">
                            <div class="fcu-stat-label"><?php esc_html_e('Conversion Rate', 'upsell-cross-sell-for-fluentcart'); ?></div>
                            <div class="fcu-stat-value" x-text="(globalStats.conversion_rate || 0) + '%'"></div>
                            <div class="fcu-stat-period" x-text="statsPeriod()"></div>
                        </div>
                        <div class="fcu-stat-card">
                            <div class="fcu-stat-label"><?php esc_html_e('Added Revenue', 'upsell-cross-sell-for-fluentcart'); ?></div>
                            <div class="fcu-stat-value" x-text="formatCents(globalStats.revenue)"></div>
                            <div class="fcu-stat-period" x-text="statsPeriod()"></div>
                        </div>
                    </div>

                    <?php // The table scrolls inside this wrapper when it cannot fit, so the
                          // page itself never scrolls sideways. In a narrower space the
                          // type and placement fold under the offer name (admin.css). ?>
                    <div class="fcu-table-wrap">
                    <table class="fcu-table">
                        <thead>
                            <tr>
                                <th><?php esc_html_e('Offer Name', 'upsell-cross-sell-for-fluentcart'); ?></th>
                                <th class="fcu-col-fold"><?php esc_html_e('Offer Type', 'upsell-cross-sell-for-fluentcart'); ?></th>
                                <th><?php esc_html_e('Shown on', 'upsell-cross-sell-for-fluentcart'); ?></th>
                                <th class="fcu-col-fold"><?php esc_html_e('Placement', 'upsell-cross-sell-for-fluentcart'); ?></th>
                                <th><?php esc_html_e('Status', 'upsell-cross-sell-for-fluentcart'); ?></th>
                                <th class="fcu-col-num"><?php esc_html_e('Impressions', 'upsell-cross-sell-for-fluentcart'); ?></th>
                                <th class="fcu-col-num"><?php esc_html_e('Conversions', 'upsell-cross-sell-for-fluentcart'); ?></th>
                                <th class="fcu-col-num"><?php esc_html_e('Conv. Rate', 'upsell-cross-sell-for-fluentcart'); ?></th>
                                <th class="fcu-col-num"><?php esc_html_e('Added Revenue', 'upsell-cross-sell-for-fluentcart'); ?></th>
                                <th class="fcu-col-shortcode"><?php esc_html_e('Shortcode', 'upsell-cross-sell-for-fluentcart'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="offer in offers" :key="offer.id">
                                <tr class="fcu-table-row" @click="editOffer(offer.id)">
                                    <td class="fcu-col-name">
                                        <button type="button" class="fcu-row-link" @click.stop="editOffer(offer.id)" x-text="offer.name"></button>
                                        <span class="fcu-badge fcu-badge--warning" x-show="offerNotice(offer)" x-text="noticeLabel(offer)" :title="noticeText(offer)"></span>
                                        <span class="fcu-row-meta" x-text="formatOfferType(offer.offer_type) + ' · ' + formatPlacement(offer.placement)"></span>
                                    </td>
                                    <td class="fcu-col-fold" x-text="formatOfferType(offer.offer_type)"></td>
                                    <td class="fcu-col-trigger"><span x-text="offer.trigger_summary" :title="offer.trigger_summary"></span></td>
                                    <td class="fcu-col-fold" x-text="formatPlacement(offer.placement)"></td>
                                    <td>
                                        <span class="fcu-badge" :class="offer.status === 'publish' ? 'fcu-badge--published' : 'fcu-badge--draft'"
                                              x-text="statusLabel(offer.status)"></span>
                                    </td>
                                    <td class="fcu-col-num" x-text="offer.stats.impressions.toLocaleString()"></td>
                                    <td class="fcu-col-num" x-text="offer.stats.conversions.toLocaleString()"></td>
                                    <td class="fcu-col-num" x-text="offer.stats.conversion_rate + '%'"></td>
                                    <td class="fcu-col-num" x-text="formatCents(offer.stats.revenue)"></td>
                                    <td class="fcu-col-shortcode" @click.stop>
                                        <button type="button" class="fcu-shortcode" @click="copyShortcode(offer.id)"
                                                :title="'[upfluent_ups_offers id=&quot;' + offer.id + '&quot;]'"
                                                :aria-label="strings.copyShortcode + ' [upfluent_ups_offers id=&quot;' + offer.id + '&quot;]'">
                                            <code x-text="'id=' + offer.id"></code>
                                            <span><?php esc_html_e('Copy', 'upsell-cross-sell-for-fluentcart'); ?></span>
                                        </button>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                    </div>
                    </div>
                    </template>
                </div>
            </template>

            <!-- EDIT VIEW -->
            <template x-if="view === 'edit' && !loading">
                <div class="fcu-editor">
                    <div class="fcu-editor-sidebar">
                        <?php // An offer the 1.12.0 upgrade retired says so until it is saved again. ?>
                        <div class="fcu-retired-note" role="note" x-show="offerNotice(currentOffer)">
                            <strong x-text="noticeLabel(currentOffer)"></strong>
                            <span x-text="noticeText(currentOffer)"></span>
                        </div>

                        <!-- Tabs: arrow keys, Home and End move between them (tabKey()) -->
                        <div class="fcu-tabs" role="tablist" aria-label="<?php esc_attr_e('Offer settings', 'upsell-cross-sell-for-fluentcart'); ?>" @keydown="tabKey($event)">
                            <?php foreach (self::editor_tabs() as $key => $label) : ?>
                                <button type="button" role="tab" id="<?php echo esc_attr('fcu-tab-' . $key); ?>" aria-controls="<?php echo esc_attr('fcu-panel-' . $key); ?>"
                                        data-tab="<?php echo esc_attr($key); ?>"
                                        :aria-selected="tab === '<?php echo esc_attr($key); ?>' ? 'true' : 'false'"
                                        :tabindex="tab === '<?php echo esc_attr($key); ?>' ? 0 : -1"
                                        :class="{ active: tab === '<?php echo esc_attr($key); ?>' }"
                                        @click="tab = '<?php echo esc_attr($key); ?>'"><?php echo esc_html($label); ?></button>
                            <?php endforeach; ?>
                        </div>

                        <!-- SETUP TAB: what the offer is and where it shows -->
                        <?php $this->open_tab_panel('setup'); ?>
                            <div class="fcu-field-group" role="radiogroup" aria-labelledby="fcu-type-heading">
                                <h2 id="fcu-type-heading"><?php esc_html_e('Offer type', 'upsell-cross-sell-for-fluentcart'); ?></h2>
                                <?php foreach ($types as $type => $meta) : ?>
                                    <label class="fcu-radio">
                                        <input type="radio" value="<?php echo esc_attr($type); ?>" x-model="currentOffer.offer_type" aria-describedby="<?php echo esc_attr('fcu-type-desc-' . $type); ?>">
                                        <?php echo esc_html($meta[0]); ?>
                                    </label>
                                    <p class="description fcu-choice-desc" id="<?php echo esc_attr('fcu-type-desc-' . $type); ?>"><?php echo esc_html($meta[1]); ?></p>
                                    <?php if ($type === 'volume_discount') : ?>
                                        <div class="fcu-sub-radios" x-show="currentOffer.offer_type === 'volume_discount'" role="radiogroup" aria-label="<?php esc_attr_e('Kind of volume discount', 'upsell-cross-sell-for-fluentcart'); ?>">
                                            <label class="fcu-radio">
                                                <input type="radio" value="quantity_breaks" x-model="currentOffer.volume_mode">
                                                <?php esc_html_e('Quantity breaks', 'upsell-cross-sell-for-fluentcart'); ?>
                                            </label>
                                            <label class="fcu-radio">
                                                <input type="radio" value="buy_x_get_y" x-model="currentOffer.volume_mode">
                                                <?php esc_html_e('Buy X get Y', 'upsell-cross-sell-for-fluentcart'); ?>
                                            </label>
                                        </div>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </div>

                            <div class="fcu-field-group" role="radiogroup" aria-labelledby="fcu-placement-heading">
                                <h2 id="fcu-placement-heading"><?php esc_html_e('Where it shows', 'upsell-cross-sell-for-fluentcart'); ?></h2>
                                <label class="fcu-radio">
                                    <input type="radio" value="product_page" x-model="currentOffer.placement">
                                    <?php esc_html_e('Product page', 'upsell-cross-sell-for-fluentcart'); ?>
                                </label>
                                <div class="fcu-sub-radios" x-show="currentOffer.placement === 'product_page'" role="radiogroup" aria-label="<?php esc_attr_e('Position on the product page', 'upsell-cross-sell-for-fluentcart'); ?>">
                                    <label class="fcu-radio">
                                        <input type="radio" value="after_content" x-model="currentOffer.product_position">
                                        <?php esc_html_e('Below the description', 'upsell-cross-sell-for-fluentcart'); ?>
                                    </label>
                                    <label class="fcu-radio">
                                        <input type="radio" value="after_buy" x-model="currentOffer.product_position">
                                        <?php esc_html_e('Below the Add to Cart buttons', 'upsell-cross-sell-for-fluentcart'); ?>
                                    </label>
                                </div>
                                <label class="fcu-radio">
                                    <input type="radio" value="post_purchase" x-model="currentOffer.placement">
                                    <?php esc_html_e('Post-purchase (thank-you page)', 'upsell-cross-sell-for-fluentcart'); ?>
                                </label>
                                <label class="fcu-radio">
                                    <input type="radio" value="custom" x-model="currentOffer.placement">
                                    <?php esc_html_e('Custom placement (only where you add its shortcode)', 'upsell-cross-sell-for-fluentcart'); ?>
                                </label>
                            </div>

                            <div class="fcu-field-group">
                                <label for="fcu-offer-name"><?php esc_html_e('Internal name', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                <input type="text" id="fcu-offer-name" x-model="currentOffer.name" class="regular-text" :aria-invalid="fieldError('name') ? 'true' : null" aria-describedby="fcu-error-name">
                                <?php $this->render_field_error('name'); ?>
                                <p class="description"><?php esc_html_e('Only you see this name.', 'upsell-cross-sell-for-fluentcart'); ?></p>
                            </div>

                            <?php // The shortcode matters most for a Custom placement, so it opens there. ?>
                            <details class="fcu-field-group fcu-design-section" :open="currentOffer.placement === 'custom'">
                                <summary><?php esc_html_e('Shortcode and priority', 'upsell-cross-sell-for-fluentcart'); ?></summary>
                                <p class="description" x-show="!currentOffer.id"><?php esc_html_e('Save the offer to get its shortcode.', 'upsell-cross-sell-for-fluentcart'); ?></p>
                                <div x-show="currentOffer.id">
                                    <p class="description" x-show="currentOffer.placement === 'custom'"><?php esc_html_e('This offer shows only where you add its shortcode: a product template, page, post or widget. On a product page it uses that product as the trigger.', 'upsell-cross-sell-for-fluentcart'); ?></p>
                                    <p class="description" x-show="currentOffer.placement !== 'custom'"><?php esc_html_e('You can also add this offer anywhere with its shortcode: in pages, posts, widgets or theme templates.', 'upsell-cross-sell-for-fluentcart'); ?></p>
                                    <div class="fcu-shortcode-box">
                                        <code x-text="'[upfluent_ups_offers id=&quot;' + currentOffer.id + '&quot;]'"></code>
                                        <button type="button" class="button button-small" @click="copyShortcode(currentOffer.id)"><?php esc_html_e('Copy', 'upsell-cross-sell-for-fluentcart'); ?></button>
                                    </div>
                                    <p class="description fcu-label-spaced">
                                        <?php esc_html_e('Or show all matching offers for a specific product:', 'upsell-cross-sell-for-fluentcart'); ?>
                                    </p>
                                    <div class="fcu-shortcode-box">
                                        <code x-text="currentOffer.placement === 'custom' ? '[upfluent_ups_offers product_id=&quot;123&quot; placement=&quot;custom&quot;]' : '[upfluent_ups_offers product_id=&quot;123&quot;]'"></code>
                                    </div>
                                    <p class="description fcu-label-spaced">
                                        <?php esc_html_e('PHP template usage:', 'upsell-cross-sell-for-fluentcart'); ?>
                                    </p>
                                    <div class="fcu-shortcode-box">
                                        <code x-text="'&lt;?php echo do_shortcode(\'[upfluent_ups_offers id=&quot;' + currentOffer.id + '&quot;]\'); ?&gt;'"></code>
                                    </div>
                                </div>

                                <label for="fcu-offer-priority" class="fcu-label-spaced"><?php esc_html_e('Priority', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                <input type="number" id="fcu-offer-priority" x-model="currentOffer.priority" min="1" max="100" class="small-text">
                                <p class="description"><?php esc_html_e('When several offers match a product, they are shown in this order, lowest number first.', 'upsell-cross-sell-for-fluentcart'); ?></p>
                            </details>

                            <?php $this->render_continue('offer'); ?>
                        </div>

                        <!-- PRODUCTS AND DISCOUNT TAB -->
                        <?php $this->open_tab_panel('offer'); ?>
                            <div class="fcu-field-group" role="radiogroup" aria-labelledby="fcu-trigger-heading">
                                <h2 id="fcu-trigger-heading"><?php esc_html_e('Show this offer on', 'upsell-cross-sell-for-fluentcart'); ?></h2>
                                <p class="description"><?php esc_html_e('Choose which product pages show this offer.', 'upsell-cross-sell-for-fluentcart'); ?></p>
                                <label class="fcu-radio">
                                    <input type="radio" value="all_products" x-model="currentOffer.trigger_mode">
                                    <?php esc_html_e('All products', 'upsell-cross-sell-for-fluentcart'); ?>
                                </label>
                                <label class="fcu-radio">
                                    <input type="radio" value="specific_products" x-model="currentOffer.trigger_mode">
                                    <?php esc_html_e('Specific products', 'upsell-cross-sell-for-fluentcart'); ?>
                                </label>
                                <label class="fcu-radio">
                                    <input type="radio" value="specific_collections" x-model="currentOffer.trigger_mode">
                                    <?php esc_html_e('Products in specific categories or brands', 'upsell-cross-sell-for-fluentcart'); ?>
                                </label>
                            </div>

                            <div class="fcu-field-group" x-show="currentOffer.trigger_mode === 'specific_collections'">
                                <label id="fcu-picker-collections-label"><?php esc_html_e('Categories and brands', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                <?php
                                $this->render_picker('collections', [
                                    'label_id'      => 'fcu-picker-collections-label',
                                    'search'        => __('Filter categories and brands…', 'upsell-cross-sell-for-fluentcart'),
                                    'list'          => __('Categories and brands', 'upsell-cross-sell-for-fluentcart'),
                                    'empty'         => __('No categories or brands found.', 'upsell-cross-sell-for-fluentcart'),
                                    'meta'          => "opt.taxonomy || ''",
                                    'server_search' => false,
                                    'error'         => 'trigger_collections',
                                ]);
                                ?>
                                <?php $this->render_field_error('trigger_collections'); ?>
                                <div class="fcu-selected-items">
                                    <template x-for="(cid, idx) in currentOffer.trigger_collections" :key="cid">
                                        <span class="fcu-tag">
                                            <span x-text="collectionLabel(cid)"></span>
                                            <button type="button" class="fcu-tag-remove" :aria-label="removeLabel(collectionLabel(cid))" @click="removePicked('collections', idx)"><span aria-hidden="true">&times;</span></button>
                                        </span>
                                    </template>
                                </div>
                            </div>

                            <div class="fcu-field-group" x-show="currentOffer.trigger_mode === 'specific_products'">
                                <label id="fcu-picker-trigger-label"><?php esc_html_e('Products that show this offer', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                <?php
                                $this->render_picker('trigger', [
                                    'label_id'      => 'fcu-picker-trigger-label',
                                    'search'        => __('Search products…', 'upsell-cross-sell-for-fluentcart'),
                                    'list'          => __('Products', 'upsell-cross-sell-for-fluentcart'),
                                    'empty'         => __('No products found.', 'upsell-cross-sell-for-fluentcart'),
                                    'meta'          => "opt.price ? formatCents(opt.price) : ''",
                                    'server_search' => true,
                                    'error'         => 'trigger_products',
                                ]);
                                ?>
                                <?php $this->render_field_error('trigger_products'); ?>
                                <div class="fcu-selected-items">
                                    <template x-for="(pid, idx) in currentOffer.trigger_products" :key="pid">
                                        <span class="fcu-tag">
                                            <span x-text="productLabel(pid)"></span>
                                            <span class="fcu-flag" x-show="triggerFlagLabel(pid)" x-text="triggerFlagLabel(pid)"></span>
                                            <button type="button" class="fcu-tag-remove" :aria-label="removeLabel(productLabel(pid))" @click="removePicked('trigger', idx)"><span aria-hidden="true">&times;</span></button>
                                        </span>
                                    </template>
                                </div>
                            </div>

                            <!-- Volume tiers (volume_discount only) -->
                            <div class="fcu-field-group" x-show="currentOffer.offer_type === 'volume_discount' && currentOffer.volume_mode === 'quantity_breaks'">
                                <h2><?php esc_html_e('Quantity breaks', 'upsell-cross-sell-for-fluentcart'); ?></h2>
                                <p class="description"><?php esc_html_e('Discount tiers for buying more of the product the widget is shown on.', 'upsell-cross-sell-for-fluentcart'); ?></p>
                                <div class="fcu-tiers">
                                    <div class="fcu-tier-row fcu-tier-row--head" aria-hidden="true">
                                        <span><?php esc_html_e('Qty', 'upsell-cross-sell-for-fluentcart'); ?></span>
                                        <span><?php esc_html_e('Discount %', 'upsell-cross-sell-for-fluentcart'); ?></span>
                                        <span><?php esc_html_e('Label', 'upsell-cross-sell-for-fluentcart'); ?></span>
                                        <span><?php esc_html_e('Popular', 'upsell-cross-sell-for-fluentcart'); ?></span>
                                        <span></span>
                                    </div>
                                    <template x-for="(tier, idx) in currentOffer.volume_tiers" :key="idx">
                                        <div class="fcu-tier-row">
                                            <input type="number" x-model.number="tier.qty" min="1" max="99" :aria-label="tierFieldLabel('tierQty', idx)">
                                            <input type="number" x-model.number="tier.discount" min="0" max="100" step="0.5" :aria-label="tierFieldLabel('tierDiscount', idx)">
                                            <input type="text" x-model="tier.label" placeholder="<?php esc_attr_e('e.g. Double', 'upsell-cross-sell-for-fluentcart'); ?>" :aria-label="tierFieldLabel('tierLabel', idx)">
                                            <input type="checkbox" x-model="tier.popular" :aria-label="tierFieldLabel('tierPopular', idx)">
                                            <button type="button" class="fcu-tag-remove" :aria-label="tierFieldLabel('removeTier', idx)" @click="removeTier(idx)"><span aria-hidden="true">&times;</span></button>
                                        </div>
                                    </template>
                                </div>
                                <button type="button" class="button" id="fcu-add-tier" @click="addTier()" x-show="currentOffer.volume_tiers.length < 6" aria-describedby="fcu-error-volume_tiers"><?php esc_html_e('+ Add tier', 'upsell-cross-sell-for-fluentcart'); ?></button>
                                <?php $this->render_field_error('volume_tiers'); ?>
                            </div>

                            <div class="fcu-field-group" x-show="currentOffer.offer_type === 'volume_discount' && currentOffer.volume_mode === 'buy_x_get_y'">
                                <h2><?php esc_html_e('Buy X get Y', 'upsell-cross-sell-for-fluentcart'); ?></h2>
                                <label for="fcu-volume-buy"><?php esc_html_e('Buy quantity (paid)', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                <input type="number" id="fcu-volume-buy" x-model.number="currentOffer.volume_buy_qty" min="1" max="99" class="small-text">
                                <label for="fcu-volume-get" class="fcu-label-spaced"><?php esc_html_e('Get quantity (free)', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                <input type="number" id="fcu-volume-get" x-model.number="currentOffer.volume_get_qty" min="1" max="99" class="small-text">
                            </div>

                            <div class="fcu-field-group" x-show="currentOffer.offer_type !== 'volume_discount'">
                                <h2 id="fcu-picker-offer-label"><?php esc_html_e('Products to offer', 'upsell-cross-sell-for-fluentcart'); ?></h2>
                                <p class="description"><?php esc_html_e('Products to recommend. A product marked as not shown is left out of the offer in your store.', 'upsell-cross-sell-for-fluentcart'); ?></p>
                                <?php
                                $this->render_picker('offer', [
                                    'label_id'      => 'fcu-picker-offer-label',
                                    'search'        => __('Search products…', 'upsell-cross-sell-for-fluentcart'),
                                    'list'          => __('Products', 'upsell-cross-sell-for-fluentcart'),
                                    'empty'         => __('No products found.', 'upsell-cross-sell-for-fluentcart'),
                                    'meta'          => "opt.price ? formatCents(opt.price) : ''",
                                    'server_search' => true,
                                    'error'         => 'offer_products',
                                ]);
                                ?>
                                <?php $this->render_field_error('offer_products'); ?>
                                <div class="fcu-offer-products-list">
                                    <template x-for="(item, idx) in currentOffer.offer_products" :key="idx">
                                        <div class="fcu-offer-product-row">
                                            <span x-text="item.label || ('#' + item.product_id)"></span>
                                            <span class="fcu-flag" x-show="flagLabel(item.product_id)" x-text="flagLabel(item.product_id)"></span>
                                            <button type="button" class="fcu-tag-remove" :aria-label="removeLabel(item.label || ('#' + item.product_id))" @click="removePicked('offer', idx)"><span aria-hidden="true">&times;</span></button>
                                        </div>
                                    </template>
                                </div>
                            </div>

                            <div class="fcu-field-group" x-show="['frequently_bought_together', 'product_add_on'].includes(currentOffer.offer_type)">
                                <h2><?php esc_html_e('Options', 'upsell-cross-sell-for-fluentcart'); ?></h2>
                                <label class="fcu-checkbox">
                                    <input type="checkbox" x-model="currentOffer.hide_if_in_cart">
                                    <?php esc_html_e('Hide products already in cart', 'upsell-cross-sell-for-fluentcart'); ?>
                                </label>
                                <label class="fcu-checkbox" x-show="currentOffer.offer_type === 'frequently_bought_together'">
                                    <input type="checkbox" x-model="currentOffer.preselect_items">
                                    <?php esc_html_e('Preselect bundle items', 'upsell-cross-sell-for-fluentcart'); ?>
                                </label>
                                <label class="fcu-checkbox">
                                    <input type="checkbox" x-model="currentOffer.show_quantity_picker">
                                    <?php esc_html_e('Show quantity picker', 'upsell-cross-sell-for-fluentcart'); ?>
                                </label>
                            </div>

                            <div class="fcu-field-group" x-show="currentOffer.offer_type !== 'volume_discount'">
                                <h2><?php esc_html_e('Discount', 'upsell-cross-sell-for-fluentcart'); ?></h2>
                                <label for="fcu-discount-type"><?php esc_html_e('Discount type', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                <select id="fcu-discount-type" x-model="currentOffer.discount_type" class="regular-text">
                                    <option value="none"><?php esc_html_e('No discount', 'upsell-cross-sell-for-fluentcart'); ?></option>
                                    <option value="percentage"><?php esc_html_e('Percentage', 'upsell-cross-sell-for-fluentcart'); ?></option>
                                    <option value="fixed" x-show="!['cross_sell', 'product_add_on'].includes(currentOffer.offer_type)"><?php esc_html_e('Fixed amount', 'upsell-cross-sell-for-fluentcart'); ?></option>
                                </select>
                            </div>

                            <div class="fcu-field-group" x-show="currentOffer.offer_type !== 'volume_discount' && currentOffer.discount_type !== 'none'">
                                <label for="fcu-discount-value"><?php esc_html_e('Discount value', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                <input type="number" id="fcu-discount-value" x-model="currentOffer.discount_value" min="0" :step="currentOffer.discount_type === 'fixed' ? currencyStep() : '0.01'" class="small-text" :aria-invalid="fieldError('discount_value') ? 'true' : null" aria-describedby="fcu-error-discount_value">
                                <span x-text="currentOffer.discount_type === 'percentage' ? '%' : currencyUnit()"></span>
                                <?php $this->render_field_error('discount_value'); ?>
                                <p class="description" x-show="currentOffer.discount_type === 'fixed'"><?php esc_html_e('Amount off the bundle, in your store currency.', 'upsell-cross-sell-for-fluentcart'); ?></p>

                                <?php // A fixed amount and quantities: once per bundle, or once per complete set. ?>
                                <div x-show="showsFixedMode()" class="fcu-label-spaced" role="radiogroup" aria-labelledby="fcu-fixed-mode-label">
                                    <label id="fcu-fixed-mode-label"><?php esc_html_e('Give the amount', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                    <label class="fcu-radio">
                                        <input type="radio" value="bundle" x-model="currentOffer.fixed_discount_mode">
                                        <?php esc_html_e('Once for the whole bundle', 'upsell-cross-sell-for-fluentcart'); ?>
                                    </label>
                                    <label class="fcu-radio">
                                        <input type="radio" value="set" x-model="currentOffer.fixed_discount_mode">
                                        <?php esc_html_e('For each complete set', 'upsell-cross-sell-for-fluentcart'); ?>
                                    </label>
                                    <p class="description"><?php esc_html_e('This decides what happens when a shopper buys more than one of each product.', 'upsell-cross-sell-for-fluentcart'); ?> <span x-text="fixedModeExample()"></span></p>
                                </div>

                                <label for="fcu-discount-label" class="fcu-label-spaced"><?php esc_html_e('Discount label', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                <input type="text" id="fcu-discount-label" x-model="currentOffer.discount_label" class="regular-text" :placeholder="defaultCopy('discount_label') || strings.discountLabelExample">
                                <p class="description"><?php esc_html_e('Chip shown next to discounted prices. Use {discount} for the amount.', 'upsell-cross-sell-for-fluentcart'); ?></p>

                                <label class="fcu-label-spaced" for="fcu-discount-name"><?php esc_html_e('Discount name (internal)', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                <input type="text" id="fcu-discount-name" x-model="currentOffer.discount_name" class="regular-text" placeholder="<?php esc_attr_e('e.g. Holiday bundle 10%', 'upsell-cross-sell-for-fluentcart'); ?>">
                                <p class="description"><?php esc_html_e('For internal use only: a label to help you recognise this discount. Customers never see it.', 'upsell-cross-sell-for-fluentcart'); ?></p>

                                <label class="fcu-checkbox fcu-label-spaced">
                                    <input type="checkbox" :checked="currentOffer.limit_discount_qty > 0" @change="currentOffer.limit_discount_qty = $event.target.checked ? 1 : 0">
                                    <?php esc_html_e('Limit the discounted quantity', 'upsell-cross-sell-for-fluentcart'); ?>
                                </label>
                                <?php
                                /* translators: %s: a number field for the units. Keep %s where the number belongs. */
                                $limit_parts = preg_split('/%(?:\d+\$)?s/', __('Discount at most %s units of each product', 'upsell-cross-sell-for-fluentcart'), 2);
                                ?>
                                <p x-show="currentOffer.limit_discount_qty > 0" class="fcu-indent fcu-inline-field">
                                    <span><?php echo esc_html($limit_parts[0]); ?></span>
                                    <input type="number" x-model.number="currentOffer.limit_discount_qty" min="1" max="99" class="small-text"
                                           aria-label="<?php esc_attr_e('Most discounted units of each product', 'upsell-cross-sell-for-fluentcart'); ?>">
                                    <span><?php echo esc_html($limit_parts[1] ?? ''); ?></span>
                                </p>

                                <div class="fcu-label-spaced" role="radiogroup" aria-labelledby="fcu-apply-label">
                                    <label id="fcu-apply-label"><?php esc_html_e('Apply discount', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                    <label class="fcu-radio">
                                        <input type="radio" value="always" x-model="currentOffer.apply_discount">
                                        <?php esc_html_e('Always', 'upsell-cross-sell-for-fluentcart'); ?>
                                    </label>
                                    <label class="fcu-radio">
                                        <input type="radio" value="trigger_in_cart" x-model="currentOffer.apply_discount">
                                        <?php esc_html_e('Only when that product is in the cart', 'upsell-cross-sell-for-fluentcart'); ?>
                                    </label>
                                </div>

                                <template x-if="currentOffer.offer_type === 'frequently_bought_together'">
                                    <div class="fcu-label-spaced" role="group" aria-labelledby="fcu-bundle-rules-label">
                                        <label id="fcu-bundle-rules-label"><?php esc_html_e('Bundle rules', 'upsell-cross-sell-for-fluentcart'); ?></label>

                                        <label class="fcu-checkbox">
                                            <input type="checkbox" x-model="currentOffer.require_upsell_item">
                                            <?php esc_html_e('Require at least one added product for the discount', 'upsell-cross-sell-for-fluentcart'); ?>
                                        </label>
                                        <p class="description fcu-indent"><?php esc_html_e('Without this, a shopper can uncheck every suggested product and still claim the bundle discount on this product alone.', 'upsell-cross-sell-for-fluentcart'); ?></p>

                                        <label class="fcu-checkbox fcu-label-spaced">
                                            <input type="checkbox" x-model="currentOffer.discount_trigger_item">
                                            <?php esc_html_e('Also discount the product being viewed', 'upsell-cross-sell-for-fluentcart'); ?>
                                        </label>
                                        <p class="description fcu-indent"><?php esc_html_e('Uncheck to charge full price for the product being viewed and discount only the added products.', 'upsell-cross-sell-for-fluentcart'); ?></p>
                                    </div>
                                </template>
                            </div>

                            <?php $this->render_continue('text'); ?>
                        </div>

                        <!-- TEXT TAB: the words shoppers read. Blank uses the default shown
                             in the field, in the store's language (Offer::default_copy()). -->
                        <?php $this->open_tab_panel('text'); ?>
                            <p class="description fcu-field-group"><?php esc_html_e('A field left blank uses the text shown in it, in your site language. A blank badge shows no badge.', 'upsell-cross-sell-for-fluentcart'); ?></p>

                            <div class="fcu-field-group">
                                <label for="fcu-offer-title"><?php esc_html_e('Heading shown to shoppers', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                <input type="text" id="fcu-offer-title" x-model="currentOffer.title" class="regular-text" :placeholder="defaultCopy('title')">
                            </div>

                            <div class="fcu-field-group">
                                <label for="fcu-offer-badge"><?php esc_html_e('Badge', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                <input type="text" id="fcu-offer-badge" x-model="currentOffer.badge_text" class="regular-text" :placeholder="defaultCopy('badge_text') || strings.badgeExample">
                            </div>

                            <div class="fcu-field-group" x-show="['frequently_bought_together', 'volume_discount'].includes(currentOffer.offer_type)">
                                <label for="fcu-offer-button"><?php esc_html_e('Button text', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                <input type="text" id="fcu-offer-button" x-model="currentOffer.button_text" class="regular-text" :placeholder="defaultCopy('button_text')">
                                <p class="description"><?php esc_html_e('{total} is the price with the discount, {compared_at} the price without it.', 'upsell-cross-sell-for-fluentcart'); ?></p>
                            </div>

                            <?php // The post-purchase widget has its own per-view timer instead. ?>
                            <div class="fcu-field-group" x-show="!isPostPurchaseWidget()">
                                <label class="fcu-checkbox">
                                    <input type="checkbox" x-model="currentOffer.countdown_enabled">
                                    <?php esc_html_e('Countdown timer', 'upsell-cross-sell-for-fluentcart'); ?>
                                </label>
                                <div x-show="currentOffer.countdown_enabled" class="fcu-indent">
                                    <label for="fcu-countdown-minutes"><?php esc_html_e('Countdown length (minutes)', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                    <input type="number" id="fcu-countdown-minutes" x-model="currentOffer.countdown_minutes" min="1" max="10080" class="small-text">
                                    <p class="description"><?php esc_html_e('The timer starts when each visitor first sees the offer, and the offer hides when it reaches zero.', 'upsell-cross-sell-for-fluentcart'); ?></p>

                                    <?php
                                    /* translators: %s: a number field for the days. Keep %s where the number belongs. */
                                    $cooloff_parts = preg_split('/%(?:\d+\$)?s/', __('Offer returns after %s days', 'upsell-cross-sell-for-fluentcart'), 2);
                                    ?>
                                    <p class="fcu-inline-field fcu-label-spaced">
                                        <span><?php echo esc_html($cooloff_parts[0]); ?></span>
                                        <input type="number" x-model.number="currentOffer.countdown_cooloff_days" min="0" max="365" step="1" class="small-text"
                                               aria-label="<?php esc_attr_e('Days before the offer returns', 'upsell-cross-sell-for-fluentcart'); ?>">
                                        <span><?php echo esc_html($cooloff_parts[1] ?? ''); ?></span>
                                    </p>
                                    <p class="description"><?php esc_html_e('After the countdown ends, the offer stays hidden from that visitor for this many days. Then it can show again with a new countdown. 0 lets it restart at once.', 'upsell-cross-sell-for-fluentcart'); ?></p>
                                </div>
                            </div>

                            <p class="description fcu-field-group" x-show="currentOffer.placement === 'post_purchase' && !isPostPurchaseWidget()">
                                <?php esc_html_e('On the thank-you page this offer type shows its usual widget. The post-purchase headline, bullets and buttons belong to Frequently bought together offers.', 'upsell-cross-sell-for-fluentcart'); ?>
                            </p>

                            <div class="fcu-field-group" x-show="isPostPurchaseWidget()">
                                <h2><?php esc_html_e('Post-purchase offer', 'upsell-cross-sell-for-fluentcart'); ?></h2>
                                <p class="description">
                                    <?php esc_html_e('Shown on the thank-you page, after payment. The order is already confirmed, so declining or letting the timer run out changes nothing — it simply hides the offer.', 'upsell-cross-sell-for-fluentcart'); ?>
                                    <?php esc_html_e('Left blank, the headline uses the heading above and the accept button uses the button text.', 'upsell-cross-sell-for-fluentcart'); ?>
                                </p>

                                <label for="fcu-pp-headline" class="fcu-label-spaced"><?php esc_html_e('Headline', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                <input type="text" id="fcu-pp-headline" x-model="currentOffer.pp_headline" class="large-text" :placeholder="currentOffer.title || defaultCopy('pp_headline')">

                                <label for="fcu-pp-subheadline" class="fcu-label-spaced"><?php esc_html_e('Sub-headline', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                <input type="text" id="fcu-pp-subheadline" x-model="currentOffer.pp_subheadline" class="large-text">

                                <label for="fcu-pp-description" class="fcu-label-spaced"><?php esc_html_e('Description', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                <textarea id="fcu-pp-description" x-model="currentOffer.pp_description" class="large-text" rows="3" placeholder="<?php esc_attr_e('A sentence or two on why this belongs with what they just bought.', 'upsell-cross-sell-for-fluentcart'); ?>"></textarea>
                                <p class="description"><?php esc_html_e('Basic formatting (bold, links, line breaks) is allowed.', 'upsell-cross-sell-for-fluentcart'); ?></p>

                                <label for="fcu-pp-bullets" class="fcu-label-spaced"><?php esc_html_e('Benefit bullets', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                <textarea id="fcu-pp-bullets" x-model="currentOffer.pp_bullets_text" class="large-text" rows="4" placeholder="<?php esc_attr_e("Ships with your original order&#10;Free returns for 30 days", 'upsell-cross-sell-for-fluentcart'); ?>"></textarea>
                                <p class="description"><?php esc_html_e('One per line. Up to 6 — past that the offer stops being scannable.', 'upsell-cross-sell-for-fluentcart'); ?></p>

                                <label for="fcu-pp-accept" class="fcu-label-spaced"><?php esc_html_e('Accept button', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                <input type="text" id="fcu-pp-accept" x-model="currentOffer.pp_accept_text" class="regular-text" :placeholder="currentOffer.button_text || defaultCopy('pp_accept_text')">
                                <p class="description"><?php esc_html_e('Supports {total} and {compared_at}.', 'upsell-cross-sell-for-fluentcart'); ?></p>

                                <label for="fcu-pp-decline" class="fcu-label-spaced"><?php esc_html_e('Decline link', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                <input type="text" id="fcu-pp-decline" x-model="currentOffer.pp_decline_text" class="regular-text">
                                <p class="description"><?php esc_html_e('Leave blank to hide the link. An easy way out reliably beats no way out.', 'upsell-cross-sell-for-fluentcart'); ?></p>

                                <label class="fcu-checkbox fcu-label-spaced">
                                    <input type="checkbox" x-model="currentOffer.pp_timer_enabled">
                                    <?php esc_html_e('Show a countdown on this offer', 'upsell-cross-sell-for-fluentcart'); ?>
                                </label>
                                <div x-show="currentOffer.pp_timer_enabled" class="fcu-indent">
                                    <input type="number" x-model.number="currentOffer.pp_timer_seconds" min="30" max="3600" step="30" class="small-text"
                                           aria-label="<?php esc_attr_e('Countdown length in seconds', 'upsell-cross-sell-for-fluentcart'); ?>">
                                    <span class="description" aria-hidden="true"><?php esc_html_e('seconds (30–3600)', 'upsell-cross-sell-for-fluentcart'); ?></span>

                                    <div class="fcu-label-spaced" role="radiogroup" aria-labelledby="fcu-pp-expire-label">
                                        <label id="fcu-pp-expire-label"><?php esc_html_e('When it reaches zero', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                        <label class="fcu-radio">
                                            <input type="radio" value="hide" x-model="currentOffer.pp_expire_action">
                                            <?php esc_html_e('Hide the offer', 'upsell-cross-sell-for-fluentcart'); ?>
                                        </label>
                                        <label class="fcu-radio">
                                            <input type="radio" value="stay" x-model="currentOffer.pp_expire_action">
                                            <?php esc_html_e('Leave it visible', 'upsell-cross-sell-for-fluentcart'); ?>
                                        </label>
                                    </div>
                                    <p class="description"><?php esc_html_e('The countdown restarts on every view — it is not remembered between visits.', 'upsell-cross-sell-for-fluentcart'); ?></p>
                                </div>
                            </div>

                            <?php $this->render_continue('design'); ?>
                        </div>

                        <!-- DESIGN TAB -->
                        <?php $this->open_tab_panel('design'); ?>
                            <div class="fcu-field-group">
                                <h2 id="fcu-style-heading"><?php esc_html_e('Style', 'upsell-cross-sell-for-fluentcart'); ?></h2>
                                <div class="fcu-skins" role="group" aria-labelledby="fcu-style-heading">
                                    <?php foreach (Offer::get_template_choices() as $slug => $meta) : ?>
                                        <button type="button"
                                                class="fcu-skin"
                                                :class="{ 'is-active': currentOffer.design.template === '<?php echo esc_attr($slug); ?>' }"
                                                :aria-pressed="currentOffer.design.template === '<?php echo esc_attr($slug); ?>'"
                                                @click="applyTemplate('<?php echo esc_js($slug); ?>')">
                                            <span class="fcu-skin__chip fcu-skin__chip--<?php echo esc_attr($slug); ?>" aria-hidden="true"></span>
                                            <span class="fcu-skin__name"><?php echo esc_html($meta[0]); ?></span>
                                        </button>
                                    <?php endforeach; ?>
                                </div>
                                <p class="description" x-text="templateHint()"></p>
                                <?php // Picking the selected style again changes nothing; this is the reset. ?>
                                <button type="button" class="button-link fcu-link-btn" @click="resetDesign()" :disabled="!templateIsCustomised()"><?php esc_html_e('Reset design to this style', 'upsell-cross-sell-for-fluentcart'); ?></button>

                            </div><!-- /Style: the skin picker is its own group -->

                            <?php // Layout, size and spacing are structural, not cosmetic, so they stay
                                  // OUTSIDE the !templateIsTheme() wrapper: an Adopt theme offer emits
                                  // no colours but still takes its arrangement, width and spacing. ?>
                            <div class="fcu-field-group" x-show="currentOffer.offer_type === 'frequently_bought_together'">
                                <h2 id="fcu-layout-heading"><?php esc_html_e('Layout', 'upsell-cross-sell-for-fluentcart'); ?></h2>
                                <div class="fcu-skins" role="group" aria-labelledby="fcu-layout-heading">
                                    <?php foreach (Offer::get_layout_choices() as $slug => $meta) : ?>
                                        <button type="button"
                                                class="fcu-skin"
                                                :class="{ 'is-active': designLayout() === '<?php echo esc_attr($slug); ?>' }"
                                                :aria-pressed="designLayout() === '<?php echo esc_attr($slug); ?>'"
                                                @click="currentOffer.design.layout = '<?php echo esc_js($slug); ?>'">
                                            <span class="fcu-skin__chip fcu-skin__chip--layout-<?php echo esc_attr($slug); ?>" aria-hidden="true"></span>
                                            <span class="fcu-skin__name"><?php echo esc_html($meta[0]); ?></span>
                                        </button>
                                    <?php endforeach; ?>
                                </div>
                                <p class="description" x-text="layoutHint()"></p>

                                <div x-show="designLayout() === 'amazon'" class="fcu-label-spaced">
                                    <label class="fcu-checkbox">
                                        <input type="checkbox"
                                               :checked="currentOffer.design.az_start_open === 'open'"
                                               @change="currentOffer.design.az_start_open = $event.target.checked ? 'open' : 'closed'">
                                        <?php esc_html_e('Open the item checklist by default', 'upsell-cross-sell-for-fluentcart'); ?>
                                    </label>
                                    <p class="description"><?php esc_html_e('Closed by default: the shopper opens it with the chevron beside the price.', 'upsell-cross-sell-for-fluentcart'); ?></p>
                                </div>
                            </div>

                            <details class="fcu-field-group fcu-design-section" open>
                                <summary><?php esc_html_e('Size and spacing', 'upsell-cross-sell-for-fluentcart'); ?></summary>
                                <label class="fcu-radio">
                                    <input type="radio" value="full" x-model="currentOffer.design.width_mode">
                                    <?php esc_html_e('Full width (fills the space it is placed in)', 'upsell-cross-sell-for-fluentcart'); ?>
                                </label>
                                <label class="fcu-radio">
                                    <input type="radio" value="fixed" x-model="currentOffer.design.width_mode">
                                    <?php esc_html_e('Fixed width', 'upsell-cross-sell-for-fluentcart'); ?>
                                </label>
                                <div x-show="currentOffer.design.width_mode === 'fixed'" class="fcu-indent fcu-design-inline">
                                    <span class="fcu-design-size__row">
                                        <input type="number" aria-label="<?php esc_attr_e('Width', 'upsell-cross-sell-for-fluentcart'); ?>" x-model.number="currentOffer.design.width" min="200" max="2000">
                                        <span class="fcu-design-size__unit">px</span>
                                    </span>
                                    <select x-model="currentOffer.design.align" aria-label="<?php esc_attr_e('Alignment', 'upsell-cross-sell-for-fluentcart'); ?>">
                                        <option value="left"><?php esc_html_e('Left', 'upsell-cross-sell-for-fluentcart'); ?></option>
                                        <option value="center"><?php esc_html_e('Centre', 'upsell-cross-sell-for-fluentcart'); ?></option>
                                        <option value="right"><?php esc_html_e('Right', 'upsell-cross-sell-for-fluentcart'); ?></option>
                                    </select>
                                </div>
                                <p class="description fcu-label-spaced"><?php esc_html_e('Never wider than the space it is placed in. On narrow screens it shrinks to fit.', 'upsell-cross-sell-for-fluentcart'); ?></p>
                                <p class="description" x-show="isPostPurchaseWidget() && currentOffer.design.width_mode !== 'fixed'"><?php esc_html_e('On the thank-you page a full-width offer is at most 480px wide. Choose a fixed width for another size.', 'upsell-cross-sell-for-fluentcart'); ?></p>

                                <table class="fcu-spacing">
                                    <caption class="screen-reader-text"><?php esc_html_e('Margin and padding in pixels: top, right, bottom, left', 'upsell-cross-sell-for-fluentcart'); ?></caption>
                                    <thead>
                                        <tr>
                                            <th scope="col"></th>
                                            <th scope="col"><?php esc_html_e('Margin (outside)', 'upsell-cross-sell-for-fluentcart'); ?></th>
                                            <th scope="col"><?php esc_html_e('Padding (inside)', 'upsell-cross-sell-for-fluentcart'); ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php
                                        $spacing_labels = [
                                            'wrap' => __('Whole offer', 'upsell-cross-sell-for-fluentcart'),
                                            'head' => __('Title row', 'upsell-cross-sell-for-fluentcart'),
                                            'badge' => __('Offer badge', 'upsell-cross-sell-for-fluentcart'),
                                            'timer' => __('Countdown', 'upsell-cross-sell-for-fluentcart'),
                                            'rows' => __('Each product', 'upsell-cross-sell-for-fluentcart'),
                                            'btn' => __('Buttons', 'upsell-cross-sell-for-fluentcart'),
                                        ];
                                        $side_labels = [__('Top', 'upsell-cross-sell-for-fluentcart'), __('Right', 'upsell-cross-sell-for-fluentcart'), __('Bottom', 'upsell-cross-sell-for-fluentcart'), __('Left', 'upsell-cross-sell-for-fluentcart')];
                                        $prop_labels = ['margin' => __('Margin', 'upsell-cross-sell-for-fluentcart'), 'padding' => __('Padding', 'upsell-cross-sell-for-fluentcart')];
                                        foreach (Offer::SPACING_ELEMENTS as $el) :
                                            ?>
                                            <tr x-show="spacingApplies('<?php echo esc_js($el); ?>')">
                                                <th scope="row"><?php echo esc_html($spacing_labels[$el]); ?></th>
                                                <?php foreach (['margin', 'padding'] as $prop) : ?>
                                                    <td data-label="<?php echo esc_attr($prop_labels[$prop]); ?>">
                                                        <span class="fcu-spacing__box">
                                                            <?php foreach ($side_labels as $i => $side) : ?>
                                                                <input type="number" min="0" max="200" placeholder="&ndash;"
                                                                       title="<?php echo esc_attr($side); ?>"
                                                                       aria-label="<?php
                                                                           /* translators: 1: part of the offer, e.g. Title row; 2: Margin or Padding; 3: Top, Right, Bottom or Left */
                                                                           echo esc_attr(sprintf(__('%1$s, %2$s, %3$s', 'upsell-cross-sell-for-fluentcart'), $spacing_labels[$el], $prop_labels[$prop], $side));
                                                                       ?>"
                                                                       x-model="currentOffer.design.<?php echo esc_attr($el . '_' . $prop); ?>[<?php echo (int) $i; ?>]">
                                                            <?php endforeach; ?>
                                                        </span>
                                                    </td>
                                                <?php endforeach; ?>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                                <p class="description"><?php esc_html_e('Pixels, in the order top, right, bottom, left. Leave a box empty to keep the default.', 'upsell-cross-sell-for-fluentcart'); ?></p>
                            </details>

                            <?php // Grouped into collapsible sections so the preview stays in view;
                                  // the most-edited group starts open. ?>
                            <div x-show="!templateIsTheme()">
                            <details class="fcu-field-group fcu-design-section" open>
                                <summary><?php esc_html_e('Background and border', 'upsell-cross-sell-for-fluentcart'); ?></summary>
                                <label class="fcu-radio">
                                    <input type="radio" value="single" x-model="currentOffer.design.bg_type">
                                    <?php esc_html_e('Single color background', 'upsell-cross-sell-for-fluentcart'); ?>
                                </label>
                                <div x-show="currentOffer.design.bg_type === 'single'" class="fcu-indent">
                                    <?php $this->design_color_field('bg_color', '', __('Background color', 'upsell-cross-sell-for-fluentcart')); ?>
                                </div>
                                <label class="fcu-radio">
                                    <input type="radio" value="gradient" x-model="currentOffer.design.bg_type">
                                    <?php esc_html_e('Gradient background', 'upsell-cross-sell-for-fluentcart'); ?>
                                </label>
                                <div x-show="currentOffer.design.bg_type === 'gradient'" class="fcu-indent">
                                    <?php $this->design_color_field('bg_gradient_start', __('Start', 'upsell-cross-sell-for-fluentcart')); ?>
                                    <?php $this->design_color_field('bg_gradient_end', __('End', 'upsell-cross-sell-for-fluentcart')); ?>
                                </div>

                                <?php $this->design_size_field('corner_radius', __('Corner radius', 'upsell-cross-sell-for-fluentcart')); ?>

                                <label class="fcu-label-spaced"><?php esc_html_e('Border size and color', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                <div class="fcu-design-inline">
                                    <?php $this->design_size_field('border_size', '', __('Border size', 'upsell-cross-sell-for-fluentcart')); ?>
                                    <?php $this->design_color_field('border_color', '', __('Border color', 'upsell-cross-sell-for-fluentcart')); ?>
                                </div>
                            </details>

                            <details class="fcu-field-group fcu-design-section" open>
                                <summary><?php esc_html_e('Button', 'upsell-cross-sell-for-fluentcart'); ?></summary>
                                <?php $this->design_color_field('button_color', __('Button color', 'upsell-cross-sell-for-fluentcart')); ?>
                                <label class="fcu-label-spaced"><?php esc_html_e('Button text size and color', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                <div class="fcu-design-inline">
                                    <?php $this->design_size_field('button_text_size', '', __('Button text size', 'upsell-cross-sell-for-fluentcart')); ?>
                                    <?php $this->design_color_field('button_text_color', '', __('Button text color', 'upsell-cross-sell-for-fluentcart')); ?>
                                </div>
                                <?php $this->design_size_field('button_radius', __('Corner radius', 'upsell-cross-sell-for-fluentcart')); ?>
                            </details>

                            <details class="fcu-field-group fcu-design-section">
                                <summary><?php esc_html_e('Typography', 'upsell-cross-sell-for-fluentcart'); ?></summary>
                                <?php
                                // key => [group label, size field name, color field name]
                                $typo = [
                                    'title'         => [__('Title size and color', 'upsell-cross-sell-for-fluentcart'), __('Title size', 'upsell-cross-sell-for-fluentcart'), __('Title color', 'upsell-cross-sell-for-fluentcart')],
                                    'product_title' => [__('Product title size and color', 'upsell-cross-sell-for-fluentcart'), __('Product title size', 'upsell-cross-sell-for-fluentcart'), __('Product title color', 'upsell-cross-sell-for-fluentcart')],
                                    'variant'       => [__('Product variant size and color', 'upsell-cross-sell-for-fluentcart'), __('Product variant size', 'upsell-cross-sell-for-fluentcart'), __('Product variant color', 'upsell-cross-sell-for-fluentcart')],
                                    'price'         => [__('Product price size and color', 'upsell-cross-sell-for-fluentcart'), __('Product price size', 'upsell-cross-sell-for-fluentcart'), __('Product price color', 'upsell-cross-sell-for-fluentcart')],
                                    'sale_price'    => [__('Discounted price size and color', 'upsell-cross-sell-for-fluentcart'), __('Discounted price size', 'upsell-cross-sell-for-fluentcart'), __('Discounted price color', 'upsell-cross-sell-for-fluentcart')],
                                ];
                                foreach ($typo as $key => $names) : ?>
                                    <label class="fcu-label-spaced"><?php echo esc_html($names[0]); ?></label>
                                    <div class="fcu-design-inline">
                                        <?php $this->design_size_field($key . '_size', '', $names[1]); ?>
                                        <?php $this->design_color_field($key . '_color', '', $names[2]); ?>
                                    </div>
                                <?php endforeach; ?>
                            </details>

                            <details class="fcu-field-group fcu-design-section">
                                <summary><?php esc_html_e('Offer badge', 'upsell-cross-sell-for-fluentcart'); ?></summary>
                                <?php $this->design_color_field('badge_bg', __('Background color', 'upsell-cross-sell-for-fluentcart')); ?>
                                <label class="fcu-label-spaced"><?php esc_html_e('Text size and color', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                <div class="fcu-design-inline">
                                    <?php $this->design_size_field('badge_text_size', '', __('Badge text size', 'upsell-cross-sell-for-fluentcart')); ?>
                                    <?php $this->design_color_field('badge_text_color', '', __('Badge text color', 'upsell-cross-sell-for-fluentcart')); ?>
                                </div>
                                <div class="fcu-design-grid fcu-label-spaced">
                                    <?php $this->design_size_field('badge_border_size', __('Border size', 'upsell-cross-sell-for-fluentcart')); ?>
                                    <?php $this->design_size_field('badge_radius', __('Corner radius', 'upsell-cross-sell-for-fluentcart')); ?>
                                </div>
                                <?php $this->design_color_field('badge_border_color', __('Border color', 'upsell-cross-sell-for-fluentcart')); ?>
                            </details>

                            <details class="fcu-field-group fcu-design-section">
                                <summary><?php esc_html_e('Discount label', 'upsell-cross-sell-for-fluentcart'); ?></summary>
                                <?php $this->design_color_field('label_bg', __('Background color', 'upsell-cross-sell-for-fluentcart')); ?>
                                <label class="fcu-label-spaced"><?php esc_html_e('Text size and color', 'upsell-cross-sell-for-fluentcart'); ?></label>
                                <div class="fcu-design-inline">
                                    <?php $this->design_size_field('label_text_size', '', __('Discount label text size', 'upsell-cross-sell-for-fluentcart')); ?>
                                    <?php $this->design_color_field('label_text_color', '', __('Discount label text color', 'upsell-cross-sell-for-fluentcart')); ?>
                                </div>
                                <div class="fcu-design-grid fcu-label-spaced">
                                    <?php $this->design_size_field('label_border_size', __('Border size', 'upsell-cross-sell-for-fluentcart')); ?>
                                    <?php $this->design_size_field('label_radius', __('Corner radius', 'upsell-cross-sell-for-fluentcart')); ?>
                                </div>
                                <?php $this->design_color_field('label_border_color', __('Border color', 'upsell-cross-sell-for-fluentcart')); ?>
                            </details>

                            <details class="fcu-field-group fcu-design-section">
                                <summary><?php esc_html_e('Checkbox', 'upsell-cross-sell-for-fluentcart'); ?></summary>
                                <?php $this->design_color_field('checkbox_color', __('Checkbox color', 'upsell-cross-sell-for-fluentcart')); ?>
                            </details>

                            </div><!-- /!templateIsTheme -->
                        </div>

                        <!-- Save bar, with the result of the last action right beside it.
                             A draft saves as a draft or publishes; a published offer saves
                             its changes (Unpublish is in the header). -->
                        <div class="fcu-save-bar">
                            <div class="fcu-save-actions" x-show="currentOffer.status !== 'publish'">
                                <button type="button" class="button button-primary button-large" @click="saveOffer('publish')" :disabled="saving">
                                    <span x-show="!saving"><?php esc_html_e('Save and publish', 'upsell-cross-sell-for-fluentcart'); ?></span>
                                    <span x-show="saving"><?php esc_html_e('Saving...', 'upsell-cross-sell-for-fluentcart'); ?></span>
                                </button>
                                <button type="button" class="button button-large" @click="saveOffer('draft')" :disabled="saving"><?php esc_html_e('Save draft', 'upsell-cross-sell-for-fluentcart'); ?></button>
                                <p class="fcu-save-hint"><?php esc_html_e('A draft is not shown in your store.', 'upsell-cross-sell-for-fluentcart'); ?></p>
                            </div>
                            <div class="fcu-save-actions" x-show="currentOffer.status === 'publish'">
                                <button type="button" class="button button-primary button-large" @click="saveOffer()" :disabled="saving">
                                    <span x-show="!saving"><?php esc_html_e('Save changes', 'upsell-cross-sell-for-fluentcart'); ?></span>
                                    <span x-show="saving"><?php esc_html_e('Saving...', 'upsell-cross-sell-for-fluentcart'); ?></span>
                                </button>
                            </div>
                            <p class="fcu-unsaved" x-show="isDirty()"><?php esc_html_e('Unsaved changes', 'upsell-cross-sell-for-fluentcart'); ?></p>
                            <?php $this->render_notices(); ?>
                        </div>
                    </div>

                    <!-- Live preview. Renders the storefront's own widget markup (class
                         names from templates/*.php) styled by frontend.css, with the
                         offer's skin and layout classes and --fcu-* variables on the
                         root exactly as Frontend puts them there. Keep the markup
                         in step with the templates when they change. -->
                    <div class="fcu-editor-preview">
                        <div class="fcu-preview-header">
                            <span class="fcu-preview-label"><?php esc_html_e('Preview', 'upsell-cross-sell-for-fluentcart'); ?></span>
                            <span class="fcu-preview-context" x-text="previewIsPostPurchase() ? strings.thankYouPage : strings.productPage"></span>
                        </div>
                        <div class="fcu-preview-body">
                            <div class="fcu-preview-stage" inert>
                            <div class="fcu-widget" :class="previewRootClass()" :style="previewVars()">

                                <!-- Header: post-purchase / cross-sell slider / every other widget -->
                                <template x-if="previewIsPostPurchase()">
                                    <div class="fcu-pp-head">
                                        <div class="fcu-pp-head__text">
                                            <h3 class="fcu-widget__title fcu-pp-headline" x-text="previewHeadline()"></h3>
                                            <p class="fcu-pp-sub" x-show="previewSubheadline()" x-text="previewSubheadline()"></p>
                                        </div>
                                        <div class="fcu-pp-head__meta">
                                            <span class="fcu-offer-badge" x-show="(currentOffer.badge_text || '').trim()" x-text="currentOffer.badge_text"></span>
                                            <span class="fcu-widget__badge" x-show="previewDiscountTotal() > 0" x-text="previewSaveText()"></span>
                                        </div>
                                    </div>
                                </template>
                                <template x-if="previewKind() === 'cross_sell'">
                                    <div class="fcu-slider__header">
                                        <h3 class="fcu-widget__title"><span x-text="previewTitle()"></span><span class="fcu-offer-badge" x-show="(currentOffer.badge_text || '').trim()" x-text="currentOffer.badge_text"></span></h3>
                                        <div class="fcu-slider__nav" x-show="previewItems().length > 1">
                                            <button type="button" class="fcu-slider__arrow fcu-slider__arrow--prev">&lsaquo;</button>
                                            <button type="button" class="fcu-slider__arrow fcu-slider__arrow--next">&rsaquo;</button>
                                        </div>
                                    </div>
                                </template>
                                <template x-if="!previewIsPostPurchase() && previewKind() !== 'cross_sell'">
                                    <div class="fcu-widget__header">
                                        <h3 class="fcu-widget__title" x-text="previewTitle()"></h3>
                                        <span class="fcu-offer-badge" x-show="(currentOffer.badge_text || '').trim()" x-text="currentOffer.badge_text"></span>
                                    </div>
                                </template>

                                <!-- Post-purchase per-view timer -->
                                <p class="fcu-pp-timer" x-show="previewIsPostPurchase() && currentOffer.pp_timer_enabled && currentOffer.pp_timer_seconds > 0">
                                    <span class="fcu-pp-timer__label"><?php esc_html_e('This offer expires in', 'upsell-cross-sell-for-fluentcart'); ?></span>
                                    <span class="fcu-pp-timer__clock" x-text="previewTimerClock()"></span>
                                </p>

                                <!-- Countdown: the storefront's own markup (days only for a day or
                                     more; none on the post-purchase widget); digits follow the length -->
                                <div class="fcu-preview-slot" x-show="currentOffer.countdown_enabled && !previewIsPostPurchase() && currentOffer.countdown_minutes < 1440" x-effect="previewCountdown($el)">
                                    <?php echo wp_kses_post(Frontend::widget_countdown_html(['countdown_enabled' => true, 'countdown_minutes' => 120])); ?>
                                </div>
                                <div class="fcu-preview-slot" x-show="currentOffer.countdown_enabled && !previewIsPostPurchase() && currentOffer.countdown_minutes >= 1440" x-effect="previewCountdown($el)">
                                    <?php echo wp_kses_post(Frontend::widget_countdown_html(['countdown_enabled' => true, 'countdown_minutes' => 1440])); ?>
                                </div>

                                <!-- Post-purchase copy -->
                                <template x-if="previewIsPostPurchase()">
                                    <div class="fcu-preview-slot">
                                        <div class="fcu-pp-desc" x-show="(currentOffer.pp_description || '').trim()"><p x-text="currentOffer.pp_description"></p></div>
                                        <ul class="fcu-pp-bullets" x-show="previewBullets().length">
                                            <template x-for="(bullet, idx) in previewBullets()" :key="'b' + idx">
                                                <li x-text="bullet"></li>
                                            </template>
                                        </ul>
                                    </div>
                                </template>

                                <!-- Frequently bought together / product add-on -->
                                <template x-if="(previewKind() === 'fbt' && !previewIsAmazon()) || previewKind() === 'add_on'">
                                    <?php $this->render_preview_product_list(); ?>
                                </template>

                                <!-- Amazon layout: cover strip, "Buy all N" bar, collapsible checklist -->
                                <template x-if="previewIsAmazon()">
                                    <div class="fcu-az-panel">
                                        <div class="fcu-az-strip">
                                            <template x-for="(item, idx) in previewItems()" :key="'az' + idx">
                                                <div class="fcu-preview-slot">
                                                    <span class="fcu-az-plus" x-show="idx > 0" aria-hidden="true">+</span>
                                                    <div class="fcu-az-tile">
                                                        <template x-if="item.image">
                                                            <img class="fcu-az-img" :src="item.image" alt="">
                                                        </template>
                                                        <template x-if="!item.image">
                                                            <div class="fcu-az-img fcu-az-img--placeholder"></div>
                                                        </template>
                                                    </div>
                                                </div>
                                            </template>
                                        </div>
                                        <div class="fcu-az-bar">
                                            <button type="button" class="fcu-az-buy">
                                                <span class="fcu-az-buy__label" x-text="previewAzLabel()"></span>
                                                <span class="fcu-az-price">
                                                    <span x-html="previewAzPrice()"></span>
                                                    <s x-show="previewDiscountTotal() > 0" x-text="formatCents(previewComparedTotal())"></s>
                                                </span>
                                            </button>
                                            <button type="button" class="fcu-az-toggle" :aria-expanded="currentOffer.design.az_start_open === 'open' ? 'true' : 'false'">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M6 9l6 6 6-6"/></svg>
                                            </button>
                                        </div>
                                        <div class="fcu-az-list" :hidden="currentOffer.design.az_start_open !== 'open'">
                                            <?php $this->render_preview_product_list(); ?>
                                        </div>
                                    </div>
                                </template>

                                <!-- Cross-sell slider -->
                                <template x-if="previewKind() === 'cross_sell'">
                                    <div class="fcu-slider__track">
                                        <div class="fcu-slider__slides">
                                            <template x-for="(item, idx) in previewItems()" :key="'cs' + idx">
                                                <div class="fcu-slider__slide">
                                                    <div class="fcu-cs-card">
                                                        <template x-if="item.image">
                                                            <img class="fcu-cs-card__img" :src="item.image" alt="" width="80" height="80">
                                                        </template>
                                                        <template x-if="!item.image">
                                                            <div class="fcu-cs-card__img fcu-cs-card__img--placeholder"></div>
                                                        </template>
                                                        <div class="fcu-cs-card__info">
                                                            <div class="fcu-cs-card__name" x-text="item.label"></div>
                                                            <div class="fcu-cs-card__price"><?php $this->render_preview_price_spans(true); ?></div>
                                                        </div>
                                                        <button type="button" class="fcu-cs-card__add-btn">+ <?php esc_html_e('Add', 'upsell-cross-sell-for-fluentcart'); ?></button>
                                                    </div>
                                                </div>
                                            </template>
                                        </div>
                                    </div>
                                </template>

                                <!-- Volume tiers -->
                                <template x-if="previewKind() === 'volume'">
                                    <div class="fcu-volume-tiers">
                                        <template x-for="(tier, idx) in previewTiers()" :key="'v' + idx">
                                            <label class="fcu-volume-tier" :class="{ 'fcu-volume-tier--popular': tier.popular }">
                                                <span class="fcu-volume-tier__tag" x-show="tier.popular"><?php esc_html_e('Most popular', 'upsell-cross-sell-for-fluentcart'); ?></span>
                                                <input type="radio" name="fcu-preview-volume" class="fcu-volume-radio" :checked="idx === 0">
                                                <span class="fcu-volume-tier__info">
                                                    <span class="fcu-volume-tier__name">
                                                        <span x-text="tier.name"></span>
                                                        <span class="fcu-volume-tier__label" x-show="tier.label" x-text="tier.label"></span>
                                                        <span class="fcu-discount-label" x-show="tier.chip && tier.pct > 0" x-text="tier.chipText"></span>
                                                    </span>
                                                    <span class="fcu-volume-tier__sub" x-text="tier.sub"></span>
                                                </span>
                                                <span class="fcu-volume-tier__price">
                                                    <span class="fcu-price" :class="{ 'fcu-price--sale': tier.save > 0 }" data-fcu-price x-text="formatCents(tier.total)"></span>
                                                    <span class="fcu-price fcu-price--original" data-fcu-price-was :hidden="!(tier.save > 0)" x-text="formatCents(tier.original)"></span>
                                                </span>
                                            </label>
                                        </template>
                                    </div>
                                </template>

                                <!-- Post-purchase products -->
                                <template x-if="previewIsPostPurchase()">
                                    <div class="fcu-widget__products">
                                        <template x-for="(item, idx) in previewItems()" :key="'pp' + idx">
                                            <div class="fcu-product-card fcu-product-card--compact">
                                                <template x-if="item.image">
                                                    <img class="fcu-product-card__img" :src="item.image" alt="" width="48" height="48">
                                                </template>
                                                <div class="fcu-product-card__info">
                                                    <div class="fcu-product-card__name" x-text="item.label"></div>
                                                    <div class="fcu-product-card__price"><?php $this->render_preview_price_spans(false); ?></div>
                                                </div>
                                            </div>
                                        </template>
                                    </div>
                                </template>

                                <!-- Buttons -->
                                <template x-if="previewKind() === 'fbt' && !previewIsAmazon()">
                                    <button type="button" class="fcu-widget__btn">
                                        <span class="fcu-widget__btn-text" x-text="previewButtonText()"></span>
                                        <span class="fcu-widget__btn-compared" x-show="previewDiscountTotal() > 0" x-text="formatCents(previewComparedTotal())"></span>
                                    </button>
                                </template>
                                <template x-if="previewKind() === 'volume'">
                                    <button type="button" class="fcu-widget__btn">
                                        <span class="fcu-widget__btn-text" x-text="previewVolumeButtonText()"></span>
                                    </button>
                                </template>
                                <template x-if="previewIsPostPurchase()">
                                    <div class="fcu-preview-slot">
                                        <button type="button" class="fcu-widget__btn fcu-widget__btn--post-purchase">
                                            <span class="fcu-widget__btn-text" x-text="previewAcceptText()"></span>
                                        </button>
                                        <button type="button" class="fcu-pp-decline" x-show="previewDecline()" x-text="previewDecline()"></button>
                                        <p class="fcu-widget__status" role="status"></p>
                                        <p class="fcu-widget__note"><?php esc_html_e('Your order is already confirmed. These items are paid for in a new order at checkout.', 'upsell-cross-sell-for-fluentcart'); ?></p>
                                    </div>
                                </template>
                                <template x-if="!previewIsPostPurchase()">
                                    <p class="fcu-widget__status" role="status"></p>
                                </template>
                            </div>
                            </div>

                            <p class="fcu-preview-note" x-show="previewUsesSamples()"><?php esc_html_e('Sample products and prices until you pick offer products.', 'upsell-cross-sell-for-fluentcart'); ?></p>
                            <p class="fcu-preview-note"><?php esc_html_e('Live prices are always re-read on the storefront.', 'upsell-cross-sell-for-fluentcart'); ?></p>
                        </div>
                    </div>
                </div>
            </template>
        </div>
        <?php
    }

    /**
     * Render the save/delete notices. Both regions stay in the DOM so screen
     * readers announce changes: success politely (status), errors at once
     * (alert). Errors stay until dismissed.
     */
    private function render_notices() {
        ?>
        <div class="fcu-notices">
            <div class="fcu-notification fcu-notification--success" role="status" :class="{ 'is-visible': notificationType === 'success' && notification }">
                <span x-text="notificationType === 'success' ? notification : ''"></span>
            </div>
            <div class="fcu-notification fcu-notification--error" role="alert" :class="{ 'is-visible': notificationType === 'error' && notification }">
                <span x-text="notificationType === 'error' ? notification : ''"></span>
                <button type="button" class="fcu-notification__close" x-show="notificationType === 'error' && notification"
                        @click="notification = ''" aria-label="<?php esc_attr_e('Dismiss', 'upsell-cross-sell-for-fluentcart'); ?>">&times;</button>
            </div>
        </div>
        <?php
    }

    /**
     * A searchable multi-select picker (trigger products, offer products,
     * collections): a toggle button, a search field and a listbox of options.
     *
     * Keyboard: the toggle opens it (Enter, Space or Arrow Down) and focus
     * lands in the search field; Arrow Down moves into the options, Arrow
     * Up/Down, Home and End move between them, Enter or Space ticks or unticks
     * the focused one, typing goes back to the search field and Escape closes
     * the panel and returns focus to the toggle (admin.js picker*()).
     *
     * @param string $which 'trigger' | 'offer' | 'collections' (admin.js picker.which).
     * @param array  $args  label_id (element naming the field), search (search
     *                      field name and placeholder), list (listbox name), empty
     *                      (no-results text), meta (Alpine expression for the text
     *                      at the end of an option, `opt` being the option),
     *                      server_search (re-query the server while typing),
     *                      error (the field whose error message the toggle points at).
     */
    private function render_picker($which, $args) {
        $id   = 'fcu-picker-' . $which;
        $open = "picker.which === '" . $which . "'";
        ?>
        <div class="fcu-picker"
             @click.outside="<?php echo esc_attr($open); ?> && closePicker()"
             @keydown.escape="<?php echo esc_attr($open); ?> && closePicker(true)"
             @focusout="<?php echo esc_attr($open); ?> && pickerFocusOut($event, $el)">
            <button type="button" class="fcu-picker__toggle" id="<?php echo esc_attr($id . '-toggle'); ?>"
                    aria-haspopup="listbox" aria-controls="<?php echo esc_attr($id . '-list'); ?>"
                    aria-labelledby="<?php echo esc_attr($args['label_id'] . ' ' . $id . '-value'); ?>"
                    :aria-expanded="<?php echo esc_attr($open); ?> ? 'true' : 'false'"
                    aria-describedby="<?php echo esc_attr('fcu-error-' . $args['error']); ?>"
                    @click="openPicker('<?php echo esc_attr($which); ?>')"
                    @keydown.arrow-down.prevent="<?php echo esc_attr($open); ?> ? pickerFocusOption(0) : openPicker('<?php echo esc_attr($which); ?>')">
                <span id="<?php echo esc_attr($id . '-value'); ?>" x-text="pickerSummary('<?php echo esc_attr($which); ?>')"></span>
                <span class="fcu-picker__caret" :class="{ open: <?php echo esc_attr($open); ?> }" aria-hidden="true">&#9662;</span>
            </button>
            <div class="fcu-picker__panel" x-show="<?php echo esc_attr($open); ?>" x-transition.opacity.duration.100ms>
                <div class="fcu-picker__search">
                    <input type="text" id="<?php echo esc_attr($id . '-search'); ?>" x-model="picker.search" autocomplete="off"
                           aria-label="<?php echo esc_attr($args['search']); ?>" aria-controls="<?php echo esc_attr($id . '-list'); ?>"
                           placeholder="<?php echo esc_attr($args['search']); ?>"
                           <?php if (!empty($args['server_search'])) : ?>@input.debounce.250ms="pickerFetch()"<?php endif; ?>
                           @keydown.arrow-down.prevent="pickerFocusOption(0)">
                </div>
                <div class="fcu-picker__list">
                    <div class="fcu-picker__empty" role="status" x-show="picker.loading"><?php esc_html_e('Loading…', 'upsell-cross-sell-for-fluentcart'); ?></div>
                    <div id="<?php echo esc_attr($id . '-list'); ?>" role="listbox" aria-multiselectable="true"
                         aria-label="<?php echo esc_attr($args['list']); ?>"
                         x-show="pickerVisible().length > 0" @keydown="pickerListKey($event)">
                        <template x-for="opt in pickerVisible()" :key="'<?php echo esc_attr($which); ?>' + opt.id">
                            <button type="button" role="option" tabindex="-1" class="fcu-picker__item"
                                    :class="{ 'is-selected': isPicked(opt) }"
                                    :aria-selected="isPicked(opt) ? 'true' : 'false'"
                                    @click="pickProduct(opt)">
                                <span class="fcu-picker__check" aria-hidden="true" x-text="isPicked(opt) ? '✓' : ''"></span>
                                <span class="fcu-picker__title" x-text="opt.title"></span>
                                <?php
                                // Products the storefront would leave out (product_flag()). A trigger
                                // product is only left out of a volume offer (triggerFlagLabel()).
                                if ($which !== 'collections') :
                                    $flag = $which === 'trigger' ? 'triggerFlagLabel(opt.id)' : 'flagLabel(opt.id)';
                                    ?>
                                    <span class="fcu-flag" x-show="<?php echo esc_attr($flag); ?>" x-text="<?php echo esc_attr($flag); ?>"></span>
                                <?php endif; ?>
                                <small class="fcu-picker__price" x-text="<?php echo esc_attr($args['meta']); ?>"></small>
                            </button>
                        </template>
                    </div>
                    <div class="fcu-picker__empty" x-show="!picker.loading && pickerVisible().length === 0"><?php echo esc_html($args['empty']); ?></div>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Preview: the FBT / add-on product cards (templates/offer-widget.php and
     * add-on-widget.php markup). Printed twice: stacked, and inside the
     * Amazon layout's checklist.
     */
    private function render_preview_product_list() {
        ?>
        <div class="fcu-widget__products">
            <template x-for="(item, idx) in previewItems()" :key="'p' + idx">
                <label class="fcu-product-card" :class="{ 'fcu-addon-card': previewKind() === 'add_on' }">
                    <input type="checkbox" class="fcu-product-check"
                           :class="{ 'fcu-addon-check': previewKind() === 'add_on', 'fcu-product-check--locked': item.is_trigger }"
                           :checked="previewItemChecked(item)">
                    <template x-if="item.image">
                        <img class="fcu-product-card__img" :src="item.image" alt="" width="64" height="64">
                    </template>
                    <template x-if="!item.image">
                        <div class="fcu-product-card__img fcu-product-card__img--placeholder"></div>
                    </template>
                    <div class="fcu-product-card__info">
                        <div class="fcu-product-card__name">
                            <span x-text="item.label"></span>
                            <span class="fcu-product-card__trigger-label" x-show="item.is_trigger"><?php esc_html_e('This product', 'upsell-cross-sell-for-fluentcart'); ?></span>
                        </div>
                        <div class="fcu-product-card__price"><?php $this->render_preview_price_spans(true); ?></div>
                        <template x-if="previewKind() === 'add_on'">
                            <span class="fcu-addon-card__state" hidden><?php esc_html_e('In your cart', 'upsell-cross-sell-for-fluentcart'); ?></span>
                        </template>
                    </div>
                    <input type="number" class="fcu-qty-input" value="1" x-show="currentOffer.show_quantity_picker" aria-label="<?php esc_attr_e('Quantity', 'upsell-cross-sell-for-fluentcart'); ?>">
                </label>
            </template>
        </div>
        <?php
    }

    /**
     * Preview: a card's price as Frontend::price_html() prints it: the
     * price (sale-styled when discounted), the struck original and the
     * discount chip, the last two hidden when there is no discount.
     *
     * @param bool $chip Whether this card type passes the discount chip.
     */
    private function render_preview_price_spans($chip) {
        ?>
        <span class="fcu-price" :class="{ 'fcu-price--sale': previewItemDiscounted(item) }" data-fcu-price
              x-text="formatCents(previewItemPrice(item, previewItemDiscounted(item)))"></span>
        <span class="fcu-price fcu-price--original" data-fcu-price-was :hidden="!previewItemDiscounted(item)" x-text="formatCents(item.price)"></span>
        <?php if ($chip) : ?>
        <template x-if="previewDiscountChip()">
            <span class="fcu-discount-label" :hidden="!previewItemDiscounted(item)" x-text="previewDiscountChip()"></span>
        </template>
        <?php endif; ?>
        <?php
    }

    /**
     * Render a Design-tab color field: a swatch picker + hex text input,
     * both bound to currentOffer.design.{key}.
     *
     * @param string $key   Design config key.
     * @param string $label Optional label above the field.
     * @param string $name  Accessible name when the field has no label of its own.
     */
    private function design_color_field($key, $label = '', $name = '') {
        $model = 'currentOffer.design.' . $key;
        $id    = 'fcu-design-' . str_replace('_', '-', $key);
        $name  = $name ?: $label;
        ?>
        <div class="fcu-design-color">
            <?php if ($label) : ?><label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?></label><?php endif; ?>
            <span class="fcu-design-color__row">
                <input type="color" id="<?php echo esc_attr($id); ?>" <?php if (!$label) : ?>aria-label="<?php echo esc_attr($name); ?>"<?php endif; ?> :value="<?php echo esc_attr($model); ?>" @input="<?php echo esc_attr($model); ?> = $event.target.value">
                <input type="text" aria-label="<?php
                    /* translators: %s: colour setting name */
                    echo esc_attr(sprintf(__('%s (hex code)', 'upsell-cross-sell-for-fluentcart'), $name));
                ?>" x-model="<?php echo esc_attr($model); ?>" maxlength="7" spellcheck="false">
            </span>
        </div>
        <?php
    }

    /**
     * Render a Design-tab pixel-size field bound to currentOffer.design.{key}.
     *
     * @param string $key   Design config key.
     * @param string $label Optional label above the field.
     * @param string $name  Accessible name when the field has no label of its own.
     */
    private function design_size_field($key, $label = '', $name = '') {
        $model = 'currentOffer.design.' . $key;
        $id    = 'fcu-design-' . str_replace('_', '-', $key);
        ?>
        <div class="fcu-design-size">
            <?php if ($label) : ?><label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?></label><?php endif; ?>
            <span class="fcu-design-size__row">
                <input type="number" id="<?php echo esc_attr($id); ?>" <?php if (!$label) : ?>aria-label="<?php echo esc_attr($name); ?>"<?php endif; ?> x-model.number="<?php echo esc_attr($model); ?>" min="0" max="200">
                <span class="fcu-design-size__unit">px</span>
            </span>
        </div>
        <?php
    }

    /**
     * The capability half of every admin AJAX handler, which checks the
     * nonce itself first (check_ajax_referer() as its first statement).
     * wp_send_json_error() halts the request, so a caller that returns from
     * this may act.
     */
    private static function require_capability() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('You are not allowed to manage offers.', 'upsell-cross-sell-for-fluentcart'), 403);
        }
    }

    /**
     * AJAX: Get all offers with their stats for the chosen timeframe and a
     * readable trigger.
     */
    public function ajax_get_offers() {
        check_ajax_referer('upfluent_ups_admin_nonce', 'nonce');
        self::require_capability();

        $days = self::stats_days(absint(wp_unslash($_POST['days'] ?? 0)));
        $offers = Offer::get_all();
        $global_stats = Analytics::get_global_stats($days);

        // Per-offer stats come from one grouped query, keyed here by offer ID.
        $stats = [];
        foreach (Analytics::get_all_offer_stats($days) as $row) {
            $stats[(int) $row['offer_id']] = $row;
        }

        // Trigger names for every offer, looked up once for the whole list.
        $product_ids    = [];
        $collection_ids = [];
        foreach ($offers as $offer) {
            $product_ids    = array_merge($product_ids, (array) $offer['trigger_products']);
            $collection_ids = array_merge($collection_ids, (array) $offer['trigger_collections']);
        }
        $product_titles   = self::product_titles($product_ids);
        $collection_names = self::collection_names($collection_ids);

        foreach ($offers as &$offer) {
            $row = $stats[(int) $offer['id']] ?? [];
            $offer['stats'] = [
                'impressions'     => (int) ($row['impressions'] ?? 0),
                'conversions'     => (int) ($row['conversions'] ?? 0),
                'conversion_rate' => $row['conversion_rate'] ?? 0,
                'revenue'         => (int) ($row['revenue'] ?? 0),
            ];
            $offer['trigger_summary'] = self::trigger_summary($offer, $product_titles, $collection_names);
        }
        unset($offer);

        wp_send_json_success([
            'offers'       => $offers,
            'global_stats' => $global_stats,
        ]);
    }

    /**
     * AJAX: Get a single offer for the editor.
     */
    public function ajax_get_offer() {
        check_ajax_referer('upfluent_ups_admin_nonce', 'nonce');
        self::require_capability();

        $offer = self::editor_offer(absint(wp_unslash($_POST['offer_id'] ?? 0)));
        if (!$offer) {
            wp_send_json_error(__('Offer not found.', 'upsell-cross-sell-for-fluentcart'), 404);
        }
        wp_send_json_success($offer);
    }

    /**
     * An offer as the editor needs it: preview snapshots filled in, plus the
     * names (and, for products, price and image) of its trigger products and
     * collections, so no chip or preview row falls back to an ID. Every
     * response that replaces the editor's offer goes through here.
     *
     * @param int $offer_id
     * @return array|null
     */
    private static function editor_offer($offer_id) {
        $offer = Offer::get($offer_id);
        if (!$offer) {
            return null;
        }
        $offer['offer_products']    = self::backfill_product_snapshots($offer['offer_products']);
        $offer['trigger_snapshots'] = self::trigger_snapshots($offer['trigger_products']);
        $offer['collection_names']  = self::collection_names($offer['trigger_collections']);
        $offer['product_flags']     = self::product_flags(array_merge(
            (array) $offer['trigger_products'],
            array_column(array_filter((array) $offer['offer_products'], 'is_array'), 'product_id')
        ));
        return $offer;
    }

    /**
     * Product titles keyed by product ID (one cache-priming query).
     *
     * @param int[] $ids
     * @return array<int, string>
     */
    private static function product_titles($ids) {
        $ids = array_values(array_unique(array_filter(array_map('absint', (array) $ids))));
        if (empty($ids)) {
            return [];
        }
        if (function_exists('_prime_post_caches')) {
            _prime_post_caches($ids, false, false);
        }
        $titles = [];
        foreach ($ids as $id) {
            $post = get_post($id);
            if ($post) {
                $titles[$id] = $post->post_title;
            }
        }
        return $titles;
    }

    /**
     * Trigger products for the editor: title, first active variation price
     * (cents) and image, keyed by product ID.
     *
     * @param int[] $ids
     * @return array<int, array{title: string, price: int, image: string}>
     */
    private static function trigger_snapshots($ids) {
        $rows = [];
        foreach (self::product_titles($ids) as $id => $title) {
            $rows[$id] = ['id' => $id, 'title' => $title, 'variation_id' => 0, 'price' => 0];
        }
        if (empty($rows)) {
            return [];
        }

        if (class_exists('FluentCart\App\Models\ProductVariation')) {
            try {
                $variations = \FluentCart\App\Models\ProductVariation::query()
                    ->whereIn('post_id', array_keys($rows))
                    ->where('item_status', 'active')
                    ->get();
                $rows = self::merge_variation_rows($rows, $variations);
            } catch (\Throwable $e) {
                // Prices stay 0; names still show
            }
        }

        $out = [];
        foreach ($rows as $id => $row) {
            $out[$id] = [
                'title' => $row['title'],
                'price' => (int) $row['price'],
                'image' => Frontend::resolve_product_image($id),
            ];
        }
        return $out;
    }

    /**
     * Collection (term) names keyed by term ID, from the fluent-products
     * taxonomies the collections picker lists.
     *
     * @param int[] $ids
     * @return array<int, string>
     */
    private static function collection_names($ids) {
        $ids = array_values(array_unique(array_filter(array_map('absint', (array) $ids))));
        if (empty($ids)) {
            return [];
        }
        $terms = get_terms([
            'taxonomy'   => get_object_taxonomies('fluent-products'),
            'include'    => $ids,
            'hide_empty' => false,
        ]);
        $names = [];
        if (!is_wp_error($terms)) {
            foreach ($terms as $term) {
                $names[(int) $term->term_id] = $term->name;
            }
        }
        return $names;
    }

    /**
     * One-line description of what triggers an offer, for the offers list:
     * "All products", the first two product names ("A, B +3 more") or
     * "Collections: …". Names are shortened; unknown IDs show as "#ID".
     * Pure — unit-tested.
     *
     * @param array $offer            Formatted offer.
     * @param array $product_titles   Product ID => title.
     * @param array $collection_names Term ID => name.
     * @return string Plain text (escape at output).
     */
    public static function trigger_summary($offer, $product_titles, $collection_names) {
        $mode = $offer['trigger_mode'] ?? 'all_products';
        if ($mode === 'all_products') {
            return __('All products', 'upsell-cross-sell-for-fluentcart');
        }
        if ($mode === 'specific_products') {
            $ids   = (array) ($offer['trigger_products'] ?? []);
            $names = $product_titles;
        } elseif ($mode === 'specific_collections') {
            $ids   = (array) ($offer['trigger_collections'] ?? []);
            $names = $collection_names;
        } else {
            return __('No trigger set', 'upsell-cross-sell-for-fluentcart');
        }

        $labels = [];
        foreach ($ids as $id) {
            $id   = (int) $id;
            $name = trim((string) ($names[$id] ?? ''));
            $labels[] = $name !== '' ? wp_html_excerpt($name, 32, '…') : '#' . $id;
        }
        if (empty($labels)) {
            return $mode === 'specific_products'
                ? __('No products selected', 'upsell-cross-sell-for-fluentcart')
                : __('No collections selected', 'upsell-cross-sell-for-fluentcart');
        }

        $text = implode(', ', array_slice($labels, 0, 2));
        if (count($labels) > 2) {
            /* translators: %d: number of further trigger products or collections */
            $text .= ' ' . sprintf(__('+%d more', 'upsell-cross-sell-for-fluentcart'), count($labels) - 2);
        }
        /* translators: %s: collection names */
        return $mode === 'specific_collections' ? sprintf(__('Collections: %s', 'upsell-cross-sell-for-fluentcart'), $text) : $text;
    }

    /**
     * Fill missing title/price/image snapshots on offer products (offers saved
     * by older versions predate snapshots) so the live preview shows real data.
     * Admin-only read path; re-saving persists the filled values.
     *
     * @param array $items offer_products entries.
     * @return array
     */
    private static function backfill_product_snapshots($items) {
        $items  = (array) $items; // a by-reference loop over a cast would fill a temporary copy
        $titles = self::product_titles(array_column(array_filter($items, 'is_array'), 'product_id'));

        foreach ($items as &$item) {
            if (!is_array($item) || empty($item['product_id'])) {
                continue;
            }
            $pid = (int) $item['product_id'];

            if (empty($item['label']) && isset($titles[$pid])) {
                $item['label'] = $titles[$pid];
            }

            if (empty($item['price']) && class_exists('FluentCart\\App\\Models\\ProductVariation')) {
                try {
                    $query = \FluentCart\App\Models\ProductVariation::query()
                        ->where('post_id', $pid)
                        ->where('item_status', 'active');
                    $variation = !empty($item['variation_id'])
                        ? \FluentCart\App\Models\ProductVariation::query()->where('id', (int) $item['variation_id'])->first()
                        : $query->first();
                    if ($variation) {
                        $item['price'] = (int) ($variation->item_price ?? 0);
                    }
                } catch (\Throwable $e) {
                    // Price stays as stored
                }
            }

            if (empty($item['image']) && class_exists(Frontend::class)) {
                $item['image'] = Frontend::resolve_product_image($pid);
            }
        }
        unset($item);
        return $items;
    }

    /**
     * Offer fields the editor may post, by how each is read at input.
     * `notice` and the stored order-bump ID are not among them: the editor
     * cannot set either. pp_description, pp_bullets and discount_value are
     * read on their own (ajax_save_offer()).
     */
    const INPUT_TEXT  = ['name', 'title', 'badge_text', 'button_text', 'discount_label', 'discount_name',
        'pp_headline', 'pp_subheadline', 'pp_accept_text', 'pp_decline_text'];
    const INPUT_KEYS  = ['status', 'offer_type', 'trigger_mode', 'discount_type', 'fixed_discount_mode',
        'apply_discount', 'volume_mode', 'placement', 'product_position', 'pp_expire_action'];
    const INPUT_INTS  = ['limit_discount_qty', 'volume_buy_qty', 'volume_get_qty', 'countdown_minutes',
        'countdown_cooloff_days', 'priority', 'pp_timer_seconds'];
    const INPUT_FLAGS = ['countdown_enabled', 'show_quantity_picker', 'hide_if_in_cart', 'preselect_items',
        'discount_trigger_item', 'require_upsell_item', 'pp_timer_enabled'];
    /** JSON-encoded structures, each with the model's sanitiser for it. */
    const INPUT_STRUCTURES = [
        'trigger_products'    => 'sanitize_id_array',
        'trigger_collections' => 'sanitize_id_array',
        'offer_products'      => 'sanitize_product_array',
        'volume_tiers'        => 'sanitize_tiers',
        'design'              => 'sanitize_design',
    ];

    /**
     * AJAX: Save (create or update) an offer.
     */
    public function ajax_save_offer() {
        check_ajax_referer('upfluent_ups_admin_nonce', 'nonce');
        self::require_capability();

        // Only the editor's fields are read, one at a time, each unslashed
        // once and sanitised by its kind as it is read. A field of the wrong
        // shape (an array where text belongs) is not read at all.
        $fields = [];
        foreach (self::INPUT_TEXT as $key) {
            if (isset($_POST[$key]) && is_scalar($_POST[$key])) {
                $fields[$key] = sanitize_text_field(wp_unslash($_POST[$key]));
            }
        }
        foreach (self::INPUT_KEYS as $key) {
            if (isset($_POST[$key]) && is_scalar($_POST[$key])) {
                $fields[$key] = sanitize_key(wp_unslash($_POST[$key]));
            }
        }
        foreach (self::INPUT_INTS as $key) {
            if (isset($_POST[$key]) && is_scalar($_POST[$key])) {
                $fields[$key] = absint(wp_unslash($_POST[$key]));
            }
        }
        foreach (self::INPUT_FLAGS as $key) {
            if (isset($_POST[$key]) && is_scalar($_POST[$key])) {
                $fields[$key] = absint(wp_unslash($_POST[$key])) ? 1 : 0;
            }
        }
        // The post-purchase description allows basic formatting. kses must
        // read what the merchant typed, not the slashed request: it allows
        // for slashed double quotes only, so a slashed href='…' lost its
        // address (WordPress 7.1.5).
        if (isset($_POST['pp_description']) && is_scalar($_POST['pp_description'])) {
            $fields['pp_description'] = wp_kses_post(wp_unslash($_POST['pp_description']));
        }
        // Benefit bullets come from a textarea, one per line;
        // Offer::sanitize_bullets() splits the string.
        if (isset($_POST['pp_bullets']) && is_scalar($_POST['pp_bullets'])) {
            $fields['pp_bullets'] = sanitize_textarea_field(wp_unslash($_POST['pp_bullets']));
        }
        if (isset($_POST['discount_value']) && is_scalar($_POST['discount_value'])) {
            $fields['discount_value'] = floatval(wp_unslash($_POST['discount_value']));
        }
        foreach (array_keys(self::INPUT_STRUCTURES) as $key) {
            if (isset($_POST[$key])) {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON: sanitize_offer_input() decodes it and passes it through the model's sanitiser for this structure (INPUT_STRUCTURES).
                $fields[$key] = is_string($_POST[$key]) ? wp_unslash($_POST[$key]) : '';
            }
        }

        $data     = self::sanitize_offer_input($fields);
        $offer_id = absint(wp_unslash($_POST['offer_id'] ?? 0));

        // The editor checks the same before it posts; this is the backstop.
        $errors = self::offer_errors($data);
        if ($errors) {
            wp_send_json_error(reset($errors));
        }

        if ($offer_id) {
            $result = Offer::update($offer_id, $data);
        } else {
            $result = Offer::create($data);
        }

        if (is_wp_error($result)) {
            wp_send_json_error($result->get_error_message());
        }

        wp_send_json_success(self::editor_offer($offer_id ? $offer_id : (int) $result));
    }

    /**
     * The offer's rules on the fields ajax_save_offer() read. Every field
     * arrives unslashed and sanitised by its kind; a JSON structure arrives
     * as its string and is decoded and sanitised here by the model's own
     * sanitiser. Fields the editor may not post are dropped. The result is
     * UNSLASHED, which is what Offer::create() and update() take.
     *
     * Public and static so it can be unit-tested without a request.
     *
     * @param array $fields The editor's fields, as ajax_save_offer() read them.
     * @return array Offer data for Offer::create() / update().
     */
    public static function sanitize_offer_input($fields) {
        $fields = is_array($fields) ? $fields : [];
        $data   = array_intersect_key($fields, array_flip(array_merge(
            self::INPUT_TEXT, self::INPUT_KEYS, self::INPUT_INTS, self::INPUT_FLAGS, ['pp_description', 'pp_bullets']
        )));

        // The two retired values can no longer be chosen: an offer type or a
        // placement outside the current sets is not passed on, so the stored
        // value (or the model's default on a new offer) stands.
        $allowed = [
            'offer_type' => defined(Offer::class . '::OFFER_TYPES')
                ? Offer::OFFER_TYPES
                : ['frequently_bought_together', 'cross_sell', 'product_add_on', 'volume_discount'],
            'placement'  => defined(Offer::class . '::PLACEMENTS')
                ? Offer::PLACEMENTS
                : ['product_page', 'post_purchase', 'custom'],
        ];
        foreach ($allowed as $field => $values) {
            if (isset($data[$field]) && !in_array($data[$field], (array) $values, true)) {
                unset($data[$field]);
            }
        }

        if (isset($data['countdown_cooloff_days'])) {
            $data['countdown_cooloff_days'] = min(365, $data['countdown_cooloff_days']);
        }

        foreach (self::INPUT_STRUCTURES as $field => $sanitizer) {
            if (isset($fields[$field])) {
                $decoded      = is_string($fields[$field]) ? json_decode($fields[$field], true) : null;
                $data[$field] = call_user_func([Offer::class, $sanitizer], is_array($decoded) ? $decoded : []);
            }
        }

        // Clamp the discount to its valid range (percentage 0-100, fixed >= 0).
        if (isset($fields['discount_value']) && is_scalar($fields['discount_value'])) {
            $data['discount_value'] = Offer::sanitize_discount($data['discount_type'] ?? 'none', (float) $fields['discount_value']);
        }

        // Buy X get Y needs at least 1 paid + 1 free unit, or the widget
        // advertises "Buy N get 0 free" at a 0% discount (volume_discount_pct
        // returns 0 for get < 1 while the tier label still says "free").
        if (($data['volume_mode'] ?? '') === 'buy_x_get_y') {
            $data['volume_buy_qty'] = max(1, (int) ($data['volume_buy_qty'] ?? 1));
            $data['volume_get_qty'] = max(1, (int) ($data['volume_get_qty'] ?? 1));
        }

        // A volume offer sells tiers of the product being viewed: no offer
        // products and no single-add discount (the cart handler refuses
        // single adds for it). Whatever another type left in those fields
        // before a type switch is cleared, not kept.
        if (($data['offer_type'] ?? '') === 'volume_discount') {
            $data['discount_type']  = 'none';
            $data['discount_value'] = 0.0;
            $data['offer_products'] = [];
        }

        return $data;
    }

    /** Offer fields whose shopper-facing default a blank value stands for. */
    const COPY_FIELDS = ['title', 'button_text', 'badge_text', 'discount_label',
        'pp_headline', 'pp_subheadline', 'pp_accept_text', 'pp_decline_text'];

    /**
     * The default copy of every copy field for every offer type, translated
     * (Offer::default_copy()): the editor shows it as the placeholder of a
     * blank field and in the preview.
     *
     * @return array<string, array<string, string>> field => offer type => text
     */
    public static function default_copy_map() {
        $map = [];
        foreach (self::COPY_FIELDS as $field) {
            foreach (Offer::OFFER_TYPES as $type) {
                $map[$field][$type] = Offer::default_copy($field, $type);
            }
        }
        return $map;
    }

    /**
     * What stops an offer from being saved, by field. Shared by the editor
     * (upfluentUpsAdmin.validation) and offer_errors().
     *
     * @return array<string, string>
     */
    public static function validation_messages() {
        return [
            'name'                => __('Give the offer a name.', 'upsell-cross-sell-for-fluentcart'),
            'trigger_products'    => __('Choose at least one product that shows this offer.', 'upsell-cross-sell-for-fluentcart'),
            'trigger_collections' => __('Choose at least one category or brand.', 'upsell-cross-sell-for-fluentcart'),
            'offer_products'      => __('Choose at least one product to offer.', 'upsell-cross-sell-for-fluentcart'),
            'volume_tiers'        => __('Add at least one quantity tier.', 'upsell-cross-sell-for-fluentcart'),
            'discount_value'      => __('Enter a discount above 0, or choose No discount.', 'upsell-cross-sell-for-fluentcart'),
        ];
    }

    /**
     * Why the posted offer cannot be saved, by field, in the order the
     * editor shows the fields. A name is always needed; an offer being
     * published must also be able to show something: its trigger products or
     * categories, its offer products or tiers, and a discount above 0 when a
     * discount type is chosen. A draft may be incomplete. Only fields present
     * in $data are judged. Mirrors admin.js offerErrors(). Pure — unit-tested.
     *
     * @param array $data Output of sanitize_offer_input().
     * @return array<string, string> field => message; empty when it may be saved.
     */
    public static function offer_errors($data) {
        $messages = self::validation_messages();
        $errors   = [];
        $has      = function ($field) use ($data) {
            return array_key_exists($field, $data);
        };

        if ($has('name') && trim((string) $data['name']) === '') {
            $errors['name'] = $messages['name'];
        }
        if (($data['status'] ?? '') !== 'publish') {
            return $errors;
        }

        $mode = $data['trigger_mode'] ?? '';
        $type = $data['offer_type'] ?? '';
        if ($mode === 'specific_products' && $has('trigger_products') && empty($data['trigger_products'])) {
            $errors['trigger_products'] = $messages['trigger_products'];
        }
        if ($mode === 'specific_collections' && $has('trigger_collections') && empty($data['trigger_collections'])) {
            $errors['trigger_collections'] = $messages['trigger_collections'];
        }
        if ($type === 'volume_discount') {
            if (($data['volume_mode'] ?? '') === 'quantity_breaks' && $has('volume_tiers') && empty($data['volume_tiers'])) {
                $errors['volume_tiers'] = $messages['volume_tiers'];
            }
        } elseif ($type !== '') {
            if ($has('offer_products') && empty($data['offer_products'])) {
                $errors['offer_products'] = $messages['offer_products'];
            }
            if (in_array($data['discount_type'] ?? 'none', ['percentage', 'fixed'], true)
                && $has('discount_value') && (float) $data['discount_value'] <= 0) {
                $errors['discount_value'] = $messages['discount_value'];
            }
        }
        return $errors;
    }

    /**
     * Why the storefront would leave a product out of an offer, or '' when
     * it shows it. The storefront keeps a published (or private) product's
     * active variations that are neither subscriptions nor out of stock and
     * drops the product when none is left (Frontend::get_product_data(),
     * is_purchasable_post()). Pure — unit-tested.
     *
     * @param string   $post_status The product post's status.
     * @param iterable $variations  Its ACTIVE variations (objects or arrays
     *                              with payment_type and stock_status).
     * @return string '' | 'draft' | 'subscription' | 'out_of_stock' | 'unavailable'
     */
    public static function product_flag($post_status, $variations) {
        if (!in_array($post_status, ['publish', 'private'], true)) {
            return 'draft';
        }
        $count = 0;
        $one_time = 0;
        foreach ($variations as $v) {
            $count++;
            $payment = is_array($v) ? ($v['payment_type'] ?? '') : ($v->payment_type ?? '');
            $stock   = is_array($v) ? ($v['stock_status'] ?? '') : ($v->stock_status ?? '');
            if ($payment === 'subscription') {
                continue;
            }
            $one_time++;
            if ($stock !== 'out-of-stock') {
                return '';
            }
        }
        if ($count === 0) {
            return 'unavailable';
        }
        return $one_time > 0 ? 'out_of_stock' : 'subscription';
    }

    /**
     * Variation records grouped by their product ID.
     *
     * @param iterable $variations
     * @return array<int, array>
     */
    private static function variations_by_product($variations) {
        $grouped = [];
        foreach ($variations as $v) {
            $pid = (int) (is_array($v) ? ($v['post_id'] ?? 0) : ($v->post_id ?? 0));
            if ($pid) {
                $grouped[$pid][] = $v;
            }
        }
        return $grouped;
    }

    /**
     * product_flag() for a set of products, keyed by product ID; products
     * the storefront shows are left out. One variation query. Empty when
     * FluentCart's variations cannot be read, so nothing is flagged on a
     * guess.
     *
     * @param int[] $ids
     * @return array<int, string>
     */
    private static function product_flags($ids) {
        $ids = array_values(array_unique(array_filter(array_map('absint', (array) $ids))));
        if (empty($ids) || !class_exists('FluentCart\App\Models\ProductVariation')) {
            return [];
        }
        try {
            $by_product = self::variations_by_product(\FluentCart\App\Models\ProductVariation::query()
                ->whereIn('post_id', $ids)
                ->where('item_status', 'active')
                ->get());
        } catch (\Throwable $e) {
            return [];
        }

        if (function_exists('_prime_post_caches')) {
            _prime_post_caches($ids, false, false);
        }
        $flags = [];
        foreach ($ids as $id) {
            $post = get_post($id);
            $flag = self::product_flag($post ? $post->post_status : '', $by_product[$id] ?? []);
            if ($flag !== '') {
                $flags[$id] = $flag;
            }
        }
        return $flags;
    }

    /**
     * AJAX: Delete an offer.
     */
    public function ajax_delete_offer() {
        check_ajax_referer('upfluent_ups_admin_nonce', 'nonce');
        self::require_capability();

        $offer_id = absint(wp_unslash($_POST['offer_id'] ?? 0));
        $deleted  = Offer::delete($offer_id);

        wp_send_json_success(['deleted' => $deleted]);
    }

    /**
     * AJAX: Duplicate an offer.
     */
    public function ajax_duplicate_offer() {
        check_ajax_referer('upfluent_ups_admin_nonce', 'nonce');
        self::require_capability();

        $offer_id = absint(wp_unslash($_POST['offer_id'] ?? 0));
        $new_id   = Offer::duplicate($offer_id);

        if (is_wp_error($new_id)) {
            wp_send_json_error($new_id->get_error_message());
        }

        wp_send_json_success(self::editor_offer($new_id));
    }

    /**
     * The timeframe for list stats: one of STATS_DAYS, 30 when anything else
     * is posted.
     */
    public static function stats_days($value) {
        $days = absint($value);
        return in_array($days, self::STATS_DAYS, true) ? $days : 30;
    }

    /**
     * AJAX: Search/browse FluentCart products for the offer editor pickers.
     *
     * An empty search term is BROWSE mode: returns the first 50 products
     * alphabetically so the picker dropdown has content the moment it opens.
     * Products are plain WP posts (post_type 'fluent-products'), so WP_Query
     * is the reliable primary source; FluentCart's variation model only
     * enriches rows with a price and default variation (batched, guarded —
     * never load-bearing for the search itself).
     */
    public function ajax_search_products() {
        check_ajax_referer('upfluent_ups_admin_nonce', 'nonce');
        self::require_capability();

        $search = sanitize_text_field(wp_unslash($_POST['search'] ?? ''));

        // Direct title query: immune to search-plugin hijacking of WP_Query's
        // 's' param and to the CPT's exclude_from_search flag.
        global $wpdb;
        if ($search !== '') {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- admin picker search, read fresh on every keystroke (see above).
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT ID, post_title FROM {$wpdb->posts}
                 WHERE post_type = 'fluent-products' AND post_status = 'publish'
                   AND post_title LIKE %s
                 ORDER BY post_title ASC LIMIT 50",
                '%' . $wpdb->esc_like($search) . '%'
            ));
        } else {
            // Browse mode: first 50 products so the picker opens populated
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- admin picker browse list, read fresh (see above).
            $rows = $wpdb->get_results(
                "SELECT ID, post_title FROM {$wpdb->posts}
                 WHERE post_type = 'fluent-products' AND post_status = 'publish'
                 ORDER BY post_title ASC LIMIT 50"
            );
        }

        $results = [];
        foreach ((array) $rows as $post) {
            $results[(int) $post->ID] = [
                'id'           => (int) $post->ID,
                'title'        => $post->post_title,
                'variation_id' => 0,
                'price'        => 0,
            ];
        }

        // Enrich with each product's first active variation (one batched query)
        if (!empty($results) && class_exists('FluentCart\App\Models\ProductVariation')) {
            try {
                $variations = \FluentCart\App\Models\ProductVariation::query()
                    ->whereIn('post_id', array_keys($results))
                    ->where('item_status', 'active')
                    ->get();
                $results = self::merge_variation_rows($results, $variations);

                // Mark what the storefront would leave out. The query above
                // lists published products only.
                $by_product = self::variations_by_product($variations);
                foreach ($results as $pid => &$row) {
                    $row['flag'] = self::product_flag('publish', $by_product[$pid] ?? []);
                }
                unset($row);
            } catch (\Throwable $e) {
                // Prices stay 0 — picker still works
            }
        }

        // Attach images for the offer editor's live preview. Batch-prime the
        // post + meta caches (and the featured-image attachments those point at)
        // so each resolve_product_image() call is a cache hit instead of ~2-4
        // queries per row on every keystroke.
        if (class_exists(Frontend::class) && !empty($results)) {
            $pids = array_keys($results);
            if (function_exists('_prime_post_caches')) {
                _prime_post_caches($pids, false, true);
                $thumb_ids = array_values(array_filter(array_map('get_post_thumbnail_id', $pids)));
                if (!empty($thumb_ids)) {
                    _prime_post_caches(array_map('intval', $thumb_ids), false, true);
                }
            }
            foreach ($results as $pid => &$row) {
                $row['image'] = Frontend::resolve_product_image($pid);
            }
            unset($row);
        }

        wp_send_json_success(array_values($results));
    }

    /**
     * AJAX: List product collections (all terms of the fluent-products
     * taxonomies) for the "Products in specific collections" trigger.
     */
    public function ajax_get_collections() {
        check_ajax_referer('upfluent_ups_admin_nonce', 'nonce');
        self::require_capability();

        $results = [];
        foreach (get_object_taxonomies('fluent-products', 'objects') as $taxonomy) {
            $terms = get_terms([
                'taxonomy'   => $taxonomy->name,
                'hide_empty' => false,
                'number'     => 200,
            ]);
            if (is_wp_error($terms)) {
                continue;
            }
            foreach ($terms as $term) {
                $results[] = [
                    'id'       => (int) $term->term_id,
                    'name'     => $term->name,
                    'taxonomy' => $taxonomy->labels->singular_name ?? $taxonomy->name,
                    'count'    => (int) $term->count,
                ];
            }
        }

        wp_send_json_success($results);
    }

    /**
     * Merge variation rows into keyed product results: each product gets its
     * first variation's ID and price (in cents). Pure — unit-tested.
     *
     * @param array    $results    Product rows keyed by product ID.
     * @param iterable $variations Variation records (object or array) with
     *                             post_id, id, item_price.
     * @return array
     */
    public static function merge_variation_rows(array $results, $variations) {
        foreach ($variations as $v) {
            $pid   = (int) (is_array($v) ? ($v['post_id'] ?? 0) : ($v->post_id ?? 0));
            $vid   = (int) (is_array($v) ? ($v['id'] ?? 0) : ($v->id ?? 0));
            $price = (int) (is_array($v) ? ($v['item_price'] ?? 0) : ($v->item_price ?? 0));

            if ($pid && $vid && isset($results[$pid]) && !$results[$pid]['variation_id']) {
                $results[$pid]['variation_id'] = $vid;
                $results[$pid]['price']        = $price;
            }
        }
        return $results;
    }
}
