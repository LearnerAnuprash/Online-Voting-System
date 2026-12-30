<?php
namespace Matdan;

defined('ABSPATH') || exit;

/** Lightweight Eng/ने switch for public pages. English text is the key; see lang/ne.php. */
final class I18n
{
    private static ?string $lang = null;
    private static ?array $ne = null;

    public static function hooks(): void
    {
        add_action('init', static function (): void {
            $want = $_GET['lang'] ?? '';
            if (in_array($want, ['en', 'ne'], true) && !headers_sent()) {
                setcookie('matdan_lang', $want, ['expires' => time() + YEAR_IN_SECONDS, 'path' => COOKIEPATH ?: '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax']);
                self::$lang = $want;
            }
        }, 1);
        add_filter('language_attributes', static fn (string $a): string => is_admin() ? $a : 'lang="' . self::lang() . '"');
    }

    public static function lang(): string
    {
        return self::$lang ??= (($_COOKIE['matdan_lang'] ?? '') === 'ne' ? 'ne' : 'en');
    }

    public static function translate(string $text, ...$args): string
    {
        if (self::lang() === 'ne') {
            self::$ne ??= require MATDAN_DIR . 'lang/ne.php';
            $text = self::$ne[$text] ?? $text;
        }
        return $args ? vsprintf($text, $args) : $text;
    }

    /** Pick the language variant of a stored field, e.g. title / title_ne. */
    public static function pick(object $row, string $field): string
    {
        $ne = $row->{$field . '_ne'} ?? '';
        return self::lang() === 'ne' && $ne !== '' ? $ne : (string) $row->$field;
    }

    public static function setting(string $key): string
    {
        $ne = (string) Settings::get($key . '_ne');
        return self::lang() === 'ne' && $ne !== '' ? $ne : (string) Settings::get($key);
    }

    /** Devanagari numerals to ASCII, so either keyboard works. */
    public static function digits(string $s): string
    {
        return strtr($s, array_combine(['०', '१', '२', '३', '४', '५', '६', '७', '८', '९'], range('0', '9')));
    }

    public static function number(int $n): string
    {
        $s = number_format($n);
        return self::lang() === 'ne' ? strtr($s, ['0' => '०', '1' => '१', '2' => '२', '3' => '३', '4' => '४', '5' => '५', '6' => '६', '7' => '७', '8' => '८', '9' => '९']) : $s;
    }

    public static function when(string $utc): string
    {
        return get_date_from_gmt($utc, 'j M Y, g:i A') . ' NPT';
    }
}
