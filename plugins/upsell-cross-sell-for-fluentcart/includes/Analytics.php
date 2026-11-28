<?php
/**
 * Analytics - lightweight impression, conversion, and revenue tracking.
 *
 * Uses a single custom table with daily aggregation to prevent bloat.
 * One row per offer per day.
 */

namespace UpfluentUps;

defined('ABSPATH') || exit;

class Analytics {

    const TABLE_NAME = 'fcu_analytics';

    /**
     * Get the full table name with wpdb prefix.
     *
     * @return string
     */
    public static function table() {
        global $wpdb;
        return $wpdb->prefix . self::TABLE_NAME;
    }

    /**
     * Window-start date on the store's LOCAL clock, to match the local-time
     * writes (record_impression/record_conversion use current_time('Y-m-d')).
     * Reads previously used UTC gmdate(), so day-boundary rows drifted in and
     * out of the 7/30/90-day windows.
     *
     * @param int $days
     * @return string Y-m-d
     */
    private static function since($days) {
        return wp_date('Y-m-d', time() - ((int) $days * DAY_IN_SECONDS));
    }

    /**
     * Create the analytics table for the current site, or bring it up to this
     * definition. Run by Offer::maybe_upgrade() when the stored data version
     * differs, and by write() when the table is missing.
     *
     * Written the way dbDelta() parses it: plain CREATE TABLE (so it can
     * compare an existing table), one column per line, two spaces after
     * PRIMARY KEY, no spaces inside the key column lists. No standalone key on
     * offer_id: the composite UNIQUE KEY already serves offer_id lookups.
     */
    public static function create_table() {
        global $wpdb;

        $table   = self::table();
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
offer_id bigint(20) unsigned NOT NULL,
event_date date NOT NULL,
impressions int(10) unsigned NOT NULL DEFAULT 0,
conversions int(10) unsigned NOT NULL DEFAULT 0,
revenue bigint(20) NOT NULL DEFAULT 0,
PRIMARY KEY  (id),
UNIQUE KEY offer_date (offer_id,event_date),
KEY idx_event_date (event_date)
) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    /**
     * Run a write. When it fails because the table is not there (a site added
     * to a network after activation, a restored database), create the table
     * and run it once more.
     *
     * @param callable $run Runs the prepared query; returns $wpdb->query()'s result.
     */
    private static function write($run) {
        global $wpdb;
        if (false !== $run()) {
            return;
        }
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- does the plugin's own table exist; not cached on purpose.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
            self::create_table();
            $run();
        }
    }

    /**
     * Record an impression for an offer (today). The plugin's own counter
     * table, written with one atomic upsert: there is no WordPress API for it
     * and nothing to cache.
     *
     * @param int $offer_id
     */
    public static function record_impression($offer_id) {
        global $wpdb;
        $table = self::table();
        $today = current_time('Y-m-d');
        self::write(function () use ($wpdb, $table, $offer_id, $today) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin's own table (see above).
            return $wpdb->query($wpdb->prepare(
                'INSERT INTO %i (offer_id, event_date, impressions) VALUES (%d, %s, 1)
                 ON DUPLICATE KEY UPDATE impressions = impressions + 1',
                $table,
                $offer_id,
                $today
            ));
        });
    }

    /**
     * Record a conversion for an offer (today).
     *
     * @param int $offer_id
     * @param int $revenue_cents Revenue in cents.
     */
    public static function record_conversion($offer_id, $revenue_cents = 0) {
        global $wpdb;
        $table = self::table();
        $today = current_time('Y-m-d');
        self::write(function () use ($wpdb, $table, $offer_id, $today, $revenue_cents) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin's own table (see record_impression()).
            return $wpdb->query($wpdb->prepare(
                'INSERT INTO %i (offer_id, event_date, conversions, revenue) VALUES (%d, %s, 1, %d)
                 ON DUPLICATE KEY UPDATE conversions = conversions + 1, revenue = revenue + %d',
                $table,
                $offer_id,
                $today,
                $revenue_cents,
                $revenue_cents
            ));
        });
    }

    /**
     * Get aggregated stats across all offers.
     *
     * @param int $days Number of days to look back.
     * @return array
     */
    public static function get_global_stats($days = 30) {
        global $wpdb;
        $table = self::table();
        $since = self::since($days);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin's own table; the stats screen shows current numbers.
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT
                COALESCE(SUM(impressions), 0) AS impressions,
                COALESCE(SUM(conversions), 0) AS conversions,
                COALESCE(SUM(revenue), 0) AS revenue
             FROM %i
             WHERE event_date >= %s',
            $table,
            $since
        ), ARRAY_A);

        $impressions = (int) ($row['impressions'] ?? 0);
        $conversions = (int) ($row['conversions'] ?? 0);

        return [
            'impressions'     => $impressions,
            'conversions'     => $conversions,
            'conversion_rate' => $impressions > 0 ? round(($conversions / $impressions) * 100, 2) : 0,
            'revenue'         => (int) ($row['revenue'] ?? 0),
        ];
    }

    /**
     * Get per-offer stats for all offers within a date range.
     *
     * @param int $days Number of days to look back.
     * @return array Rows of offer_id, impressions, conversions, conversion_rate, revenue.
     */
    public static function get_all_offer_stats($days = 30) {
        global $wpdb;
        $table = self::table();
        $since = self::since($days);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin's own table; the stats screen shows current numbers.
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT
                offer_id,
                COALESCE(SUM(impressions), 0) AS impressions,
                COALESCE(SUM(conversions), 0) AS conversions,
                COALESCE(SUM(revenue), 0) AS revenue
             FROM %i
             WHERE event_date >= %s
             GROUP BY offer_id
             ORDER BY revenue DESC',
            $table,
            $since
        ), ARRAY_A);

        $results = [];
        foreach ($rows as $row) {
            $offer_id    = (int) $row['offer_id'];
            $impressions = (int) $row['impressions'];
            $conversions = (int) $row['conversions'];

            $results[] = [
                'offer_id'        => $offer_id,
                'impressions'     => $impressions,
                'conversions'     => $conversions,
                'conversion_rate' => $impressions > 0 ? round(($conversions / $impressions) * 100, 2) : 0,
                'revenue'         => (int) $row['revenue'],
            ];
        }

        return $results;
    }
}
