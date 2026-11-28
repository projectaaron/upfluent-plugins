<?php
/**
 * FluentHub (fluent-toolkit) portal integration.
 *
 * FluentHub's "unified UI" replaces the WordPress admin chrome with its own
 * workspace shell — a product sidebar plus a top bar — and wraps the page of
 * any app that has registered itself. This class registers our offers screen
 * so it loads inside that shell like FluentCart, FluentCRM and the rest.
 *
 * EVERY detail below is read from fluent-toolkit's own source
 * (Classes/UnifiedUiHandler.php, Classes/AdminMenu.php), not inferred:
 *
 *  - The plugin is `fluent-toolkit`; the UI calls itself FluentHub. Presence is
 *    `defined('FLUENT_TOOLKIT_VERSION')`.
 *  - Apps are registered through `fluent_toolkit/unified_apps`, an array KEYED
 *    BY ADMIN PAGE SLUG. The shell decides whether to wrap the current request
 *    with `isset($apps[$plugin_page])`, so our key must be our page slug.
 *  - Our screen is a SUBMENU of `fluent-cart`, so the descriptor must carry
 *    `parent_slug`. Without it the handler builds the hook name as
 *    `toplevel_page_upfluent-ups`, which never fires for a submenu page, and the
 *    shell silently does not render. (`fluent-mail` under `options-general.php`
 *    is the same case upstream.)
 *  - `disabled => true` keeps the entry OUT of the sidebar as its own product
 *    while still satisfying the `isset()` test above — which is exactly what
 *    "nested inside Commerce" needs. The sidebar's own render loop filters on
 *    `disabled` and `group`; it does NOT read `hide_on_menu`, despite that key
 *    appearing upstream, so `disabled` is the only thing that actually hides
 *    an entry.
 *  - The links themselves already reach the sidebar through FluentCart:
 *    `AddonRegistrar` hooks `fluent_cart/global_admin_menu_more_items`,
 *    FluentCart folds those into its menu under "More", and FluentHub mirrors
 *    FluentCart's menu verbatim into the Commerce section.
 *
 * The filter fires on `init` priority 10 inside FluentHub, whereas the plugin's
 * own bootstrap can run as late as `init` priority 20 — so this class is
 * registered from `plugins_loaded` in the main plugin file, independent of
 * FluentCart detection, the same way the addon registrar is.
 */

namespace UpfluentUps;

defined('ABSPATH') || exit;

class FluentHub {

    /** Our admin page slug — also the key FluentHub matches on. */
    const PAGE_SLUG = 'upfluent-ups';

    /** The FluentCart menu our page is a submenu of. */
    const PARENT_SLUG = 'fluent-cart';

    public function __construct() {
        add_filter('fluent_toolkit/unified_apps', [$this, 'register_app']);
    }

    /**
     * Add our screen to FluentHub's app registry.
     *
     * @param array $apps
     * @return array
     */
    public function register_app($apps) {
        if (!is_array($apps)) {
            return $apps;
        }

        $base = admin_url('admin.php?page=' . self::PAGE_SLUG);

        $apps[self::PAGE_SLUG] = [
            // Hidden as its own sidebar product — our links live under
            // Commerce. See the class docblock for why this is `disabled`
            // rather than `hide_on_menu`.
            'disabled'      => true,
            'title'         => __('Upsell Offers', 'upsell-cross-sell-for-fluentcart'),
            'parent_slug'   => self::PARENT_SLUG,
            'dashboard_url' => $base . '#/',
            // Read for the shell's mobile quick-nav even while disabled.
            'items'         => [
                'fcu_offers' => [
                    'title' => __('Offers', 'upsell-cross-sell-for-fluentcart'),
                    'url'   => $base . '#/',
                ],
            ],
            // Our admin CSS paints with FluentCart's --fct-* tokens, whose
            // .fluent_theme_dark values follow the portal's theme toggle, so
            // the page does not stay stuck in light.
            'has_dark_mode' => true,
        ];

        return $apps;
    }
}
