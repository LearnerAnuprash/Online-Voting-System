<?php
namespace Matdan;

defined('ABSPATH') || exit;

/**
 * Server-side state for a multi-step process. The browser only holds a random
 * token in an HttpOnly cookie, so steps cannot be skipped or edited client-side.
 */
final class Flow
{
    private const COOKIE = 'matdan_flow';
    private const TTL = 1800;

    private function __construct(public readonly int $id, public readonly string $type, public array $data)
    {
    }

    public static function start(string $type, array $data): self
    {
        global $wpdb;
        self::current()?->destroy();
        $token = bin2hex(random_bytes(32));
        $wpdb->insert(Schema::table('flows'), [
            'token_hash' => hash('sha256', $token),
            'type' => $type,
            'data_enc' => self::seal($data),
            'expires_at' => gmdate('Y-m-d H:i:s', time() + self::TTL),
        ]);
        self::cookie($token, time() + self::TTL);
        $_COOKIE[self::COOKIE] = $token;
        return new self((int) $wpdb->insert_id, $type, $data);
    }

    public static function current(string ...$types): ?self
    {
        global $wpdb;
        $token = $_COOKIE[self::COOKIE] ?? '';
        if (!is_string($token) || !preg_match('/^[0-9a-f]{64}$/', $token)) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . Schema::table('flows') . ' WHERE token_hash = %s AND expires_at > %s',
            hash('sha256', $token), gmdate('Y-m-d H:i:s')
        ));
        if (!$row || ($types && !in_array($row->type, $types, true))) {
            return null;
        }
        return new self((int) $row->id, $row->type, json_decode(Crypto::decryptText($row->data_enc), true));
    }

    public static function need(string ...$types): self
    {
        return self::current(...$types) ?? throw new Problem(mt('Your session has expired. Please start again.'), 440, 'flow_expired');
    }

    public function set(array $changes): void
    {
        global $wpdb;
        $this->data = array_merge($this->data, $changes);
        $wpdb->update(Schema::table('flows'), ['data_enc' => self::seal($this->data)], ['id' => $this->id]);
    }

    public function destroy(): void
    {
        global $wpdb;
        Documents::deleteWhere('flow_id', $this->id);
        $wpdb->delete(Schema::table('flows'), ['id' => $this->id]);
        self::cookie('', 1);
        unset($_COOKIE[self::COOKIE]);
    }

    /**
     * Take a per-flow lock so parallel requests cannot replay the same step.
     * Released automatically when the request's database connection closes.
     */
    public static function lock(): void
    {
        global $wpdb;
        $token = $_COOKIE[self::COOKIE] ?? '';
        if (is_string($token) && $token !== ''
            && !(int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 20)', 'mdf_' . substr(hash('sha256', $token), 0, 40)))) {
            throw new Problem(mt('Please try again.'), 409, 'busy');
        }
    }

    // One-time e-mail codes -------------------------------------------------

    public function sendCode(string $email): void
    {
        RateLimiter::hit('otp_send', strtolower($email), 6, HOUR_IN_SECONDS);
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $this->set(['otp' => Crypto::mac($this->id . '|' . $code, 'otp'), 'otp_exp' => time() + 600, 'otp_tries' => 0]);
        Mailer::code($email, $code);
    }

    public function checkCode(string $code): void
    {
        $d = $this->data;
        if (empty($d['otp']) || $d['otp_exp'] < time() || $d['otp_tries'] >= 5) {
            throw new Problem(mt('This code has expired. Request a new one.'), 400, 'otp_expired');
        }
        $this->set(['otp_tries' => $d['otp_tries'] + 1]);
        if (!hash_equals($d['otp'], Crypto::mac($this->id . '|' . preg_replace('/\D/', '', I18n::digits($code)), 'otp'))) {
            throw new Problem(mt('The code is not correct.'), 400, 'otp_wrong');
        }
        $this->set(['otp' => null]);
    }

    public static function purgeExpired(): void
    {
        global $wpdb;
        $t = Schema::table('flows');
        foreach ($wpdb->get_col($wpdb->prepare("SELECT id FROM $t WHERE expires_at < %s LIMIT 500", gmdate('Y-m-d H:i:s'))) as $id) {
            Documents::deleteWhere('flow_id', (int) $id);
            $wpdb->delete($t, ['id' => $id]);
        }
    }

    private static function seal(array $data): string
    {
        return Crypto::encryptText((string) wp_json_encode($data));
    }

    private static function cookie(string $value, int $expires): void
    {
        setcookie(self::COOKIE, $value, [
            'expires' => $expires, 'path' => COOKIEPATH ?: '/', 'domain' => (string) COOKIE_DOMAIN,
            'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Strict',
        ]);
    }
}
