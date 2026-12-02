<?php

namespace UpfluentSf;

defined('ABSPATH') || exit;

/**
 * "Get updates" card at the top of this plugin's own screen (owner, 30 Nov
 * 2026). It is a plain link to the sign-up page on upfluent.io: the plugin
 * sends nothing and stores nothing. The link carries UTM parameters naming
 * this plugin, so upfluent.io can count sign-ups per plugin. Shown to
 * administrators only, on this screen only (no admin-wide notice).
 */
class UpdatesCard
{
    const URL    = 'https://upfluent.io/updates/';
    const SOURCE = 'upfluent-3pl-connector-for-shipfusion-and-fluentcart';
    const HANDLE = 'upfluent-sf-updates';

    /** The sign-up link with this plugin's tracking parameters. */
    public static function url(): string
    {
        return add_query_arg([
            'utm_source'   => self::SOURCE,
            'utm_medium'   => 'plugin',
            'utm_campaign' => 'plugin-updates',
            'utm_content'  => 'admin-card',
        ], self::URL);
    }

    /** Loads the card's styles on the screen whose ?page= is $page. */
    public static function register(string $page): void
    {
        add_action('admin_enqueue_scripts', function () use ($page) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only reads which admin screen this is
            if (!isset($_GET['page']) || sanitize_text_field(wp_unslash($_GET['page'])) !== $page) {
                return;
            }
            wp_register_style(self::HANDLE, false, [], UPFLUENT_SF_VERSION);
            wp_enqueue_style(self::HANDLE);
            wp_add_inline_style(self::HANDLE, self::css());
        });
    }

    public static function html(): string
    {
        if (!current_user_can('manage_options')) {
            return '';
        }

        return '<div class="upfluent-sf-updates"><div class="upfluent-sf-updates-icon" aria-hidden="true">'
            . '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg>'
            . '</div><div class="upfluent-sf-updates-body">'
            . '<p class="upfluent-sf-updates-title">' . esc_html__('New Fluent plugins, in your inbox', 'upfluent-3pl-connector-for-shipfusion-and-fluentcart') . '</p>'
            . '<p class="upfluent-sf-updates-text">' . esc_html__('We make free plugins for FluentCart, FluentCRM and the rest of the Fluent suite. Get one short email when a new plugin or a big update ships.', 'upfluent-3pl-connector-for-shipfusion-and-fluentcart') . '</p>'
            . '</div><div class="upfluent-sf-updates-action">'
            . '<a class="upfluent-sf-updates-btn" href="' . esc_url(self::url()) . '" target="_blank" rel="noopener">' . esc_html__('Get updates', 'upfluent-3pl-connector-for-shipfusion-and-fluentcart') . '</a>'
            . '<span class="upfluent-sf-updates-note">' . esc_html__('Opens upfluent.io. Unsubscribe any time.', 'upfluent-3pl-connector-for-shipfusion-and-fluentcart') . '</span>'
            . '</div></div>';
    }

    private static function css(): string
    {
        $c = '.upfluent-sf-updates';
        return $c . '{display:flex;align-items:center;gap:16px;box-sizing:border-box;max-width:1080px;margin:16px 20px 8px 0;padding:16px 20px;'
            . 'background:linear-gradient(135deg,#f4f3ff 0%,#ffffff 70%);border:1px solid #d9d6fe;border-left:4px solid #635bff;border-radius:12px;'
            . 'box-shadow:0 1px 2px rgba(16,24,40,.06);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:#1d2327}'
            . $c . '-icon{flex:0 0 44px;height:44px;border-radius:10px;background:#635bff;color:#fff;display:flex;align-items:center;justify-content:center}'
            . $c . '-body{flex:1 1 auto;min-width:0}'
            . $c . ' p{margin:0}'
            . $c . '-title{font-size:15px;font-weight:600;line-height:1.4;color:inherit}'
            . $c . '-text{font-size:13px;line-height:1.5;color:#50575e;margin-top:2px!important}'
            . $c . '-action{flex:0 0 auto;display:flex;flex-direction:column;align-items:flex-end;gap:4px}'
            . $c . ' a' . $c . '-btn,' . $c . ' a' . $c . '-btn:visited{display:inline-block;padding:9px 18px;border-radius:8px;background:#635bff;color:#fff;font-size:13px;font-weight:600;text-decoration:none;white-space:nowrap}'
            . $c . ' a' . $c . '-btn:hover,' . $c . ' a' . $c . '-btn:focus{background:#4f46e5;color:#fff}'
            . $c . '-note{font-size:11px;color:#646970}'
            . '@media (max-width:782px){' . $c . '{flex-wrap:wrap;margin-right:10px}' . $c . '-action{align-items:flex-start}}'
            . 'body.fluent_theme_dark ' . $c . ',html.fluent_theme_dark ' . $c . ',html.dark ' . $c . '{background:linear-gradient(135deg,#252347 0%,#1d1d1d 70%);border-color:#3b3770;color:#f3f0e8}'
            . 'body.fluent_theme_dark ' . $c . '-text,html.fluent_theme_dark ' . $c . '-text,html.dark ' . $c . '-text,body.fluent_theme_dark ' . $c . '-note,html.fluent_theme_dark ' . $c . '-note,html.dark ' . $c . '-note{color:#a3a09a}';
    }
}
