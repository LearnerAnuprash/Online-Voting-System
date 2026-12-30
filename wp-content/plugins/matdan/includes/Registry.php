<?php
namespace Matdan;

defined('ABSPATH') || exit;

/** Default source: the voter roll imported from CSV. */
final class Registry implements RegistrySource
{
    public static function source(): RegistrySource
    {
        $source = apply_filters('matdan_registry', null);
        return $source instanceof RegistrySource ? $source : new self();
    }

    /** Accepts 10 or 11 digits with optional separators, in Latin or Devanagari numerals. */
    public static function normaliseNid(string $nid): string
    {
        $digits = preg_replace('/[\s\-]/', '', I18n::digits($nid));
        if (!preg_match('/^\d{10,11}$/', $digits)) {
            throw new Problem(mt('Enter the 10 or 11-digit National ID number.'), 422, 'nid');
        }
        return $digits;
    }

    public static function nidHash(string $nid): string
    {
        return Crypto::mac($nid, 'nid');
    }

    public function lookup(string $nid, string $dob): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Schema::table('roll') . ' WHERE nid_hash = %s', self::nidHash($nid)));
        if (!$row || !hash_equals($row->dob_hash, Crypto::mac($nid . '|' . $dob, 'dob'))) {
            return null;
        }
        return ['name' => $row->full_name, 'constituency' => $row->constituency];
    }

    /** @return array{added:int,errors:string[]} */
    public static function importCsv(string $path): array
    {
        global $wpdb;
        $t = Schema::table('roll');
        $fh = fopen($path, 'r');
        $head = array_map(static fn ($h) => strtolower(trim((string) $h, " \t\n\r\0\x0B\u{FEFF}")), fgetcsv($fh, null, ',', '"', '') ?: []);
        if (array_diff(['nid', 'dob', 'full_name', 'constituency'], $head)) {
            throw new Problem('The CSV needs the columns nid, dob, full_name and constituency.');
        }
        $added = 0;
        $errors = [];
        $line = 1;
        while (($cells = fgetcsv($fh, null, ',', '"', '')) !== false) {
            $line++;
            if ($cells === [null]) {
                continue;
            }
            if (count($cells) !== count($head)) {
                $errors[] = "Line $line: wrong number of columns";
                continue;
            }
            $r = array_combine($head, array_map('trim', $cells));
            try {
                $nid = self::normaliseNid($r['nid']);
                $dob = Voters::validDob($r['dob']);
            } catch (Problem $e) {
                $errors[] = "Line $line: " . $e->getMessage();
                continue;
            }
            $ok = $wpdb->query($wpdb->prepare(
                "INSERT INTO $t (nid_hash, dob_hash, full_name, constituency) VALUES (%s, %s, %s, %s)
                 ON DUPLICATE KEY UPDATE dob_hash = VALUES(dob_hash), full_name = VALUES(full_name), constituency = VALUES(constituency)",
                self::nidHash($nid), Crypto::mac($nid . '|' . $dob, 'dob'),
                sanitize_text_field($r['full_name']), sanitize_text_field($r['constituency'])
            ));
            if ($ok === false) {
                $errors[] = "Line $line: could not be saved";
            } else {
                $added++;
            }
        }
        fclose($fh);
        Audit::log('roll_imported', ['rows' => $added, 'errors' => count($errors)]);
        return ['added' => $added, 'errors' => $errors];
    }

    public static function count(): int
    {
        global $wpdb;
        return (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Schema::table('roll'));
    }
}
