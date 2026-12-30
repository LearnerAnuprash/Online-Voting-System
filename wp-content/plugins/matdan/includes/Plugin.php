<?php
namespace Matdan;

defined('ABSPATH') || exit;

final class Plugin
{
    public static function boot(): void
    {
        Schema::maybeUpgrade();
        I18n::hooks();
        Mailer::hooks();
        Auth::hooks();
        Voters::hooks();
        Shortcodes::hooks();
        add_action('rest_api_init', [Rest::class, 'register']);
        add_action('matdan_cleanup', [self::class, 'cleanup']);
        if (is_admin()) {
            Admin::hooks();
        }
        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('matdan', Cli::class);
        }
    }

    public static function cleanup(): void
    {
        Flow::purgeExpired();
        RateLimiter::purge();
    }
}
