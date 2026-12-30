<?php
namespace Matdan;

defined('ABSPATH') || exit;

final class RateLimiter
{
    /** Count a hit; throws once more than $max happen inside $window seconds. */
    public static function hit(string $action, string $who, int $max, int $window): void
    {
        global $wpdb;
        $t = Schema::table('rate');
        $bucket = Crypto::mac($action . '|' . $who, 'rate');
        $now = time();
        // Single statement, so parallel requests cannot slip past the limit.
        $wpdb->query($wpdb->prepare(
            "INSERT INTO $t (bucket, hits, resets_at) VALUES (%s, 1, %d)
             ON DUPLICATE KEY UPDATE hits = IF(resets_at <= %d, 1, hits + 1), resets_at = IF(resets_at <= %d, %d, resets_at)",
            $bucket, $now + $window, $now, $now, $now + $window
        ));
        $hits = (int) $wpdb->get_var($wpdb->prepare("SELECT hits FROM $t WHERE bucket = %s", $bucket));
        if ($hits > $max) {
            if ($hits === $max + 1) {
                Audit::log('rate_limited', ['action' => $action]);
            }
            throw new Problem(mt('Too many attempts. Please wait a while and try again.'), 429, 'rate_limited');
        }
    }

    public static function clear(string $action, string $who): void
    {
        global $wpdb;
        $wpdb->delete(Schema::table('rate'), ['bucket' => Crypto::mac($action . '|' . $who, 'rate')]);
    }

    public static function ip(): string
    {
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $proxies = array_filter(array_map('trim', explode(',', (string) Settings::get('trusted_proxy'))));
        if ($proxies && in_array($remote, $proxies, true)) {
            $chain = array_map('trim', explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')));
            // The right-most address is the one our own proxy observed.
            $client = end($chain);
            if (filter_var($client, FILTER_VALIDATE_IP)) {
                return $client;
            }
        }
        return $remote;
    }

    public static function purge(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM ' . Schema::table('rate') . ' WHERE resets_at < %d', time()));
    }
}
