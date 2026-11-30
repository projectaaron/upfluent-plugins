<?php
/**
 * Plugin Name: Upsell & Cross-Sell for FluentCart
 * Description: Lightweight upsell and cross-sell offers for FluentCart. Frequently bought together bundles, product page cross-sells, and post-purchase offers with discount support and analytics.
 * Version: 2.0.1
 * Author: upfluent.io
 * Author URI: https://upfluent.io/
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Requires Plugins: fluent-cart
 * Text Domain: upsell-cross-sell-for-fluentcart
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

defined('ABSPATH') || exit;

// One copy at a time: another copy of this plugin has already loaded.
if (defined('UPFLUENT_UPS_VERSION')) {
    return;
}

define('UPFLUENT_UPS_VERSION', '2.0.1');
define('UPFLUENT_UPS_FILE', __FILE__);
define('UPFLUENT_UPS_DIR', plugin_dir_path(__FILE__));
define('UPFLUENT_UPS_URL', plugin_dir_url(__FILE__));
// The oldest FluentCart this version runs on; below it the plugin does not boot.
define('UPFLUENT_UPS_MIN_FLUENTCART', '2.3.0');
// Version of the stored data (analytics table, offer meta). Stored in the
// `fcu_db_version` option; Offer::maybe_upgrade() runs when the two differ.
define('UPFLUENT_UPS_DB_VERSION', '2');

require_once UPFLUENT_UPS_DIR . 'includes/Offer.php';
require_once UPFLUENT_UPS_DIR . 'includes/Analytics.php';
require_once UPFLUENT_UPS_DIR . 'includes/Frontend.php';
require_once UPFLUENT_UPS_DIR . 'includes/CartHandler.php';
require_once UPFLUENT_UPS_DIR . 'includes/AddonRegistrar.php';
require_once UPFLUENT_UPS_DIR . 'includes/FluentHub.php';
require_once UPFLUENT_UPS_DIR . 'includes/Uninstaller.php';

/** Support link on the Plugins screen. */
add_filter('plugin_row_meta', function ($links, $file) {
    if ($file === plugin_basename(UPFLUENT_UPS_FILE)) {
        $links[] = '<a href="' . esc_url('https://upfluent.io/support/') . '" target="_blank" rel="noopener">' . esc_html__('Support', 'upsell-cross-sell-for-fluentcart') . '</a>';
    }
    return $links;
}, 10, 2);

/**
 * Wiring, on plugins_loaded before FluentCart fires fluentcart_loaded there
 * (priority 10, boot/app.php, 2.3.3). By then every plugin file is loaded, so
 * the check for the 1.x copy also holds when this copy loaded first (network
 * activated).
 */
add_action('plugins_loaded', function () {
    /**
     * One copy at a time. The plugin before 2.0.0 lives in the folder
     * fluentcart-upsell and uses the same offers and statistics. While it is
     * active this copy does nothing and asks administrators to deactivate it.
     */
    if (defined('FCU_VERSION') || class_exists('FCU_Offer', false)) {
        $old_copy_notice = function () {
            $old = 'fluentcart-upsell/fluentcart-upsell.php';
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
            $network = is_multisite() && is_plugin_active_for_network($old);
            if (!current_user_can($network ? 'manage_network_plugins' : 'activate_plugins') || $network !== is_network_admin()) {
                return;
            }
            $base = $network ? network_admin_url('plugins.php') : admin_url('plugins.php');
            $url  = wp_nonce_url(add_query_arg(['action' => 'deactivate', 'plugin' => rawurlencode($old)], $base), 'deactivate-plugin_' . $old);
            printf(
                '<div class="notice notice-warning"><p>%s</p><p><a class="button button-primary" href="%s">%s</a></p></div>',
                esc_html__('Upsell & Cross-Sell for FluentCart 2.0 is waiting for the old copy of the plugin (folder fluentcart-upsell) to be deactivated. Your offers and statistics are shared and stay as they are. Delete the old copy only after this one is active.', 'upsell-cross-sell-for-fluentcart'),
                esc_url($url),
                esc_html__('Deactivate the old copy', 'upsell-cross-sell-for-fluentcart')
            );
        };
        add_action('admin_notices', $old_copy_notice);
        add_action('network_admin_notices', $old_copy_notice);
        return;
    }

    // FLUENTCART_VERSION is defined in fluent-cart.php (checked on 2.3.3).
    $too_old = defined('FLUENTCART_VERSION') && version_compare(FLUENTCART_VERSION, UPFLUENT_UPS_MIN_FLUENTCART, '<');

    // FluentCart missing: tell administrators (WordPress 6.5+ normally blocks
    // activation through Requires Plugins; this covers a later deactivation).
    add_action('admin_notices', function () {
        if (class_exists('FluentCart\App\App') || !current_user_can('activate_plugins')) {
            return;
        }
        $message = sprintf(
            /* translators: 1: plugin name, 2: link to FluentCart */
            esc_html__('%1$s needs %2$s to be installed and active.', 'upsell-cross-sell-for-fluentcart'),
            '<strong>' . esc_html__('Upsell & Cross-Sell for FluentCart', 'upsell-cross-sell-for-fluentcart') . '</strong>',
            '<a href="' . esc_url('https://fluentcart.com/?by=272') . '" target="_blank" rel="sponsored noopener">FluentCart</a>'
        );
        echo '<div class="notice notice-error"><p>' . wp_kses_post($message) . '</p></div>';
    });

    // Register as a FluentCart addon (card in Features & addon + nav item). The
    // nav item and the FluentHub entry open the offers page, which an older
    // FluentCart does not get. On init, so the labels can be translated
    // (WordPress loads translations from after_setup_theme); FluentCart reads
    // both filters later, when it renders its menu and its add-on list.
    add_action('init', function () use ($too_old) {
        new \UpfluentUps\AddonRegistrar([
            'key'           => 'upsell-cross-sell-for-fluentcart',
            'title'         => __('Upsell & Cross-Sell', 'upsell-cross-sell-for-fluentcart'),
            'description'   => __('Frequently bought together bundles, cross-sell carousels, product add-ons, volume discounts and post-purchase offers with discount support and analytics.', 'upsell-cross-sell-for-fluentcart'),
            'settings_page' => $too_old ? '' : 'upfluent-ups',
            'plugin_file'   => plugin_basename(UPFLUENT_UPS_FILE),
            'logo'          => UPFLUENT_UPS_URL . 'assets/images/logo.svg',
            'dark_logo'     => UPFLUENT_UPS_URL . 'assets/images/logo-dark.svg',
            'repo_link'     => 'https://upfluent.io/support/',
            // One nav entry only — FluentCart lists it under "More" and FluentHub
            // mirrors that into Commerce.
            'nav_label'     => __('Upsell Offers', 'upsell-cross-sell-for-fluentcart'),
        ]);
    }, 1);

    // FluentHub (fluent-toolkit) portal integration, independent of FluentCart
    // (FluentHub builds its app registry on init).
    if (!$too_old) {
        new \UpfluentUps\FluentHub();
    }

    // Boot when FluentCart has loaded (fires on plugins_loaded).
    add_action('fluentcart_loaded', function () use ($too_old) {
        if ($too_old) {
            add_action('admin_notices', function () {
                if (!current_user_can('manage_options')) {
                    return;
                }
                $message = sprintf(
                    /* translators: 1: plugin name, 2: minimum FluentCart version, 3: installed FluentCart version */
                    __('%1$s needs FluentCart %2$s or newer. This site runs FluentCart %3$s, so its offers are switched off until FluentCart is updated.', 'upsell-cross-sell-for-fluentcart'),
                    __('Upsell & Cross-Sell for FluentCart', 'upsell-cross-sell-for-fluentcart'),
                    UPFLUENT_UPS_MIN_FLUENTCART,
                    defined('FLUENTCART_VERSION') ? FLUENTCART_VERSION : ''
                );
                echo '<div class="notice notice-error"><p>' . esc_html($message) . '</p></div>';
            });
            return;
        }

        add_action('init', [\UpfluentUps\Offer::class, 'register_post_type']);

        if (is_admin()) {
            require_once UPFLUENT_UPS_DIR . 'includes/Admin.php';
            require_once UPFLUENT_UPS_DIR . 'includes/UpdatesCard.php';
            new \UpfluentUps\Admin();
            \UpfluentUps\UpdatesCard::register('upfluent-ups');
            add_action('admin_init', [\UpfluentUps\Offer::class, 'maybe_upgrade']);
        }

        new \UpfluentUps\Frontend();
        new \UpfluentUps\CartHandler();
    });

    // [upfluent_ups_offers] and [fluentcart_upsell], also without FluentCart
    // (they render nothing then), so pages never print the raw tag.
    add_action('init', [\UpfluentUps\Frontend::class, 'register_shortcodes']);
}, 5);

/**
 * Run on plugin activation. A network activation runs this for the current
 * site only; every other site is brought up to date by Offer::maybe_upgrade()
 * on its own admin side.
 */
register_activation_hook(__FILE__, [\UpfluentUps\Offer::class, 'maybe_upgrade']);

register_uninstall_hook(__FILE__, ['\\UpfluentUps\\Uninstaller', 'run']);
