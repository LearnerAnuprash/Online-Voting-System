<?php
namespace Matdan;

defined('ABSPATH') || exit;

/** Public screens as shortcodes, so they work inside any theme. */
final class Shortcodes
{
    public const PAGES = [
        'register' => 'Voter registration', 'login' => 'Sign in', 'dashboard' => 'My voter account',
        'elections' => 'Elections', 'vote' => 'Vote', 'results' => 'Results', 'verify' => 'Check a receipt',
    ];

    public static function hooks(): void
    {
        foreach (array_keys(self::PAGES) as $view) {
            add_shortcode('matdan_' . $view, static function () use ($view): string {
                ob_start();
                include MATDAN_DIR . "views/$view.php";
                return (string) ob_get_clean();
            });
        }
        add_action('template_redirect', [self::class, 'guard']);
        // WordPress swaps emoji for images from an external host. Ballot pages must not
        // depend on, or report visitors to, a third party.
        foreach (['wp_head', 'admin_print_scripts'] as $hook) {
            remove_action($hook, 'print_emoji_detection_script', $hook === 'wp_head' ? 7 : 10);
        }
        add_filter('emoji_svg_url', '__return_false');
        add_action('wp_enqueue_scripts', [self::class, 'assets']);
        add_action('send_headers', static function (): void {
            header('X-Content-Type-Options: nosniff');
            header("Content-Security-Policy: frame-ancestors 'none'; base-uri 'self'; object-src 'none'");
            header('Referrer-Policy: strict-origin-when-cross-origin');
            header('Permissions-Policy: camera=(self), microphone=(), geolocation=()');
        });
        // Page titles follow the language switch.
        add_filter('the_title', static function (string $title, $id = 0): string {
            return !is_admin() && in_array((int) $id, self::ids(), true) ? mt($title) : $title;
        }, 10, 2);
    }

    private static function ids(): array
    {
        return array_map('intval', (array) get_option('matdan_pages', []));
    }

    public static function url(string $view, array $query = []): string
    {
        $id = self::ids()[$view] ?? 0;
        return add_query_arg($query, $id ? (string) get_permalink($id) : home_url('/'));
    }

    public static function createPages(): void
    {
        $ids = self::ids();
        foreach (self::PAGES as $view => $title) {
            if (empty($ids[$view]) || !get_post($ids[$view])) {
                $ids[$view] = wp_insert_post([
                    'post_type' => 'page', 'post_status' => 'publish', 'post_title' => $title,
                    'post_name' => $view, 'post_content' => "[matdan_$view]", 'comment_status' => 'closed',
                ]);
            }
        }
        update_option('matdan_pages', $ids);
    }

    public static function guard(): void
    {
        $view = is_page() ? array_search(get_queried_object_id(), self::ids(), true) : false;
        if ($view === false) {
            return;
        }
        nocache_headers();
        $voter = Auth::voter();
        if (in_array($view, ['dashboard', 'vote'], true) && !$voter) {
            wp_safe_redirect(self::url('login'));
            exit;
        }
        if (in_array($view, ['register', 'login'], true) && $voter) {
            wp_safe_redirect(self::url('dashboard'));
            exit;
        }
    }

    public static function assets(): void
    {
        $v = static fn (string $f): string => MATDAN_VERSION . '.' . filemtime(MATDAN_DIR . $f);
        wp_enqueue_style('matdan', MATDAN_URL . 'assets/app.css', [], $v('assets/app.css'));
        wp_enqueue_script('matdan', MATDAN_URL . 'assets/app.js', [], $v('assets/app.js'), ['strategy' => 'defer', 'in_footer' => true]);
        wp_localize_script('matdan', 'MATDAN', [
            'api' => rest_url('matdan/v1/'),
            'nonce' => is_user_logged_in() ? wp_create_nonce('wp_rest') : '',
            't' => [
                'center' => mt('Look straight at the camera'),
                'left' => mt('Slowly turn your head to your left'),
                'right' => mt('Slowly turn your head to your right'),
                'closer' => mt('Move your face closer to the camera'),
                'step' => mt('Step'),
                'checking' => mt('Checking…'),
                'verified' => mt('Face check complete'),
                'noCamera' => mt('The camera could not be opened. Allow camera access in your browser and try again.'),
                'offline' => mt('No connection. Check your internet and try again.'),
                'again' => mt('Try again'),
                'blank' => mt('Blank vote'),
                'chooseAll' => mt('Make a choice, or choose a blank vote, in every contest.'),
                'copied' => mt('Copied'),
                'sent' => mt('A new code has been sent.'),
                'counted' => mt('Ballots in this election have been counted.'),
            ],
        ]);
    }

    public static function symbol(object $candidate): string
    {
        $s = (string) $candidate->symbol;
        if (str_starts_with($s, 'http')) {
            return '<img src="' . esc_url($s) . '" alt="" loading="lazy">';
        }
        return '<span aria-hidden="true">' . esc_html($s !== '' ? $s : mb_substr($candidate->name, 0, 1)) . '</span>';
    }
}
