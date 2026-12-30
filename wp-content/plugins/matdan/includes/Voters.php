<?php
namespace Matdan;

defined('ABSPATH') || exit;

final class Voters
{
    public static function hooks(): void
    {
        // Erase identity data with the account. Participation rows stay so that
        // ballot counts still reconcile; they no longer point to a person.
        add_action('deleted_user', static function (int $userId): void {
            global $wpdb;
            if ($v = self::byUser($userId)) {
                Documents::deleteWhere('voter_id', (int) $v->id);
                $wpdb->delete(Schema::table('voters'), ['id' => $v->id]);
                Audit::log('voter_erased', ['voter' => (int) $v->id]);
            }
        });
    }

    public static function find(int $id): ?object
    {
        return self::one('id', $id);
    }

    public static function byUser(int $userId): ?object
    {
        return $userId ? self::one('user_id', $userId) : null;
    }

    public static function byNid(string $nid): ?object
    {
        return self::one('nid_hash', Registry::nidHash($nid));
    }

    private static function one(string $column, int|string $value): ?object
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Schema::table('voters') . " WHERE $column = %s", $value));
    }

    public static function validDob(string $dob): string
    {
        $dob = I18n::digits(trim($dob));
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $dob);
        if (!$d || $d->format('Y-m-d') !== $dob || $d > new \DateTimeImmutable('today') || (int) $d->format('Y') < 1900) {
            throw new Problem(mt('Enter a valid date of birth (AD).'), 422, 'dob');
        }
        return $dob;
    }

    public static function ageOn(string $dob, string $date): int
    {
        return (new \DateTimeImmutable($dob))->diff(new \DateTimeImmutable($date))->y;
    }

    /** Create the account once every registration step is complete. */
    public static function create(Flow $flow, array $face): int
    {
        global $wpdb;
        $d = $flow->data;
        $userId = wp_insert_user([
            'user_login' => 'voter_' . bin2hex(random_bytes(10)),
            'user_pass' => wp_generate_password(40),
            'user_email' => $d['email'],
            'display_name' => $d['name'],
            'role' => 'matdan_voter',
        ]);
        if (is_wp_error($userId)) {
            throw new Problem(mt('This e-mail address cannot be used.'), 409, 'email');
        }
        // Only the hash was kept between steps, never the password itself.
        $wpdb->update($wpdb->users, ['user_pass' => $d['pass']], ['ID' => $userId]);
        clean_user_cache($userId);

        $now = gmdate('Y-m-d H:i:s');
        $wpdb->suppress_errors(true);
        $ok = $wpdb->insert(Schema::table('voters'), [
            'user_id' => $userId,
            'nid_hash' => Registry::nidHash($d['nid']),
            'nid_enc' => Crypto::encryptText($d['nid']),
            'full_name' => $d['name'],
            'dob' => $d['dob'],
            'mobile_enc' => Crypto::encryptText($d['mobile']),
            'constituency' => $d['constituency'],
            'roll_match' => $d['roll_match'] ? 1 : 0,
            'face_enc' => Crypto::encryptText((string) wp_json_encode($face)),
            'doc_type' => $d['doc_type'],
            'doc_score' => self::docScore($d, $face),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $id = (int) $wpdb->insert_id;
        $wpdb->suppress_errors(false);
        if (!$ok) {
            // The unique NID key caught a parallel registration.
            require_once ABSPATH . 'wp-admin/includes/user.php';
            wp_delete_user($userId);
            throw new Problem(mt('This National ID is already registered. Please sign in.'), 409, 'nid_taken');
        }
        Documents::moveToVoter($flow->id, $id);
        Audit::log('voter_registered', ['voter' => $id]);
        return $id;
    }

    public static function adoptDemoFace(object $voter, array $face): void
    {
        global $wpdb;
        $wpdb->update(Schema::table('voters'), ['face_enc' => Crypto::encryptText((string) wp_json_encode($face))], ['id' => $voter->id]);
        update_user_meta((int) $voter->user_id, 'matdan_demo', 'enrolled');
        Audit::log('demo_face_saved', ['voter' => (int) $voter->id]);
    }

    public static function resubmit(object $voter, Flow $flow, array $face): void
    {
        global $wpdb;
        $changed = $wpdb->update(Schema::table('voters'), [
            'face_enc' => Crypto::encryptText((string) wp_json_encode($face)),
            'doc_type' => $flow->data['doc_type'],
            'doc_score' => self::docScore($flow->data, $face),
            'status' => 'pending',
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['id' => $voter->id, 'status' => 'rejected']);
        if (!$changed) {
            throw new Problem(mt('This application cannot be changed now.'), 409, 'state');
        }
        Documents::moveToVoter($flow->id, (int) $voter->id);
        Audit::log('voter_resubmitted', ['voter' => (int) $voter->id]);
    }

    private static function docScore(array $d, array $face): ?float
    {
        return empty($d['doc_face']) ? null : round(Face::distance($d['doc_face'], $face), 4);
    }

    public static function review(int $id, string $status, string $note, string $constituency): void
    {
        global $wpdb;
        $voter = self::find($id) ?? throw new Problem('Voter not found.', 404);
        $allowed = ['pending' => ['approved', 'rejected'], 'rejected' => ['approved'], 'approved' => ['suspended'], 'suspended' => ['approved']];
        if (!in_array($status, $allowed[$voter->status] ?? [], true)) {
            throw new Problem("A {$voter->status} application cannot become $status.", 409);
        }
        if ($status !== 'approved' && $note === '') {
            throw new Problem('Give a reason. The voter will see it.');
        }
        if ($status === 'approved') {
            $kinds = array_column(Documents::forVoter($id), 'kind');
            if (!in_array('front', $kinds, true) || !in_array('selfie', $kinds, true)) {
                throw new Problem('The document or live photo is missing, so this voter cannot be approved.');
            }
            if ($constituency === '') {
                throw new Problem('Set the constituency before approving.');
            }
        }
        // The WHERE on the old status stops two officers overwriting each other.
        $changed = $wpdb->update(Schema::table('voters'), [
            'status' => $status,
            'review_note' => $note,
            'constituency' => $status === 'approved' ? $constituency : $voter->constituency,
            'reviewed_by' => get_current_user_id(),
            'reviewed_at' => gmdate('Y-m-d H:i:s'),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['id' => $id, 'status' => $voter->status]);
        if (!$changed) {
            throw new Problem('Another officer has just updated this application. Reload the page.', 409);
        }
        if ($status === 'suspended') {
            \WP_Session_Tokens::get_instance((int) $voter->user_id)->destroy_all();
        }
        Audit::log('voter_' . $status, ['voter' => $id, 'from' => $voter->status]);
        Mailer::status($voter, $status, $note);
    }

    public static function face(object $voter): array
    {
        return json_decode(Crypto::decryptText($voter->face_enc), true);
    }

    public static function maskedNid(object $voter): string
    {
        return '••• ••• ' . substr(Crypto::decryptText($voter->nid_enc), -4);
    }

    /** @return array<string,int> */
    public static function counts(): array
    {
        global $wpdb;
        $rows = $wpdb->get_results('SELECT status, COUNT(*) n FROM ' . Schema::table('voters') . ' GROUP BY status', OBJECT_K);
        $out = [];
        foreach (['pending', 'approved', 'rejected', 'suspended'] as $s) {
            $out[$s] = (int) ($rows[$s]->n ?? 0);
        }
        return $out;
    }

    /** @return object[] keyset pagination, oldest first, so it stays fast on large tables */
    public static function page(string $status, int $after, int $limit = 50): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            'SELECT id, full_name, constituency, roll_match, doc_type, doc_score, status, created_at FROM ' . Schema::table('voters')
            . ' WHERE status = %s AND id > %d ORDER BY id LIMIT %d', $status, $after, $limit
        ));
    }
}
