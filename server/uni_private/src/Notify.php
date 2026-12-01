<?php
declare(strict_types=1);

namespace Uni;

/** Firebase Cloud Messaging HTTP v1 sender (service-account OAuth, no Composer dependency). */
final class Fcm
{
    /** @var null|callable(string,array,string):array{0:int,1:string} test hook replacing the HTTP transport */
    public static $transport = null;

    public static function enabled(): bool
    {
        $f = Env::get('FCM_SERVICE_ACCOUNT');
        return self::$transport !== null || ($f && is_file(self::path($f)));
    }

    private static function path(string $f): string
    {
        return str_starts_with($f, '/') ? $f : UNI_PRIVATE . '/' . $f;
    }

    public static function buildMessage(string $token, string $title, string $body, array $data = []): array
    {
        $d = [];
        foreach ($data as $k => $v) {
            $d[(string)$k] = is_scalar($v) ? (string)$v : Util::jsonEncode($v);
        }
        return ['message' => [
            'token' => $token,
            'notification' => ['title' => mb_substr($title, 0, 100), 'body' => mb_substr($body, 0, 250)],
            'data' => $d,
            'android' => ['priority' => 'HIGH', 'notification' => ['channel_id' => 'uni_default', 'sound' => 'default']],
        ]];
    }

    private static function http(string $url, array $headers, string $body): array
    {
        if (self::$transport) {
            return (self::$transport)($url, $headers, $body);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$code, (string)$res];
    }

    private static function accessToken(array $sa): string
    {
        if (self::$transport) {
            return 'test-token';
        }
        $cache = UNI_PRIVATE . '/storage/cache/fcm_token.json';
        if (is_file($cache) && ($c = json_decode((string)file_get_contents($cache), true)) && ($c['exp'] ?? 0) > time() + 60) {
            return $c['token'];
        }
        $now = time();
        $h = Util::b64e('{"alg":"RS256","typ":"JWT"}');
        $p = Util::b64e(json_encode(['iss' => $sa['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging', 'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600]));
        openssl_sign("$h.$p", $sig, $sa['private_key'], OPENSSL_ALGO_SHA256);
        $jwt = "$h.$p." . Util::b64e($sig);
        [$code, $res] = self::http('https://oauth2.googleapis.com/token', ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt]));
        $j = json_decode($res, true);
        if ($code !== 200 || empty($j['access_token'])) {
            throw new \RuntimeException('FCM auth failed: ' . $res);
        }
        @file_put_contents($cache, json_encode(['token' => $j['access_token'], 'exp' => $now + (int)($j['expires_in'] ?? 3000)]), LOCK_EX);
        return $j['access_token'];
    }

    /** @return string 'ok'|'invalid_token'|'error' */
    public static function send(string $token, string $title, string $body, array $data = []): string
    {
        $sa = ['project_id' => 'test'];
        if (!self::$transport) {
            $f = Env::get('FCM_SERVICE_ACCOUNT');
            if (!$f || !is_file(self::path($f))) {
                return 'error';
            }
            $sa = json_decode((string)file_get_contents(self::path($f)), true) ?: [];
        }
        try {
            $at = self::accessToken($sa);
            [$code, $res] = self::http(
                'https://fcm.googleapis.com/v1/projects/' . ($sa['project_id'] ?? '') . '/messages:send',
                ['Authorization: Bearer ' . $at, 'Content-Type: application/json'],
                json_encode(self::buildMessage($token, $title, $body, $data))
            );
        } catch (\Throwable $e) {
            Log::error('FCM: ' . $e->getMessage());
            return 'error';
        }
        if ($code === 200) {
            return 'ok';
        }
        if ($code === 404 || str_contains($res, 'UNREGISTERED') || str_contains($res, 'INVALID_ARGUMENT')) {
            return 'invalid_token';
        }
        Log::error("FCM send failed $code: $res");
        return 'error';
    }
}

final class Notifier
{
    /**
     * Create in-app notifications and queue them for push.
     * If $perm is given, only users who currently hold that permission receive it
     * (so users never get notifications about modules that were switched off for them).
     */
    public static function toUsers(array $userIds, string $title, string $body, string $type, array $data = [], ?string $perm = null): int
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        $n = 0;
        foreach ($userIds as $uid) {
            $u = Auth::load($uid);
            if (!$u || ($u->row['status'] ?? '') !== 'active') {
                continue;
            }
            if ($perm !== null && !Perm::can($u, $perm)) {
                continue;
            }
            Db::insert('notifications', [
                'user_id' => $uid, 'title' => mb_substr($title, 0, 190), 'body' => mb_substr($body, 0, 500), 'type' => $type,
                'data' => $data ? Util::jsonEncode($data) : null, 'is_read' => 0, 'created_at' => Util::now(),
            ]);
            $n++;
        }
        return $n;
    }

    /** @return int[] user ids */
    public static function usersByRole(string ...$roles): array
    {
        $in = Db::in($roles);
        return array_map('intval', array_column(Db::all("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE r.code IN $in AND u.status='active'", $roles), 'id'));
    }

    /** Student user ids enrolled in a class (optionally one section). */
    public static function studentsOfClass(int $classId, ?int $sectionId = null): array
    {
        $sql = "SELECT s.user_id FROM enrollments e JOIN students s ON s.id=e.student_id WHERE e.class_id=? AND e.status='enrolled'";
        $p = [$classId];
        if ($sectionId) {
            $sql .= ' AND e.section_id=?';
            $p[] = $sectionId;
        }
        return array_map('intval', array_column(Db::all($sql, $p), 'user_id'));
    }

    public static function studentsOfCourse(int $courseId): array
    {
        $c = Db::one('SELECT class_id, section_id FROM courses WHERE id=?', [$courseId]);
        return $c ? self::studentsOfClass((int)$c['class_id'], $c['section_id'] ? (int)$c['section_id'] : null) : [];
    }

    /** Send queued notifications to devices that have an FCM token. */
    public static function flushPush(int $limit = 200): int
    {
        if (!Fcm::enabled()) {
            return 0;
        }
        $rows = Db::all('SELECT id, user_id, title, body, type, data FROM notifications WHERE pushed_at IS NULL ORDER BY id LIMIT ' . (int)$limit);
        $sent = 0;
        foreach ($rows as $n) {
            foreach (Db::all("SELECT id, fcm_token FROM devices WHERE user_id=? AND status='active' AND fcm_token IS NOT NULL AND fcm_token<>''", [$n['user_id']]) as $d) {
                $data = ['type' => $n['type'], 'notification_id' => $n['id']] + (json_decode((string)$n['data'], true) ?: []);
                $res = Fcm::send($d['fcm_token'], $n['title'], $n['body'], $data);
                if ($res === 'invalid_token') {
                    Db::update('devices', ['fcm_token' => null], 'id=?', [$d['id']]);
                } elseif ($res === 'ok') {
                    $sent++;
                }
            }
            Db::update('notifications', ['pushed_at' => Util::now()], 'id=?', [$n['id']]);
        }
        return $sent;
    }
}
