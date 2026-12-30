<?php
namespace Matdan;

defined('ABSPATH') || exit;

/** wp matdan ... */
final class Cli
{
    /** Import the voter roll: wp matdan import <file.csv> */
    public function import(array $args): void
    {
        try {
            $r = Registry::importCsv($args[0]);
        } catch (Problem $e) {
            \WP_CLI::error($e->getMessage());
        }
        array_map([\WP_CLI::class, 'warning'], array_slice($r['errors'], 0, 20));
        \WP_CLI::success("{$r['added']} people imported, " . count($r['errors']) . ' rows skipped.');
    }

    /** Count a closed election without web time limits: wp matdan count <election-id> */
    public function count(array $args): void
    {
        fwrite(STDERR, 'Counting passphrase: ');
        try {
            \WP_CLI::success(Voting::count((int) $args[0], rtrim((string) fgets(STDIN), "\r\n")) . ' ballots counted.');
        } catch (Problem $e) {
            \WP_CLI::error($e->getMessage());
        }
    }

    /** Verify the audit log hash chain: wp matdan audit */
    public function audit(): void
    {
        $bad = Audit::firstBroken();
        $bad === null ? \WP_CLI::success('Audit log is intact.') : \WP_CLI::error("Audit log is broken at entry #$bad.");
    }

    /**
     * Add fictional demo data: a small voter roll and one open election.
     * Counting passphrase: demo-passphrase-2026
     */
    public function demo(): void
    {
        if (Elections::all(true)) {
            \WP_CLI::error('Elections already exist; demo data was not added.');
        }
        $csv = wp_tempnam('roll');
        file_put_contents($csv, "nid,dob,full_name,constituency\n"
            . "1000000001,1990-01-15,Demo Voter One,Kathmandu-1\n1000000002,1985-06-20,Demo Voter Two,Kathmandu-1\n"
            . "1000000003,1998-11-02,Demo Voter Three,Lalitpur-2\n1000000004,1972-03-09,Demo Voter Four,Kaski-1\n");
        Registry::importCsv($csv);
        unlink($csv);

        $id = Elections::save(0, [
            'title' => 'Demonstration Election', 'title_ne' => 'नमुना निर्वाचन',
            'description' => 'A sample election with fictional candidates and parties.',
            'starts_at' => wp_date('Y-m-d\TH:i', time() - 3600), 'ends_at' => wp_date('Y-m-d\TH:i', time() + 30 * DAY_IN_SECONDS),
        ]);
        foreach ([
            ['Proportional representation', 'समानुपातिक', '', [['Mountain Party', 'हिमाल दल', '🏔️'], ['River Party', 'नदी दल', '🌊'], ['Lamp Party', 'दियो दल', '🪔']]],
            ['House of Representatives, Kathmandu-1', 'प्रतिनिधि सभा, काठमाडौँ-१', 'Kathmandu-1', [['Candidate A', 'उम्मेदवार क', '🏔️', 'Mountain Party'], ['Candidate B', 'उम्मेदवार ख', '🌊', 'River Party'], ['Candidate C', 'उम्मेदवार ग', '🌳']]],
            ['House of Representatives, Lalitpur-2', 'प्रतिनिधि सभा, ललितपुर-२', 'Lalitpur-2', [['Candidate D', 'उम्मेदवार घ', '🪔', 'Lamp Party'], ['Candidate E', 'उम्मेदवार ङ', '🏔️', 'Mountain Party']]],
        ] as [$title, $ne, $area, $people]) {
            $c = Elections::addContest($id, ['title' => $title, 'title_ne' => $ne, 'constituency' => $area]);
            foreach ($people as $p) {
                Elections::addCandidate($c, ['name' => $p[0], 'name_ne' => $p[1], 'symbol' => $p[2], 'party' => $p[3] ?? ($area ? '' : 'Party list')]);
            }
        }
        Elections::publish($id, 'demo-passphrase-2026', 'demo-passphrase-2026');
        foreach (['Voter registration is open' => 'Register with your National ID, a photo of your document and a short face check.',
            'How your vote stays secret' => 'Ballots are sealed before they are stored and carry no name, time or number that points to you.'] as $title => $body) {
            wp_insert_post(['post_title' => $title, 'post_content' => $body, 'post_status' => 'publish', 'post_type' => 'post']);
        }
        \WP_CLI::success('Demo data added. To test registration use NID 1000000001, born 1990-01-15. Counting passphrase: demo-passphrase-2026');
        $this->demo_voters();
    }

    /**
     * Add three approved, fictional voters that are ready to vote. Demo mode only.
     * The first face check on each account saves that face for later sign-ins.
     *
     * @subcommand demo-voters
     */
    public function demo_voters(): void
    {
        if (!Settings::get('demo')) {
            \WP_CLI::error('Demo mode is off.');
        }
        foreach ([['2000000001', 'Sita Demo', '1992-04-10', 'Kathmandu-1'], ['2000000002', 'Ram Demo', '1988-09-21', 'Kathmandu-1'], ['2000000003', 'Maya Demo', '1995-12-05', 'Lalitpur-2']] as $i => [$nid, $name, $dob, $area]) {
            if (Voters::byNid($nid)) {
                \WP_CLI::log("$nid already exists, skipped.");
                continue;
            }
            self::addDemoVoter($nid, $name, $dob, $area, 'demo' . ($i + 1) . '@matdan.example', 'demo-voter-2026');
        }
        \WP_CLI::success('Ready to vote: NID 2000000001, 2000000002, 2000000003. Password: demo-voter-2026');
    }

    /**
     * Add one approved voter that is ready to vote. Demo mode only.
     *
     * ## OPTIONS
     *
     * <nid>
     * : National ID number, 10 or 11 digits.
     *
     * <name>
     * : Full name.
     *
     * --password=<password>
     * : Password for signing in.
     *
     * --email=<email>
     * : Address that sign-in codes are sent to.
     *
     * [--dob=<dob>]
     * : Date of birth, YYYY-MM-DD.
     * ---
     * default: 2000-01-01
     * ---
     *
     * [--constituency=<constituency>]
     * : Where the voter votes.
     * ---
     * default: Kathmandu-1
     * ---
     *
     * @subcommand demo-voter
     */
    public function demo_voter(array $args, array $opt): void
    {
        if (!Settings::get('demo')) {
            \WP_CLI::error('Demo mode is off.');
        }
        try {
            $nid = Registry::normaliseNid($args[0]);
            $dob = Voters::validDob($opt['dob']);
        } catch (Problem $e) {
            \WP_CLI::error($e->getMessage());
        }
        if (Voters::byNid($nid)) {
            \WP_CLI::error('This National ID is already registered.');
        }
        self::addDemoVoter($nid, $args[1], $dob, $opt['constituency'], $opt['email'], $opt['password']);
        \WP_CLI::success("{$args[1]} can now sign in with NID $nid.");
    }

    private static function addDemoVoter(string $nid, string $name, string $dob, string $area, string $email, string $password): void
    {
        global $wpdb;
        $user = wp_insert_user([
            'user_login' => 'voter_' . bin2hex(random_bytes(10)), 'user_pass' => $password,
            'user_email' => $email, 'display_name' => $name, 'role' => 'matdan_voter',
        ]);
        if (is_wp_error($user)) {
            \WP_CLI::error($user->get_error_message());
        }
        $now = gmdate('Y-m-d H:i:s');
        $wpdb->insert(Schema::table('voters'), [
            'user_id' => $user, 'nid_hash' => Registry::nidHash($nid), 'nid_enc' => Crypto::encryptText($nid),
            'full_name' => $name, 'dob' => $dob, 'mobile_enc' => Crypto::encryptText('9800000000'), 'constituency' => $area,
            'face_enc' => Crypto::encryptText('[]'), 'doc_type' => 'nid', 'status' => 'approved',
            'review_note' => 'Demo account', 'created_at' => $now, 'updated_at' => $now,
        ]);
        update_user_meta($user, 'matdan_demo', 'new');
        Audit::log('demo_voter_added', ['voter' => (int) Voters::byNid($nid)->id]);
    }
}
