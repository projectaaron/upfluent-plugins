<?php
/**
 * FluentCart add-on registrar
 * -------------------------------------------------------------------------
 * Surfaces this plugin natively inside FluentCart's admin so it stays visible
 * even when FluentHub combines all the Fluent apps into one menu:
 *
 *   1. A card in FluentCart's "Features & addon" list
 *      (Settings → Features & addon) — shows as "Active" while the plugin is on.
 *   2. An item in FluentCart's admin navigation that opens the plugin's
 *      settings page.
 *
 * Both render through FluentCart's own Vue app (via PHP filters), so unlike a
 * JS-injected menu item they survive FluentHub's combined-menu mode.
 *
 * The card entry matches the exact shape FluentCart returns from
 * `GET /settings/modules/plugin-addons` (see docs/fluentcart/api/settings.md):
 *   title, description, logo, dark_logo, plugin_slug, plugin_file,
 *   source_type, source_link, upcoming, repo_link, is_installed, is_active
 *
 * Requirements: WordPress + FluentCart active. No other dependencies.
 *
 * Notes:
 *  - `settings_page` is the `?page=` slug of the plugin's standalone settings
 *    page (registered however you like — e.g. add_menu_page/add_submenu_page).
 *  - `plugin_file` should be "<dir>/<file>.php" (what plugin_basename returns
 *    for the MAIN plugin file) so FluentCart can detect the active state.
 * -------------------------------------------------------------------------
 */

namespace UpfluentUps;

defined('ABSPATH') || exit;

class AddonRegistrar
{
    /** @var array<string,mixed> */
    private $config;

    /**
     * @param array $config {
     *   @type string $key           Unique addon slug (required).
     *   @type string $title         Display name (required).
     *   @type string $description   Short description shown on the card.
     *   @type string $settings_page The ?page= slug of your settings page (required for the nav link).
     *   @type string $plugin_file   plugin_basename() of your main plugin file (for active-state detection).
     *   @type string $logo          Absolute URL to a logo (SVG/PNG) for light UI (optional).
     *   @type string $dark_logo     Absolute URL to a logo for dark UI (optional; falls back to logo).
     *   @type string $source_type   'wordpress' | 'github' | 'cdn' (default 'github').
     *   @type string $source_link   URL to the addon source/zip (optional).
     *   @type string $repo_link     Link shown on the addon card (optional).
     *   @type array  $permission    FluentCart permission keys for the nav item (default ['is_super_admin']).
     *   @type string $nav_label     Label for the nav entry (defaults to $title, which names the product).
     * }
     */
    public function __construct(array $config)
    {
        $this->config = array_merge([
            'key'           => '',
            'title'         => '',
            'description'   => '',
            'settings_page' => '',
            'plugin_file'   => '',
            'logo'          => '',
            'dark_logo'     => '',
            'source_type'   => 'github',
            'source_link'   => '',
            'repo_link'     => '',
            'permission'    => ['is_super_admin'],
            'nav_label'     => '',
        ], $config);

        if (empty($this->config['key']) || empty($this->config['title'])) {
            return; // misconfigured — do nothing rather than register a broken entry
        }

        add_filter('fluent_cart/module_settings/plugin_addons', [$this, 'registerAddonCard']);
        add_filter('fluent_cart/global_admin_menu_more_items', [$this, 'registerNavItem']);
    }

    /**
     * Add the card to Settings → Features & addon.
     * Matches FluentCart core's addon entry shape exactly.
     *
     * @param mixed $addons
     * @return array
     */
    public function registerAddonCard($addons): array
    {
        if (!is_array($addons)) {
            $addons = [];
        }

        // Don't clobber an entry FluentCart (or another registrar) already set.
        if (isset($addons[$this->config['key']])) {
            return $addons;
        }

        $plugin_file = $this->config['plugin_file'];
        $plugin_slug = $plugin_file ? dirname($plugin_file) : $this->config['key'];
        $logo        = $this->config['logo'];
        $dark_logo   = $this->config['dark_logo'] ?: $logo;

        $addons[$this->config['key']] = [
            'title'        => $this->config['title'],
            'description'  => $this->config['description'],
            'logo'         => $logo,
            'dark_logo'    => $dark_logo,
            'plugin_slug'  => $plugin_slug,
            'plugin_file'  => $plugin_file,
            'source_type'  => $this->config['source_type'],
            'source_link'  => $this->config['source_link'],
            'upcoming'     => false,
            'repo_link'    => $this->config['repo_link'],
            // The plugin is running if this code executes, so it is
            // installed and active. FluentCart may recompute these from
            // plugin_file; providing them keeps the card correct if it
            // merges our entry instead.
            'is_installed' => true,
            'is_active'    => $this->is_plugin_active($plugin_file),
        ];

        return $addons;
    }

    /**
     * Add a nav item to FluentCart's admin menu (the "more" group, alongside
     * Integrations / Coupons / Taxes) that opens the plugin's settings page.
     *
     * @param mixed $items
     * @return array
     */
    public function registerNavItem($items): array
    {
        if (!is_array($items)) {
            $items = [];
        }
        if (empty($this->config['settings_page'])) {
            return $items;
        }

        $base = admin_url('admin.php?page=' . $this->config['settings_page']);

        $items[$this->config['key']] = [
            // Navigation says where you land; the addon card says what the
            // product is. They are allowed to differ, and usually should.
            'label'      => $this->config['nav_label'] ?: $this->config['title'],
            'link'       => $base,
            'permission' => $this->config['permission'],
        ];

        return $items;
    }

    /**
     * Whether the given plugin file is active. Loads the plugin helper if
     * is_plugin_active() isn't available yet (early hook contexts).
     *
     * @param string $plugin_file
     * @return bool
     */
    private function is_plugin_active($plugin_file): bool
    {
        if (!$plugin_file) {
            return true; // registered inline; assume active
        }
        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        return is_plugin_active($plugin_file);
    }
}
