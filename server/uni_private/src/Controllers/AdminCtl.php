<?php
declare(strict_types=1);

namespace Uni;

/** User management, dynamic permissions, devices/sessions, settings, audit, backups, APK releases, generic resources. */
final class AdminCtl
{
    private const ROLE_MODULE = ['student' => 'students', 'teacher' => 'teachers', 'coordinator' => 'coordinators'];
    private const PROFILE_TABLE = ['student' => 'students', 'teacher' => 'teachers', 'coordinator' => 'coordinators'];

    public static function tempPassword(): string
    {
        $chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $p = '';
        for ($i = 0; $i < 10; $i++) {
            $p .= $chars[random_int(0, strlen($chars) - 1)];
        }
        return $p . random_int(10, 99);
    }

    private static function roleOf(int $userId): string
    {
        $r = Db::val('SELECT r.code FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?', [$userId]);
        if (!$r) {
            throw new ApiException(404, 'User not found', 'not_found');
        }
        return (string)$r;
    }

    private static function guardTarget(AuthUser $u, string $role, string $action): void
    {
        if ($role === 'super_admin') {
            $u->requireSuper();
            return;
        }
        Perm::need($u, (self::ROLE_MODULE[$role] ?? 'students') . '.' . $action);
    }

    private static function profileRules(string $role, bool $partial): array
    {
        return match ($role) {
            'student' => ['reg_no' => 'required|string|max:50', 'program_id' => 'required|int', 'admission_date' => 'nullable|date', 'guardian_name' => 'nullable|string|max:150', 'guardian_phone' => 'nullable|string|max:30', 'address' => 'nullable|string|max:255'],
            'teacher' => ['employee_no' => 'required|string|max:50', 'department_id' => 'required|int', 'designation' => 'nullable|string|max:100', 'qualification' => 'nullable|string|max:150', 'joining_date' => 'nullable|date'],
            'coordinator' => ['employee_no' => 'required|string|max:50', 'department_id' => 'nullable|int', 'designation' => 'nullable|string|max:100'],
            default => [],
        };
    }

    public static function userDetail(int $id): array
    {
        $u = Db::one('SELECT u.id, u.username, u.email, u.phone, u.full_name, u.status, u.profile_id, u.last_login_at, u.created_at, r.code AS role FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?', [$id]);
        if (!$u) {
            throw new ApiException(404, 'User not found', 'not_found');
        }
        $tbl = self::PROFILE_TABLE[$u['role']] ?? null;
        if ($tbl) {
            $u['profile'] = Db::one("SELECT * FROM $tbl WHERE user_id=?", [$id]);
            if ($u['role'] === 'student' && $u['profile']) {
                $u['enrollment'] = Db::one("SELECT e.id, e.class_id, e.section_id, e.semester_id, e.status, c.name AS class_name FROM enrollments e JOIN classes c ON c.id=e.class_id WHERE e.student_id=? ORDER BY e.id DESC LIMIT 1", [$u['profile']['id']]);
            }
        }
        return $u;
    }

    public static function createUser(AuthUser $actor, array $in): array
    {
        $role = (string)($in['role'] ?? '');
        if (!isset(self::PROFILE_TABLE[$role])) {
            throw new ApiException(422, 'role must be student, teacher or coordinator', 'validation_failed', ['fields' => ['role' => 'Invalid role']]);
        }
        self::guardTarget($actor, $role, 'create');
        $v = Validator::check($in, ['username' => 'required|string|min:3|max:100', 'full_name' => 'required|string|max:150', 'email' => 'nullable|email|max:190', 'phone' => 'nullable|string|max:30', 'password' => 'nullable|string|max:200', 'status' => 'nullable|string|in:active,inactive'] + self::profileRules($role, false));
        if (!preg_match('/^[A-Za-z0-9._@-]+$/', $v['username'])) {
            throw new ApiException(422, 'Username may contain letters, digits and . _ @ - only.', 'validation_failed', ['fields' => ['username' => 'Invalid characters']]);
        }
        $pw = $v['password'] ?? null;
        $temp = null;
        if ($pw === null || $pw === '') {
            $pw = $temp = self::tempPassword();
        } else {
            Passwords::assertStrong($pw);
        }
        $profile = array_intersect_key($v, self::profileRules($role, false));
        $enr = is_array($in['enrollment'] ?? null) ? $in['enrollment'] : null;
        try {
            $uid = Db::tx(function () use ($v, $role, $pw, $temp, $profile, $enr) {
                $uid = Db::insert('users', [
                    'role_id' => (int)Db::val('SELECT id FROM roles WHERE code=?', [$role]), 'username' => $v['username'], 'email' => $v['email'] ?? null, 'phone' => $v['phone'] ?? null,
                    'password_hash' => Passwords::hash($pw), 'full_name' => $v['full_name'], 'status' => $v['status'] ?? 'active', 'perm_version' => 1,
                    'must_change_password' => $temp ? 1 : 0, 'created_at' => Util::now(), 'updated_at' => Util::now(),
                ]);
                $pid = Db::insert(self::PROFILE_TABLE[$role], ['user_id' => $uid] + $profile);
                if ($role === 'student' && $enr) {
                    $e = Validator::check($enr, ['class_id' => 'required|int', 'section_id' => 'nullable|int', 'semester_id' => 'required|int']);
                    Db::insert('enrollments', $e + ['student_id' => $pid, 'status' => 'enrolled']);
                }
                return $uid;
            });
        } catch (\PDOException $e) {
            if (Db::isDuplicate($e)) {
                throw new ApiException(409, 'Username, email or registration/employee number already exists.', 'duplicate');
            }
            if (Db::isFkViolation($e)) {
                throw new ApiException(422, 'A referenced program, department or class does not exist.', 'invalid_reference');
            }
            throw $e;
        }
        Audit::log($actor->id, 'user_created', 'user', $uid, ['role' => $role]);
        return self::userDetail($uid) + ($temp ? ['temporary_password' => $temp] : []);
    }

    public static function updateUser(AuthUser $actor, int $id, array $in): array
    {
        $role = self::roleOf($id);
        self::guardTarget($actor, $role, 'edit');
        $rules = ['full_name' => 'string|max:150', 'email' => 'nullable|email|max:190', 'phone' => 'nullable|string|max:30', 'status' => 'string|in:active,inactive,suspended'] + array_map(fn($r) => str_replace('required|', '', $r), self::profileRules($role, true));
        $v = Validator::check($in, $rules, true);
        if (isset($v['status']) && $v['status'] !== 'active') {
            if ($id === $actor->id) {
                throw new ApiException(422, 'You cannot deactivate your own account.', 'validation_failed');
            }
            if ($role === 'super_admin' && (int)Db::val("SELECT COUNT(*) FROM users u JOIN roles r ON r.id=u.role_id WHERE r.code='super_admin' AND u.status='active' AND u.id<>?", [$id]) === 0) {
                throw new ApiException(409, 'At least one active Super Admin must remain.', 'last_super_admin');
            }
        }
        $userCols = array_intersect_key($v, array_flip(['full_name', 'email', 'phone', 'status']));
        $profile = array_diff_key($v, $userCols);
        try {
            Db::tx(function () use ($id, $role, $userCols, $profile) {
                if ($userCols) {
                    Db::update('users', $userCols + ['updated_at' => Util::now()], 'id=?', [$id]);
                }
                if ($profile && isset(self::PROFILE_TABLE[$role])) {
                    Db::update(self::PROFILE_TABLE[$role], $profile, 'user_id=?', [$id]);
                }
            });
        } catch (\PDOException $e) {
            if (Db::isDuplicate($e)) {
                throw new ApiException(409, 'Email or registration/employee number already exists.', 'duplicate');
            }
            throw $e;
        }
        if (isset($userCols['status']) && $userCols['status'] !== 'active') {
            Auth::revokeUser($id);
        }
        Audit::log($actor->id, 'user_updated', 'user', $id, $userCols);
        return self::userDetail($id);
    }

    public static function routes(Router $r): void
    {
        // ---- generic resources ----
        $r->get('/r-schema/{res}', function (Request $q, array $p) {
            $u = Auth::require($q);
            $s = Resources::schema($p['res']);
            Perm::need($u, $s['module'] . '.view');
            return $s;
        });
        $r->get('/r/{res}', fn(Request $q, array $p) => Resources::list(Auth::require($q), $p['res'], $q));
        $r->post('/r/{res}', fn(Request $q, array $p) => Response::json(Resources::create(Auth::require($q), $p['res'], $q->body), 201));
        $r->get('/r/{res}/{id}', fn(Request $q, array $p) => Resources::get(Auth::require($q), $p['res'], (int)$p['id']));
        $r->put('/r/{res}/{id}', fn(Request $q, array $p) => Resources::update(Auth::require($q), $p['res'], (int)$p['id'], $q->body));
        $r->delete('/r/{res}/{id}', fn(Request $q, array $p) => Resources::delete(Auth::require($q), $p['res'], (int)$p['id']));
        $r->get('/lookup/{res}', function (Request $q, array $p) {
            $q->query['per_page'] = (string)min(200, max(1, $q->int('per_page', 100)));
            $res = Resources::list(Auth::require($q), $p['res'], $q);
            return ['data' => array_map(fn($x) => ['id' => (int)$x['id'], 'label' => $x['_label']], $res['data']), 'meta' => $res['meta']];
        });

        // ---- users ----
        $r->get('/users', function (Request $q) {
            $u = Auth::require($q);
            $role = (string)$q->input('role', 'student');
            if (!isset(self::PROFILE_TABLE[$role])) {
                throw new ApiException(422, 'role must be student, teacher or coordinator', 'validation_failed');
            }
            self::guardTarget($u, $role, 'view');
            $tbl = self::PROFILE_TABLE[$role];
            $page = max(1, $q->int('page', 1));
            $per = max(1, min(100, $q->int('per_page', 25)));
            $where = 'WHERE r.code=?';
            $params = [$role];
            if (($s = trim((string)$q->input('q', ''))) !== '') {
                $where .= ' AND (u.full_name LIKE ? OR u.username LIKE ? OR p.' . ($role === 'student' ? 'reg_no' : 'employee_no') . ' LIKE ?)';
                $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $s) . '%';
                array_push($params, $like, $like, $like);
            }
            if ($st = $q->input('status')) {
                $where .= ' AND u.status=?';
                $params[] = $st;
            }
            if ($role === 'student' && ($cid = (int)$q->input('class_id', 0))) {
                $where .= " AND EXISTS (SELECT 1 FROM enrollments e WHERE e.student_id=p.id AND e.class_id=? AND e.status='enrolled')";
                $params[] = $cid;
            }
            $from = "FROM users u JOIN roles r ON r.id=u.role_id JOIN $tbl p ON p.user_id=u.id $where";
            $total = (int)Db::val("SELECT COUNT(*) $from", $params);
            $idCol = $role === 'student' ? 'p.reg_no' : 'p.employee_no';
            $rows = Db::all("SELECT u.id, u.username, u.full_name, u.email, u.phone, u.status, u.last_login_at, p.id AS profile_id, $idCol AS code $from ORDER BY u.full_name LIMIT $per OFFSET " . (($page - 1) * $per), $params);
            return ['data' => $rows, 'meta' => ['page' => $page, 'per_page' => $per, 'total' => $total]];
        });
        $r->post('/users', fn(Request $q) => Response::json(self::createUser(Auth::require($q), $q->body), 201));
        $r->get('/users/{id}', function (Request $q, array $p) {
            $u = Auth::require($q);
            self::guardTarget($u, self::roleOf((int)$p['id']), 'view');
            return self::userDetail((int)$p['id']);
        });
        $r->put('/users/{id}', fn(Request $q, array $p) => self::updateUser(Auth::require($q), (int)$p['id'], $q->body));
        $r->delete('/users/{id}', function (Request $q, array $p) {
            $u = Auth::require($q);
            $id = (int)$p['id'];
            $role = self::roleOf($id);
            self::guardTarget($u, $role, 'delete');
            if ($id === $u->id) {
                throw new ApiException(422, 'You cannot delete your own account.', 'validation_failed');
            }
            if ($role === 'super_admin') {
                throw new ApiException(409, 'Super Admin accounts cannot be deleted from the API.', 'immutable');
            }
            try {
                Db::delete('users', 'id=?', [$id]);
            } catch (\PDOException $e) {
                if (Db::isFkViolation($e)) {
                    throw new ApiException(409, 'This user has related records (attendance, fees, marks...) and cannot be deleted. Deactivate the account instead.', 'in_use');
                }
                throw $e;
            }
            Audit::log($u->id, 'user_deleted', 'user', $id);
            return ['deleted' => true];
        });
        $r->post('/users/{id}/reset-password', function (Request $q, array $p) {
            $u = Auth::require($q);
            $id = (int)$p['id'];
            self::guardTarget($u, self::roleOf($id), 'manage');
            $pw = self::tempPassword();
            Db::update('users', ['password_hash' => Passwords::hash($pw), 'must_change_password' => 1, 'failed_logins' => 0, 'locked_until' => null, 'updated_at' => Util::now()], 'id=?', [$id]);
            Auth::revokeUser($id);
            Audit::log($u->id, 'password_reset', 'user', $id);
            return ['temporary_password' => $pw];
        });
        $r->post('/users/{id}/revoke-sessions', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'devices.manage');
            Auth::revokeUser((int)$p['id']);
            Audit::log($u->id, 'sessions_revoked', 'user', $p['id']);
            return ['ok' => true];
        });

        // ---- role & permission management (Super Admin only) ----
        $r->get('/admin/roles', function (Request $q) {
            Auth::require($q)->requireSuper();
            return ['data' => Db::all('SELECT id, code, name FROM roles ORDER BY id')];
        });
        $r->get('/admin/permissions/catalog', function (Request $q) {
            Auth::require($q)->requireSuper();
            return ['modules' => Perm::catalog(), 'actions' => Perm::ACTIONS];
        });
        $r->get('/admin/permissions/{target}/{id}', function (Request $q, array $p) {
            Auth::require($q)->requireSuper();
            $id = (int)$p['id'];
            $out = Perm::raw($p['target'], $id) + ['target' => $p['target'], 'id' => $id];
            if ($p['target'] === 'user' && ($au = Auth::load($id))) {
                $out['effective'] = Perm::effective($au);
                $out['profile_id'] = $au->profileId;
            }
            return $out;
        });
        $r->put('/admin/permissions/{target}/{id}', function (Request $q, array $p) {
            $u = Auth::require($q)->requireSuperRet();
            $mods = is_array($q->body['modules'] ?? null) ? $q->body['modules'] : [];
            $perms = is_array($q->body['permissions'] ?? null) ? $q->body['permissions'] : [];
            $norm = fn($a) => array_map(fn($v) => $v === null ? null : filter_var($v, FILTER_VALIDATE_BOOLEAN), $a);
            Perm::save($p['target'], (int)$p['id'], $norm($mods), $norm($perms));
            Audit::log($u->id, 'permissions_changed', $p['target'], $p['id'], ['modules' => count($mods), 'permissions' => count($perms)]);
            return ['ok' => true, 'version' => Settings::get('perm_version')];
        });
        $r->get('/admin/profiles', function (Request $q) {
            Auth::require($q)->requireSuper();
            return ['data' => Db::all('SELECT p.id, p.name, p.description, p.base_role_id, (SELECT COUNT(*) FROM users u WHERE u.profile_id=p.id) AS users FROM permission_profiles p ORDER BY p.name')];
        });
        $r->post('/admin/profiles', function (Request $q) {
            $u = Auth::require($q)->requireSuperRet();
            $v = Validator::check($q->body, ['name' => 'required|string|max:120', 'description' => 'nullable|string|max:255', 'copy_from_role_id' => 'nullable|int']);
            try {
                $id = Db::tx(function () use ($v) {
                    $id = Db::insert('permission_profiles', ['name' => $v['name'], 'description' => $v['description'] ?? null, 'base_role_id' => $v['copy_from_role_id'] ?? null, 'created_at' => Util::now()]);
                    if (!empty($v['copy_from_role_id'])) {
                        foreach (Db::all('SELECT module_id, enabled FROM role_modules WHERE role_id=?', [$v['copy_from_role_id']]) as $m) {
                            Db::insert('profile_modules', ['profile_id' => $id, 'module_id' => $m['module_id'], 'enabled' => $m['enabled']]);
                        }
                        foreach (Db::all('SELECT permission_id, allowed FROM role_permissions WHERE role_id=?', [$v['copy_from_role_id']]) as $m) {
                            Db::insert('profile_permissions', ['profile_id' => $id, 'permission_id' => $m['permission_id'], 'allowed' => $m['allowed']]);
                        }
                    }
                    return $id;
                });
            } catch (\PDOException $e) {
                if (Db::isDuplicate($e)) {
                    throw new ApiException(409, 'A profile with this name already exists.', 'duplicate');
                }
                throw $e;
            }
            Audit::log($u->id, 'profile_created', 'permission_profile', $id);
            return Response::json(['id' => $id], 201);
        });
        $r->delete('/admin/profiles/{id}', function (Request $q, array $p) {
            $u = Auth::require($q)->requireSuperRet();
            Db::tx(function () use ($p) {
                Db::update('users', ['profile_id' => null], 'profile_id=?', [(int)$p['id']]);
                Db::delete('permission_profiles', 'id=?', [(int)$p['id']]);
            });
            Perm::bump();
            Audit::log($u->id, 'profile_deleted', 'permission_profile', $p['id']);
            return ['deleted' => true];
        });
        $r->post('/admin/users/{id}/profile', function (Request $q, array $p) {
            $u = Auth::require($q)->requireSuperRet();
            $pid = $q->body['profile_id'] ?? null;
            if ($pid !== null && !Db::val('SELECT id FROM permission_profiles WHERE id=?', [(int)$pid])) {
                throw new ApiException(422, 'Profile not found', 'validation_failed');
            }
            Db::update('users', ['profile_id' => $pid === null ? null : (int)$pid], 'id=?', [(int)$p['id']]);
            Perm::bump((int)$p['id']);
            Audit::log($u->id, 'profile_assigned', 'user', $p['id'], ['profile_id' => $pid]);
            return ['ok' => true];
        });

        // ---- devices & sessions ----
        $r->get('/admin/devices', function (Request $q) {
            Perm::need(Auth::require($q), 'devices.view');
            $uid = (int)$q->input('user_id', 0);
            return ['data' => Db::all('SELECT d.id, d.user_id, u.full_name, u.username, d.device_uid, d.name, d.platform, d.app_version, d.last_ip, d.last_seen_at, d.status,
                (SELECT COUNT(*) FROM user_sessions s WHERE s.device_id=d.id AND s.revoked_at IS NULL AND s.expires_at > ?) AS active_sessions
                FROM devices d JOIN users u ON u.id=d.user_id' . ($uid ? ' WHERE d.user_id=' . $uid : '') . ' ORDER BY d.last_seen_at DESC LIMIT 300', [Util::now()])];
        });
        $r->post('/admin/devices/{id}/{action}', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'devices.manage');
            if (!in_array($p['action'], ['block', 'unblock'], true)) {
                throw new ApiException(404, 'Not found', 'not_found');
            }
            $id = (int)$p['id'];
            Db::update('devices', ['status' => $p['action'] === 'block' ? 'blocked' : 'active'], 'id=?', [$id]);
            if ($p['action'] === 'block') {
                Db::update('user_sessions', ['revoked_at' => Util::now()], 'device_id=? AND revoked_at IS NULL', [$id]);
            }
            Audit::log($u->id, 'device_' . $p['action'], 'device', $id);
            return ['ok' => true];
        });
        $r->get('/admin/sessions', function (Request $q) {
            Perm::need(Auth::require($q), 'devices.view');
            return ['data' => Db::all('SELECT s.id, s.user_id, u.full_name, s.device_id, s.created_at, s.last_used_at, s.expires_at, s.ip, s.user_agent FROM user_sessions s JOIN users u ON u.id=s.user_id
                WHERE s.revoked_at IS NULL AND s.expires_at > ? ORDER BY s.id DESC LIMIT 300', [Util::now()])];
        });
        $r->post('/admin/sessions/{id}/revoke', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'devices.manage');
            Db::update('user_sessions', ['revoked_at' => Util::now()], 'id=? AND revoked_at IS NULL', [(int)$p['id']]);
            Audit::log($u->id, 'session_revoked', 'user_session', $p['id']);
            return ['ok' => true];
        });

        // ---- settings, audit ----
        $r->get('/admin/settings', function (Request $q) {
            Perm::need(Auth::require($q), 'settings.view');
            $s = Settings::all();
            unset($s['perm_version']);
            return ['settings' => $s];
        });
        $r->put('/admin/settings', function (Request $q) {
            $u = Auth::require($q);
            Perm::need($u, 'settings.edit');
            $numeric = ['qr_refresh_seconds' => [10, 120], 'qr_expiry_seconds' => [30, 60], 'attendance_late_minutes' => [0, 240], 'station_default_radius_m' => [10, 5000], 'station_max_accuracy_m' => [5, 1000],
                'upload_max_mb' => [1, 100], 'access_token_ttl' => [300, 86400], 'refresh_token_ttl_days' => [1, 365], 'min_attendance_percent' => [0, 100], 'impossible_travel_kmh' => [20, 1000]];
            $changed = [];
            foreach ($q->body as $k => $val) {
                if (!array_key_exists($k, Settings::DEFAULTS) || $k === 'perm_version' || !is_scalar($val)) {
                    throw new ApiException(422, "Unknown or protected setting: $k", 'validation_failed');
                }
                $val = trim((string)$val);
                if (isset($numeric[$k]) && (!is_numeric($val) || $val < $numeric[$k][0] || $val > $numeric[$k][1])) {
                    throw new ApiException(422, "$k must be between {$numeric[$k][0]} and {$numeric[$k][1]}", 'validation_failed');
                }
                if ($k === 'working_days' && !preg_match('/^[1-7](,[1-7])*$/', $val)) {
                    throw new ApiException(422, 'working_days must look like 1,2,3,4,5', 'validation_failed');
                }
                if ($k === 'teacher_late_after' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $val)) {
                    throw new ApiException(422, 'teacher_late_after must be HH:MM', 'validation_failed');
                }
                if (in_array($k, ['maintenance_mode', 'reject_mock_location'], true) && !in_array($val, ['0', '1'], true)) {
                    throw new ApiException(422, "$k must be 0 or 1", 'validation_failed');
                }
                Settings::set($k, $val);
                $changed[$k] = $val;
            }
            Audit::log($u->id, 'settings_changed', 'settings', null, $changed);
            return ['ok' => true];
        });
        $r->get('/admin/audit', function (Request $q) {
            Perm::need(Auth::require($q), 'audit.view');
            $page = max(1, $q->int('page', 1));
            $per = max(1, min(200, $q->int('per_page', 50)));
            $w = [];
            $p = [];
            foreach (['user_id', 'action', 'entity'] as $c) {
                if (($v = $q->input($c)) !== null && $v !== '') {
                    $w[] = "a.$c=?";
                    $p[] = $v;
                }
            }
            $ws = $w ? 'WHERE ' . implode(' AND ', $w) : '';
            return [
                'data' => Db::all("SELECT a.id, a.user_id, u.username, a.action, a.entity, a.entity_id, a.details, a.ip, a.created_at FROM audit_logs a LEFT JOIN users u ON u.id=a.user_id $ws ORDER BY a.id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $p),
                'meta' => ['page' => $page, 'per_page' => $per, 'total' => (int)Db::val("SELECT COUNT(*) FROM audit_logs a $ws", $p)],
            ];
        });

        // ---- backups ----
        $r->get('/admin/backups', function (Request $q) {
            Perm::need(Auth::require($q), 'backup.view');
            return ['data' => Backup::list()];
        });
        $r->post('/admin/backups', function (Request $q) {
            $u = Auth::require($q);
            Perm::need($u, 'backup.create');
            $b = Backup::create();
            Backup::prune();
            Audit::log($u->id, 'backup_created', 'backup', $b['file']);
            return Response::json($b, 201);
        });
        $r->get('/admin/backups/{file}', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'backup.export');
            Audit::log($u->id, 'backup_downloaded', 'backup', $p['file']);
            return Response::file(Backup::path($p['file']), 'application/gzip', $p['file']);
        });

        // ---- notifications broadcast ----
        $r->post('/admin/notifications/broadcast', function (Request $q) {
            $u = Auth::require($q);
            Perm::need($u, 'notifications.create');
            $v = Validator::check($q->body, ['title' => 'required|string|max:190', 'body' => 'required|string|max:500', 'audience' => 'required|string|in:all,students,teachers,coordinators,class', 'class_id' => 'nullable|int']);
            $uids = match ($v['audience']) {
                'all' => Notifier::usersByRole('student', 'teacher', 'coordinator'),
                'students' => Notifier::usersByRole('student'),
                'teachers' => Notifier::usersByRole('teacher'),
                'coordinators' => Notifier::usersByRole('coordinator'),
                'class' => empty($v['class_id']) ? throw new ApiException(422, 'class_id is required', 'validation_failed') : Notifier::studentsOfClass((int)$v['class_id']),
            };
            $n = Notifier::toUsers($uids, $v['title'], $v['body'], 'broadcast', [], 'notifications.view');
            Audit::log($u->id, 'broadcast', 'notification', null, ['audience' => $v['audience'], 'sent' => $n]);
            return ['sent' => $n];
        });

        // ---- APK versions ----
        $r->get('/admin/app-versions', function (Request $q) {
            Perm::need(Auth::require($q), 'app_versions.view');
            return ['data' => Db::all('SELECT id, version_name, version_code, release_notes, is_mandatory, sha256, size_bytes, status, published_at, created_at FROM app_versions ORDER BY version_code DESC')];
        });
        $r->post('/admin/app-versions', function (Request $q) {
            $u = Auth::require($q);
            Perm::need($u, 'app_versions.create');
            $v = Validator::check($q->body, ['version_name' => 'required|string|max:30', 'version_code' => 'required|int|min:1|max:2000000000', 'release_notes' => 'nullable|string|max:5000', 'is_mandatory' => 'nullable|bool', 'server_file' => 'nullable|string|max:150']);
            $file = null;
            if (!empty($q->files['apk']['name'])) {
                $file = Files::store($q->files['apk'], 'apk', $u->id);
            } elseif (!empty($v['server_file'])) {
                $file = self::registerServerApk($v['server_file'], $u->id);
            } else {
                throw new ApiException(422, 'Upload an APK file or provide server_file (a file already placed in storage/apk).', 'validation_failed');
            }
            try {
                $id = Db::insert('app_versions', [
                    'version_name' => $v['version_name'], 'version_code' => $v['version_code'], 'release_notes' => $v['release_notes'] ?? null, 'is_mandatory' => $v['is_mandatory'] ?? 0,
                    'file_id' => $file['id'], 'sha256' => $file['sha256'], 'size_bytes' => $file['size_bytes'], 'status' => 'draft', 'created_by' => $u->id, 'created_at' => Util::now(),
                ]);
            } catch (\PDOException $e) {
                Files::delete((int)$file['id']);
                if (Db::isDuplicate($e)) {
                    throw new ApiException(409, 'This version code already exists. Each release needs a higher version code.', 'duplicate');
                }
                throw $e;
            }
            Audit::log($u->id, 'app_version_created', 'app_version', $id, ['code' => $v['version_code']]);
            return Response::json(['id' => $id, 'sha256' => $file['sha256'], 'size_bytes' => (int)$file['size_bytes']], 201);
        });
        $r->put('/admin/app-versions/{id}', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'app_versions.edit');
            $v = Validator::check($q->body, ['release_notes' => 'nullable|string|max:5000', 'is_mandatory' => 'bool', 'version_name' => 'string|max:30'], true);
            Db::update('app_versions', $v, 'id=?', [(int)$p['id']]);
            return ['ok' => true];
        });
        $r->post('/admin/app-versions/{id}/publish', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'app_versions.publish');
            $v = Db::one('SELECT * FROM app_versions WHERE id=?', [(int)$p['id']]);
            if (!$v || !$v['file_id']) {
                throw new ApiException(404, 'Version not found', 'not_found');
            }
            Db::update('app_versions', ['status' => 'published', 'published_at' => Util::now()], 'id=?', [$v['id']]);
            $n = Notifier::toUsers(Notifier::usersByRole('student', 'teacher', 'coordinator', 'super_admin'), 'App update available', 'Version ' . $v['version_name'] . ($v['is_mandatory'] ? ' (required)' : '') . ' is available. Open the app to update.', 'app_update', ['version_code' => (int)$v['version_code']]);
            Audit::log($u->id, 'app_version_published', 'app_version', $v['id']);
            return ['ok' => true, 'notified' => $n];
        });
        $r->post('/admin/app-versions/{id}/withdraw', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'app_versions.publish');
            Db::update('app_versions', ['status' => 'withdrawn'], 'id=?', [(int)$p['id']]);
            Audit::log($u->id, 'app_version_withdrawn', 'app_version', $p['id']);
            return ['ok' => true];
        });
        $r->delete('/admin/app-versions/{id}', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'app_versions.delete');
            $v = Db::one('SELECT file_id, status FROM app_versions WHERE id=?', [(int)$p['id']]);
            if ($v && $v['status'] === 'published') {
                throw new ApiException(409, 'Withdraw the version before deleting it.', 'validation_failed');
            }
            Db::delete('app_versions', 'id=?', [(int)$p['id']]);
            if ($v) {
                Files::delete($v['file_id'] ? (int)$v['file_id'] : null);
            }
            return ['deleted' => true];
        });
    }

    /** Register an APK that was uploaded through FTP/cPanel File Manager into storage/apk (for hosts with small upload limits). */
    public static function registerServerApk(string $name, int $ownerId): array
    {
        if (!preg_match('/^[A-Za-z0-9._-]+\.apk$/', $name)) {
            throw new ApiException(422, 'Invalid file name.', 'validation_failed');
        }
        $src = Files::root() . '/apk/' . $name;
        if (!is_file($src)) {
            throw new ApiException(404, 'File not found in storage/apk.', 'not_found');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'apk');
        copy($src, $tmp);
        $prev = Env::get('APP_ENV');
        Env::set('APP_ENV', 'testing'); // tmp file is not an HTTP upload
        try {
            return Files::store(['name' => $name, 'tmp_name' => $tmp, 'size' => filesize($tmp), 'error' => 0], 'apk', $ownerId);
        } finally {
            Env::set('APP_ENV', (string)$prev);
            @unlink($tmp);
        }
    }
}
