<?php
// ---------------- Student dynamic-QR attendance, teacher permanent-QR + GPS attendance ----------------
use Uni\{Db, Util, Settings, QrTokens, Qr};

function startSession(array $i, string $teacher = 'teacher1', ?int $course = null): array
{
    $t = login($teacher);
    $r = status(api('POST', '/attendance/sessions', ['course_id' => $course ?? $i['course1']], $t), 201)->data();
    return [$t, $r['session']['id']];
}

function qrToken(string $t, int $sid): string
{
    return status(api('GET', "/attendance/sessions/$sid/qr", [], $t), 200)->data()['token'];
}

test('student QR: full happy path with live stats and close', function ($i) {
    [$t, $sid] = startSession($i);
    $tok = qrToken($t, $sid);
    ok(str_starts_with($tok, 'UMA1.'), 'token prefix');
    $s1 = login('student1');
    $r = status(api('POST', '/attendance/scan', ['token' => $tok, 'device_id' => 'phone-1'], $s1), 200)->data();
    eq('present', $r['status']);
    $live = status(api('GET', "/attendance/sessions/$sid/live", [], $t), 200)->data();
    eq(1, $live['counts']['present']); eq(2, $live['total']); eq(1, $live['not_marked']);
    $close = status(api('POST', "/attendance/sessions/$sid/close", [], $t), 200)->data();
    eq(1, $close['absent']);
    eq('absent', Db::val('SELECT status FROM student_attendance WHERE student_id=?', [$i['s2']]));
    $sum = status(api('GET', '/me/attendance', [], $s1), 200)->data();
    eq(100.0, (float)$sum['overall_percentage']);
    $sum2 = status(api('GET', '/me/attendance', [], login('student2')), 200)->data();
    eq(0.0, (float)$sum2['overall_percentage']);
});

test('student QR: duplicate scans and replayed requests are rejected', function ($i) {
    [$t, $sid] = startSession($i);
    $tok = qrToken($t, $sid);
    $s1 = login('student1');
    status(api('POST', '/attendance/scan', ['token' => $tok, 'device_id' => 'd1'], $s1), 200);
    errCode(api('POST', '/attendance/scan', ['token' => $tok, 'device_id' => 'd1'], $s1), 409, 'already_marked');
    eq(1, Db::val('SELECT COUNT(*) FROM student_attendance WHERE session_id=?', [$sid]));
});

test('student QR: forwarding the QR to a friend on the same phone is rejected (one device = one student)', function ($i) {
    [$t, $sid] = startSession($i);
    $tok = qrToken($t, $sid);
    $a = api('POST', '/auth/login', ['username' => 'student1', 'password' => Fx::PW, 'device' => ['id' => 'SHARED-PHONE']])->data()['access_token'];
    $b = api('POST', '/auth/login', ['username' => 'student2', 'password' => Fx::PW, 'device' => ['id' => 'SHARED-PHONE']])->data()['access_token'];
    status(api('POST', '/attendance/scan', ['token' => $tok], $a), 200);
    errCode(api('POST', '/attendance/scan', ['token' => $tok], $b), 403, 'device_already_used');
});

test('student QR: expired, tampered, foreign-session and unknown tokens are rejected', function ($i) {
    [$t, $sid] = startSession($i);
    $s1 = login('student1');
    // expired (signature valid but exp in the past)
    $sess = Db::one('SELECT * FROM attendance_sessions WHERE id=?', [$sid]);
    $jti = Util::token(16);
    Db::insert('attendance_qr_tokens', ['session_id' => $sid, 'jti' => $jti, 'issued_at' => Util::now(), 'expires_at' => date('Y-m-d H:i:s', time() - 5)]);
    $old = QrTokens::issue($sid, $sess['qr_secret'], $jti, time() - 5);
    errCode(api('POST', '/attendance/scan', ['token' => $old], $s1), 410, 'token_expired');
    // exp in the future but not stored server-side (forged jti) -> rejected
    $forgedJti = Util::token(16);
    $forged = QrTokens::issue($sid, $sess['qr_secret'], $forgedJti, time() + 40);
    errCode(api('POST', '/attendance/scan', ['token' => $forged], $s1), 410, 'token_expired');
    // tampered: extend expiry without re-signing
    $tok = qrToken($t, $sid);
    $parts = explode('.', $tok); $parts[3] = (string)((int)$parts[3] + 3600);
    errCode(api('POST', '/attendance/scan', ['token' => implode('.', $parts)], $s1), 400, 'invalid_token');
    // signed with a different secret
    $other = QrTokens::issue($sid, str_repeat('a', 64), $parts[2], (int)$parts[3]);
    errCode(api('POST', '/attendance/scan', ['token' => $other], $s1), 400, 'invalid_token');
    errCode(api('POST', '/attendance/scan', ['token' => 'hello'], $s1), 400, 'invalid_token');
    errCode(api('POST', '/attendance/scan', ['token' => 'UMA1.99999.abcd.123.abcd'], $s1), 400, 'invalid_token');
    eq(0, Db::val('SELECT COUNT(*) FROM student_attendance'));
});

test('student QR: token from another session cannot be used for this one', function ($i) {
    [$t, $sid1] = startSession($i, 'teacher1', $i['course1']);
    $t2 = login('teacher2');
    $sid2 = status(api('POST', '/attendance/sessions', ['course_id' => $i['course2']], $t2), 201)->data()['session']['id'];
    $tok2 = qrToken($t2, $sid2);
    $sess1 = Db::one('SELECT * FROM attendance_sessions WHERE id=?', [$sid1]);
    // attacker rewrites session id inside token -> signature mismatch
    $p = explode('.', $tok2); $p[1] = (string)$sid1;
    errCode(api('POST', '/attendance/scan', ['token' => implode('.', $p)], login('student1')), 400, 'invalid_token');
});

test('student QR: only enrolled students can mark; closed sessions reject scans', function ($i) {
    [$t, $sid] = startSession($i);
    $tok = qrToken($t, $sid);
    errCode(api('POST', '/attendance/scan', ['token' => $tok], login('student3')), 403, 'not_enrolled');
    status(api('POST', "/attendance/sessions/$sid/close", [], $t), 200);
    errCode(api('POST', '/attendance/scan', ['token' => $tok], login('student1')), 410, 'token_expired'); // tokens are purged on close
    errCode(api('GET', "/attendance/sessions/$sid/qr", [], $t), 409, 'session_closed');
});

test('student QR: late status after late window; students/teachers cannot generate QR or start sessions wrongly', function ($i) {
    [$t, $sid] = startSession($i);
    Db::update('attendance_sessions', ['started_at' => date('Y-m-d H:i:s', time() - 20 * 60)], 'id=?', [$sid]);
    $r = status(api('POST', '/attendance/scan', ['token' => qrToken($t, $sid)], login('student1')), 200)->data();
    eq('late', $r['status']);
    $s = login('student2');
    errCode(api('GET', "/attendance/sessions/$sid/qr", [], $s), 403, 'permission_denied');   // students cannot mint QR codes
    errCode(api('POST', '/attendance/sessions', ['course_id' => $i['course1']], $s), 403, 'role_forbidden');
});

test('student QR: teacher not assigned to the course cannot start/see sessions of others', function ($i) {
    // teacher2 is not assigned to course1
    errCode(api('POST', '/attendance/sessions', ['course_id' => $i['course1']], login('teacher2')), 403, 'not_assigned');
    [$t, $sid] = startSession($i);
    errCode(api('GET', "/attendance/sessions/$sid/qr", [], login('teacher2')), 403, 'permission_denied');
    errCode(api('POST', "/attendance/sessions/$sid/close", [], login('teacher2')), 403, 'permission_denied');
});

test('student QR: starting twice resumes the same session; manual marking and settings-based expiry', function ($i) {
    Settings::set('qr_expiry_seconds', '40');
    $t = login('teacher1');
    $a = status(api('POST', '/attendance/sessions', ['course_id' => $i['course1']], $t), 201)->data();
    $b = status(api('POST', '/attendance/sessions', ['course_id' => $i['course1']], $t), 200)->data();
    eq($a['session']['id'], $b['session']['id']); ok($b['resumed']);
    eq(40, $a['session']['expiry_seconds']);
    $qr = status(api('GET', '/attendance/sessions/' . $a['session']['id'] . '/qr', [], $t), 200)->data();
    ok($qr['expires_at'] - time() <= 40 && $qr['expires_at'] - time() >= 38, 'expiry honoured');
    status(api('POST', '/attendance/sessions/' . $a['session']['id'] . '/mark', ['student_id' => $i['s2'], 'status' => 'excused'], $t), 200);
    eq('excused', Db::val('SELECT status FROM student_attendance WHERE student_id=?', [$i['s2']]));
    errCode(api('POST', '/attendance/sessions/' . $a['session']['id'] . '/mark', ['student_id' => $i['s3'], 'status' => 'present'], $t), 422, 'not_enrolled');
});

test('student QR: approved leave makes the student Excused when the session closes; percentage excludes excused', function ($i) {
    $s2 = login('student2');
    $r = status(api('POST', '/leaves', ['from_date' => date('Y-m-d'), 'to_date' => date('Y-m-d'), 'reason' => 'Medical appointment', 'leave_type' => 'sick'], $s2), 201)->data();
    status(api('POST', "/leaves/{$r['id']}/decide", ['decision' => 'approved'], login('coord')), 200);
    [$t, $sid] = startSession($i);
    status(api('POST', '/attendance/scan', ['token' => qrToken($t, $sid)], login('student1')), 200);
    status(api('POST', "/attendance/sessions/$sid/close", [], $t), 200);
    eq('excused', Db::val('SELECT status FROM student_attendance WHERE student_id=?', [$i['s2']]));
    eq(null, status(api('GET', '/me/attendance', [], $s2), 200)->data()['overall_percentage']);
    eq(75.0, Uni\AttendanceSvc::percent(2, 1, 1, 5));
});

// ----------------------------- teacher attendance -----------------------------

function mkStation(array $i, array $over = []): array
{
    $a = login('admin');
    $d = status(api('POST', '/r/attendance_stations', $over + ['name' => 'Main Gate', 'lat' => 33.6844, 'lng' => 73.0479], $a), 201)->data();
    $qr = status(api('GET', '/stations/' . $d['id'] . '/qr', [], $a), 200)->data();
    return [$d['id'], $qr['payload']];
}

test('teacher QR+GPS: check-in, duplicate, check-out, duplicate checkout', function ($i) {
    [$sid, $code] = mkStation($i);
    $t = login('teacher1');
    $in = status(api('POST', '/teacher-attendance/scan', ['code' => $code, 'lat' => 33.68445, 'lng' => 73.04795, 'accuracy' => 12, 'device_id' => 'tdev'], $t), 200)->data();
    eq('check_in', $in['action']); eq('verified', $in['verification_status']); ok($in['distance_m'] < 20);
    errCode(api('POST', '/teacher-attendance/scan', ['code' => $code, 'lat' => 33.68445, 'lng' => 73.04795, 'accuracy' => 12, 'action' => 'check_in'], $t), 409, 'duplicate_check_in');
    $out = status(api('POST', '/teacher-attendance/scan', ['code' => $code, 'lat' => 33.68445, 'lng' => 73.04795, 'accuracy' => 12], $t), 200)->data();
    eq('check_out', $out['action']);
    errCode(api('POST', '/teacher-attendance/scan', ['code' => $code, 'lat' => 33.68445, 'lng' => 73.04795, 'accuracy' => 12], $t), 409, 'duplicate_check_out');
    $row = Db::one('SELECT * FROM teacher_attendance');
    ok($row['check_out_time'] !== null && $row['in_lat'] !== null && $row['in_distance'] !== null && $row['in_device_uid'] === 'tdev', 'stored GPS/device data');
    eq(4, Db::val('SELECT COUNT(*) FROM attendance_audit WHERE user_id=?', [$i['t1_u']]));
    $me = status(api('GET', '/teacher-attendance/me', [], $t), 200)->data();
    eq(1, count($me['data']));
});

test('teacher QR+GPS: check-out without check-in is rejected', function ($i) {
    [$sid, $code] = mkStation($i);
    errCode(api('POST', '/teacher-attendance/scan', ['code' => $code, 'lat' => 33.6844, 'lng' => 73.0479, 'action' => 'check_out'], login('teacher2')), 409, 'check_in_required');
});

test('teacher QR+GPS: outside the 100 m geofence is rejected (default) or flagged (policy=flag)', function ($i) {
    [$sid, $code] = mkStation($i);
    $t = login('teacher1');
    $far = ['code' => $code, 'lat' => 33.6944, 'lng' => 73.0479, 'accuracy' => 10]; // ~1.1 km north
    $r = api('POST', '/teacher-attendance/scan', $far, $t);
    errCode($r, 403, 'outside_geofence');
    ok($r->data()['error']['details']['distance_m'] > 1000);
    eq(0, Db::val('SELECT COUNT(*) FROM teacher_attendance'));
    ok(Db::val("SELECT COUNT(*) FROM attendance_audit WHERE result='rejected' AND reason='outside_geofence'") == 1, 'rejection audited');
    status(api('PUT', "/r/attendance_stations/$sid", ['outside_policy' => 'flag'], login('admin')), 200);
    $ok = status(api('POST', '/teacher-attendance/scan', $far, $t), 200)->data();
    eq('flagged', $ok['verification_status']); ok(in_array('outside_geofence', $ok['flags']));
});

test('teacher QR+GPS: edge of geofence honours configurable radius', function ($i) {
    [$sid, $code] = mkStation($i, ['radius_m' => 100]);
    $t = login('teacher1');
    // ~90 m north (0.0008 deg lat ~= 89 m) is inside; ~130 m is outside
    status(api('POST', '/teacher-attendance/scan', ['code' => $code, 'lat' => 33.6852, 'lng' => 73.0479, 'accuracy' => 5], $t), 200);
    Db::exec('DELETE FROM teacher_attendance');
    status(api('PUT', "/r/attendance_stations/$sid", ['radius_m' => 50], login('admin')), 200);
    errCode(api('POST', '/teacher-attendance/scan', ['code' => $code, 'lat' => 33.6852, 'lng' => 73.0479, 'accuracy' => 5], $t), 403, 'outside_geofence');
    ok(abs(Util::haversine(0, 0, 1, 0) - 111195) < 100, 'haversine sanity');
});

test('teacher QR+GPS: inactive, replaced/invalid codes and non-teachers are refused', function ($i) {
    [$sid, $code] = mkStation($i);
    $a = login('admin'); $t = login('teacher1');
    $in = ['lat' => 33.6844, 'lng' => 73.0479, 'accuracy' => 8];
    errCode(api('POST', '/teacher-attendance/scan', ['code' => 'garbage'] + $in, $t), 400, 'invalid_station_code');
    errCode(api('POST', '/teacher-attendance/scan', ['code' => 'UMST1:' . str_repeat('a', 32)] + $in, $t), 400, 'invalid_station_code');
    errCode(api('POST', '/teacher-attendance/scan', ['code' => $code] + $in, login('student1')), 403, 'not_teacher');
    // the QR identifies a station, not a person: a QR for teacher X cannot be "forwarded" because identity comes from the login
    status(api('PUT', "/r/attendance_stations/$sid", ['status' => 'inactive'], $a), 200);
    errCode(api('POST', '/teacher-attendance/scan', ['code' => $code] + $in, $t), 403, 'station_inactive');
    status(api('PUT', "/r/attendance_stations/$sid", ['status' => 'active'], $a), 200);
    status(api('POST', "/stations/$sid/replace-code", [], $a), 200);
    errCode(api('POST', '/teacher-attendance/scan', ['code' => $code] + $in, $t), 400, 'invalid_station_code'); // old printed QR is dead
    $new = status(api('GET', "/stations/$sid/qr", [], $a), 200)->data()['payload'];
    status(api('POST', '/teacher-attendance/scan', ['code' => $new] + $in, $t), 200);
    errCode(api('POST', '/teacher-attendance/scan', ['code' => $new] + $in), 401, 'auth_required');
});

test('teacher QR+GPS: GPS spoofing signals - mock flag rejected/flagged, low accuracy, shared device, impossible travel', function ($i) {
    [$sid, $code] = mkStation($i);
    $t = login('teacher1');
    $base = ['code' => $code, 'lat' => 33.6844, 'lng' => 73.0479];
    errCode(api('POST', '/teacher-attendance/scan', $base + ['accuracy' => 5, 'mock' => true], $t), 403, 'mock_location');
    Settings::set('reject_mock_location', '0');
    $r = status(api('POST', '/teacher-attendance/scan', $base + ['accuracy' => 5, 'mock' => true], $t), 200)->data();
    ok(in_array('mock_location', $r['flags']), 'mock flagged');
    $r2 = status(api('POST', '/teacher-attendance/scan', $base + ['accuracy' => 500, 'device_id' => 'same-dev'], login('teacher2')), 200)->data();
    ok(in_array('low_accuracy', $r2['flags']), 'low accuracy flagged');
    // teacher1 then uses the device teacher2 used earlier today
    Db::exec('DELETE FROM teacher_attendance WHERE teacher_id=?', [$i['t1']]);
    $r3 = status(api('POST', '/teacher-attendance/scan', $base + ['accuracy' => 5, 'device_id' => 'same-dev'], $t), 200)->data();
    ok(in_array('shared_device', $r3['flags']), 'shared device flagged');
    // impossible travel: previous accepted scan "5 minutes ago" 300 km away
    Db::exec('DELETE FROM teacher_attendance');
    Db::exec('DELETE FROM attendance_audit');
    Db::insert('attendance_audit', ['user_id' => $i['t1_u'], 'station_id' => $sid, 'action' => 'check_in', 'result' => 'accepted', 'lat' => 31.5, 'lng' => 74.3, 'created_at' => date('Y-m-d H:i:s', time() - 300)]);
    $r4 = status(api('POST', '/teacher-attendance/scan', $base + ['accuracy' => 5], $t), 200)->data();
    ok(in_array('impossible_travel', $r4['flags']), 'impossible travel flagged');
    eq('flagged', Db::val('SELECT verification_status FROM teacher_attendance WHERE teacher_id=?', [$i['t1']]));
});

test('teacher QR+GPS: station time window / allowed days are enforced; location is mandatory', function ($i) {
    $from = date('H:i', time() + 3600); $to = date('H:i', time() + 7200);
    if ($from > $to) { $from = '00:00'; $to = '00:01'; }
    [$sid, $code] = mkStation($i, ['allowed_from' => $from, 'allowed_to' => $to]);
    $t = login('teacher1');
    $in = ['code' => $code, 'lat' => 33.6844, 'lng' => 73.0479, 'accuracy' => 5];
    errCode(api('POST', '/teacher-attendance/scan', $in, $t), 403, 'outside_allowed_time');
    status(api('PUT', "/r/attendance_stations/$sid", ['allowed_from' => null, 'allowed_to' => null], login('admin')), 200);
    errCode(api('POST', '/teacher-attendance/scan', ['code' => $code], $t), 422, 'location_required');
    $other = date('N') % 7 + 1;
    status(api('PUT', "/r/attendance_stations/$sid", ['allowed_days' => (string)$other], login('admin')), 200);
    errCode(api('POST', '/teacher-attendance/scan', $in, $t), 403, 'outside_allowed_days');
});

test('teacher attendance: access control for stations and listings', function ($i) {
    [$sid, $code] = mkStation($i);
    foreach (['teacher1', 'student1'] as $u) {
        errCode(api('POST', '/r/attendance_stations', ['name' => 'x', 'lat' => 1, 'lng' => 1], login($u)), 403, 'module_disabled');
    }
    errCode(api('GET', "/stations/$sid/qr", [], login('coord')), 403, 'module_disabled');
    $t = login('teacher1');
    status(api('POST', '/teacher-attendance/scan', ['code' => $code, 'lat' => 33.6844, 'lng' => 73.0479, 'accuracy' => 5], $t), 200);
    status(api('POST', '/teacher-attendance/scan', ['code' => $code, 'lat' => 33.6844, 'lng' => 73.0479, 'accuracy' => 5], login('teacher2')), 200);
    eq(1, count(status(api('GET', '/teacher-attendance', [], $t), 200)->data()['data']), 'teacher sees only own');
    eq(2, count(status(api('GET', '/teacher-attendance', [], login('coord')), 200)->data()['data']), 'coordinator sees all');
    $svg = status(api('GET', "/stations/$sid/qr", [], login('admin')), 200)->data()['svg'];
    ok(str_starts_with($svg, '<svg') && strlen($svg) > 1000, 'QR svg rendered');
});
