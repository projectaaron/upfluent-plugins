<?php

namespace UpfluentCmf;

defined('ABSPATH') || exit;

/**
 * The settings screen and the ways of reaching it, all inside FluentCart
 * (owner, 30 Nov 2026). With FluentHub's unified UI the page itself opens
 * inside the FluentHub shell (FluentHub.php) without being a separate app:
 *
 *   fluent_cart/global_admin_menu_more_items   "Custom Fields" in FluentCart's
 *        own menu, under More. With FluentHub's unified UI this is the only
 *        visible entry: FluentHub hides the WordPress submenu and mirrors
 *        FluentCart's menu instead.
 *   fluent_cart/module_settings/plugin_addons  a card in FluentCart's
 *        Settings → Features & addon → Plugin Addons, shown as Active.
 *   add_submenu_page()                         FluentCart's submenu in the
 *        WordPress sidebar, when FluentHub does not replace it.
 *
 * The page itself is a plain WordPress screen with a link back into FluentCart.
 * See render() for why FluentCart's own menu is not reproduced on it.
 */
class AdminMenu
{
    const PAGE_SLUG = 'fct-custom-meta';
    const MENU_KEY  = 'fct_custom_fields';

    /** FluentCart's submenu keys in its own order, captured before anything is added. */
    private $fluentCartOrder = [];

    public function register(): void
    {
        add_filter('fluent_cart/global_admin_menu_more_items', [$this, 'addMenuItem'], 10, 2);
        add_filter('fluent_cart/module_settings/plugin_addons', [$this, 'addAddonCard']);
        add_action('admin_menu', [$this, 'addSubmenuPage'], 99);
        add_action('admin_menu', [$this, 'restoreSubmenuOrder'], PHP_INT_MAX);
    }

    public static function url(): string
    {
        return admin_url('admin.php?page=' . self::PAGE_SLUG);
    }

    /**
     * "Custom Fields" in FluentCart's own menu, under More. Item shape matches
     * AdminHelper::getMenuItems(): label, link, and a permission array checked
     * with PermissionManager::hasPermission().
     *
     * @param array $items
     * @param array $args  ['base_url' => string]
     */
    public function addMenuItem($items, $args = [])
    {
        if (!is_array($items)) {
            return $items;
        }

        $items[self::MENU_KEY] = [
            'label'      => __('Custom Fields', 'custom-meta-fields-for-fluentcart'),
            'link'       => self::url(),
            'permission' => ['store/settings'],
        ];

        return $items;
    }

    /**
     * A card in Settings → Features & addon → Plugin Addons. Shape matches the
     * entries FluentCart returns from GET settings/modules/plugin-addons
     * (docs/fluentcart/api/settings.md); this code only runs while the plugin
     * is active, so the card shows as Active.
     *
     * @param mixed $addons
     * @return array
     */
    public function addAddonCard($addons)
    {
        if (!is_array($addons)) {
            $addons = [];
        }
        if (isset($addons['custom-meta-fields-for-fluentcart'])) {
            return $addons;
        }

        $file = plugin_basename(UPFLUENT_CMF_FILE);
        $addons['custom-meta-fields-for-fluentcart'] = [
            'title'        => __('Custom Meta Fields', 'custom-meta-fields-for-fluentcart'),
            'description'  => __('Extra product and checkout fields, product identifiers (GTIN, MPN, brand) and Google-ready product data.', 'custom-meta-fields-for-fluentcart'),
            'logo'         => UPFLUENT_CMF_URL . 'assets/icon.svg',
            'dark_logo'    => UPFLUENT_CMF_URL . 'assets/icon.svg',
            'plugin_slug'  => dirname($file),
            'plugin_file'  => $file,
            'source_type'  => 'wordpress',
            'source_link'  => 'https://wordpress.org/plugins/custom-meta-fields-for-fluentcart/',
            'upcoming'     => false,
            'repo_link'    => 'https://wordpress.org/plugins/custom-meta-fields-for-fluentcart/',
            'is_installed' => true,
            'is_active'    => true,
        ];

        return $addons;
    }

    /**
     * FluentCart's own top bar (Dashboard, Orders, Products, More …) above our
     * screen, the way FluentCart shows it on its classic screens such as
     * Brands and Categories (FluentProducts::customizeTaxonomyScreen(),
     * FluentCart 2.3.3; same as Upsell & Cross-Sell). FluentCart loads these
     * files only on its own pages, so we load them here. FluentCart's
     * renderAdminMenu() honours its `fluent_cart/show_admin_top_bar` filter.
     * `Vite` is FluentCart's asset helper, not a documented API: without it the
     * screen simply has no bar.
     */
    public static function enqueueFluentCartChrome(): void
    {
        if (!class_exists('\\FluentCart\\App\\Vite') || !defined('FLUENTCART_VERSION')) {
            return;
        }
        \FluentCart\App\Vite::enqueueStyle('fluent_cart_admin_app_css', 'styles/tailwind/style.css');
        \FluentCart\App\Vite::enqueueScript('fluent_cart_admin_global_js', 'admin/global.js');
        // The bar's light/dark button and the stored mode (MenuHandler::enqueueDarkModeToggleForTaxonomy()).
        \FluentCart\App\Vite::enqueueScript('fluent_cart_dark_mode_toggle', 'admin/dark-mode-toggle.js', [], FLUENTCART_VERSION, true);
        add_action('in_admin_header', [self::class, 'renderFluentCartMenu']);
    }

    /** FluentCart's top bar, printed the way its classic screens print it. */
    public static function renderFluentCartMenu(): void
    {
        echo '<div style="margin-inline-start: -20px;" class="fc_taxonomy_menu" id="fct_admin_menu_holder">';
        do_action('fluent_cart/admin_menu'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- FluentCart's own action that prints its top bar.
        echo '</div>';
    }

    /** The page, under FluentCart in the WordPress sidebar. */
    public function addSubmenuPage(): void
    {
        global $submenu;
        $this->fluentCartOrder = array_keys($submenu['fluent-cart'] ?? []);

        add_submenu_page(
            'fluent-cart',
            __('Custom Meta Fields', 'custom-meta-fields-for-fluentcart'),
            __('Custom Fields', 'custom-meta-fields-for-fluentcart'),
            Permissions::menuCapability(),
            self::PAGE_SLUG,
            [$this, 'render']
        );
    }

    /**
     * add_submenu_page() ksort()s the parent's items. FluentCart keys its own
     * items by name ('dashboard', 'orders', ...), so that sort alphabetises its
     * menu and puts numerically keyed pages (ours)
     * first, which also repoints the top-level "FluentCart" link. Put
     * FluentCart's items back in their order, with added pages after them.
     */
    public function restoreSubmenuOrder(): void
    {
        global $submenu;
        if (!$this->fluentCartOrder || empty($submenu['fluent-cart']) || !is_array($submenu['fluent-cart'])) {
            return;
        }

        $items  = $submenu['fluent-cart'];
        $sorted = [];
        foreach ($this->fluentCartOrder as $key) {
            if (isset($items[$key])) {
                $sorted[$key] = $items[$key];
                unset($items[$key]);
            }
        }
        foreach ($items as $key => $item) {
            $sorted[$key] = $item;
        }
        $submenu['fluent-cart'] = $sorted;
    }

    /**
     * The settings screen. FluentCart's top bar is printed above it by
     * renderFluentCartMenu() (in_admin_header), with FluentCart's own admin
     * stylesheet loaded by enqueueFluentCartChrome().
     */
    public function render(): void
    {
        if (!Permissions::canManageDefinitions()) {
            echo '<div class="fct-cm-app"><section class="fct-cm-card fct-cm-card--note"><p>'
                . esc_html__('You do not have permission to manage custom fields.', 'custom-meta-fields-for-fluentcart')
                . '</p></section></div>';
            return;
        }

        echo UpdatesCard::html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in UpdatesCard::html()
        echo ReviewNotice::html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in ReviewNotice::html()
        echo '<div id="fct-custom-meta-app"></div>';
        echo '<div class="fct-cm-app fct-cm-app--legal' . (FluentHub::isPortalRequest() ? ' fct-cm-app--hub' : '') . '"><p class="fct-cm-legal">'
            . esc_html__('Custom Meta Fields for FluentCart is free and open source software, licensed under the GPL v2 or later. It is provided as is, without warranty of any kind.', 'custom-meta-fields-for-fluentcart')
            . '</p></div>';
    }

    public static function isCurrentPage(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return isset($_GET['page']) && sanitize_text_field(wp_unslash($_GET['page'])) === self::PAGE_SLUG;
    }
}
