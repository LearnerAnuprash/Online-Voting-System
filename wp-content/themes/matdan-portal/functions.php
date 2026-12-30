<?php
defined('ABSPATH') || exit;

add_action('after_setup_theme', static function (): void {
    add_theme_support('title-tag');
    add_theme_support('post-thumbnails');
    add_theme_support('html5', ['search-form', 'gallery', 'caption', 'style', 'script']);
});

add_action('wp_enqueue_scripts', static function (): void {
    // Loads after the plugin so the theme can override its design tokens.
    $deps = wp_style_is('matdan', 'enqueued') ? ['matdan'] : [];
    wp_enqueue_style('matdan-portal', get_stylesheet_uri(), $deps, (string) filemtime(__DIR__ . '/style.css'));
}, 20);

/** Plugin helpers with fallbacks, so the theme never fatals if the plugin is off. */
function portal_t(string $text, ...$args): string
{
    return function_exists('mt') ? mt($text, ...$args) : ($args ? vsprintf($text, $args) : $text);
}

function portal_url(string $view): string
{
    return class_exists('Matdan\Shortcodes') ? Matdan\Shortcodes::url($view) : home_url('/');
}

function portal_name(string $key): string
{
    return class_exists('Matdan\I18n') ? Matdan\I18n::setting($key) : ($key === 'portal' ? get_bloginfo('name') : '');
}

add_action('admin_notices', static function (): void {
    if (!function_exists('mt')) {
        echo '<div class="notice notice-warning"><p>The Matdan Portal theme needs the Matdan plugin.</p></div>';
    }
});
