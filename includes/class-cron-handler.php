<?php
declare(strict_types=1);

namespace CentralLogger;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Scheduled WP-Cron handler for log retention and rotation.
 */
final class CronHandler
{
    public const CRON_HOOK = 'central_logger_daily_prune_event';

    /**
     * Initialize cron hooks.
     */
    public static function init(): void
    {
        add_action(self::CRON_HOOK, [self::class, 'handleDailyPruning']);
    }

    /**
     * Register daily schedule on plugin activation.
     */
    public static function schedule(): void
    {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK);
        }
    }

    /**
     * Unschedule cron on plugin deactivation.
     */
    public static function unschedule(): void
    {
        $timestamp = wp_next_scheduled(self::CRON_HOOK);
        if ($timestamp) {
            wp_unschedule_event($timestamp, self::CRON_HOOK);
        }
    }

    /**
     * Daily pruning worker callback.
     *
     * Applies per-plugin retention overrides independently from the global retention period.
     */
    public static function handleDailyPruning(): void
    {
        $settings = LogManager::getSettings();
        $globalRetentionDays = (int) ($settings['retention_days'] ?? 30);
        $retentionOverrides = LogManager::getRetentionOverrides();
        $totalDeleted = 0;

        foreach ($retentionOverrides as $pluginSlug => $pluginDays) {
            if ($pluginDays > 0) {
                $totalDeleted += self::pruneForPlugin($pluginSlug, $pluginDays);
            }
        }

        if ($globalRetentionDays > 0) {
            $totalDeleted += self::prune($globalRetentionDays, array_keys($retentionOverrides));
        }

        if ($totalDeleted > 0) {
            delete_transient('cl_distinct_source_plugins');
        }
    }

    /**
     * Prune logs older than N days using chunked batch deletions.
     *
     * @param int $retentionDays Days to retain.
     * @param string[] $excludePlugins Plugin slugs governed by their own retention overrides.
     * @return int Number of deleted rows.
     */
    public static function prune(int $retentionDays, array $excludePlugins = []): int
    {
        global $wpdb;

        if ($retentionDays <= 0) {
            return 0;
        }

        $table = Installer::getTableName();
        $cutoffDate = gmdate('Y-m-d H:i:s', time() - ($retentionDays * DAY_IN_SECONDS));
        $totalDeleted = 0;
        $batchLimit = 5000;

        $cleanExcluded = array_values(array_filter(array_map('sanitize_key', $excludePlugins), static fn (string $s): bool => $s !== ''));

        // Perform chunked batch deletions to prevent table locking on large datasets
        do {
            if (!empty($cleanExcluded)) {
                $placeholders = implode(', ', array_fill(0, count($cleanExcluded), '%s'));
                $params = array_merge([$cutoffDate], $cleanExcluded, [$batchLimit]);
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
                $deleted = $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE timestamp < %s AND source_plugin NOT IN ({$placeholders}) LIMIT %d", ...$params));
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
                $deleted = $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE timestamp < %s LIMIT %d", $cutoffDate, $batchLimit));
            }

            if ($deleted === false || $deleted <= 0) {
                break;
            }

            $totalDeleted += (int) $deleted;
        } while ($deleted === $batchLimit);

        return $totalDeleted;
    }

    /**
     * Prune logs for a single source plugin older than N days using idx_plugin_time.
     *
     * @param string $sourcePlugin Source plugin slug.
     * @param int $retentionDays Days to retain.
     * @return int Number of deleted rows.
     */
    public static function pruneForPlugin(string $sourcePlugin, int $retentionDays): int
    {
        global $wpdb;

        $pluginSlug = sanitize_key($sourcePlugin);
        if ($pluginSlug === '' || $retentionDays <= 0) {
            return 0;
        }

        $table = Installer::getTableName();
        $cutoffDate = gmdate('Y-m-d H:i:s', time() - ($retentionDays * DAY_IN_SECONDS));
        $totalDeleted = 0;
        $batchLimit = 5000;

        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
            $deleted = $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE source_plugin = %s AND timestamp < %s LIMIT %d", $pluginSlug, $cutoffDate, $batchLimit));

            if ($deleted === false || $deleted <= 0) {
                break;
            }

            $totalDeleted += (int) $deleted;
        } while ($deleted === $batchLimit);

        return $totalDeleted;
    }

    /**
     * Clear all logs completely.
     *
     * @return int Number of deleted rows.
     */
    public static function truncateLogs(): int
    {
        global $wpdb;
        $table = Installer::getTableName();

        // Invalidate distinct plugins transient cache
        delete_transient('cl_distinct_source_plugins');

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $deleted = $wpdb->query("TRUNCATE TABLE {$table}");
        return (int) $deleted;
    }
}
