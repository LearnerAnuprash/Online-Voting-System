<?php
namespace Matdan;

defined('ABSPATH') || exit;

/** Identity images: re-encoded, encrypted, and kept outside the web root. */
final class Documents
{
    public const TYPES = ['nid' => 'National ID card', 'citizenship' => 'Citizenship certificate', 'passport' => 'Passport'];

    private static function dir(): string
    {
        $dir = rtrim((string) (getenv('MATDAN_PRIVATE_DIR') ?: dirname(ABSPATH) . '/matdan-private'), '/');
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            throw new \RuntimeException('Private document directory is not available.');
        }
        return $dir;
    }

    /** Re-encoding drops metadata and anything hidden in the file. */
    public static function cleanImage(string $bytes, int $maxSide = 1800): string
    {
        $info = @getimagesizefromstring($bytes);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw new Problem(mt('Upload a clear JPG, PNG or WebP photo.'), 422, 'image');
        }
        if ($info[0] * $info[1] > 40_000_000) {
            throw new Problem(mt('The image dimensions are too large.'), 422, 'image');
        }
        // 40 MP needs roughly 200 MB once decoded.
        wp_raise_memory_limit('image');
        $img = @imagecreatefromstring($bytes);
        if (!$img) {
            throw new Problem(mt('Upload a clear JPG, PNG or WebP photo.'), 422, 'image');
        }
        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($bytes));
            $turn = [3 => 180, 6 => -90, 8 => 90][$exif['Orientation'] ?? 1] ?? 0;
            $img = $turn ? imagerotate($img, $turn, 0) : $img;
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $scale = min(1, $maxSide / max($w, $h));
        $out = imagecreatetruecolor(max(1, (int) ($w * $scale)), max(1, (int) ($h * $scale)));
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        imagecopyresampled($out, $img, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);
        ob_start();
        imagejpeg($out, null, 88);
        return (string) ob_get_clean();
    }

    public static function fromUpload(?array $file): string
    {
        if (!$file || ($file['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            throw new Problem(mt('Please choose a photo smaller than 6 MB.'), 422, 'image');
        }
        $bytes = (string) file_get_contents($file['tmp_name']);
        $info = @getimagesizefromstring($bytes);
        if ($info && min($info[0], $info[1]) < 300) {
            throw new Problem(mt('The photo is too small to read. Use at least 300 pixels on each side.'), 422, 'image');
        }
        return self::cleanImage($bytes);
    }

    /** @param 'flow_id'|'voter_id' $owner */
    public static function store(string $owner, int $id, string $kind, string $jpeg): void
    {
        global $wpdb;
        self::deleteWhere($owner, $id, $kind);
        $name = bin2hex(random_bytes(16)) . '.bin';
        if (file_put_contents(self::dir() . '/' . $name, Crypto::encrypt($jpeg, 'documents'), LOCK_EX) === false) {
            throw new \RuntimeException('Document could not be written.');
        }
        $wpdb->insert(Schema::table('documents'), [$owner => $id, 'kind' => $kind, 'file' => $name, 'created_at' => gmdate('Y-m-d H:i:s')]);
    }

    public static function moveToVoter(int $flowId, int $voterId): void
    {
        global $wpdb;
        $t = Schema::table('documents');
        if ($wpdb->get_var($wpdb->prepare("SELECT 1 FROM $t WHERE flow_id = %d LIMIT 1", $flowId))) {
            self::deleteWhere('voter_id', $voterId);
            $wpdb->update($t, ['voter_id' => $voterId, 'flow_id' => null], ['flow_id' => $flowId]);
        }
    }

    /** @return object[] */
    public static function forVoter(int $voterId): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . Schema::table('documents') . ' WHERE voter_id = %d ORDER BY id', $voterId));
    }

    public static function find(int $id): ?object
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Schema::table('documents') . ' WHERE id = %d', $id));
    }

    public static function read(object $doc): string
    {
        return Crypto::decrypt((string) file_get_contents(self::dir() . '/' . basename($doc->file)), 'documents');
    }

    /** @param 'flow_id'|'voter_id' $owner */
    public static function deleteWhere(string $owner, int $id, ?string $kind = null): void
    {
        global $wpdb;
        $t = Schema::table('documents');
        foreach ($wpdb->get_results($wpdb->prepare("SELECT id, kind, file FROM $t WHERE $owner = %d", $id)) as $d) {
            if ($kind === null || $d->kind === $kind) {
                @unlink(self::dir() . '/' . basename($d->file));
                $wpdb->delete($t, ['id' => $d->id]);
            }
        }
    }
}
