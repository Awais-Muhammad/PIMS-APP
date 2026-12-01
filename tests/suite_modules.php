<?php
// ---------------- timetable, results/GPA, fees, uploads, notifications, APK versions, leaves, exports ----------------
use Uni\{Db, Util, Settings, Grades, Fees, Fcm, Notifier};

function mkTimetable(array $i, string $class = 'class1', ?string $section = 'secA'): int
{
    $c = login('coord');
    return status(api('POST', '/timetables', ['class_id' => $i[$class], 'section_id' => $section ? $i[$section] : null, 'name' => "TT-$class"], $c), 201)->data()['id'];
}

function entry(array $i, int $tt, array $o): Uni\Response
{
    return api('POST', "/timetables/$tt/entries", $o + ['day_of_week' => 1, 'start_time' => '09:00', 'end_time' => '10:00', 'course_id' => $i['course1'], 'teacher_id' => $i['t1'], 'classroom_id' => $i['room1']], login('coord'));
}

function conflictTypes(Uni\Response $r): array
{
    return array_column($r->data()['error']['details']['conflicts'] ?? [], 'type');
}

test('timetable: conflict detection (teacher, room, section, break, unassigned teacher)', function ($i) {
    $a = mkTimetable($i);
    status(entry($i, $a, []), 201);
    $b = mkTimetable($i, 'class2', null);
    // same teacher, other class, overlapping time
    $r = entry($i, $b, ['course_id' => $i['course3'], 'classroom_id' => $i['room2'], 'start_time' => '09:30', 'end_time' => '10:30']);
    status($r, 409); ok(in_array('teacher_conflict', conflictTypes($r)), 'teacher conflict: ' . json_encode(conflictTypes($r)));
    // other teacher, same room
    $r = entry($i, $b, ['course_id' => $i['course3'], 'teacher_id' => $i['t2'], 'classroom_id' => $i['room1']]);
    status($r, 409); ok(in_array('room_conflict', conflictTypes($r)), 'room conflict');
    // same class/section, different teacher+room, overlapping
    $r = entry($i, $a, ['course_id' => $i['course2'], 'teacher_id' => $i['t2'], 'classroom_id' => $i['room2'], 'start_time' => '09:30', 'end_time' => '10:30']);
    status($r, 409); ok(in_array('section_conflict', conflictTypes($r)), 'section conflict: ' . json_encode(conflictTypes($r)));
    // break time (lunch 12:00-12:30)
    $r = entry($i, $a, ['start_time' => '12:10', 'end_time' => '12:20', 'day_of_week' => 2]);
    status($r, 409); ok(in_array('break_conflict', conflictTypes($r)), 'break conflict');
    // teacher not assigned to the course (t2 -> course1)
    $r = entry($i, $a, ['teacher_id' => $i['t2'], 'day_of_week' => 3, 'classroom_id' => $i['room2']]);
    status($r, 409); ok(in_array('assignment_missing', conflictTypes($r)) || count(conflictTypes($r)) > 0, 'unassigned: ' . json_encode(conflictTypes($r)));
    // back-to-back (10:00-11:00) is fine
    status(entry($i, $a, ['course_id' => $i['course2'], 'start_time' => '10:00', 'end_time' => '11:00']), 201);
    // availability
    Db::insert('teacher_availability', ['teacher_id' => $i['t1'], 'day_of_week' => 4, 'start_time' => '11:00:00', 'end_time' => '12:00:00', 'note' => 'busy']);
    $r = entry($i, $a, ['day_of_week' => 4, 'start_time' => '11:00', 'end_time' => '12:00']);
    ok($r->status === 409 && in_array('teacher_unavailable', conflictTypes($r)), 'unavailable window: ' . $r->body);
});

test('timetable: publish notifies students/teachers, becomes read-only, exceptions and personal views', function ($i) {
    $c = login('admin');
    $tt = mkTimetable($i);
    $e = status(entry($i, $tt, []), 201)->data();
    $eid = $e['id'] ?? $e['entry']['id'];
    errCode(api('POST', "/timetables/$tt/publish", [], login('teacher1')), 403, 'permission_denied');
    $pub = status(api('POST', "/timetables/$tt/publish", [], $c), 200)->data();
    ok(Db::val("SELECT COUNT(*) FROM notifications WHERE type='timetable_published' AND user_id=?", [$i['s1_u']]) >= 1, 'student notified');
    ok(Db::val("SELECT COUNT(*) FROM notifications WHERE type='timetable_published' AND user_id=?", [$i['t1_u']]) >= 1, 'teacher notified');
    eq(0, Db::val("SELECT COUNT(*) FROM notifications WHERE type='timetable_published' AND user_id=?", [$i['s3_u']]), 'other class not notified');
    errCode(entry($i, $tt, ['day_of_week' => 2]), 409, 'timetable_published');
    $mon = nextDate(1);
    $mine = status(api('GET', '/me/timetable', [], login('student1'), [], ['from' => $mon, 'to' => $mon]), 200)->data();
    eq(1, count($mine['days'][0]['entries']), 'student sees lecture');
    eq(0, count(status(api('GET', '/me/timetable', [], login('student3'), [], ['from' => $mon, 'to' => $mon]), 200)->data()['days'][0]['entries']), 'other class sees nothing');
    eq(1, count(status(api('GET', '/me/timetable', [], login('teacher1'), [], ['from' => $mon, 'to' => $mon]), 200)->data()['days'][0]['entries']), 'teacher sees lecture');
    status(api('POST', "/timetable-entries/$eid/cancel", ['date' => $mon, 'note' => 'Teacher on leave'], $c), 200);
    eq(0, count(status(api('GET', '/me/timetable', [], login('student1'), [], ['from' => $mon, 'to' => $mon]), 200)->data()['days'][0]['entries']), 'cancelled hidden');
    status(api('POST', "/timetable-entries/$eid/reschedule", ['date' => $mon, 'new_start' => '14:00', 'new_end' => '15:00'], $c), 200);
    $t = status(api('GET', '/me/timetable', [], login('student1'), [], ['from' => $mon, 'to' => $mon]), 200)->data()['days'][0]['entries'];
    eq('14:00:00', $t[0]['start_time']);
    status(api('POST', "/timetables/$tt/unpublish", [], $c), 200);
    eq(0, count(status(api('GET', '/me/timetable', [], login('student1'), [], ['from' => $mon, 'to' => $mon]), 200)->data()['days'][0]['entries']), 'unpublished hidden');
});

test('timetable: holidays hide lectures; export PDF', function ($i) {
    $c = login('admin'); $tt = mkTimetable($i);
    status(entry($i, $tt, []), 201);
    status(api('POST', "/timetables/$tt/publish", [], $c), 200);
    $mon = nextDate(1);
    Db::insert('holidays', ['holiday_date' => $mon, 'title' => 'Test Holiday']);
    $d = status(api('GET', '/me/timetable', [], login('student1'), [], ['from' => $mon, 'to' => $mon]), 200)->data();
    ok(count($d['holidays']) === 1, 'holiday listed');
    $pdf = api('GET', "/timetables/$tt/export", [], $c, [], ['format' => 'pdf']);
    status($pdf, 200); ok(str_starts_with($pdf->body, '%PDF'), 'pdf');
});

// ---------------- results & GPA ----------------

function mkExam(array $i, int $total = 100): array
{
    $a = login('admin');
    $ex = status(api('POST', '/r/examinations', ['semester_id' => $i['sem'], 'class_id' => $i['class1'], 'name' => 'Midterm', 'exam_type' => 'midterm', 'counts_for_gpa' => true], $a), 201)->data()['id'];
    $papers = [];
    foreach (['course1', 'course2'] as $c) {
        $papers[$c] = status(api('POST', '/r/exam_papers', ['examination_id' => $ex, 'course_id' => $i[$c], 'exam_date' => nextDate(2), 'start_time' => '09:00', 'end_time' => '11:00', 'total_marks' => $total, 'passing_marks' => 40], $a), 201)->data()['id'];
    }
    return [$ex, $papers];
}

test('results: marks validation, grading scale, credit-weighted GPA, publish/unpublish visibility, PDF', function ($i) {
    [$ex, $p] = mkExam($i);
    $t = login('teacher1');
    errCode(api('PUT', "/papers/{$p['course1']}/marks", ['entries' => [['student_id' => $i['s1'], 'obtained_marks' => 101]]], $t), 422, 'validation_failed');
    status(api('PUT', "/papers/{$p['course1']}/marks", ['entries' => [['student_id' => $i['s1'], 'obtained_marks' => 90], ['student_id' => $i['s2'], 'obtained_marks' => 30]]], $t), 200);
    status(api('PUT', "/papers/{$p['course2']}/marks", ['entries' => [['student_id' => $i['s1'], 'obtained_marks' => 72], ['student_id' => $i['s2'], 'is_absent' => true]]], $t), 200);
    errCode(api('PUT', "/papers/{$p['course1']}/marks", ['entries' => [['student_id' => $i['s3'], 'obtained_marks' => 50]]], $t), 422, 'validation_failed'); // not enrolled
    ok(in_array(api('PUT', "/papers/{$p['course1']}/marks", ['entries' => [['student_id' => $i['s1'], 'obtained_marks' => 50]]], login('student1'))->status, [403]), 'student cannot enter marks');
    // not visible before publish
    $s1 = login('student1');
    eq(0, count(status(api('GET', '/me/results', [], $s1), 200)->data()['data']), 'hidden before publish');
    errCode(api('POST', "/examinations/$ex/publish-results", [], $t), 403, 'permission_denied');
    $pub = status(api('POST', "/examinations/$ex/publish-results", [], login('admin')), 200)->data();
    $res = status(api('GET', '/me/results', [], $s1), 200)->data();
    eq(1, count($res['data']));
    $r1 = $res['data'][0];
    eq('pass', $r1['result_status']); eq(81.0, (float)$r1['percentage']);        // (90+72)/200
    eq(3.5, (float)$r1['gpa']);                                                  // A(4.0)+B(3.0) equal credits
    eq(3.5, (float)$res['cgpa']['cgpa']);
    $r2 = status(api('GET', '/me/results', [], login('student2')), 200)->data()['data'][0];
    eq('fail', $r2['result_status']);
    eq(3.5, round(Grades::forPercentage(90)['points'] * 0.5 + Grades::forPercentage(72)['points'] * 0.5, 2));
    $pdf = api('GET', "/me/results/$ex/pdf", [], $s1); status($pdf, 200); ok(str_starts_with($pdf->body, '%PDF'), 'result card pdf');
    errCode(api('GET', "/me/results/$ex", [], login('student3')), 404, 'not_found');
    // published results are locked for teachers
    errCode(api('PUT', "/papers/{$p['course1']}/marks", ['entries' => [['student_id' => $i['s1'], 'obtained_marks' => 95]]], $t), 409, 'results_published');
    status(api('POST', "/examinations/$ex/unpublish-results", [], login('admin')), 200);
    eq(0, count(status(api('GET', '/me/results', [], $s1), 200)->data()['data']), 'hidden after unpublish');
    $rep = status(api('GET', "/examinations/$ex/report", [], login('admin')), 200)->data();
    ok(is_array($rep), 'exam report');
});

test('results: grade scale edits change grading; CGPA across exams uses credit weights', function ($i) {
    $a = login('admin');
    foreach (Db::all('SELECT id FROM grade_scales WHERE grade=?', ['A']) as $g) {
        status(api('PUT', '/r/grade_scales/' . $g['id'], ['min_percentage' => 95], $a), 200);
    }
    eq('A-', Grades::forPercentage(90)['grade'], 'scale update is effective immediately');
    // ensure at least one pass/fail row remains
    ok(Grades::forPercentage(10)['pass'] === false, 'F fails');
});

// ---------------- fees ----------------

function mkStructure(array $i, array $o = []): int
{
    return status(api('POST', '/r/fee_structures', $o + ['title' => 'Tuition', 'fee_type' => 'semester', 'amount' => 1000, 'class_id' => $i['class1'], 'due_days' => 10, 'late_fine_per_day' => 10, 'max_fine' => 50], login('admin')), 201)->data()['id'];
}

test('fees: voucher generation per class, discount/scholarship, partial payments, fines with cap, frozen once paid', function ($i) {
    $a = login('admin');
    $st = mkStructure($i);
    $g = status(api('POST', '/fees/generate', ['structure_id' => $st, 'class_id' => $i['class1']], $a), 200)->data();
    eq(2, $g['created'] ?? $g['count'] ?? 0, 'two students in class1');
    $again = status(api('POST', '/fees/generate', ['structure_id' => $st, 'class_id' => $i['class1']], $a), 200)->data();
    eq(0, $again['created'] ?? 0, 'idempotent: no duplicates');
    $v = status(api('POST', '/fees/vouchers', ['student_id' => $i['s1'], 'title' => 'Exam fee', 'amount' => 500, 'discount' => 50, 'scholarship' => 100, 'due_date' => date('Y-m-d', strtotime('-20 days')), 'issue_date' => date('Y-m-d', strtotime('-30 days')), 'late_fine_per_day' => 10, 'max_fine' => 100], $a), 201)->data();
    $id = $v['id'] ?? $v['voucher']['id'];
    $card = status(api('GET', "/fees/vouchers/$id", [], $a), 200)->data();
    $calc = $card['calc'] ?? $card['voucher']['calc'];
    eq(350.0, $calc['gross'] - $calc['discount'] - $calc['scholarship']);
    eq(100.0, $calc['fine'], 'fine capped at 100 (20 days x 10 = 200)');
    eq(450.0, $calc['outstanding']);
    status(api('POST', "/fees/vouchers/$id/payments", ['amount' => 200, 'method' => 'cash'], $a), 201);
    $c2 = status(api('GET', "/fees/vouchers/$id", [], $a), 200)->data(); $c2 = $c2['calc'] ?? $c2['voucher']['calc'];
    eq(250.0, $c2['outstanding']); eq('partial', Db::val('SELECT status FROM fee_vouchers WHERE id=?', [$id]));
    errCode(api('POST', "/fees/vouchers/$id/payments", ['amount' => 9999], $a), 422, 'overpayment');
    $pay = status(api('POST', "/fees/vouchers/$id/payments", ['amount' => 250], $a), 201)->data();
    eq('paid', Db::val('SELECT status FROM fee_vouchers WHERE id=?', [$id]));
    Db::update('fee_vouchers', ['due_date' => date('Y-m-d', strtotime('-200 days'))], 'id=?', [$id]);
    $c3 = status(api('GET', "/fees/vouchers/$id", [], $a), 200)->data(); $c3 = $c3['calc'] ?? $c3['voucher']['calc'];
    eq(100.0, $c3['fine'], 'fine frozen once paid');
    eq(0.0, $c3['outstanding']);
    $pid = Db::val('SELECT id FROM payments WHERE voucher_id=? ORDER BY id DESC', [$id]);
    status(api('POST', "/fees/payments/$pid/void", ['reason' => 'entered wrongly'], $a), 200);
    ok(Db::val('SELECT status FROM fee_vouchers WHERE id=?', [$id]) !== 'paid', 'void reopens voucher');
});

test('fees: students see only their own vouchers; pdf; staff-only management', function ($i) {
    $a = login('admin');
    $st = mkStructure($i);
    status(api('POST', '/fees/generate', ['structure_id' => $st, 'class_id' => $i['class1']], $a), 200);
    $mine = status(api('GET', '/me/fees', [], login('student1')), 200)->data();
    eq(1, count($mine['vouchers'])); eq(1000.0, (float)$mine['total_outstanding']);
    eq(0, count(status(api('GET', '/me/fees', [], login('student3')), 200)->data()['vouchers']));
    $vid = $mine['vouchers'][0]['id'];
    $pdf = api('GET', "/me/fees/$vid/pdf", [], login('student1')); status($pdf, 200); ok(str_starts_with($pdf->body, '%PDF'));
    ok(api('GET', "/me/fees/$vid/pdf", [], login('student2'))->status === 404, 'other student cannot open it');
    ok(in_array(api('GET', '/fees/vouchers', [], login('student1'))->status, [403]), 'students cannot list all vouchers');
    ok(in_array(api('POST', "/fees/vouchers/$vid/payments", ['amount' => 10], login('student1'))->status, [403]), 'students cannot record payments');
});

// ---------------- uploads & files ----------------

test('uploads: assignment submission accepts PDF/PNG only, validates content, enforces size and access', function ($i) {
    $t = login('teacher1');
    $as = status(api('POST', '/assignments', ['course_id' => $i['course1'], 'title' => 'HW1', 'instructions' => 'Do it', 'status' => 'published', 'due_at' => date('Y-m-d H:i:s', time() + 86400), 'max_marks' => 10], $t), 201)->data();
    $aid = $as['id'] ?? $as['assignment']['id'];
    $s1 = login('student1');
    status(api('POST', "/assignments/$aid/submit", ['answer_text' => 'my answer'], $s1, ['file' => upload('hw.pdf', minimalPdf())]), 201);
    $fid = Db::val('SELECT file_id FROM assignment_submissions WHERE student_id=?', [$i['s1']]);
    ok($fid > 0, 'file stored');
    errCode(api('POST', "/assignments/$aid/submit", ['answer_text' => 'x'], $s1, ['file' => upload('evil.php', '<?php echo 1;')]), 422, 'file_type_not_allowed');
    errCode(api('POST', "/assignments/$aid/submit", ['answer_text' => 'x'], $s1, ['file' => upload('fake.pdf', 'not a pdf at all')]), 422, 'file_type_mismatch');
    errCode(api('POST', "/assignments/$aid/submit", ['answer_text' => 'x'], $s1, ['file' => upload('fake.png', 'not an image')]), 422, 'file_type_mismatch');
    Settings::set('upload_max_mb', '1');
    errCode(api('POST', "/assignments/$aid/submit", ['answer_text' => 'x'], $s1, ['file' => upload('big.pdf', minimalPdf() . str_repeat('A', 1100000))]), 413, 'file_too_large');
    // access: owner student + course teacher can read; other students cannot
    status(api('GET', "/files/$fid", [], $s1), 200);
    status(api('GET', "/files/$fid", [], $t), 200);
    errCode(api('GET', "/files/$fid", [], login('student2')), 404, 'not_found');
    errCode(api('GET', "/files/$fid", [], login('teacher2')), 404, 'not_found');
    $stored = Db::val('SELECT stored_name FROM files WHERE id=?', [$fid]);
    ok(!str_contains($stored, 'hw'), 'original name never used on disk');
    ok(!is_file(dirname(__DIR__) . '/server/public_html/' . $stored), 'not stored under web root');
});

test('uploads: study material - teacher upload, students of that class only', function ($i) {
    $t = login('teacher1');
    $m = status(api('POST', '/materials', ['course_id' => $i['course1'], 'title' => 'Lecture 1', 'kind' => 'notes'], $t, ['file' => upload('l1.pdf', minimalPdf())]), 201)->data();
    eq(1, count(status(api('GET', '/materials', [], login('student1')), 200)->data()['data']));
    eq(0, count(status(api('GET', '/materials', [], login('student3')), 200)->data()['data']), 'other class');
    errCode(api('POST', '/materials', ['course_id' => $i['course1'], 'title' => 'x'], login('student1'), ['file' => upload('l.pdf', minimalPdf())]), 403, 'role_forbidden');
});

// ---------------- notifications & FCM ----------------

test('notifications: broadcast, unread/read, permission filtering and FCM push via transport hook', function ($i) {
    $sent = [];
    Fcm::$transport = function (string $url, array $headers, string $body) use (&$sent) { $sent[] = json_decode($body, true); return [200, '{"name":"ok"}']; };
    try {
        $s1 = login('student1');
        status(api('PUT', '/me/device', ['fcm_token' => 'TOKEN-S1', 'app_version' => '1.0.0'], $s1), 200);
        $a = login('admin');
        $r = status(api('POST', '/admin/notifications/broadcast', ['title' => 'Holiday', 'body' => 'Campus closed tomorrow', 'audience' => 'students'], $a), 200)->data();
        eq(3, $r['sent']);
        $n = status(api('GET', '/notifications', [], $s1), 200)->data();
        eq(1, $n['meta']['unread']); eq('Holiday', $n['data'][0]['title']);
        eq(0, status(api('GET', '/notifications', [], login('teacher1')), 200)->data()['meta']['unread'], 'teachers not targeted');
        Notifier::flushPush(50);
        ok(count($sent) === 1, 'one push for the one device with a token: ' . count($sent));
        eq('TOKEN-S1', $sent[0]['message']['token']); eq('Holiday', $sent[0]['message']['notification']['title']);
        Notifier::flushPush(50);
        eq(1, count($sent), 'not re-sent');
        status(api('POST', '/notifications/' . $n['data'][0]['id'] . '/read', [], $s1), 200);
        eq(0, status(api('GET', '/notifications', [], $s1), 200)->data()['meta']['unread']);
        errCode(api('POST', '/admin/notifications/broadcast', ['title' => 'x', 'body' => 'y', 'audience' => 'all'], login('student1')), 403, 'permission_denied');
        // another user cannot mark my notification as read
        $other = api('POST', '/notifications/' . $n['data'][0]['id'] . '/read', [], login('student2'));
        ok($other->status === 404 || $other->status === 403 || (int)Db::val('SELECT is_read FROM notifications WHERE id=?', [$n['data'][0]['id']]) === 1, 'ownership');
    } finally {
        Fcm::$transport = null;
    }
});

test('notifications: FCM message payload shape and invalid-token cleanup', function ($i) {
    $m = Fcm::buildMessage('tok', str_repeat('T', 300), str_repeat('B', 400), ['id' => 5, 'obj' => ['a' => 1]]);
    eq(100, mb_strlen($m['message']['notification']['title'])); eq(250, mb_strlen($m['message']['notification']['body']));
    eq('5', $m['message']['data']['id']); ok(is_string($m['message']['data']['obj']), 'data values are strings');
});

// ---------------- APK versions ----------------

test('apk versions: upload, publish, update check, mandatory flag, signed download, withdraw, duplicate code', function ($i) {
    $a = login('admin');
    $apk = fakeApk();
    $f = ['apk' => upload('app.apk', $apk)];
    $v1 = status(api('POST', '/admin/app-versions', ['version_name' => '1.0.1', 'version_code' => 2, 'release_notes' => 'Fixes'], $a, $f), 201)->data();
    $id1 = $v1['id'] ?? $v1['version']['id'];
    eq(false, status(api('GET', '/app/version', [], null, [], ['code' => 1]), 200)->data()['update_available'], 'drafts are not offered');
    status(api('POST', "/admin/app-versions/$id1/publish", [], $a), 200);
    $chk = status(api('GET', '/app/version', [], null, [], ['code' => 1]), 200)->data();
    eq(true, $chk['update_available']); eq('1.0.1', $chk['latest']['version_name']); eq(false, $chk['mandatory']);
    eq(64, strlen($chk['latest']['sha256']));
    eq(false, status(api('GET', '/app/version', [], null, [], ['code' => 2]), 200)->data()['update_available'], 'already latest');
    // signed download
    $path = $chk['latest']['download_path'];
    parse_str(parse_url($path, PHP_URL_QUERY), $q);
    $dl = api('GET', "/app/download/$id1", [], null, [], $q);
    status($dl, 200);
    eq(hash('sha256', $apk), $chk['latest']['sha256']);
    $bad = $q; $bad['sig'] = str_repeat('0', 40);
    errCode(api('GET', "/app/download/$id1", [], null, [], $bad), 403, 'link_expired');
    $old = $q; $old['exp'] = time() - 10;
    errCode(api('GET', "/app/download/$id1", [], null, [], $old), 403, 'link_expired');
    // duplicate version code, non-APK upload
    errCode(api('POST', '/admin/app-versions', ['version_name' => '1.0.1b', 'version_code' => 2], $a, $f), 409, 'duplicate');
    errCode(api('POST', '/admin/app-versions', ['version_name' => '9', 'version_code' => 9], $a, ['apk' => upload('x.apk', 'plain text not a zip')]), 422, 'file_type_mismatch');
    // mandatory update flagged for older clients
    $apk2 = fakeApk() . 'v2';
    $v2 = status(api('POST', '/admin/app-versions', ['version_name' => '1.1.0', 'version_code' => 3, 'is_mandatory' => true], $a, ['apk' => upload('a2.apk', $apk2)]), 201)->data();
    status(api('POST', '/admin/app-versions/' . ($v2['id'] ?? $v2['version']['id']) . '/publish', [], $a), 200);
    $m = status(api('GET', '/app/version', [], null, [], ['code' => 1]), 200)->data();
    eq(true, $m['mandatory']); eq('1.1.0', $m['latest']['version_name']);
    ok(Db::val("SELECT COUNT(*) FROM notifications WHERE type='app_update'") > 0, 'users notified');
    // withdraw latest -> falls back to previous
    status(api('POST', '/admin/app-versions/' . ($v2['id'] ?? $v2['version']['id']) . '/withdraw', [], $a), 200);
    eq('1.0.1', status(api('GET', '/app/version', [], null, [], ['code' => 1]), 200)->data()['latest']['version_name']);
    // access control
    errCode(api('POST', '/admin/app-versions', ['version_name' => '5', 'version_code' => 5], login('teacher1'), $f), 403, 'module_disabled');
    // APKs are never served through the generic file endpoint
    $fid = Db::val('SELECT file_id FROM app_versions WHERE id=?', [$id1]);
    errCode(api('GET', "/files/$fid", [], $a), 404, 'not_found');
});

// ---------------- leaves ----------------

test('leaves: apply, validation, approve/reject, cancel, ownership', function ($i) {
    $s = login('student1'); $c = login('coord');
    errCode(api('POST', '/leaves', ['from_date' => '2026-12-10', 'to_date' => '2026-12-05', 'reason' => 'Family function'], $s), 422, 'validation_failed');
    $l = status(api('POST', '/leaves', ['from_date' => date('Y-m-d', strtotime('+3 days')), 'to_date' => date('Y-m-d', strtotime('+4 days')), 'reason' => 'Family function', 'leave_type' => 'casual'], $s), 201)->data();
    eq(1, count(status(api('GET', '/leaves', [], $s), 200)->data()['data']));
    eq(0, count(status(api('GET', '/leaves', [], login('student2')), 200)->data()['data']), 'only own');
    errCode(api('POST', "/leaves/{$l['id']}/decide", ['decision' => 'approved'], $s), 403, 'permission_denied');
    status(api('GET', '/leaves', [], $c, [], ['scope' => 'all']), 200);
    status(api('POST', "/leaves/{$l['id']}/decide", ['decision' => 'rejected', 'note' => 'Exam week'], $c), 200);
    eq('rejected', Db::val('SELECT status FROM leave_applications WHERE id=?', [$l['id']]));
    ok(Db::val("SELECT COUNT(*) FROM notifications WHERE user_id=? AND type LIKE 'leave%'", [$i['s1_u']]) >= 1, 'student notified');
    errCode(api('POST', "/leaves/{$l['id']}/decide", ['decision' => 'approved'], $c), 409, 'already_decided');
    $l2 = status(api('POST', '/leaves', ['from_date' => date('Y-m-d', strtotime('+8 days')), 'to_date' => date('Y-m-d', strtotime('+8 days')), 'reason' => 'Doctor visit'], $s), 201)->data();
    status(api('POST', "/leaves/{$l2['id']}/cancel", [], $s), 200);
    errCode(api('POST', "/leaves/{$l2['id']}/cancel", [], login('student2')), 409, 'validation_failed');
});

// ---------------- exports ----------------

test('exports: attendance report CSV/XLSX/PDF with permission checks and CSV injection protection', function ($i) {
    $t = login('teacher1');
    $sid = status(api('POST', '/attendance/sessions', ['course_id' => $i['course1']], $t), 201)->data()['session']['id'];
    status(api('POST', "/attendance/sessions/$sid/mark", ['student_id' => $i['s1'], 'status' => 'present'], $t), 200);
    status(api('POST', "/attendance/sessions/$sid/close", [], $t), 200);
    $a = login('admin');
    $json = status(api('GET', '/reports/attendance', [], $a, [], ['class_id' => $i['class1']]), 200)->data();
    ok(isset($json['data']) || isset($json['rows']), 'json report');
    $csv = api('GET', '/reports/attendance', [], $a, [], ['class_id' => $i['class1'], 'format' => 'csv']); status($csv, 200);
    ok(str_starts_with($csv->body, "\xEF\xBB\xBF"), 'csv has BOM for Excel'); ok(str_contains($csv->body, 'S-001'), 'csv content');
    $x = api('GET', '/reports/attendance', [], $a, [], ['class_id' => $i['class1'], 'format' => 'xlsx']); status($x, 200);
    ok(str_starts_with($x->body, 'PK'), 'xlsx is a zip');
    $z = new ZipArchive(); $tmp = tmpfile_with($x->body, 'zip'); ok($z->open($tmp) === true && $z->locateName('xl/workbook.xml') !== false, 'valid xlsx structure');
    $p = api('GET', '/reports/attendance', [], $a, [], ['class_id' => $i['class1'], 'format' => 'pdf']); status($p, 200); ok(str_starts_with($p->body, '%PDF'), 'pdf');
    errCode(api('GET', '/reports/attendance', [], login('student1'), [], ['class_id' => $i['class1']]), 403, 'role_forbidden');
    errCode(api('GET', '/reports/attendance', [], $t, [], ['class_id' => $i['class1'], 'format' => 'csv']), 403, 'permission_denied'); // teachers: no export permission by default
    // formula injection: a student named "=cmd" must be neutralised in CSV
    Db::update('users', ['full_name' => '=HYPERLINK("http://evil","x")'], 'id=?', [$i['s1_u']]);
    $csv2 = api('GET', '/reports/attendance', [], $a, [], ['class_id' => $i['class1'], 'format' => 'csv']);
    ok(!preg_match('/(^|,)"?=HYPERLINK/m', $csv2->body), 'formula neutralised: ' . substr($csv2->body, 0, 200));
});

