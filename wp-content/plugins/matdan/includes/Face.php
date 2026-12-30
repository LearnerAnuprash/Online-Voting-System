<?php
namespace Matdan;

defined('ABSPATH') || exit;

/**
 * Face policy. The face service measures; this class decides. The browser never
 * sees or supplies a face descriptor, a score, or the upcoming liveness steps.
 */
final class Face
{
    private const CHALLENGE_TTL = 180;
    private const MAX_FRAMES = 90;

    public static function analyse(string $image): array
    {
        $url = getenv('MATDAN_FACE_URL') ?: '';
        $res = wp_remote_post(rtrim($url, '/') . '/analyze', [
            'timeout' => 20,
            'headers' => ['X-Face-Token' => (string) getenv('MATDAN_FACE_TOKEN'), 'Content-Type' => 'application/octet-stream'],
            'body' => $image,
        ]);
        $body = is_wp_error($res) ? null : json_decode(wp_remote_retrieve_body($res), true);
        if (!is_array($body) || wp_remote_retrieve_response_code($res) !== 200) {
            // Fail closed: no face service, no verification.
            throw new Problem(mt('Face verification is temporarily unavailable. Please try again shortly.'), 503, 'face_down');
        }
        return $body;
    }

    public static function distance(array $a, array $b): float
    {
        if (count($a) !== 128 || count($b) !== 128) {
            return 9.0;
        }
        $sum = 0.0;
        foreach ($a as $i => $v) {
            $sum += ($v - $b[$i]) ** 2;
        }
        return sqrt($sum);
    }

    /** Begin a random sequence: look straight, then turns and moving closer. */
    public static function begin(Flow $flow): array
    {
        $steps = ['center'];
        while (count($steps) < 4) {
            $next = ['left', 'right', 'closer'][random_int(0, 2)];
            if ($next !== end($steps)) {
                $steps[] = $next;
            }
        }
        $flow->set(['face' => ['steps' => $steps, 'at' => 0, 'frames' => 0, 'expires' => time() + self::CHALLENGE_TTL, 'ref' => null, 'size' => 1, 'done' => false]]);
        return ['step' => $steps[0], 'index' => 0, 'total' => count($steps)];
    }

    /**
     * Check one camera frame against the current step.
     * @return array{step?:string,index?:int,total?:int,hint?:string,done?:bool}
     */
    public static function frame(Flow $flow, string $bytes): array
    {
        $f = $flow->data['face'] ?? null;
        if (!$f || $f['done'] || $f['expires'] < time() || $f['frames'] >= self::MAX_FRAMES) {
            throw new Problem(mt('The face check timed out. Please start it again.'), 400, 'face_restart');
        }
        $f['frames']++;
        $flow->set(['face' => $f]);

        $jpeg = Documents::cleanImage($bytes, 800);
        $m = self::analyse($jpeg);
        $step = $f['steps'][$f['at']];
        $state = ['step' => $step, 'index' => $f['at'], 'total' => count($f['steps'])];

        if (!$m['faces']) {
            return $state + ['hint' => mt('No face found. Move into the frame and add light.')];
        }
        if ($m['faces'] > 1) {
            return $state + ['hint' => mt('Only one person may be in the frame.')];
        }
        if ($m['size'] < 0.16) {
            return $state + ['hint' => mt('Move closer to the camera.')];
        }
        // Leaves room for a later "move closer" step.
        if ($step === 'center' && $m['size'] > 0.55) {
            return $state + ['hint' => mt('Move back a little.')];
        }
        $posed = match ($step) {
            'center' => $m['yaw'] > 0.40 && $m['yaw'] < 0.60 && $m['score'] > 0.7,
            'left' => $m['yaw'] > 0.66,
            'right' => $m['yaw'] < 0.34,
            'closer' => $m['size'] >= $f['size'] * 1.3 && $m['yaw'] > 0.35 && $m['yaw'] < 0.65,
        };
        if (!$posed) {
            return $state;
        }
        if ($step === 'center' && $f['ref'] === null) {
            $f['ref'] = $m['descriptor'];
            $f['size'] = $m['size'];
            if (in_array($flow->type, ['register', 'resubmit'], true)) {
                Documents::store('flow_id', $flow->id, 'selfie', $jpeg); // for the reviewing officer
            }
        } elseif (self::distance($f['ref'], $m['descriptor']) > 0.6) {
            // A different person took over mid-check.
            $f['done'] = false;
            $f['expires'] = 0;
            $flow->set(['face' => $f]);
            throw new Problem(mt('The face changed during the check. Please start it again.'), 400, 'face_restart');
        }
        $f['at']++;
        $f['done'] = $f['at'] >= count($f['steps']);
        $flow->set(['face' => $f]);
        return $f['done']
            ? ['done' => true]
            : ['step' => $f['steps'][$f['at']], 'index' => $f['at'], 'total' => count($f['steps'])];
    }

    /** Descriptor from a completed liveness check, or null. */
    public static function result(Flow $flow): ?array
    {
        $f = $flow->data['face'] ?? null;
        return $f && $f['done'] && $f['expires'] > time() - 1200 ? $f['ref'] : null;
    }

    public static function matches(array $live, array $enrolled): bool
    {
        return self::distance($live, $enrolled) <= (float) Settings::get('face_threshold');
    }
}
