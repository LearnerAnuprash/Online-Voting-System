<?php
namespace Matdan;

defined('ABSPATH') || exit;

final class Schema
{
    private const VERSION = '1';

    public static function table(string $name): string
    {
        global $wpdb;
        return $wpdb->prefix . 'matdan_' . $name;
    }

    public static function activate(): void
    {
        self::install();
        Shortcodes::createPages();
        if (!wp_next_scheduled('matdan_cleanup')) {
            wp_schedule_event(time() + 300, 'hourly', 'matdan_cleanup');
        }
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook('matdan_cleanup');
    }

    public static function maybeUpgrade(): void
    {
        if (get_option('matdan_schema') !== self::VERSION) {
            self::install();
        }
    }

    private static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $c = 'ENGINE=InnoDB ' . $wpdb->get_charset_collate();
        $t = static fn (string $name): string => self::table($name);

        // The electoral roll. NIDs are only ever stored as keyed hashes here.
        dbDelta("CREATE TABLE {$t('roll')} (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            nid_hash char(64) NOT NULL,
            dob_hash char(64) NOT NULL,
            full_name varchar(191) NOT NULL,
            constituency varchar(80) NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY nid_hash (nid_hash)
        ) $c;");

        dbDelta("CREATE TABLE {$t('voters')} (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint unsigned NOT NULL,
            nid_hash char(64) NOT NULL,
            nid_enc text NOT NULL,
            full_name varchar(191) NOT NULL,
            dob date NOT NULL,
            mobile_enc text NOT NULL,
            constituency varchar(80) NOT NULL DEFAULT '',
            roll_match tinyint NOT NULL DEFAULT 0,
            face_enc mediumtext NOT NULL,
            doc_type varchar(30) NOT NULL,
            doc_score float NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            review_note text NULL,
            reviewed_by bigint unsigned NULL,
            reviewed_at datetime NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY user_id (user_id),
            UNIQUE KEY nid_hash (nid_hash),
            KEY status_created (status,created_at)
        ) $c;");

        dbDelta("CREATE TABLE {$t('documents')} (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            voter_id bigint unsigned NULL,
            flow_id bigint unsigned NULL,
            kind varchar(20) NOT NULL,
            file varchar(80) NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY voter_id (voter_id),
            KEY flow_id (flow_id)
        ) $c;");

        // Short-lived state for multi-step registration, sign-in and face checks.
        dbDelta("CREATE TABLE {$t('flows')} (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            token_hash char(64) NOT NULL,
            type varchar(20) NOT NULL,
            data_enc mediumtext NOT NULL,
            expires_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY token_hash (token_hash),
            KEY expires_at (expires_at)
        ) $c;");

        dbDelta("CREATE TABLE {$t('rate')} (
            bucket char(64) NOT NULL,
            hits int unsigned NOT NULL,
            resets_at int unsigned NOT NULL,
            PRIMARY KEY  (bucket),
            KEY resets_at (resets_at)
        ) $c;");

        dbDelta("CREATE TABLE {$t('elections')} (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            title varchar(191) NOT NULL,
            title_ne varchar(191) NOT NULL DEFAULT '',
            description text NOT NULL,
            starts_at datetime NOT NULL,
            ends_at datetime NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'draft',
            public_key varchar(64) NOT NULL DEFAULT '',
            secret_wrapped text NULL,
            ballots_counted bigint unsigned NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY status_dates (status,starts_at,ends_at)
        ) $c;");

        dbDelta("CREATE TABLE {$t('contests')} (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            election_id bigint unsigned NOT NULL,
            title varchar(191) NOT NULL,
            title_ne varchar(191) NOT NULL DEFAULT '',
            constituency varchar(80) NOT NULL DEFAULT '',
            blank_votes bigint unsigned NULL,
            PRIMARY KEY  (id),
            KEY election_id (election_id)
        ) $c;");

        dbDelta("CREATE TABLE {$t('candidates')} (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            contest_id bigint unsigned NOT NULL,
            name varchar(191) NOT NULL,
            name_ne varchar(191) NOT NULL DEFAULT '',
            party varchar(191) NOT NULL DEFAULT '',
            symbol varchar(191) NOT NULL DEFAULT '',
            votes bigint unsigned NULL,
            PRIMARY KEY  (id),
            KEY contest_id (contest_id)
        ) $c;");

        // Who voted. The composite primary key is the one-person-one-vote rule.
        dbDelta("CREATE TABLE {$t('participation')} (
            election_id bigint unsigned NOT NULL,
            voter_id bigint unsigned NOT NULL,
            voted_at datetime NOT NULL,
            PRIMARY KEY  (election_id,voter_id)
        ) $c;");

        // What was voted. Deliberately has no voter, time or sequence column; the
        // random primary key also makes the physical row order random.
        dbDelta("CREATE TABLE {$t('ballots')} (
            id char(32) NOT NULL,
            election_id bigint unsigned NOT NULL,
            sealed text NOT NULL,
            receipt_hash char(64) NOT NULL,
            mac char(64) NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY receipt_hash (receipt_hash),
            KEY election_ballot (election_id,id)
        ) $c;");

        dbDelta("CREATE TABLE {$t('audit')} (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            at datetime NOT NULL,
            actor_id bigint unsigned NOT NULL DEFAULT 0,
            action varchar(60) NOT NULL,
            details text NOT NULL,
            prev_hash char(64) NOT NULL,
            hash char(64) NOT NULL,
            PRIMARY KEY  (id),
            KEY action (action)
        ) $c;");

        add_role('matdan_voter', 'Voter', []);
        add_role('matdan_reviewer', 'Verification Officer', ['read' => true, 'matdan_review' => true]);
        add_role('matdan_officer', 'Election Officer', ['read' => true, 'matdan_elections' => true, 'matdan_audit' => true]);
        if ($admin = get_role('administrator')) {
            foreach (['matdan_review', 'matdan_elections', 'matdan_audit', 'matdan_settings'] as $cap) {
                $admin->add_cap($cap);
            }
        }
        update_option('matdan_schema', self::VERSION);
    }
}
