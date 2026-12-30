<?php
namespace Matdan;

defined('ABSPATH') || exit;

final class Settings
{
    public const DEFAULTS = [
        'authority' => 'Government of Nepal',
        'authority_ne' => 'नेपाल सरकार',
        'portal' => 'Online Voting Portal',
        'portal_ne' => 'अनलाइन मतदान पोर्टल',
        'phone' => '',
        'email' => '',
        'demo' => 1,
        'require_roll' => 1,
        'face_threshold' => 0.5,
        'min_age' => 18,
        'trusted_proxy' => '',
    ];

    public static function get(string $key): mixed
    {
        $saved = get_option('matdan_settings', []);
        return (is_array($saved) ? $saved : [])[$key] ?? self::DEFAULTS[$key];
    }

    public static function save(array $in): void
    {
        $out = [];
        foreach (['authority', 'authority_ne', 'portal', 'portal_ne', 'phone', 'trusted_proxy'] as $k) {
            $out[$k] = sanitize_text_field($in[$k] ?? '');
        }
        $out['email'] = sanitize_email($in['email'] ?? '');
        $out['demo'] = empty($in['demo']) ? 0 : 1;
        $out['require_roll'] = empty($in['require_roll']) ? 0 : 1;
        // 0.6 is the model's published same-person limit; never allow looser.
        $out['face_threshold'] = min(0.6, max(0.3, (float) ($in['face_threshold'] ?? 0.5)));
        $out['min_age'] = min(100, max(16, (int) ($in['min_age'] ?? 18)));
        update_option('matdan_settings', $out);
    }
}
