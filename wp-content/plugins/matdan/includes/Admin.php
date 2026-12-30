<?php
namespace Matdan;

defined('ABSPATH') || exit;

final class Admin
{
    /** action => [capability, handler] */
    private const ACTIONS = [
        'review' => ['matdan_review', 'doReview'],
        'import_roll' => ['matdan_elections', 'doImport'],
        'save_election' => ['matdan_elections', 'doSaveElection'],
        'delete_election' => ['matdan_elections', 'doDeleteElection'],
        'add_contest' => ['matdan_elections', 'doAddContest'],
        'remove_contest' => ['matdan_elections', 'doRemoveContest'],
        'add_candidate' => ['matdan_elections', 'doAddCandidate'],
        'remove_candidate' => ['matdan_elections', 'doRemoveCandidate'],
        'publish' => ['matdan_elections', 'doPublish'],
        'count' => ['matdan_elections', 'doCount'],
        'release' => ['matdan_elections', 'doRelease'],
        'settings' => ['matdan_settings', 'doSettings'],
    ];

    public static function hooks(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_post_matdan', [self::class, 'handle']);
        add_action('admin_post_matdan_doc', [self::class, 'document']);
        add_action('admin_enqueue_scripts', static function (string $hook): void {
            if (str_contains($hook, 'matdan')) {
                wp_enqueue_style('matdan-admin', MATDAN_URL . 'assets/admin.css', [], MATDAN_VERSION . filemtime(MATDAN_DIR . 'assets/admin.css'));
            }
        });
        add_action('admin_notices', static function (): void {
            if (!Crypto::ready() && current_user_can('manage_options')) {
                echo '<div class="notice notice-error"><p><strong>Matdan is disabled:</strong> set the MATDAN_KEY environment variable to 32 random bytes, base64 encoded.</p></div>';
            }
        });
    }

    public static function menu(): void
    {
        $pending = current_user_can('matdan_review') ? Voters::counts()['pending'] : 0;
        $bubble = $pending ? " <span class=\"awaiting-mod\">$pending</span>" : '';
        // Each officer role sees only the screens it has the capability for.
        $top = current_user_can('matdan_review') ? 'matdan_review' : 'matdan_elections';
        add_menu_page('Matdan', 'Matdan' . $bubble, $top, 'matdan', [self::class, 'overview'], 'dashicons-yes-alt', 3);
        foreach ([
            ['matdan', 'Overview', $top, 'overview'],
            ['matdan-voters', 'Voter applications' . $bubble, 'matdan_review', 'voters'],
            ['matdan-elections', 'Elections', 'matdan_elections', 'elections'],
            ['matdan-roll', 'Voter roll', 'matdan_elections', 'roll'],
            ['matdan-audit', 'Audit log', 'matdan_audit', 'audit'],
            ['matdan-settings', 'Settings', 'matdan_settings', 'settings'],
        ] as [$slug, $title, $cap, $method]) {
            add_submenu_page('matdan', wp_strip_all_tags($title), $title, $cap, $slug, [self::class, $method]);
        }
    }

    // Request handling -----------------------------------------------------------

    public static function handle(): void
    {
        $do = sanitize_key($_POST['do'] ?? '');
        [$cap, $method] = self::ACTIONS[$do] ?? wp_die('Unknown action.', '', 400);
        if (!current_user_can($cap)) {
            wp_die('You are not allowed to do this.', '', 403);
        }
        check_admin_referer('matdan_' . $do);
        $back = wp_get_referer() ?: admin_url('admin.php?page=matdan');
        try {
            $result = self::$method(wp_unslash($_POST));
            $back = $result['to'] ?? $back;
            $notice = ['ok', $result['msg']];
        } catch (Problem $e) {
            $notice = ['error', $e->getMessage()];
        }
        set_transient('matdan_notice_' . get_current_user_id(), $notice, 60);
        wp_safe_redirect($back);
        exit;
    }

    private static function url(string $page, array $args = []): string
    {
        return add_query_arg(['page' => $page] + $args, admin_url('admin.php'));
    }

    private static function doReview(array $p): array
    {
        $id = (int) $p['id'];
        $status = sanitize_key($p['decision'] ?? '');
        Voters::review($id, $status, sanitize_textarea_field($p['note'] ?? ''), sanitize_text_field($p['constituency'] ?? ''));
        return ['msg' => "Application #$id is now $status.", 'to' => self::url('matdan-voters')];
    }

    private static function doImport(): array
    {
        $f = $_FILES['csv'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
            throw new Problem('Choose a CSV file.');
        }
        $r = Registry::importCsv($f['tmp_name']);
        $msg = "{$r['added']} people imported.";
        if ($r['errors']) {
            $msg .= ' ' . count($r['errors']) . ' rows skipped: ' . implode('; ', array_slice($r['errors'], 0, 5));
        }
        return ['msg' => $msg];
    }

    private static function doSaveElection(array $p): array
    {
        $id = Elections::save((int) ($p['id'] ?? 0), $p);
        return ['msg' => 'Election saved.', 'to' => self::url('matdan-elections', ['id' => $id])];
    }

    private static function doDeleteElection(array $p): array
    {
        Elections::delete((int) $p['id']);
        return ['msg' => 'Draft deleted.', 'to' => self::url('matdan-elections')];
    }

    private static function doAddContest(array $p): array
    {
        Elections::addContest((int) $p['id'], $p);
        return ['msg' => 'Contest added.'];
    }

    private static function doRemoveContest(array $p): array
    {
        Elections::removeContest((int) $p['id']);
        return ['msg' => 'Contest removed.'];
    }

    private static function doAddCandidate(array $p): array
    {
        Elections::addCandidate((int) $p['id'], $p);
        return ['msg' => 'Candidate added.'];
    }

    private static function doRemoveCandidate(array $p): array
    {
        Elections::removeCandidate((int) $p['id']);
        return ['msg' => 'Candidate removed.'];
    }

    private static function doPublish(array $p): array
    {
        Elections::publish((int) $p['id'], (string) $p['passphrase'], (string) $p['repeat']);
        return ['msg' => 'Election published. Keep the counting passphrase safe: ballots cannot be opened without it.'];
    }

    private static function doCount(array $p): array
    {
        set_time_limit(0);
        return ['msg' => Voting::count((int) $p['id'], (string) $p['passphrase']) . ' ballots counted. Check the numbers, then release them.'];
    }

    private static function doRelease(array $p): array
    {
        Elections::release((int) $p['id']);
        return ['msg' => 'Results are now public.'];
    }

    private static function doSettings(array $p): array
    {
        Settings::save($p);
        Audit::log('settings_changed');
        return ['msg' => 'Settings saved.'];
    }

    /** Decrypt and stream one identity image to an authorised officer. */
    public static function document(): void
    {
        $id = absint($_GET['id'] ?? 0);
        if (!current_user_can('matdan_review') || !wp_verify_nonce(sanitize_text_field($_GET['_wpnonce'] ?? ''), 'matdan_doc_' . $id)) {
            wp_die('Not allowed.', '', 403);
        }
        $doc = Documents::find($id);
        if (!$doc || !$doc->voter_id) {
            wp_die('Not found.', '', 404);
        }
        $jpeg = Documents::read($doc);
        header('Content-Type: image/jpeg');
        header('Content-Length: ' . strlen($jpeg));
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        echo $jpeg; // phpcs:ignore -- binary image
        exit;
    }

    // Markup helpers ----------------------------------------------------------------

    private static function open(string $title): void
    {
        echo '<div class="wrap matdan"><h1>' . esc_html($title) . '</h1>';
        $key = 'matdan_notice_' . get_current_user_id();
        if ($n = get_transient($key)) {
            delete_transient($key);
            printf('<div class="notice notice-%s"><p>%s</p></div>', $n[0] === 'ok' ? 'success' : 'error', esc_html($n[1]));
        }
    }

    private static function form(string $do, array $hidden = [], string $attr = ''): void
    {
        printf('<form method="post" action="%s" %s>', esc_url(admin_url('admin-post.php')), $attr); // $attr is a literal
        echo '<input type="hidden" name="action" value="matdan">';
        foreach (['do' => $do] + $hidden as $k => $v) {
            printf('<input type="hidden" name="%s" value="%s">', esc_attr($k), esc_attr((string) $v));
        }
        wp_nonce_field('matdan_' . $do);
    }

    private static function field(string $label, string $name, string $value = '', string $type = 'text', string $extra = ''): void
    {
        printf('<label class="mda-field"><span>%s</span><input type="%s" name="%s" value="%s" %s></label>',
            esc_html($label), esc_attr($type), esc_attr($name), esc_attr($value), $extra); // $extra is a literal
    }

    // Screens ----------------------------------------------------------------------

    public static function overview(): void
    {
        self::open('Overview');
        echo '<div class="mda-stats">';
        foreach (Voters::counts() + ['voter roll' => Registry::count()] as $label => $n) {
            printf('<div><strong>%s</strong><span>%s</span></div>', esc_html(number_format_i18n($n)), esc_html(ucfirst($label)));
        }
        echo '</div><h2>Elections</h2><table class="widefat striped"><thead><tr><th>Election</th><th>Phase</th><th>Voted</th></tr></thead><tbody>';
        foreach (Elections::all(true) as $e) {
            printf('<tr><td>%s</td><td>%s</td><td>%s</td></tr>', esc_html($e->title), esc_html(ucfirst(Elections::phase($e))), esc_html(number_format_i18n(Elections::turnout((int) $e->id))));
        }
        echo '</tbody></table></div>';
    }

    public static function voters(): void
    {
        if ($id = absint($_GET['id'] ?? 0)) {
            self::voter($id);
            return;
        }
        self::open('Voter applications');
        $status = sanitize_key($_GET['status'] ?? 'pending');
        $counts = Voters::counts();
        $status = isset($counts[$status]) ? $status : 'pending';
        echo '<ul class="subsubsub">';
        foreach ($counts as $s => $n) {
            printf('<li><a href="%s" class="%s">%s <span class="count">(%d)</span></a> &nbsp;</li>',
                esc_url(self::url('matdan-voters', ['status' => $s])), $s === $status ? 'current' : '', esc_html(ucfirst($s)), $n);
        }
        echo '</ul><table class="widefat striped"><thead><tr><th>#</th><th>Name</th><th>Constituency</th><th>Voter roll</th><th>Document</th><th>Document photo vs face</th><th>Submitted</th><th></th></tr></thead><tbody>';
        $rows = Voters::page($status, absint($_GET['after'] ?? 0));
        foreach ($rows as $v) {
            printf('<tr><td>%d</td><td><strong>%s</strong></td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td><a class="button" href="%s">Review</a></td></tr>',
                $v->id, esc_html($v->full_name), esc_html($v->constituency ?: '—'), $v->roll_match ? 'Match' : '<b class="mda-bad">No match</b>',
                esc_html(Documents::TYPES[$v->doc_type] ?? ''), self::score($v->doc_score), esc_html(I18n::when($v->created_at)),
                esc_url(self::url('matdan-voters', ['id' => $v->id])));
        }
        if (!$rows) {
            echo '<tr><td colspan="8">Nothing here.</td></tr>';
        }
        echo '</tbody></table>';
        if (count($rows) === 50) {
            printf('<p><a class="button" href="%s">Next 50</a></p>', esc_url(self::url('matdan-voters', ['status' => $status, 'after' => end($rows)->id])));
        }
        echo '</div>';
    }

    private static function score(?string $distance): string
    {
        if ($distance === null) {
            return '—';
        }
        $d = (float) $distance;
        [$class, $text] = $d <= 0.5 ? ['good', 'Likely same person'] : ($d <= 0.6 ? ['warn', 'Unclear, look closely'] : ['bad', 'Likely different person']);
        return sprintf('<b class="mda-%s">%s</b> <small>(distance %.2f)</small>', $class, $text, $d);
    }

    private static function voter(int $id): void
    {
        $v = Voters::find($id);
        self::open($v ? $v->full_name : 'Not found');
        if (!$v) {
            echo '</div>';
            return;
        }
        Audit::log('voter_viewed', ['voter' => $id]);
        $user = get_userdata((int) $v->user_id);
        echo '<p><a href="' . esc_url(self::url('matdan-voters')) . '">← All applications</a></p><div class="mda-review"><div class="mda-docs">';
        $labels = ['front' => 'Document, front', 'back' => 'Document, back', 'selfie' => 'Live photo from the face check'];
        foreach (Documents::forVoter($id) as $d) {
            $src = wp_nonce_url(admin_url('admin-post.php?action=matdan_doc&id=' . $d->id), 'matdan_doc_' . $d->id);
            printf('<figure><a href="%1$s" target="_blank"><img src="%1$s" alt="%2$s"></a><figcaption>%2$s</figcaption></figure>', esc_url($src), esc_attr($labels[$d->kind] ?? $d->kind));
        }
        echo '</div><div class="mda-side"><table class="widefat striped"><tbody>';
        foreach ([
            'Status' => esc_html(ucfirst($v->status)),
            'National ID' => esc_html(Crypto::decryptText($v->nid_enc)),
            'Date of birth' => esc_html($v->dob . ' (age ' . Voters::ageOn($v->dob, wp_date('Y-m-d')) . ')'),
            'Voter roll' => $v->roll_match ? '<b class="mda-good">NID and date of birth match</b>' : '<b class="mda-bad">No match. Check with the registry.</b>',
            'Document photo vs face' => self::score($v->doc_score),
            'Document type' => esc_html(Documents::TYPES[$v->doc_type] ?? ''),
            'Mobile' => esc_html(Crypto::decryptText($v->mobile_enc)),
            'E-mail' => esc_html($user->user_email ?? ''),
            'Submitted' => esc_html(I18n::when($v->updated_at)),
            'Last note' => esc_html($v->review_note ?: '—'),
        ] as $k => $html) {
            echo "<tr><th>$k</th><td>$html</td></tr>"; // values escaped above
        }
        echo '</tbody></table>';
        self::form('review', ['id' => $id], 'class="mda-box"');
        echo '<h2>Decision</h2><p>Check that the document is genuine, its number and name match, and the document photo, live photo and applicant are the same person.</p>';
        self::field('Constituency', 'constituency', $v->constituency);
        echo '<label class="mda-field"><span>Reason (shown to the voter; required to reject or suspend)</span><textarea name="note" rows="3"></textarea></label><p>';
        if ($v->status !== 'approved') {
            echo '<button class="button button-primary button-large" name="decision" value="approved">Approve</button> ';
        }
        if ($v->status === 'pending') {
            echo '<button class="button button-large" name="decision" value="rejected">Reject</button>';
        }
        if ($v->status === 'approved') {
            echo '<button class="button button-large" name="decision" value="suspended">Suspend</button>';
        }
        echo '</p></form></div></div></div>';
    }

    public static function elections(): void
    {
        if (isset($_GET['id'])) {
            self::election(absint($_GET['id']));
            return;
        }
        self::open('Elections');
        printf('<p><a class="button button-primary" href="%s">Create election</a></p>', esc_url(self::url('matdan-elections', ['id' => 0])));
        echo '<table class="widefat striped"><thead><tr><th>Title</th><th>Voting starts</th><th>Voting ends</th><th>Phase</th><th></th></tr></thead><tbody>';
        foreach (Elections::all(true) as $e) {
            printf('<tr><td><strong>%s</strong></td><td>%s</td><td>%s</td><td>%s</td><td><a class="button" href="%s">Manage</a></td></tr>',
                esc_html($e->title), esc_html(I18n::when($e->starts_at)), esc_html(I18n::when($e->ends_at)),
                esc_html(ucfirst(Elections::phase($e)) . ($e->status === 'counted' ? ', counted' : '')), esc_url(self::url('matdan-elections', ['id' => $e->id])));
        }
        echo '</tbody></table></div>';
    }

    private static function election(int $id): void
    {
        $e = $id ? Elections::find($id) : null;
        self::open($e ? $e->title : 'Create election');
        echo '<p><a href="' . esc_url(self::url('matdan-elections')) . '">← All elections</a></p>';
        $draft = !$e || $e->status === 'draft';
        $phase = $e ? Elections::phase($e) : 'draft';

        if ($draft) {
            $local = static fn (?string $utc): string => $utc ? get_date_from_gmt($utc, 'Y-m-d\TH:i') : '';
            self::form('save_election', ['id' => $id], 'class="mda-box"');
            echo '<h2>Details</h2><div class="mda-cols">';
            self::field('Title (English)', 'title', $e->title ?? '', 'text', 'required');
            self::field('Title (Nepali)', 'title_ne', $e->title_ne ?? '');
            self::field('Voting starts (' . wp_timezone_string() . ')', 'starts_at', $local($e->starts_at ?? null), 'datetime-local', 'required');
            self::field('Voting ends', 'ends_at', $local($e->ends_at ?? null), 'datetime-local', 'required');
            echo '</div><label class="mda-field"><span>Description</span><textarea name="description" rows="2">' . esc_textarea($e->description ?? '') . '</textarea></label><button class="button button-primary">Save</button></form>';
        } else {
            printf('<div class="mda-box"><p><strong>%s</strong> &nbsp; %s to %s &nbsp; Voted: %s</p></div>', esc_html(ucfirst($phase)),
                esc_html(I18n::when($e->starts_at)), esc_html(I18n::when($e->ends_at)), esc_html(number_format_i18n(Elections::turnout($id))));
        }
        if (!$e) {
            echo '</div>';
            return;
        }

        $counted = in_array($e->status, ['counted', 'released'], true);
        foreach (Elections::contests($id) as $c) {
            echo '<div class="mda-box"><h2>' . esc_html($c->title) . ' <small>' . esc_html($c->constituency ?: 'All constituencies') . '</small></h2>';
            echo '<table class="widefat striped"><thead><tr><th>Symbol</th><th>Candidate</th><th>Party</th><th>' . ($counted ? 'Votes' : '') . '</th></tr></thead><tbody>';
            foreach ($c->candidates as $x) {
                printf('<tr><td class="mda-symbol">%s</td><td>%s <small>%s</small></td><td>%s</td><td>', Shortcodes::symbol($x), esc_html($x->name), esc_html($x->name_ne), esc_html($x->party ?: 'Independent'));
                if ($counted) {
                    echo esc_html(number_format_i18n((int) $x->votes));
                } elseif ($draft) {
                    self::form('remove_candidate', ['id' => $x->id]);
                    echo '<button class="button-link-delete">Remove</button></form>';
                }
                echo '</td></tr>';
            }
            if ($counted) {
                echo '<tr><td></td><td>Blank votes</td><td></td><td>' . esc_html(number_format_i18n((int) $c->blank_votes)) . '</td></tr>';
            }
            echo '</tbody></table>';
            if ($draft) {
                self::form('add_candidate', ['id' => $c->id], 'class="mda-inline"');
                self::field('Name', 'name', '', 'text', 'required');
                self::field('Name (Nepali)', 'name_ne');
                self::field('Party (blank = independent)', 'party');
                self::field('Symbol (emoji or image URL)', 'symbol');
                echo '<button class="button">Add candidate</button></form>';
                self::form('remove_contest', ['id' => $c->id]);
                echo '<button class="button-link-delete">Remove this contest</button></form>';
            }
            echo '</div>';
        }

        if ($draft) {
            self::form('add_contest', ['id' => $id], 'class="mda-box mda-inline"');
            echo '<h2>Add contest</h2>';
            self::field('Title', 'title', '', 'text', 'required');
            self::field('Title (Nepali)', 'title_ne');
            self::field('Constituency (blank = everyone)', 'constituency');
            echo '<button class="button">Add contest</button></form>';

            self::form('publish', ['id' => $id], 'class="mda-box"');
            echo '<h2>Publish</h2><p>Publishing freezes dates, contests and candidates. Votes are sealed with a key locked by this passphrase. <strong>It is not stored and cannot be recovered. If it is lost, the votes cannot be counted.</strong></p><div class="mda-cols">';
            self::field('Counting passphrase (12+ characters)', 'passphrase', '', 'password', 'required minlength="12" autocomplete="new-password"');
            self::field('Repeat passphrase', 'repeat', '', 'password', 'required autocomplete="new-password"');
            echo '</div><button class="button button-primary">Publish election</button></form>';

            self::form('delete_election', ['id' => $id], 'onsubmit="return confirm(\'Delete this draft?\')"');
            echo '<button class="button-link-delete">Delete draft</button></form>';
        } elseif ($e->status === 'published' && $phase === 'closed') {
            self::form('count', ['id' => $id], 'class="mda-box"');
            echo '<h2>Count ballots</h2><p>Every ballot is checked for tampering and compared with the number of people who voted.</p>';
            self::field('Counting passphrase', 'passphrase', '', 'password', 'required autocomplete="off"');
            echo '<button class="button button-primary">Count ballots</button></form>';
        } elseif ($e->status === 'counted') {
            self::form('release', ['id' => $id], 'class="mda-box"');
            echo '<h2>Release results</h2><p>This makes the numbers above public.</p><button class="button button-primary">Release results</button></form>';
        }
        echo '</div>';
    }

    public static function roll(): void
    {
        self::open('Voter roll');
        printf('<p>%s people on the roll. Registration checks NID and date of birth against this list.</p>', esc_html(number_format_i18n(Registry::count())));
        self::form('import_roll', [], 'class="mda-box" enctype="multipart/form-data"');
        echo '<h2>Import CSV</h2><p>Columns: <code>nid,dob,full_name,constituency</code>. Dates are AD, as YYYY-MM-DD. NIDs are stored only as keyed hashes. Importing the same NID again updates it.</p>
            <p><input type="file" name="csv" accept=".csv,text/csv" required></p><button class="button button-primary">Import</button></form></div>';
    }

    public static function audit(): void
    {
        global $wpdb;
        self::open('Audit log');
        if (isset($_GET['check'])) {
            $bad = Audit::firstBroken();
            echo $bad === null
                ? '<div class="notice notice-success"><p>The log is intact.</p></div>'
                : '<div class="notice notice-error"><p>Entry #' . (int) $bad . ' was altered, or an entry before it was removed.</p></div>';
        }
        echo '<p><a class="button" href="' . esc_url(self::url('matdan-audit', ['check' => 1])) . '">Check log integrity</a></p>
            <table class="widefat striped"><thead><tr><th>#</th><th>Time</th><th>By</th><th>Action</th><th>Details</th></tr></thead><tbody>';
        $before = absint($_GET['before'] ?? 0) ?: PHP_INT_MAX;
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . Schema::table('audit') . ' WHERE id < %d ORDER BY id DESC LIMIT 100', $before));
        foreach ($rows as $r) {
            $u = $r->actor_id ? get_userdata((int) $r->actor_id) : null;
            printf('<tr><td>%d</td><td>%s</td><td>%s</td><td>%s</td><td><code>%s</code></td></tr>', $r->id, esc_html(I18n::when($r->at)), esc_html($u ? $u->user_login : 'System or visitor'), esc_html(str_replace('_', ' ', $r->action)), esc_html($r->details));
        }
        echo '</tbody></table>';
        if (count($rows) === 100) {
            printf('<p><a class="button" href="%s">Older</a></p>', esc_url(self::url('matdan-audit', ['before' => end($rows)->id])));
        }
        echo '</div>';
    }

    public static function settings(): void
    {
        self::open('Settings');
        self::form('settings', [], 'class="mda-box"');
        echo '<div class="mda-cols">';
        foreach (['authority' => 'Authority (English)', 'authority_ne' => 'Authority (Nepali)', 'portal' => 'Portal name (English)', 'portal_ne' => 'Portal name (Nepali)', 'phone' => 'Phone', 'email' => 'E-mail',
            'trusted_proxy' => 'Trusted proxy IPs (comma separated)'] as $k => $label) {
            self::field($label, $k, (string) Settings::get($k));
        }
        self::field('Minimum voting age', 'min_age', (string) Settings::get('min_age'), 'number', 'min="16" max="100"');
        self::field('Face match limit (0.3 strict to 0.6 loose)', 'face_threshold', (string) Settings::get('face_threshold'), 'number', 'min="0.3" max="0.6" step="0.01"');
        echo '</div>';
        printf('<p><label><input type="checkbox" name="require_roll" value="1" %s> Only people on the voter roll may register</label></p>', checked(1, Settings::get('require_roll'), false));
        printf('<p><label><input type="checkbox" name="demo" value="1" %s> Show the “demonstration system” banner. Turn off only when the responsible authority has approved this site for official use.</label></p>', checked(1, Settings::get('demo'), false));
        echo '<button class="button button-primary">Save settings</button></form></div>';
    }
}
