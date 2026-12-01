<?php
declare(strict_types=1);

namespace Uni;

final class Jwt
{
    private static function key(): string
    {
        return hash_hmac('sha256', 'uni-jwt-v1', Util::appKey(), true);
    }

    public static function encode(array $claims): string
    {
        $h = Util::b64e('{"alg":"HS256","typ":"JWT"}');
        $p = Util::b64e(json_encode($claims));
        return $h . '.' . $p . '.' . Util::b64e(hash_hmac('sha256', "$h.$p", self::key(), true));
    }

    public static function decode(string $jwt): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new ApiException(401, 'Invalid token', 'token_invalid');
        }
        [$h, $p, $s] = $parts;
        $hdr = json_decode(Util::b64d($h), true);
        if (!is_array($hdr) || ($hdr['alg'] ?? '') !== 'HS256') {
            throw new ApiException(401, 'Invalid token', 'token_invalid');
        }
        if (!hash_equals(Util::b64e(hash_hmac('sha256', "$h.$p", self::key(), true)), $s)) {
            throw new ApiException(401, 'Invalid token', 'token_invalid');
        }
        $c = json_decode(Util::b64d($p), true);
        if (!is_array($c) || ($c['iss'] ?? '') !== 'uni-api') {
            throw new ApiException(401, 'Invalid token', 'token_invalid');
        }
        if (($c['exp'] ?? 0) < time()) {
            throw new ApiException(401, 'Token expired', 'token_expired');
        }
        return $c;
    }
}

final class Passwords
{
    public static function hash(string $pw): string
    {
        if (defined('PASSWORD_ARGON2ID')) {
            return password_hash($pw, PASSWORD_ARGON2ID, ['memory_cost' => 19456, 'time_cost' => 2, 'threads' => 1]);
        }
        return password_hash($pw, PASSWORD_BCRYPT, ['cost' => 12]); // fallback when PHP lacks Argon2
    }

    public static function verify(string $pw, string $hash): bool
    {
        return password_verify($pw, $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        return defined('PASSWORD_ARGON2ID') && !str_starts_with($hash, '$argon2id$');
    }

    public static function assertStrong(string $pw): void
    {
        if (strlen($pw) < 8 || !preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw)) {
            throw new ApiException(422, 'Password must be at least 8 characters and contain letters and digits.', 'weak_password');
        }
    }
}

final class RateLimit
{
    public static function hit(string $key, int $max, int $windowSeconds): void
    {
        $key = substr($key, 0, 190);
        $now = time();
        Db::tx(function () use ($key, $max, $windowSeconds, $now) {
            $row = Db::one('SELECT window_start, hits FROM rate_limits WHERE rkey=?' . Db::forUpdate(), [$key]);
            if (!$row || $now - (int)$row['window_start'] >= $windowSeconds) {
                Db::upsert('rate_limits', ['rkey' => $key, 'window_start' => $now, 'hits' => 1], ['rkey']);
                return;
            }
            $hits = (int)$row['hits'] + 1;
            Db::update('rate_limits', ['hits' => $hits], 'rkey=?', [$key]);
            if ($hits > $max) {
                $retry = max(1, $windowSeconds - ($now - (int)$row['window_start']));
                throw new ApiException(429, 'Too many requests. Try again in ' . $retry . ' seconds.', 'rate_limited', ['retry_after' => $retry]);
            }
        });
    }

    public static function purge(): void
    {
        Db::delete('rate_limits', 'window_start < ?', [time() - 86400]);
    }
}

final class AuthUser
{
    public function __construct(
        public int $id,
        public string $role,
        public string $username,
        public string $fullName,
        public ?int $profileId,
        public int $permVersion,
        public int $sessionId = 0,
        public ?int $deviceId = null,
        public array $row = []
    ) {
    }

    public function isSuper(): bool
    {
        return $this->role === 'super_admin';
    }

    public function is(string ...$roles): bool
    {
        return in_array($this->role, $roles, true);
    }

    public function can(string $perm): bool
    {
        return Perm::can($this, $perm);
    }

    public function need(string $perm): void
    {
        Perm::need($this, $perm);
    }

    private array $ids = [];

    private function profileId2(string $table): ?int
    {
        if (!array_key_exists($table, $this->ids)) {
            $v = Db::val("SELECT id FROM $table WHERE user_id=?", [$this->id]);
            $this->ids[$table] = $v === null ? null : (int)$v;
        }
        return $this->ids[$table];
    }

    public function studentId(): ?int { return $this->profileId2('students'); }
    public function teacherId(): ?int { return $this->profileId2('teachers'); }
    public function coordinatorId(): ?int { return $this->profileId2('coordinators'); }

    public function requireStudent(): int
    {
        $id = $this->role === 'student' ? $this->studentId() : null;
        if (!$id) {
            throw new ApiException(403, 'This action is for students only.', 'role_forbidden');
        }
        return $id;
    }

    public function requireTeacher(): int
    {
        $id = $this->role === 'teacher' ? $this->teacherId() : null;
        if (!$id) {
            throw new ApiException(403, 'This action is for teachers only.', 'role_forbidden');
        }
        return $id;
    }

    public function requireSuper(): void
    {
        if (!$this->isSuper()) {
            throw new ApiException(403, 'Super Admin only.', 'role_forbidden');
        }
    }

    public function requireSuperRet(): self
    {
        $this->requireSuper();
        return $this;
    }
}

final class Auth
{
    public static ?AuthUser $current = null;

    public static function accessTtl(): int
    {
        return max(60, Settings::int('access_token_ttl'));
    }

    public static function login(string $username, string $password, array $device, string $ip, string $ua): array
    {
        $username = trim($username);
        if ($username === '' || $password === '') {
            throw new ApiException(422, 'Username and password are required.', 'validation_failed');
        }
        RateLimit::hit('login:ip:' . $ip, 40, 600);
        RateLimit::hit('login:user:' . strtolower($username), 10, 900);

        $u = Db::one('SELECT u.*, r.code AS role_code FROM users u JOIN roles r ON r.id=u.role_id WHERE u.username=? OR u.email=?', [$username, $username]);
        if (!$u) {
            Passwords::hash($password); // spend similar CPU time so unknown usernames are not distinguishable by timing
            Audit::log(null, 'login_failed', 'user', null, ['username' => $username]);
            throw new ApiException(401, 'Invalid username or password.', 'invalid_credentials');
        }
        if ($u['locked_until'] && $u['locked_until'] > Util::now()) {
            throw new ApiException(423, 'Account temporarily locked. Try again later.', 'account_locked');
        }
        if (!Passwords::verify($password, $u['password_hash'])) {
            $f = (int)$u['failed_logins'] + 1;
            $upd = ['failed_logins' => $f];
            if ($f >= 5) {
                $upd['locked_until'] = date('Y-m-d H:i:s', time() + 900);
                $upd['failed_logins'] = 0;
            }
            Db::update('users', $upd, 'id=?', [$u['id']]);
            Audit::log((int)$u['id'], 'login_failed', 'user', $u['id']);
            throw new ApiException(401, 'Invalid username or password.', 'invalid_credentials');
        }
        if ($u['status'] !== 'active') {
            throw new ApiException(403, 'This account is not active. Contact the administrator.', 'account_inactive');
        }
        if (Settings::get('maintenance_mode') === '1' && $u['role_code'] !== 'super_admin') {
            throw new ApiException(503, 'System is under maintenance. Please try later.', 'maintenance');
        }
        $upd = ['failed_logins' => 0, 'locked_until' => null, 'last_login_at' => Util::now()];
        if (Passwords::needsRehash($u['password_hash'])) {
            $upd['password_hash'] = Passwords::hash($password);
        }
        Db::update('users', $upd, 'id=?', [$u['id']]);

        $deviceId = self::registerDevice((int)$u['id'], $device, $ip);
        [$sid, $refresh] = self::newSession((int)$u['id'], $deviceId, $ip, $ua, Util::token(16));
        Audit::log((int)$u['id'], 'login', 'user', $u['id'], ['device' => $device['id'] ?? null]);
        return self::tokenResponse($u, $sid, $refresh);
    }

    private static function registerDevice(int $userId, array $device, string $ip): ?int
    {
        $uid = substr(trim((string)($device['id'] ?? '')), 0, 100);
        if ($uid === '') {
            return null;
        }
        $row = Db::one('SELECT id, status FROM devices WHERE user_id=? AND device_uid=?', [$userId, $uid]);
        $data = [
            'name' => substr((string)($device['name'] ?? ''), 0, 150) ?: null,
            'platform' => substr((string)($device['platform'] ?? ''), 0, 30) ?: null,
            'app_version' => substr((string)($device['app_version'] ?? ''), 0, 30) ?: null,
            'last_ip' => $ip, 'last_seen_at' => Util::now(),
        ];
        if ($row) {
            if ($row['status'] === 'blocked') {
                throw new ApiException(403, 'This device has been blocked by the administrator.', 'device_blocked');
            }
            Db::update('devices', $data, 'id=?', [$row['id']]);
            return (int)$row['id'];
        }
        return Db::insert('devices', ['user_id' => $userId, 'device_uid' => $uid] + $data + ['status' => 'active']);
    }

    /** @return array{0:int,1:string} session id and plain refresh token */
    private static function newSession(int $userId, ?int $deviceId, string $ip, string $ua, string $family): array
    {
        $refresh = Util::b64e(random_bytes(40));
        $ttl = max(1, Settings::int('refresh_token_ttl_days')) * 86400;
        $sid = Db::insert('user_sessions', [
            'user_id' => $userId, 'device_id' => $deviceId, 'token_hash' => hash('sha256', $refresh),
            'family_id' => $family, 'expires_at' => date('Y-m-d H:i:s', time() + $ttl),
            'created_at' => Util::now(), 'last_used_at' => Util::now(), 'ip' => $ip, 'user_agent' => $ua ?: null,
        ]);
        return [$sid, $refresh];
    }

    public static function refresh(string $refreshToken, string $ip, string $ua): array
    {
        RateLimit::hit('refresh:ip:' . $ip, 60, 600);
        $hash = hash('sha256', $refreshToken);
        $out = Db::tx(function () use ($hash, $ip, $ua) {
            $s = Db::one('SELECT * FROM user_sessions WHERE token_hash=?' . Db::forUpdate(), [$hash]);
            if (!$s) {
                return 'invalid';
            }
            if ($s['revoked_at'] !== null) {
                // A rotated token was presented again: assume theft and kill the whole family (committed, then rejected below).
                if ($s['replaced_by'] !== null) {
                    Db::update('user_sessions', ['revoked_at' => Util::now()], 'family_id=? AND revoked_at IS NULL', [$s['family_id']]);
                    Audit::log((int)$s['user_id'], 'refresh_reuse_detected', 'user_session', $s['id']);
                }
                return 'invalid';
            }
            if ($s['expires_at'] < Util::now()) {
                return 'expired';
            }
            $u = Db::one('SELECT u.*, r.code AS role_code FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?', [$s['user_id']]);
            if (!$u || $u['status'] !== 'active') {
                return 'inactive';
            }
            if ($s['device_id']) {
                $d = Db::one('SELECT status FROM devices WHERE id=?', [$s['device_id']]);
                if ($d && $d['status'] === 'blocked') {
                    return 'blocked';
                }
                Db::update('devices', ['last_seen_at' => Util::now(), 'last_ip' => $ip], 'id=?', [$s['device_id']]);
            }
            [$sid, $new] = self::newSession((int)$u['id'], $s['device_id'] ? (int)$s['device_id'] : null, $ip, $ua, $s['family_id']);
            Db::update('user_sessions', ['revoked_at' => Util::now(), 'replaced_by' => $sid], 'id=?', [$s['id']]);
            return self::tokenResponse($u, $sid, $new);
        });
        if (is_string($out)) {
            throw match ($out) {
                'expired' => new ApiException(401, 'Session expired. Please log in again.', 'refresh_expired'),
                'inactive' => new ApiException(403, 'Account is not active.', 'account_inactive'),
                'blocked' => new ApiException(403, 'This device has been blocked.', 'device_blocked'),
                default => new ApiException(401, 'Session ended. Please log in again.', 'refresh_invalid'),
            };
        }
        return $out;
    }

    /** Build an AuthUser (without a session) for server-side permission checks, e.g. notification targeting. */
    public static function load(int $userId): ?AuthUser
    {
        $row = Db::one('SELECT u.*, r.code AS role_code FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?', [$userId]);
        if (!$row) {
            return null;
        }
        return new AuthUser((int)$row['id'], $row['role_code'], $row['username'], $row['full_name'], $row['profile_id'] ? (int)$row['profile_id'] : null, (int)$row['perm_version'], 0, null, $row);
    }

    public static function logout(AuthUser $u): void
    {
        Db::update('user_sessions', ['revoked_at' => Util::now()], 'id=? AND revoked_at IS NULL', [$u->sessionId]);
        Audit::log($u->id, 'logout', 'user', $u->id);
    }

    public static function revokeUser(int $userId): void
    {
        Db::update('user_sessions', ['revoked_at' => Util::now()], 'user_id=? AND revoked_at IS NULL', [$userId]);
    }

    private static function tokenResponse(array $u, int $sid, string $refresh): array
    {
        $now = time();
        $ttl = self::accessTtl();
        $jwt = Jwt::encode(['iss' => 'uni-api', 'sub' => (int)$u['id'], 'sid' => $sid, 'role' => $u['role_code'], 'pv' => (int)$u['perm_version'], 'iat' => $now, 'exp' => $now + $ttl]);
        return [
            'access_token' => $jwt, 'token_type' => 'Bearer', 'expires_in' => $ttl, 'refresh_token' => $refresh,
            'user' => self::publicUser($u),
        ];
    }

    public static function publicUser(array $u): array
    {
        $role = $u['role_code'] ?? $u['role'] ?? '';
        $out = [
            'id' => (int)$u['id'], 'username' => $u['username'], 'full_name' => $u['full_name'], 'email' => $u['email'] ?? null,
            'phone' => $u['phone'] ?? null, 'role' => $role, 'must_change_password' => (int)($u['must_change_password'] ?? 0),
        ];
        $tbl = ['student' => 'students', 'teacher' => 'teachers', 'coordinator' => 'coordinators'][$role] ?? null;
        if ($tbl) {
            $out[$role . '_id'] = ($v = Db::val("SELECT id FROM $tbl WHERE user_id=?", [$u['id']])) === null ? null : (int)$v;
        }
        return $out;
    }

    /** Authenticate a request or throw 401. Checks signature, expiry, live session, account and device status. */
    public static function require(Request $req): AuthUser
    {
        $tok = $req->bearer();
        if (!$tok) {
            throw new ApiException(401, 'Authentication required', 'auth_required');
        }
        $c = Jwt::decode($tok);
        $row = Db::one(
            'SELECT u.*, r.code AS role_code, s.device_id AS s_device FROM user_sessions s
             JOIN users u ON u.id=s.user_id JOIN roles r ON r.id=u.role_id
             WHERE s.id=? AND s.user_id=? AND s.revoked_at IS NULL AND s.expires_at > ?',
            [(int)($c['sid'] ?? 0), (int)($c['sub'] ?? 0), Util::now()]
        );
        if (!$row) {
            throw new ApiException(401, 'Session is no longer valid', 'session_revoked');
        }
        if ($row['status'] !== 'active') {
            throw new ApiException(403, 'Account is not active', 'account_inactive');
        }
        if ($row['s_device']) {
            $d = Db::val('SELECT status FROM devices WHERE id=?', [$row['s_device']]);
            if ($d === 'blocked') {
                throw new ApiException(403, 'Device blocked', 'device_blocked');
            }
        }
        if (Settings::get('maintenance_mode') === '1' && $row['role_code'] !== 'super_admin') {
            throw new ApiException(503, 'System is under maintenance.', 'maintenance');
        }
        $u = new AuthUser((int)$row['id'], $row['role_code'], $row['username'], $row['full_name'], $row['profile_id'] ? (int)$row['profile_id'] : null, (int)$row['perm_version'], (int)$c['sid'], $row['s_device'] ? (int)$row['s_device'] : null, $row);
        self::$current = $u;
        return $u;
    }
}

/**
 * Dynamic permissions. Everything lives in MySQL; nothing is hardcoded per user.
 * Resolution (most specific wins): user override > permission profile > role default.
 * A permission is effective only if its module is enabled. Super Admin always has everything.
 */
final class Perm
{
    public const ACTIONS = ['view', 'create', 'edit', 'delete', 'approve', 'publish', 'export', 'manage'];

    public const MODULES = [
        'dashboard' => 'Dashboard',
        'students' => 'Student Management',
        'teachers' => 'Teacher Management',
        'coordinators' => 'Coordinator Management',
        'departments' => 'Departments',
        'programs' => 'Academic Programs',
        'sessions' => 'Sessions & Semesters',
        'classes' => 'Classes & Sections',
        'subjects' => 'Subjects & Courses',
        'teacher_assignments' => 'Teacher Assignments',
        'classrooms' => 'Classrooms',
        'timetable' => 'Timetable Management',
        'student_attendance' => 'Student Attendance',
        'teacher_attendance' => 'Teacher Attendance',
        'qr_stations' => 'QR Stations',
        'exams' => 'Examination Management',
        'results' => 'Results Management',
        'fees' => 'Fee Management',
        'assignments' => 'Assignments & Study Material',
        'leaves' => 'Leave Applications',
        'announcements' => 'Announcements',
        'notifications' => 'Notifications',
        'reports' => 'Reports',
        'devices' => 'Devices & Sessions',
        'backup' => 'Database Backup',
        'settings' => 'System Settings',
        'audit' => 'Audit Logs',
        'app_versions' => 'APK Version Management',
    ];

    public static bool $useCache = true;

    public static function bump(?int $userId = null): void
    {
        if ($userId === null) {
            Settings::set('perm_version', (string)((int)Settings::get('perm_version') + 1));
        } else {
            Db::exec('UPDATE users SET perm_version = perm_version + 1 WHERE id=?', [$userId]);
        }
    }

    public static function version(AuthUser|int $user): string
    {
        $uid = $user instanceof AuthUser ? $user->id : $user;
        $uv = (int)Db::val('SELECT perm_version FROM users WHERE id=?', [$uid]);
        return Settings::get('perm_version') . '.' . $uv;
    }

    /** @return array{version:string,modules:array<string,bool>,permissions:array<string,bool>} */
    public static function effective(AuthUser $user): array
    {
        $ver = self::version($user);
        $cacheFile = null;
        if (self::$useCache && defined('UNI_PRIVATE')) {
            $dir = UNI_PRIVATE . '/storage/cache';
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $cacheFile = $dir . '/perm_' . $user->id . '_' . $user->profileId . '_' . $ver . '.json';
            if (is_file($cacheFile) && ($j = json_decode((string)file_get_contents($cacheFile), true))) {
                return $j;
            }
        }
        $mods = Db::all('SELECT id, code FROM modules');
        $perms = Db::all('SELECT id, module_id, code FROM permissions');
        $modCode = array_column($mods, 'code', 'id');
        $outM = [];
        $outP = [];
        if ($user->isSuper()) {
            foreach ($mods as $m) { $outM[$m['code']] = true; }
            foreach ($perms as $p) { $outP[$p['code']] = true; }
        } else {
            $roleId = (int)Db::val('SELECT role_id FROM users WHERE id=?', [$user->id]);
            $load = static function (string $tbl, string $col, int $id, string $valCol, string $keyCol): array {
                return array_column(Db::all("SELECT $keyCol AS k, $valCol AS v FROM $tbl WHERE $col=?", [$id]), 'v', 'k');
            };
            $rm = $load('role_modules', 'role_id', $roleId, 'enabled', 'module_id');
            $rp = $load('role_permissions', 'role_id', $roleId, 'allowed', 'permission_id');
            $pm = $user->profileId ? $load('profile_modules', 'profile_id', $user->profileId, 'enabled', 'module_id') : [];
            $pp = $user->profileId ? $load('profile_permissions', 'profile_id', $user->profileId, 'allowed', 'permission_id') : [];
            $um = $load('user_modules', 'user_id', $user->id, 'enabled', 'module_id');
            $up = $load('user_permissions', 'user_id', $user->id, 'allowed', 'permission_id');
            $enabledById = [];
            foreach ($mods as $m) {
                $id = $m['id'];
                $v = $um[$id] ?? $pm[$id] ?? $rm[$id] ?? 0;
                $enabledById[$id] = (bool)$v;
                $outM[$m['code']] = (bool)$v;
            }
            foreach ($perms as $p) {
                $id = $p['id'];
                $v = $up[$id] ?? $pp[$id] ?? $rp[$id] ?? 0;
                $outP[$p['code']] = $enabledById[$p['module_id']] && (bool)$v;
            }
        }
        $res = ['version' => $ver, 'modules' => $outM, 'permissions' => $outP];
        if ($cacheFile) {
            @file_put_contents($cacheFile, json_encode($res), LOCK_EX);
        }
        return $res;
    }

    public static function can(AuthUser $user, string $perm): bool
    {
        if ($user->isSuper()) {
            return true;
        }
        $e = self::effective($user);
        return $e['permissions'][$perm] ?? false;
    }

    public static function moduleEnabled(AuthUser $user, string $module): bool
    {
        return $user->isSuper() || (self::effective($user)['modules'][$module] ?? false);
    }

    public static function need(AuthUser $user, string $perm): void
    {
        if ($user->isSuper()) {
            return;
        }
        $e = self::effective($user);
        $module = explode('.', $perm)[0];
        if (!($e['modules'][$module] ?? false)) {
            throw new ApiException(403, 'This module is disabled for your account.', 'module_disabled', ['module' => $module]);
        }
        if (!($e['permissions'][$perm] ?? false)) {
            throw new ApiException(403, 'You do not have permission: ' . $perm, 'permission_denied', ['permission' => $perm]);
        }
    }

    public static function needAny(AuthUser $user, array $perms): void
    {
        foreach ($perms as $p) {
            if ($user->can($p)) {
                return;
            }
        }
        throw new ApiException(403, 'You do not have permission: ' . implode(' or ', $perms), 'permission_denied', ['permission' => $perms]);
    }

    /** Raw (explicit) grants for the matrix editor: null = inherited. */
    public static function raw(string $target, int $id): array
    {
        [$mt, $pt, $col] = self::tables($target);
        $mods = [];
        foreach (Db::all("SELECT m.code, x.enabled FROM $mt x JOIN modules m ON m.id=x.module_id WHERE x.$col=?", [$id]) as $r) {
            $mods[$r['code']] = (bool)$r['enabled'];
        }
        $perms = [];
        foreach (Db::all("SELECT p.code, x.allowed FROM $pt x JOIN permissions p ON p.id=x.permission_id WHERE x.$col=?", [$id]) as $r) {
            $perms[$r['code']] = (bool)$r['allowed'];
        }
        return ['modules' => $mods, 'permissions' => $perms];
    }

    public static function catalog(): array
    {
        $out = [];
        foreach (Db::all('SELECT id, code, name FROM modules ORDER BY sort_order, id') as $m) {
            $out[] = ['code' => $m['code'], 'name' => $m['name'], 'actions' => self::ACTIONS];
        }
        return $out;
    }

    private static function tables(string $target): array
    {
        return match ($target) {
            'role' => ['role_modules', 'role_permissions', 'role_id'],
            'profile' => ['profile_modules', 'profile_permissions', 'profile_id'],
            'user' => ['user_modules', 'user_permissions', 'user_id'],
            default => throw new ApiException(422, 'target must be role, profile or user', 'validation_failed'),
        };
    }

    /** @param array<string,?bool> $modules @param array<string,?bool> $perms null = remove override (inherit) */
    public static function save(string $target, int $id, array $modules, array $perms): void
    {
        [$mt, $pt, $col] = self::tables($target);
        if ($target === 'role' && Db::val('SELECT code FROM roles WHERE id=?', [$id]) === 'super_admin') {
            throw new ApiException(422, 'Super Admin permissions cannot be changed.', 'immutable');
        }
        $modIds = array_column(Db::all('SELECT id, code FROM modules'), 'id', 'code');
        $permIds = array_column(Db::all('SELECT id, code FROM permissions'), 'id', 'code');
        Db::tx(function () use ($mt, $pt, $col, $id, $modules, $perms, $modIds, $permIds, $target) {
            foreach ($modules as $code => $val) {
                if (!isset($modIds[$code])) {
                    throw new ApiException(422, "Unknown module $code", 'validation_failed');
                }
                if ($val === null) {
                    Db::delete($mt, "$col=? AND module_id=?", [$id, $modIds[$code]]);
                } else {
                    Db::upsert($mt, [$col => $id, 'module_id' => $modIds[$code], 'enabled' => $val ? 1 : 0], [$col, 'module_id']);
                }
            }
            foreach ($perms as $code => $val) {
                if (!isset($permIds[$code])) {
                    throw new ApiException(422, "Unknown permission $code", 'validation_failed');
                }
                if ($val === null) {
                    Db::delete($pt, "$col=? AND permission_id=?", [$id, $permIds[$code]]);
                } else {
                    Db::upsert($pt, [$col => $id, 'permission_id' => $permIds[$code], 'allowed' => $val ? 1 : 0], [$col, 'permission_id']);
                }
            }
            // any change invalidates cached permissions: per-user for user target, global otherwise
            Perm::bump($target === 'user' ? $id : null);
        });
    }
}
