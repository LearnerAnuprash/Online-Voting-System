<?php
namespace Matdan;

defined('ABSPATH') || exit;

final class Voting
{
    private const PAD = 1024;

    public static function hasVoted(int $electionId, int $voterId): bool
    {
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare(
            'SELECT 1 FROM ' . Schema::table('participation') . ' WHERE election_id = %d AND voter_id = %d', $electionId, $voterId
        ));
    }

    /** Why this voter cannot vote in this election right now, or null if they can. */
    public static function blocked(object $election, object $voter): ?string
    {
        return match (true) {
            $voter->status !== 'approved' => mt('Your registration has not been approved yet.'),
            Elections::phase($election) === 'upcoming' => mt('Voting has not started yet.'),
            Elections::phase($election) !== 'open' => mt('Voting is closed.'),
            // Judged on the voting date in Nepal, not in UTC.
            Voters::ageOn($voter->dob, get_date_from_gmt($election->starts_at, 'Y-m-d')) < (int) Settings::get('min_age')
                => mt('You do not meet the minimum voting age for this election.'),
            self::hasVoted((int) $election->id, (int) $voter->id) => mt('You have already voted in this election.'),
            default => null,
        };
    }

    /**
     * Cast one sealed ballot.
     * @param array<int|string,mixed> $choices contest id => candidate id, or null for a blank vote
     * @return string receipt code, shown once and stored only as a hash
     */
    public static function cast(int $electionId, object $voter, array $choices): string
    {
        global $wpdb;
        $election = Elections::find($electionId);
        if (!$election || $election->status === 'draft') {
            throw new Problem(mt('Election not found.'), 404);
        }
        if ($why = self::blocked($election, $voter)) {
            throw new Problem($why, 403, 'blocked');
        }
        if (!Auth::faceIsFresh()) {
            throw new Problem(mt('Verify your face again before voting.'), 403, 'face_needed');
        }

        $contests = Elections::contests($electionId, $voter->constituency);
        if (!$contests || count($contests) !== count($choices)) {
            throw new Problem(mt('Make a choice, or choose a blank vote, in every contest.'), 422, 'choices');
        }
        $clean = [];
        foreach ($contests as $c) {
            if (!array_key_exists($c->id, $choices)) {
                throw new Problem(mt('Make a choice, or choose a blank vote, in every contest.'), 422, 'choices');
            }
            $pick = $choices[$c->id];
            if ($pick !== null && (!is_int($pick) || !in_array($pick, array_map(static fn ($x) => (int) $x->id, $c->candidates), true))) {
                throw new Problem(mt('One of the choices is not valid.'), 422, 'choices');
            }
            $clean[(int) $c->id] = $pick;
        }

        // Fixed-size padding: ciphertext length must not hint at the choice.
        $sealed = base64_encode(sodium_crypto_box_seal(sodium_pad((string) wp_json_encode($clean), self::PAD), base64_decode($election->public_key)));
        $ballotId = bin2hex(random_bytes(16));
        $receipt = implode('-', str_split(strtoupper(bin2hex(random_bytes(10))), 5));

        $wpdb->query('START TRANSACTION');
        try {
            // Shared locks: counting and suspension wait for this vote, or are seen by it.
            $open = $wpdb->get_var($wpdb->prepare(
                'SELECT 1 FROM ' . Schema::table('elections') . " WHERE id = %d AND status = 'published' AND starts_at <= %s AND ends_at > %s LOCK IN SHARE MODE",
                $electionId, gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')
            ));
            $active = $wpdb->get_var($wpdb->prepare(
                'SELECT 1 FROM ' . Schema::table('voters') . " WHERE id = %d AND status = 'approved' LOCK IN SHARE MODE", $voter->id
            ));
            if (!$open || !$active) {
                throw new Problem(mt('Voting is closed.'), 403, 'blocked');
            }
            $first = $wpdb->query($wpdb->prepare(
                'INSERT IGNORE INTO ' . Schema::table('participation') . ' (election_id, voter_id, voted_at) VALUES (%d, %d, %s)',
                $electionId, $voter->id, gmdate('Y-m-d H:i:s')
            ));
            if ($first === 0) {
                throw new Problem(mt('You have already voted in this election.'), 409, 'already_voted');
            }
            $saved = $first && $wpdb->insert(Schema::table('ballots'), [
                'id' => $ballotId, 'election_id' => $electionId, 'sealed' => $sealed,
                'receipt_hash' => self::receiptHash($receipt),
                'mac' => self::ballotMac($electionId, $ballotId, $sealed),
            ]);
            if (!$saved || $wpdb->query('COMMIT') === false) {
                throw new \RuntimeException('Ballot could not be stored.');
            }
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
        return $receipt;
    }

    /** Says only that a ballot is in the box. It can never show the choice, so it cannot prove a vote to a buyer. */
    public static function checkReceipt(string $receipt): ?object
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            'SELECT e.title, e.title_ne, e.status FROM ' . Schema::table('ballots') . ' b JOIN ' . Schema::table('elections')
            . ' e ON e.id = b.election_id WHERE b.receipt_hash = %s', self::receiptHash($receipt)
        ));
    }

    private static function receiptHash(string $receipt): string
    {
        return Crypto::mac(strtoupper(preg_replace('/[^0-9a-f]/i', '', $receipt)), 'receipt');
    }

    private static function ballotMac(int $electionId, string $id, string $sealed): string
    {
        return Crypto::mac("$electionId|$id|$sealed", 'ballot');
    }

    /** Open and count every ballot. Refuses to produce a result if anything does not reconcile. */
    public static function count(int $electionId, string $passphrase): int
    {
        global $wpdb;
        $e = Elections::find($electionId);
        if (!$e || $e->status !== 'published' || Elections::phase($e) !== 'closed') {
            throw new Problem('Ballots can be counted once, after voting has closed.', 409);
        }
        $lock = $wpdb->prefix . 'matdan_count_' . $electionId;
        if (!(int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock))) {
            throw new Problem('This election is already being counted.', 409);
        }
        try {
            $pair = Crypto::unlockElection($e->secret_wrapped, $passphrase);
            // Wait for any vote transaction that began before closing time.
            $wpdb->query('START TRANSACTION');
            $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . Schema::table('elections') . ' WHERE id = %d FOR UPDATE', $electionId));
            $wpdb->query('COMMIT');

            $valid = [];
            foreach (Elections::contests($electionId) as $c) {
                $valid[(int) $c->id] = array_fill_keys(array_map(static fn ($x) => (int) $x->id, $c->candidates), 0) + [0 => 0];
            }
            $total = 0;
            $after = '';
            $t = Schema::table('ballots');
            while ($rows = $wpdb->get_results($wpdb->prepare(
                "SELECT id, sealed, mac FROM $t WHERE election_id = %d AND id > %s ORDER BY id LIMIT 2000", $electionId, $after
            ))) {
                foreach ($rows as $b) {
                    $plain = hash_equals(self::ballotMac($electionId, $b->id, $b->sealed), $b->mac)
                        ? sodium_crypto_box_seal_open(base64_decode($b->sealed), $pair) : false;
                    $choices = $plain === false ? null : json_decode(sodium_unpad($plain, self::PAD), true);
                    if (!is_array($choices)) {
                        self::refuse($electionId, 'altered_ballot', 'A stored ballot was altered. Counting stopped; nothing was saved.');
                    }
                    foreach ($choices as $contest => $pick) {
                        if (!isset($valid[$contest][$pick ?? 0])) {
                            self::refuse($electionId, 'invalid_choice', 'A ballot has an unknown choice. Counting stopped; nothing was saved.');
                        }
                        $valid[$contest][$pick ?? 0]++;
                    }
                    $total++;
                }
                $after = end($rows)->id;
            }
            $voters = Elections::turnout($electionId);
            if ($voters !== $total) {
                self::refuse($electionId, 'count_mismatch', "$voters people voted but $total ballots exist. Counting stopped; nothing was saved.");
            }

            $wpdb->query('START TRANSACTION');
            $ok = true;
            foreach ($valid as $contest => $tally) {
                $ok = $ok && false !== $wpdb->update(Schema::table('contests'), ['blank_votes' => $tally[0]], ['id' => $contest]);
                unset($tally[0]);
                foreach ($tally as $candidate => $votes) {
                    $ok = $ok && false !== $wpdb->update(Schema::table('candidates'), ['votes' => $votes], ['id' => $candidate]);
                }
            }
            $ok = $ok && $wpdb->update(Schema::table('elections'), ['status' => 'counted', 'ballots_counted' => $total], ['id' => $electionId]);
            if (!$ok) {
                $wpdb->query('ROLLBACK');
                throw new \RuntimeException('Results could not be saved.');
            }
            $wpdb->query('COMMIT');
            Audit::log('ballots_counted', ['election' => $electionId, 'ballots' => $total]);
            return $total;
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    private static function refuse(int $electionId, string $why, string $message): never
    {
        Audit::log('count_refused', ['election' => $electionId, 'reason' => $why]);
        throw new Problem($message, 409, $why);
    }
}
