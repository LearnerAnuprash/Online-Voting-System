<?php
namespace Matdan;

defined('ABSPATH') || exit;

/** Status: draft -> published -> counted -> released. Phase is derived from the clock. */
final class Elections
{
    public static function find(int $id): ?object
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Schema::table('elections') . ' WHERE id = %d', $id));
    }

    /** @return object[] */
    public static function all(bool $drafts = false): array
    {
        global $wpdb;
        return $wpdb->get_results('SELECT * FROM ' . Schema::table('elections')
            . ($drafts ? '' : " WHERE status <> 'draft'") . ' ORDER BY starts_at DESC LIMIT 200');
    }

    /** @return 'draft'|'upcoming'|'open'|'closed'|'released' */
    public static function phase(object $e): string
    {
        if ($e->status === 'draft' || $e->status === 'released') {
            return $e->status;
        }
        $now = gmdate('Y-m-d H:i:s');
        return $now < $e->starts_at ? 'upcoming' : ($now < $e->ends_at ? 'open' : 'closed');
    }

    /**
     * Contests with their candidates.
     * @param string|null $constituency null for all; otherwise only what that voter may vote in
     * @return object[]
     */
    public static function contests(int $electionId, ?string $constituency = null): array
    {
        global $wpdb;
        $sql = 'SELECT * FROM ' . Schema::table('contests') . ' WHERE election_id = %d';
        $args = [$electionId];
        if ($constituency !== null) {
            $sql .= " AND (constituency = '' OR constituency = %s)";
            $args[] = $constituency;
        }
        $contests = $wpdb->get_results($wpdb->prepare("$sql ORDER BY id", ...$args));
        if (!$contests) {
            return [];
        }
        $ids = implode(',', array_map(static fn ($c) => (int) $c->id, $contests));
        $by = [];
        foreach ($wpdb->get_results('SELECT * FROM ' . Schema::table('candidates') . " WHERE contest_id IN ($ids) ORDER BY id") as $c) {
            $by[$c->contest_id][] = $c;
        }
        foreach ($contests as $c) {
            $c->candidates = $by[$c->id] ?? [];
        }
        return $contests;
    }

    public static function turnout(int $id): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Schema::table('participation') . ' WHERE election_id = %d', $id));
    }

    // Editing (drafts only) --------------------------------------------------

    private static function needDraft(int $id): object
    {
        $e = self::find($id) ?? throw new Problem('Election not found.', 404);
        if ($e->status !== 'draft') {
            throw new Problem('This election is published and can no longer be changed.', 409);
        }
        return $e;
    }

    private static function utc(string $local): string
    {
        $d = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $local, wp_timezone());
        return $d ? $d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:00') : throw new Problem('Enter valid start and end times.');
    }

    public static function save(int $id, array $in): int
    {
        global $wpdb;
        $row = [
            'title' => sanitize_text_field($in['title'] ?? ''),
            'title_ne' => sanitize_text_field($in['title_ne'] ?? ''),
            'description' => sanitize_textarea_field($in['description'] ?? ''),
            'starts_at' => self::utc((string) ($in['starts_at'] ?? '')),
            'ends_at' => self::utc((string) ($in['ends_at'] ?? '')),
        ];
        if ($row['title'] === '') {
            throw new Problem('Give the election a title.');
        }
        if ($row['ends_at'] <= $row['starts_at']) {
            throw new Problem('Voting must end after it starts.');
        }
        if ($id) {
            self::needDraft($id);
            $wpdb->update(Schema::table('elections'), $row, ['id' => $id]);
        } else {
            $wpdb->insert(Schema::table('elections'), $row + ['created_at' => gmdate('Y-m-d H:i:s')]);
            $id = (int) $wpdb->insert_id;
        }
        Audit::log('election_saved', ['election' => $id]);
        return $id;
    }

    public static function addContest(int $electionId, array $in): int
    {
        global $wpdb;
        self::needDraft($electionId);
        $title = sanitize_text_field($in['title'] ?? '');
        if ($title === '') {
            throw new Problem('Give the contest a title.');
        }
        $wpdb->insert(Schema::table('contests'), [
            'election_id' => $electionId, 'title' => $title,
            'title_ne' => sanitize_text_field($in['title_ne'] ?? ''),
            'constituency' => sanitize_text_field($in['constituency'] ?? ''),
        ]);
        return (int) $wpdb->insert_id;
    }

    public static function addCandidate(int $contestId, array $in): int
    {
        global $wpdb;
        self::needDraft(self::electionOf($contestId));
        $name = sanitize_text_field($in['name'] ?? '');
        if ($name === '') {
            throw new Problem('Give the candidate a name.');
        }
        $symbol = trim((string) ($in['symbol'] ?? ''));
        $wpdb->insert(Schema::table('candidates'), [
            'contest_id' => $contestId, 'name' => $name,
            'name_ne' => sanitize_text_field($in['name_ne'] ?? ''),
            'party' => sanitize_text_field($in['party'] ?? ''),
            'symbol' => str_starts_with($symbol, 'http') ? esc_url_raw($symbol) : sanitize_text_field($symbol),
        ]);
        return (int) $wpdb->insert_id;
    }

    private static function electionOf(int $contestId): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare('SELECT election_id FROM ' . Schema::table('contests') . ' WHERE id = %d', $contestId));
    }

    public static function removeContest(int $id): void
    {
        global $wpdb;
        self::needDraft(self::electionOf($id));
        $wpdb->delete(Schema::table('candidates'), ['contest_id' => $id]);
        $wpdb->delete(Schema::table('contests'), ['id' => $id]);
    }

    public static function removeCandidate(int $id): void
    {
        global $wpdb;
        $contest = (int) $wpdb->get_var($wpdb->prepare('SELECT contest_id FROM ' . Schema::table('candidates') . ' WHERE id = %d', $id));
        self::needDraft(self::electionOf($contest));
        $wpdb->delete(Schema::table('candidates'), ['id' => $id]);
    }

    public static function delete(int $id): void
    {
        global $wpdb;
        self::needDraft($id);
        foreach (self::contests($id) as $c) {
            self::removeContest((int) $c->id);
        }
        $wpdb->delete(Schema::table('elections'), ['id' => $id]);
        Audit::log('election_deleted', ['election' => $id]);
    }

    /** Freeze the ballot and create the key pair that seals votes until counting. */
    public static function publish(int $id, string $passphrase, string $repeat): void
    {
        global $wpdb;
        $e = self::needDraft($id);
        if (strlen($passphrase) < 12) {
            throw new Problem('Use a counting passphrase of at least 12 characters.');
        }
        if (!hash_equals($passphrase, $repeat)) {
            throw new Problem('The two passphrases are different.');
        }
        if ($e->ends_at <= gmdate('Y-m-d H:i:s')) {
            throw new Problem('The end time has already passed.');
        }
        $contests = self::contests($id);
        if (!$contests) {
            throw new Problem('Add at least one contest.');
        }
        foreach ($contests as $c) {
            if (!$c->candidates) {
                throw new Problem("Add at least one candidate to “{$c->title}”.");
            }
        }
        $keys = Crypto::electionKeys($passphrase);
        $wpdb->update(Schema::table('elections'),
            ['status' => 'published', 'public_key' => $keys['public'], 'secret_wrapped' => $keys['wrapped']],
            ['id' => $id, 'status' => 'draft']);
        Audit::log('election_published', ['election' => $id, 'public_key' => $keys['public']]);
    }

    public static function release(int $id): void
    {
        global $wpdb;
        if (!$wpdb->update(Schema::table('elections'), ['status' => 'released'], ['id' => $id, 'status' => 'counted'])) {
            throw new Problem('Count the ballots before releasing results.', 409);
        }
        Audit::log('results_released', ['election' => $id]);
    }
}
