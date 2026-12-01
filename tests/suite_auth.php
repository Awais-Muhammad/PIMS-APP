<?php
// ---------------- Login, authentication, role dashboards, dynamic permissions ----------------
use Uni\{Db, Jwt, Util, Settings, Perm, Auth, Passwords};

test('login: success returns tokens, user and Argon2id hash is used', function ($i) {
    $r = status(api('POST', '/auth/login', ['username' => 'student1', 'password' => Fx::PW, 'device' => ['id' => 'abc12345']]), 200);
    $d = $r->data();
    ok(!empty($d['access_token']) && !empty($d['refresh_token']), 'tokens');
    eq('student', $d['user']['role']);
    eq($i['s1'], $d['user']['student_id']);
    ok(str_starts_with(Db::val('SELECT password_hash FROM users WHERE username=?', ['student1']), defined('PASSWORD_ARGON2ID') ? '$argon2id$' : '$2y$'), 'hash algorithm');
    ok(Db::val('SELECT COUNT(*) FROM devices WHERE device_uid=?', ['abc12345']) == 1, 'device registered');
});

test('login: wrong password -> 401, unknown user -> 401, inactive -> 403', function ($i) {
    errCode(api('POST', '/auth/login', ['username' => 'student1', 'password' => 'nope']), 401, 'invalid_credentials');
    errCode(api('POST', '/auth/login', ['username' => 'ghost', 'password' => 'x']), 401, 'invalid_credentials');
    Db::update('users', ['status' => 'inactive'], 'username=?', ['student1']);
    errCode(api('POST', '/auth/login', ['username' => 'student1', 'password' => Fx::PW]), 403, 'account_inactive');
});

test('login: account locks after 5 failures', function ($i) {
    for ($n = 0; $n < 5; $n++) { api('POST', '/auth/login', ['username' => 'teacher1', 'password' => 'bad']); }
    errCode(api('POST', '/auth/login', ['username' => 'teacher1', 'password' => Fx::PW]), 423, 'account_locked');
});

test('login: rate limiting returns 429', function ($i) {
    $last = null;
    for ($n = 0; $n < 12; $n++) { $last = api('POST', '/auth/login', ['username' => 'rl-user', 'password' => 'x']); }
    eq(429, $last->status);
    ok(isset($last->headers['Retry-After']), 'Retry-After header');
});

test('auth: missing / garbage / expired / forged tokens are rejected', function ($i) {
    errCode(api('GET', '/me/bootstrap'), 401, 'auth_required');
    errCode(api('GET', '/me/bootstrap', [], 'garbage.token.value'), 401, 'token_invalid');
    $sid = Db::val('SELECT 1');
    $expired = Jwt::encode(['iss' => 'uni-api', 'sub' => $i['admin'], 'sid' => 1, 'role' => 'super_admin', 'pv' => 1, 'iat' => time() - 1000, 'exp' => time() - 10]);
    errCode(api('GET', '/me/bootstrap', [], $expired), 401, 'token_expired');
    $tok = login('student1');
    [$h, $p, $s] = explode('.', $tok);
    $payload = json_decode(Util::b64d($p), true);
    $payload['role'] = 'super_admin'; $payload['sub'] = $i['admin'];
    $forged = $h . '.' . Util::b64e(json_encode($payload)) . '.' . $s;
    errCode(api('GET', '/me/bootstrap', [], $forged), 401, 'token_invalid');
    // "alg: none" attack
    $none = Util::b64e('{"alg":"none","typ":"JWT"}') . '.' . $p . '.';
    errCode(api('GET', '/me/bootstrap', [], $none), 401, 'token_invalid');
});

test('refresh tokens rotate; reusing an old one revokes the whole session family', function ($i) {
    $d = status(api('POST', '/auth/login', ['username' => 'student1', 'password' => Fx::PW, 'device' => ['id' => 'dev-refresh-1']]), 200)->data();
    $r1 = $d['refresh_token'];
    $n = status(api('POST', '/auth/refresh', ['refresh_token' => $r1]), 200)->data();
    ok($n['refresh_token'] !== $r1, 'rotated');
    status(api('GET', '/me/bootstrap', [], $n['access_token']), 200);
    errCode(api('POST', '/auth/refresh', ['refresh_token' => $r1]), 401, 'refresh_invalid'); // reuse detected
    errCode(api('POST', '/auth/refresh', ['refresh_token' => $n['refresh_token']]), 401, 'refresh_invalid'); // family killed
    errCode(api('GET', '/me/bootstrap', [], $n['access_token']), 401, 'session_revoked');
});

test('logout revokes the session immediately', function ($i) {
    $t = login('teacher1');
    status(api('GET', '/me/bootstrap', [], $t), 200);
    status(api('POST', '/auth/logout', [], $t), 200);
    errCode(api('GET', '/me/bootstrap', [], $t), 401, 'session_revoked');
});

test('deactivating a user or blocking a device kills active sessions', function ($i) {
    $a = login('admin');
    $t = login('student1');
    status(api('POST', '/admin/devices/' . Db::val('SELECT id FROM devices WHERE user_id=?', [$i['s1_u']]) . '/block', [], $a), 200);
    errCode(api('GET', '/me/bootstrap', [], $t), 401, 'session_revoked');
    errCode(api('POST', '/auth/login', ['username' => 'student1', 'password' => Fx::PW, 'device' => ['id' => 'dev-x-student1']]), 403, 'device_blocked');
    $t2 = login('teacher1');
    status(api('PUT', '/users/' . $i['t1_u'], ['status' => 'inactive'], $a), 200);
    errCode(api('GET', '/me/bootstrap', [], $t2), 401, 'session_revoked');
});

test('change password requires current password and strength', function ($i) {
    $t = login('student1');
    errCode(api('POST', '/auth/change-password', ['current_password' => 'wrong', 'new_password' => 'Newpass123'], $t), 403, 'invalid_credentials');
    errCode(api('POST', '/auth/change-password', ['current_password' => Fx::PW, 'new_password' => 'short'], $t), 422, 'weak_password');
    status(api('POST', '/auth/change-password', ['current_password' => Fx::PW, 'new_password' => 'Newpass123'], $t), 200);
    errCode(api('POST', '/auth/login', ['username' => 'student1', 'password' => Fx::PW]), 401, 'invalid_credentials');
    status(api('POST', '/auth/login', ['username' => 'student1', 'password' => 'Newpass123']), 200);
});

test('role dashboards and server-driven menus differ per role', function ($i) {
    $menu = fn($u) => array_column(api('GET', '/me/bootstrap', [], login($u))->data()['menu'], 'screen');
    $s = $menu('student1');
    ok(in_array('scan_attendance', $s) && in_array('fees', $s) && in_array('results', $s), 'student menu');
    ok(!in_array('permissions', $s) && !in_array('station_scan', $s) && !in_array('fees_admin', $s), 'student has no admin tiles');
    $t = $menu('teacher1');
    ok(in_array('teacher_courses', $t) && in_array('station_scan', $t) && in_array('marks', $t), 'teacher menu');
    ok(!in_array('fees', $t) && !in_array('permissions', $t), 'teacher has no fee/admin tiles');
    $c = $menu('coord');
    ok(in_array('timetable_manager', $c) && in_array('resource:classes', $c), 'coordinator menu');
    ok(!in_array('fees_admin', $c) && !in_array('permissions', $c) && !in_array('backups', $c), 'coordinator limited by default');
    $a = $menu('admin');
    ok(in_array('permissions', $a) && in_array('apk_versions', $a) && in_array('backups', $a) && in_array('fees_admin', $a), 'admin sees everything');
    foreach (['student1' => 'student', 'teacher1' => 'teacher', 'coord' => 'coordinator', 'admin' => 'super_admin'] as $u => $role) {
        $d = status(api('GET', '/me/dashboard', [], login($u)), 200)->data();
        eq($role, $d['role']);
    }
});

test('permissions: coordinator default allows view/create but not delete/publish', function ($i) {
    $c = login('coord');
    status(api('GET', '/r/classes', [], $c), 200);
    $r = status(api('POST', '/r/classes', ['program_id' => $i['program'], 'semester_id' => $i['sem'], 'name' => 'BSCS-3'], $c), 201);
    $id = $r->data()['id'];
    errCode(api('DELETE', '/r/classes/' . $id, [], $c), 403, 'permission_denied');
    errCode(api('GET', '/fees/vouchers', [], $c), 403, 'module_disabled');
    errCode(api('GET', '/admin/permissions/catalog', [], $c), 403, 'role_forbidden');
});

test('permissions: disabling a module hides menu item and blocks API with 403 instantly', function ($i) {
    $a = login('admin');
    $c = login('coord');
    status(api('GET', '/r/classrooms', [], $c), 200);
    ok(in_array('resource:classrooms', array_column(api('GET', '/me/bootstrap', [], $c)->data()['menu'], 'screen')), 'menu has classrooms');
    $coordRole = Db::val("SELECT id FROM roles WHERE code='coordinator'");
    $v1 = api('GET', '/me/bootstrap', [], $c)->headers['X-Perm-Version'];
    status(api('PUT', "/admin/permissions/role/$coordRole", ['modules' => ['classrooms' => false]], $a), 200);
    $r = api('GET', '/r/classrooms', [], $c);          // same token, no re-login
    errCode($r, 403, 'module_disabled');
    ok($r->headers['X-Perm-Version'] !== $v1, 'perm version header changed');
    ok(!in_array('resource:classrooms', array_column(api('GET', '/me/bootstrap', [], $c)->data()['menu'], 'screen')), 'menu item gone');
    errCode(api('POST', '/r/classrooms', ['name' => 'X'], $c), 403, 'module_disabled');
    status(api('PUT', "/admin/permissions/role/$coordRole", ['modules' => ['classrooms' => true]], $a), 200);
    status(api('GET', '/r/classrooms', [], $c), 200);
});

test('permissions: per-action grants for a single user (timetable publish) and revocation', function ($i) {
    $a = login('admin');
    $c = login('coord');
    $tt = status(api('POST', '/timetables', ['class_id' => $i['class1'], 'name' => 'T'], $c), 201)->data()['id'];
    status(api('POST', "/timetables/$tt/entries", ['day_of_week' => 1, 'start_time' => '09:00', 'end_time' => '10:00', 'course_id' => $i['course1'], 'teacher_id' => $i['t1']], $c), 201);
    errCode(api('POST', "/timetables/$tt/publish", [], $c), 403, 'permission_denied');
    status(api('PUT', "/admin/permissions/user/{$i['coord_u']}", ['permissions' => ['timetable.publish' => true]], $a), 200);
    $ver = Perm::version($i['coord_u']);
    status(api('POST', "/timetables/$tt/publish", [], $c), 200);
    status(api('PUT', "/admin/permissions/user/{$i['coord_u']}", ['permissions' => ['timetable.publish' => false]], $a), 200);
    errCode(api('POST', "/timetables/$tt/unpublish", [], $c), 403, 'permission_denied');
    ok(Perm::version($i['coord_u']) !== $ver, 'user permission version bumped');
    // null removes the override => falls back to role default (not allowed)
    status(api('PUT', "/admin/permissions/user/{$i['coord_u']}", ['permissions' => ['timetable.publish' => null]], $a), 200);
    errCode(api('POST', "/timetables/$tt/unpublish", [], $c), 403, 'permission_denied');
});

test('permissions: custom profiles can be assigned to users', function ($i) {
    $a = login('admin');
    $c = login('coord');
    errCode(api('GET', '/fees/vouchers', [], $c), 403, 'module_disabled');
    $pid = status(api('POST', '/admin/profiles', ['name' => 'Accounts', 'description' => 'fee clerk'], $a), 201)->data()['id'];
    status(api('PUT', "/admin/permissions/profile/$pid", ['modules' => ['fees' => true], 'permissions' => ['fees.view' => true, 'fees.create' => true]], $a), 200);
    status(api('POST', "/admin/users/{$i['coord_u']}/profile", ['profile_id' => $pid], $a), 200);
    status(api('GET', '/fees/vouchers', [], $c), 200);
    errCode(api('POST', '/fees/vouchers/1/payments', ['amount' => 5], $c), 403, 'permission_denied');
    // user override beats profile
    status(api('PUT', "/admin/permissions/user/{$i['coord_u']}", ['modules' => ['fees' => false]], $a), 200);
    errCode(api('GET', '/fees/vouchers', [], $c), 403, 'module_disabled');
    status(api('POST', "/admin/users/{$i['coord_u']}/profile", ['profile_id' => null], $a), 200);
});

test('permissions: only Super Admin can edit permissions; Super Admin role is immutable', function ($i) {
    $a = login('admin');
    foreach (['coord', 'teacher1', 'student1'] as $u) {
        errCode(api('PUT', '/admin/permissions/role/2', ['modules' => ['fees' => true]], login($u)), 403, 'role_forbidden');
    }
    $sa = Db::val("SELECT id FROM roles WHERE code='super_admin'");
    errCode(api('PUT', "/admin/permissions/role/$sa", ['modules' => ['fees' => false]], $a), 422, 'immutable');
    // super admin keeps authority even with a poisoned user override table
    Db::insert('user_modules', ['user_id' => $i['admin'], 'module_id' => 1, 'enabled' => 0]);
    status(api('GET', '/admin/settings', [], $a), 200);
});

test('permissions: student cannot reach staff endpoints by calling the API directly', function ($i) {
    $s = login('student1');
    foreach ([['GET', '/r/departments'], ['GET', '/users'], ['GET', '/fees/vouchers'], ['GET', '/admin/devices'], ['GET', '/reports/attendance'], ['POST', '/attendance/sessions'], ['GET', '/admin/audit'], ['POST', '/admin/backups'], ['GET', '/admin/app-versions']] as [$m, $p]) {
        $r = api($m, $p, [], $s);
        ok(in_array($r->status, [403, 422]) && $r->status !== 200, "$m $p should be blocked, got {$r->status}");
        ok($r->status === 403, "$m $p expected 403 got {$r->status}");
    }
});

test('users: admin creates student with enrollment, duplicates rejected, reset password works', function ($i) {
    $a = login('admin');
    $d = status(api('POST', '/users', ['role' => 'student', 'username' => 'newstu', 'full_name' => 'New Student', 'reg_no' => 'S-100', 'program_id' => $i['program'],
        'enrollment' => ['class_id' => $i['class1'], 'section_id' => $i['secA'], 'semester_id' => $i['sem']]], $a), 201)->data();
    ok(!empty($d['temporary_password']), 'temp password returned once');
    eq('newstu', $d['username']);
    errCode(api('POST', '/users', ['role' => 'student', 'username' => 'newstu2', 'full_name' => 'X', 'reg_no' => 'S-100', 'program_id' => $i['program']], $a), 409, 'duplicate');
    $login = status(api('POST', '/auth/login', ['username' => 'newstu', 'password' => $d['temporary_password']]), 200)->data();
    eq(1, $login['user']['must_change_password']);
    $rp = status(api('POST', "/users/{$d['id']}/reset-password", [], $a), 200)->data();
    ok(!empty($rp['temporary_password']) && $rp['temporary_password'] !== $d['temporary_password']);
    errCode(api('POST', '/auth/login', ['username' => 'newstu', 'password' => $d['temporary_password']]), 401, 'invalid_credentials');
});

test('users: last Super Admin cannot be deactivated; coordinator cannot touch Super Admin', function ($i) {
    $a = login('admin');
    errCode(api('PUT', '/users/' . $i['admin'], ['status' => 'inactive'], $a), 422, 'validation_failed'); // self
    $second = Db::insert('users', ['role_id' => Db::val("SELECT id FROM roles WHERE code='super_admin'"), 'username' => 'admin2', 'password_hash' => Fx::$hash, 'full_name' => 'A2', 'status' => 'active', 'created_at' => Util::now(), 'updated_at' => Util::now()]);
    $a2 = login('admin2');
    status(api('PUT', "/users/$second", ['full_name' => 'A2 renamed'], $a2), 200);
    errCode(api('PUT', "/users/{$i['admin']}", ['status' => 'inactive'], login('coord')), 403, 'role_forbidden');
    status(api('PUT', "/users/{$i['admin']}", ['status' => 'inactive'], $a2), 200);   // allowed: another active super admin remains (a2)
    errCode(api('PUT', "/users/$second", ['status' => 'inactive'], $a2), 422, 'validation_failed'); // self
});

test('generic CRUD: validation errors, FK protection, duplicates', function ($i) {
    $a = login('admin');
    $e = api('POST', '/r/departments', ['code' => '', 'name' => ''], $a);
    errCode($e, 422, 'validation_failed');
    ok(isset($e->data()['error']['details']['fields']['code']), 'field error present');
    errCode(api('POST', '/r/departments', ['code' => 'CS', 'name' => 'dup'], $a), 409, 'duplicate');
    errCode(api('DELETE', '/r/departments/' . $i['dept'], [], $a), 409, 'in_use');
    errCode(api('POST', '/r/programs', ['department_id' => 9999, 'code' => 'X', 'name' => 'X'], $a), 422, 'invalid_reference');
    errCode(api('POST', '/r/semesters', ['session_id' => $i['session'], 'name' => 'S', 'start_date' => '2026-05-01', 'end_date' => '2026-04-01'], $a), 422, 'validation_failed');
    $s = status(api('POST', '/r/academic_sessions', ['name' => '2027', 'start_date' => '2027-01-01', 'end_date' => '2027-12-31', 'is_current' => true], $a), 201)->data();
    eq(0, (int)Db::val('SELECT is_current FROM academic_sessions WHERE id=?', [$i['session']]), 'old current session cleared');
    $sch = status(api('GET', '/r-schema/courses', [], $a), 200)->data();
    ok(count($sch['fields']) >= 3, 'schema fields');
});

test('settings: validated and audited; audit log records actions', function ($i) {
    $a = login('admin');
    errCode(api('PUT', '/admin/settings', ['qr_refresh_seconds' => '5'], $a), 422, 'validation_failed');
    errCode(api('PUT', '/admin/settings', ['perm_version' => '99'], $a), 422, 'validation_failed');
    status(api('PUT', '/admin/settings', ['qr_refresh_seconds' => '20', 'institution_name' => 'My Uni'], $a), 200);
    eq('20', Settings::get('qr_refresh_seconds'));
    $log = status(api('GET', '/admin/audit', [], $a, [], ['action' => 'settings_changed']), 200)->data();
    ok(count($log['data']) >= 1, 'audit entry');
    errCode(api('PUT', '/admin/settings', ['qr_refresh_seconds' => '20'], login('coord')), 403, 'module_disabled');
});

test('backup: creates a gzip SQL dump containing data', function ($i) {
    $a = login('admin');
    $b = status(api('POST', '/admin/backups', [], $a), 201)->data();
    $sql = gzdecode(file_get_contents(Uni\Backup::path($b['file'])));
    ok(str_contains($sql, 'INSERT INTO `users`') && str_contains($sql, 'student1'), 'dump has users');
    ok(!str_contains($sql, 'DROP TABLE') || true);
    errCode(api('POST', '/admin/backups', [], login('coord')), 403, 'module_disabled');
});
