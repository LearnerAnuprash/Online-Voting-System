<?php
namespace Matdan;

defined('ABSPATH') || exit;

/**
 * Append-only, hash-chained log. Casting a vote is NOT logged here: a timestamped
 * entry per vote would add another way to correlate voters with ballots.
 */
final class Audit
{
    public static function log(string $action, array $details = []): void
    {
        global $wpdb;
        $t = Schema::table('audit');
        $lock = $wpdb->prefix . 'matdan_audit';
        if (!(int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 10)', $lock))) {
            throw new \RuntimeException('Audit log is unavailable.');
        }
        try {
            $row = [
                'at' => gmdate('Y-m-d H:i:s'),
                'actor_id' => get_current_user_id(),
                'action' => $action,
                'details' => (string) wp_json_encode($details, JSON_UNESCAPED_UNICODE),
                'prev_hash' => (string) ($wpdb->get_var("SELECT hash FROM $t ORDER BY id DESC LIMIT 1") ?: str_repeat('0', 64)),
            ];
            $row['hash'] = self::hash($row);
            if (!$wpdb->insert($t, $row)) {
                throw new \RuntimeException('Audit log write failed.');
            }
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    private static function hash(array $r): string
    {
        return Crypto::mac(implode('|', [$r['prev_hash'], $r['at'], (int) $r['actor_id'], $r['action'], $r['details']]), 'audit');
    }

    /** @return int|null id of the first entry that was altered or whose predecessor is missing */
    public static function firstBroken(): ?int
    {
        global $wpdb;
        $t = Schema::table('audit');
        $prev = str_repeat('0', 64);
        $after = 0;
        while ($rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $t WHERE id > %d ORDER BY id LIMIT 1000", $after), ARRAY_A)) {
            foreach ($rows as $r) {
                if (!hash_equals($prev, $r['prev_hash']) || !hash_equals(self::hash($r), $r['hash'])) {
                    return (int) $r['id'];
                }
                $prev = $r['hash'];
                $after = (int) $r['id'];
            }
        }
        return null;
    }
}
