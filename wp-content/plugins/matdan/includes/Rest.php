<?php
namespace Matdan;

defined('ABSPATH') || exit;

/** Public API: /wp-json/matdan/v1/... Thin controllers over the domain classes. */
final class Rest
{
    public static function register(): void
    {
        $routes = [
            'register/start' => 'registerStart',
            'register/email' => 'registerEmail',
            'register/documents' => 'documents',
            'register/submit' => 'registerSubmit',
            'resubmit/start' => 'resubmitStart',
            'login/start' => 'loginStart',
            'login/code' => 'loginCode',
            'login/face' => 'loginFace',
            'code/resend' => 'codeResend',
            'face/start' => 'faceStart',
            'face/frame' => 'faceFrame',
            'vote/face' => 'voteFace',
            'vote/(?P<id>\d+)' => 'vote',
            'receipt' => 'receipt',
            'logout' => 'logout',
        ];
        foreach ($routes as $path => $method) {
            register_rest_route('matdan/v1', '/' . $path, [
                'methods' => 'POST',
                'permission_callback' => [self::class, 'sameOrigin'],
                'callback' => static fn (\WP_REST_Request $r) => self::run($method, $r),
            ]);
        }
    }

    /** CSRF guard for the signed-out steps; signed-in calls also need the WP nonce. */
    public static function sameOrigin(\WP_REST_Request $r): bool
    {
        $origin = (string) $r->get_header('origin');
        $home = wp_parse_url(home_url());
        $want = $home['scheme'] . '://' . $home['host'] . (isset($home['port']) ? ':' . $home['port'] : '');
        return $origin === $want && $r->get_header('x-matdan') === '1';
    }

    private static function run(string $method, \WP_REST_Request $r): \WP_REST_Response
    {
        try {
            if (!Crypto::ready()) {
                throw new Problem('The portal is not configured yet.', 503, 'config');
            }
            $res = new \WP_REST_Response(self::$method($r) + ['ok' => true]);
        } catch (Problem $e) {
            $res = new \WP_REST_Response(['ok' => false, 'code' => $e->slug, 'message' => $e->getMessage()], $e->status);
        } catch (\Throwable $e) {
            error_log('matdan: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $res = new \WP_REST_Response(['ok' => false, 'code' => 'server', 'message' => mt('Something went wrong. Please try again.')], 500);
        }
        $res->header('Cache-Control', 'no-store');
        return $res;
    }

    private static function text(\WP_REST_Request $r, string $key, int $max = 191): string
    {
        $v = $r->get_param($key);
        return is_string($v) ? mb_substr(sanitize_text_field($v), 0, $max) : '';
    }

    private static function raw(\WP_REST_Request $r, string $key): string
    {
        $v = $r->get_param($key);
        return is_string($v) ? substr($v, 0, 4096) : '';
    }

    // Registration -----------------------------------------------------------

    private static function registerStart(\WP_REST_Request $r): array
    {
        RateLimiter::hit('register_ip', RateLimiter::ip(), 30, HOUR_IN_SECONDS);
        $nid = Registry::normaliseNid(self::text($r, 'nid'));
        $dob = Voters::validDob(self::text($r, 'dob'));
        $email = sanitize_email(self::raw($r, 'email'));
        $mobile = preg_replace('/[\s\-]/', '', I18n::digits(self::text($r, 'mobile')));
        $password = trim(self::raw($r, 'password')); // WordPress trims when hashing
        if (Voters::ageOn($dob, wp_date('Y-m-d')) < (int) Settings::get('min_age')) {
            throw new Problem(mt('You must be at least %d years old to register.', (int) Settings::get('min_age')), 422, 'dob');
        }
        if (!is_email($email)) {
            throw new Problem(mt('Enter a valid e-mail address.'), 422, 'email');
        }
        if (!preg_match('/^(\+?977)?9\d{9}$/', $mobile)) {
            throw new Problem(mt('Enter a valid 10-digit mobile number.'), 422, 'mobile');
        }
        if (mb_strlen($password) < 10 || str_contains($password, $nid) || count(array_unique(mb_str_split($password))) < 5) {
            throw new Problem(mt('Use a password of at least 10 characters that is hard to guess.'), 422, 'password');
        }
        if (!$r->get_param('consent')) {
            throw new Problem(mt('Your consent is needed to process your identity documents and face data.'), 422, 'consent');
        }
        // Slows down guessing which date of birth belongs to an NID.
        RateLimiter::hit('register_nid', $nid, 10, HOUR_IN_SECONDS);
        $person = Registry::source()->lookup($nid, $dob);
        if (!$person && Settings::get('require_roll')) {
            throw new Problem(mt('These details do not match the voter roll. Check them or contact the election office.'), 422, 'roll');
        }
        if (Voters::byNid($nid)) {
            throw new Problem(mt('This National ID is already registered. Please sign in.'), 409, 'nid_taken');
        }
        if (email_exists($email)) {
            throw new Problem(mt('This e-mail address cannot be used.'), 409, 'email');
        }
        $name = $person['name'] ?? self::text($r, 'name');
        if ($name === '') {
            throw new Problem(mt('Enter your full name.'), 422, 'name');
        }
        $flow = Flow::start('register', [
            'nid' => $nid, 'dob' => $dob, 'name' => $name, 'email' => $email, 'mobile' => $mobile,
            'pass' => wp_hash_password($password),
            'constituency' => $person['constituency'] ?? '', 'roll_match' => (bool) $person, 'email_ok' => false,
        ]);
        $flow->sendCode($email);
        return ['next' => 'code', 'name' => $name];
    }

    private static function registerEmail(\WP_REST_Request $r): array
    {
        Flow::lock();
        $flow = Flow::need('register');
        $flow->checkCode(self::text($r, 'code'));
        $flow->set(['email_ok' => true]);
        return ['next' => 'documents'];
    }

    private static function documents(\WP_REST_Request $r): array
    {
        Flow::lock();
        $flow = Flow::need('register', 'resubmit');
        if ($flow->type === 'register' && empty($flow->data['email_ok'])) {
            throw new Problem(mt('Verify your e-mail first.'), 403, 'order');
        }
        RateLimiter::hit('documents', (string) $flow->id, 15, HOUR_IN_SECONDS);
        $type = self::text($r, 'doc_type');
        if (!isset(Documents::TYPES[$type])) {
            throw new Problem(mt('Choose a document type.'), 422, 'doc_type');
        }
        $files = $r->get_file_params();
        $front = Documents::fromUpload($files['front'] ?? null);
        $back = $type === 'passport' ? null : Documents::fromUpload($files['back'] ?? null);
        $seen = Face::analyse($front);
        if (!$seen['faces']) {
            throw new Problem(mt('No photo of a face was found on the front of the document. Take a sharper, closer picture.'), 422, 'doc_face');
        }
        Documents::store('flow_id', $flow->id, 'front', $front);
        Documents::deleteWhere('flow_id', $flow->id, 'back');
        if ($back) {
            Documents::store('flow_id', $flow->id, 'back', $back);
        }
        $flow->set(['doc_type' => $type, 'doc_face' => $seen['descriptor']]);
        return ['next' => 'face'];
    }

    private static function registerSubmit(\WP_REST_Request $r): array
    {
        Flow::lock();
        $flow = Flow::need('register', 'resubmit');
        if (empty($flow->data['doc_type'])) {
            throw new Problem(mt('Upload your document first.'), 403, 'order');
        }
        $face = Face::result($flow) ?? throw new Problem(mt('Complete the face check first.'), 403, 'face_needed');
        if ($flow->type === 'resubmit') {
            $voter = Auth::needVoter();
            if ((int) $voter->id !== $flow->data['voter']) {
                throw new Problem(mt('Please sign in first.'), 403, 'signin');
            }
            Voters::resubmit($voter, $flow, $face);
        } else {
            Voters::create($flow, $face);
        }
        $flow->destroy();
        return ['next' => 'done'];
    }

    private static function resubmitStart(): array
    {
        $voter = Auth::needVoter();
        if ($voter->status !== 'rejected') {
            throw new Problem(mt('This application cannot be changed now.'), 409, 'state');
        }
        Flow::start('resubmit', ['voter' => (int) $voter->id]);
        return ['next' => 'documents'];
    }

    // Sign-in ------------------------------------------------------------------

    private static function loginStart(\WP_REST_Request $r): array
    {
        Auth::begin(self::text($r, 'nid'), trim(self::raw($r, 'password')));
        return ['next' => 'code'];
    }

    private static function loginCode(\WP_REST_Request $r): array
    {
        Flow::lock();
        $flow = Flow::need('login');
        $flow->checkCode(self::text($r, 'code'));
        $flow->set(['otp_ok' => true]);
        if (Voters::find((int) $flow->data['voter'])?->status === 'approved') {
            return ['next' => 'face'];
        }
        Auth::finish($flow);
        return ['next' => 'done', 'redirect' => Shortcodes::url('dashboard')];
    }

    private static function loginFace(): array
    {
        Flow::lock();
        Auth::finish(Flow::need('login'));
        return ['next' => 'done', 'redirect' => Shortcodes::url('dashboard')];
    }

    private static function codeResend(): array
    {
        Flow::lock();
        $flow = Flow::need('register', 'login');
        RateLimiter::hit('otp_resend', (string) $flow->id, 3, 600);
        $flow->sendCode($flow->data['email']);
        return [];
    }

    private static function logout(): array
    {
        wp_logout();
        return ['redirect' => home_url('/')];
    }

    // Face check ---------------------------------------------------------------

    private static function faceStart(\WP_REST_Request $r): array
    {
        if ($r->get_param('purpose') === 'vote') {
            $voter = Auth::needVoter();
            $flow = Flow::start('vote', ['voter' => (int) $voter->id]);
            $who = 'v' . $voter->id;
        } else {
            Flow::lock();
            $flow = Flow::need('register', 'resubmit', 'login');
            if ($flow->type === 'login' && empty($flow->data['otp_ok'])) {
                throw new Problem(mt('Enter the e-mailed code first.'), 403, 'order');
            }
            if ($flow->type !== 'login' && empty($flow->data['doc_type'])) {
                throw new Problem(mt('Upload your document first.'), 403, 'order');
            }
            $who = isset($flow->data['voter']) ? 'v' . $flow->data['voter'] : 'f' . $flow->id;
        }
        RateLimiter::hit('face', $who, 15, 1800);
        return Face::begin($flow);
    }

    private static function faceFrame(\WP_REST_Request $r): array
    {
        Flow::lock();
        $flow = Flow::need('register', 'resubmit', 'login', 'vote');
        $body = $r->get_body();
        if ($body === '' || strlen($body) > 1_500_000) {
            throw new Problem(mt('Please try again.'), 413, 'frame');
        }
        return Face::frame($flow, $body);
    }

    private static function voteFace(): array
    {
        Flow::lock();
        $voter = Auth::needVoter();
        $flow = Flow::need('vote');
        if ($flow->data['voter'] !== (int) $voter->id) {
            throw new Problem(mt('Please sign in first.'), 403, 'signin');
        }
        Auth::matchFace($flow, $voter);
        $flow->destroy();
        Auth::refreshFace();
        return [];
    }

    // Voting ---------------------------------------------------------------------

    private static function vote(\WP_REST_Request $r): array
    {
        $voter = Auth::needVoter();
        $choices = $r->get_json_params()['choices'] ?? null;
        if (!is_array($choices)) {
            throw new Problem(mt('One of the choices is not valid.'), 422, 'choices');
        }
        return ['receipt' => Voting::cast((int) $r['id'], $voter, $choices)];
    }

    private static function receipt(\WP_REST_Request $r): array
    {
        RateLimiter::hit('receipt', RateLimiter::ip(), 30, 600);
        $found = Voting::checkReceipt(self::text($r, 'receipt', 60));
        if (!$found) {
            throw new Problem(mt('No ballot matches this receipt. Check the code.'), 404, 'receipt');
        }
        return [
            'message' => mt('This ballot is stored in the ballot box.'),
            'election' => I18n::pick($found, 'title'),
            'counted' => in_array($found->status, ['counted', 'released'], true),
        ];
    }
}
