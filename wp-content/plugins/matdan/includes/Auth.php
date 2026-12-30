<?php
namespace Matdan;

defined('ABSPATH') || exit;

/** Voter sign-in: NID + password, e-mailed code, then live face match. */
final class Auth
{
    private const FACE_FRESH = 600;
    private static ?int $faceAt = null;

    public static function hooks(): void
    {
        // Voters have exactly one way in. This closes wp-login, XML-RPC, application passwords.
        add_filter('authenticate', static function ($user, $login) {
            if ((string) $login !== '') {
                try {
                    RateLimiter::hit('wp_login', RateLimiter::ip(), 20, 900);
                } catch (Problem $e) {
                    return new \WP_Error('matdan_rate', $e->getMessage());
                }
            }
            return $user instanceof \WP_User && self::isVoter($user)
                ? new \WP_Error('matdan_portal_only', 'Voters must sign in through the voting portal.')
                : $user;
        }, 999, 2);
        add_filter('wp_is_application_passwords_available_for_user', static fn ($ok, $user) => $ok && !self::isVoter($user), 10, 2);
        add_filter('xmlrpc_enabled', '__return_false');

        add_filter('auth_cookie_expiration', static function (int $ttl, int $userId): int {
            $user = get_userdata($userId);
            return $user && self::isVoter($user) ? HOUR_IN_SECONDS : $ttl;
        }, 10, 2);
        add_filter('attach_session_information', static function (array $info): array {
            return self::$faceAt ? $info + ['matdan_face_at' => self::$faceAt] : $info;
        });

        add_filter('show_admin_bar', static fn ($show) => $show && !self::isVoter(wp_get_current_user()));
        // Runs before core's capability check, which would show a bare error page.
        add_action('auth_redirect', static function ($userId): void {
            $user = get_userdata((int) $userId);
            if ($user && self::isVoter($user)) {
                wp_safe_redirect(Shortcodes::url('dashboard'));
                exit;
            }
        });
        // Do not publish account names.
        add_filter('rest_endpoints', static function (array $routes): array {
            if (!current_user_can('list_users')) {
                unset($routes['/wp/v2/users'], $routes['/wp/v2/users/(?P<id>[\d]+)']);
            }
            return $routes;
        });
        add_action('template_redirect', static function (): void {
            if (is_author()) {
                wp_safe_redirect(home_url('/'));
                exit;
            }
        }, 1);
    }

    public static function isVoter(\WP_User $user): bool
    {
        return in_array('matdan_voter', (array) $user->roles, true);
    }

    public static function voter(): ?object
    {
        return Voters::byUser(get_current_user_id());
    }

    public static function needVoter(): object
    {
        return self::voter() ?? throw new Problem(mt('Please sign in first.'), 401, 'signin');
    }

    public static function begin(string $nidInput, string $password): Flow
    {
        $nid = Registry::normaliseNid($nidInput);
        RateLimiter::hit('login_ip', RateLimiter::ip(), 60, 900);
        RateLimiter::hit('login_nid', $nid, 8, 900);

        $voter = Voters::byNid($nid);
        $user = $voter ? get_userdata((int) $voter->user_id) : null;
        // Hash either way so timing does not reveal whether the NID is registered.
        $dummy = get_option('matdan_dummy_hash');
        if (!$dummy) {
            update_option('matdan_dummy_hash', $dummy = wp_hash_password(wp_generate_password(32)), false);
        }
        $hash = $user ? $user->user_pass : $dummy;
        $ok = wp_check_password($password, $hash, $user ? $user->ID : '');
        if (!$ok || !$user) {
            throw new Problem(mt('The National ID or password is not correct.'), 401, 'credentials');
        }
        // Demo accounts have a published password, so they die with demo mode.
        if (get_user_meta($user->ID, 'matdan_demo', true) && !Settings::get('demo')) {
            throw new Problem(mt('The National ID or password is not correct.'), 401, 'credentials');
        }
        if ($voter->status === 'suspended') {
            throw new Problem(mt('This account is suspended. Contact the election office.'), 403, 'suspended');
        }
        $flow = Flow::start('login', ['voter' => (int) $voter->id, 'nid' => $nid, 'email' => $user->user_email, 'otp_ok' => false]);
        $flow->sendCode($user->user_email);
        return $flow;
    }

    /** Finish sign-in once every factor this voter needs is satisfied. */
    public static function finish(Flow $flow): void
    {
        $voter = Voters::find((int) $flow->data['voter']);
        if (!$voter || $voter->status === 'suspended' || empty($flow->data['otp_ok'])) {
            throw new Problem(mt('Please start signing in again.'), 403, 'flow_expired');
        }
        // Unapproved applicants can only read their status, so no face match yet.
        if ($voter->status === 'approved') {
            self::matchFace($flow, $voter);
            self::$faceAt = time();
        }
        RateLimiter::clear('login_nid', $flow->data['nid']);
        $flow->destroy();
        wp_set_auth_cookie((int) $voter->user_id, false, is_ssl());
    }

    public static function matchFace(Flow $flow, object $voter): void
    {
        $live = Face::result($flow) ?? throw new Problem(mt('Complete the face check first.'), 403, 'face_needed');
        // Demo accounts (created only by `wp matdan demo-voters`) adopt the first face they see.
        if (Settings::get('demo') && get_user_meta((int) $voter->user_id, 'matdan_demo', true) === 'new') {
            Voters::adoptDemoFace($voter, $live);
            return;
        }
        if (!Face::matches($live, Voters::face($voter))) {
            $flow->set(['face' => null]);
            Audit::log('face_mismatch', ['voter' => (int) $voter->id, 'during' => $flow->type]);
            throw new Problem(mt('Your face did not match your registration photo. Try again in better light.'), 403, 'face_mismatch');
        }
    }

    public static function faceIsFresh(): bool
    {
        $s = \WP_Session_Tokens::get_instance(get_current_user_id())->get(wp_get_session_token());
        return $s && ($s['matdan_face_at'] ?? 0) > time() - self::FACE_FRESH;
    }

    public static function refreshFace(): void
    {
        $m = \WP_Session_Tokens::get_instance(get_current_user_id());
        $token = wp_get_session_token();
        if ($s = $m->get($token)) {
            $s['matdan_face_at'] = time();
            $m->update($token, $s);
        }
    }
}
