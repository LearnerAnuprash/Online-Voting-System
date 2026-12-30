<?php
/**
 * Plugin Name: Matdan – Online Voting
 * Description: National ID registration, document and face verification, officer approval, sealed one-time ballots and public results.
 * Version: 1.0.0
 * Requires PHP: 8.1
 * Requires at least: 6.4
 * License: GPL-2.0-or-later
 * Text Domain: matdan
 */
defined('ABSPATH') || exit;

define('MATDAN_VERSION', '1.0.0');
define('MATDAN_FILE', __FILE__);
define('MATDAN_DIR', plugin_dir_path(__FILE__));
define('MATDAN_URL', plugin_dir_url(__FILE__));

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Matdan\\')) {
        $file = MATDAN_DIR . 'includes/' . substr($class, 7) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

/** Translate an English source string into the visitor's language. */
function mt(string $text, ...$args): string
{
    return Matdan\I18n::translate($text, ...$args);
}

register_activation_hook(__FILE__, [Matdan\Schema::class, 'activate']);
register_deactivation_hook(__FILE__, [Matdan\Schema::class, 'deactivate']);
add_action('plugins_loaded', [Matdan\Plugin::class, 'boot']);
