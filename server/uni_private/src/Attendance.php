<?php
declare(strict_types=1);

namespace Uni;

/** Student attendance via short-lived signed QR tokens shown on the teacher's phone. */
final class AttendanceSvc
{
    public static function session(int $id): array
    {
        $s = Db::one('SELECT s.*, sub.name AS subject_name, sub.code AS subject_code, c.class_id, c.section_id, cl.name AS class_name
                      FROM attendance_sessions s JOIN courses c ON c.id=s.course_id JOIN subjects sub ON sub.id=c.subject_id JOIN classes cl ON cl.id=c.class_id WHERE s.id=?', [$id]);
        if (!$s) {
            throw new ApiException(404, 'Attendance session not found', 'not_found');
        }
        return $s;
    }

    /** Owner teacher, or staff with student_attendance.manage. */
    public static function authorise(AuthUser $u, array $session, bool $write = true): void
    {
        if ($u->is('teacher') && $u->teacherId() === (int)$session['teacher_id']) {
            return;
        }
        Perm::need($u, $write ? 'student_attendance.manage' : 'student_attendance.view');
    }

    public static function isEnrolled(int $studentId, array $course): bool
    {
        $sql = "SELECT e.id FROM enrollments e WHERE e.student_id=? AND e.class_id=? AND e.status='enrolled'";
        $p = [$studentId, $course['class_id']];
        if (!empty($course['section_id'])) {
            $sql .= ' AND e.section_id=?';
            $p[] = $course['section_id'];
        }
        return (bool)Db::val($sql . ' LIMIT 1', $p);
    }

    public static function enrolledStudents(array $course): array
    {
        $sql = "SELECT s.id, s.reg_no, u.full_name, s.user_id FROM enrollments e JOIN students s ON s.id=e.student_id JOIN users u ON u.id=s.user_id WHERE e.class_id=? AND e.status='enrolled'";
        $p = [$course['class_id']];
        if (!empty($course['section_id'])) {
            $sql .= ' AND e.section_id=?';
            $p[] = $course['section_id'];
        }
        return Db::all($sql . ' ORDER BY s.reg_no', $p);
    }

    public static function start(AuthUser $u, array $d): array
    {
        $tid = $u->requireTeacher();
        Perm::need($u, 'student_attendance.create');
        $courseId = (int)$d['course_id'];
        if (!Db::val('SELECT id FROM teacher_assignments WHERE teacher_id=? AND course_id=?', [$tid, $courseId])) {
            throw new ApiException(403, 'You are not assigned to this course.', 'not_assigned');
        }
        $course = Db::one("SELECT * FROM courses WHERE id=? AND status='active'", [$courseId]);
        if (!$course) {
            throw new ApiException(404, 'Course not found', 'not_found');
        }
        $active = Db::one("SELECT id, lecture_date FROM attendance_sessions WHERE teacher_id=? AND course_id=? AND status='active'", [$tid, $courseId]);
        if ($active) {
            if ($active['lecture_date'] === Util::today()) {
                return ['session' => self::session((int)$active['id']), 'resumed' => true];
            }
            self::closeSession((int)$active['id']); // stale session from an earlier day
        }
        $refresh = max(10, min(120, (int)($d['refresh_seconds'] ?? Settings::get('qr_refresh_seconds'))));
        $expiry = max($refresh, min(60, (int)($d['expiry_seconds'] ?? Settings::get('qr_expiry_seconds'))));
        $expiry = max(30, $expiry);
        $loc = !empty($d['require_location']) && isset($d['lat'], $d['lng']);
        $id = Db::insert('attendance_sessions', [
            'course_id' => $courseId, 'teacher_id' => $tid, 'lecture_date' => Util::today(), 'started_at' => Util::now(), 'status' => 'active',
            'qr_secret' => Util::token(32), 'refresh_seconds' => $refresh, 'expiry_seconds' => $expiry,
            'late_after_minutes' => (int)($d['late_after_minutes'] ?? Settings::get('attendance_late_minutes')),
            'require_location' => $loc ? 1 : 0, 'lat' => $loc ? (float)$d['lat'] : null, 'lng' => $loc ? (float)$d['lng'] : null,
            'radius_m' => $loc ? (int)($d['radius_m'] ?? 150) : null, 'topic' => $d['topic'] ?? null,
        ]);
        Audit::log($u->id, 'attendance_session_started', 'attendance_session', $id);
        return ['session' => self::session($id), 'resumed' => false];
    }

    public static function qr(AuthUser $u, int $sid): array
    {
        $s = self::session($sid);
        self::authorise($u, $s);
        if ($s['status'] !== 'active') {
            throw new ApiException(409, 'Session is closed.', 'session_closed');
        }
        RateLimit::hit('qr:' . $sid, 90, 600);
        $exp = time() + (int)$s['expiry_seconds'];
        $jti = Util::token(16);
        Db::insert('attendance_qr_tokens', ['session_id' => $sid, 'jti' => $jti, 'issued_at' => Util::now(), 'expires_at' => date('Y-m-d H:i:s', $exp)]);
        Db::delete('attendance_qr_tokens', 'session_id=? AND expires_at < ?', [$sid, date('Y-m-d H:i:s', time() - 300)]);
        return [
            'token' => QrTokens::issue($sid, $s['qr_secret'], $jti, $exp), 'expires_at' => $exp, 'expires_in' => (int)$s['expiry_seconds'],
            'refresh_seconds' => (int)$s['refresh_seconds'], 'server_time' => time(),
        ];
    }

    public static function scan(AuthUser $u, string $token, ?string $deviceUid, ?float $lat, ?float $lng): array
    {
        $studentId = $u->requireStudent();
        Perm::need($u, 'student_attendance.create');
        RateLimit::hit('scan:' . $u->id, 30, 300);
        $p = QrTokens::parse($token);
        $s = $p ? Db::one('SELECT * FROM attendance_sessions WHERE id=?', [$p['sid']]) : null;
        if (!$p || !$s || !QrTokens::verifySignature($p, $s['qr_secret'])) {
            throw new ApiException(400, 'Invalid attendance QR code.', 'invalid_token');
        }
        if ($p['exp'] < time()) {
            throw new ApiException(410, 'QR code has expired. Scan the latest code on the teacher\'s screen.', 'token_expired');
        }
        $row = Db::one('SELECT id, expires_at FROM attendance_qr_tokens WHERE jti=? AND session_id=?', [$p['jti'], $s['id']]);
        if (!$row || $row['expires_at'] < Util::now()) {
            throw new ApiException(410, 'QR code has expired. Scan the latest code on the teacher\'s screen.', 'token_expired');
        }
        if ($s['status'] !== 'active') {
            throw new ApiException(409, 'Attendance session has ended.', 'session_closed');
        }
        $course = Db::one('SELECT * FROM courses WHERE id=?', [$s['course_id']]);
        if (!self::isEnrolled($studentId, $course)) {
            throw new ApiException(403, 'You are not enrolled in this class.', 'not_enrolled');
        }
        if ($s['require_location']) {
            if ($lat === null || $lng === null) {
                throw new ApiException(422, 'Location is required for this session.', 'location_required');
            }
            if (Util::haversine((float)$s['lat'], (float)$s['lng'], $lat, $lng) > (int)$s['radius_m']) {
                throw new ApiException(403, 'You are not in the classroom area.', 'outside_location');
            }
        }
        // Prefer the device recorded server-side at login over a client-supplied value.
        if ($u->deviceId) {
            $deviceUid = (string)(Db::val('SELECT device_uid FROM devices WHERE id=?', [$u->deviceId]) ?: $deviceUid);
        }
        $minutes = (time() - strtotime($s['started_at'])) / 60;
        $status = $minutes > (int)$s['late_after_minutes'] ? 'late' : 'present';
        try {
            Db::tx(function () use ($s, $studentId, $status, $p, $deviceUid, $lat, $lng) {
                if (Db::val('SELECT id FROM student_attendance WHERE session_id=? AND student_id=?', [$s['id'], $studentId])) {
                    throw new ApiException(409, 'Your attendance is already recorded.', 'already_marked');
                }
                if ($deviceUid && Db::val('SELECT id FROM student_attendance WHERE session_id=? AND device_uid=?', [$s['id'], $deviceUid])) {
                    throw new ApiException(403, 'This device was already used to mark attendance for another student.', 'device_already_used');
                }
                Db::insert('student_attendance', [
                    'session_id' => $s['id'], 'student_id' => $studentId, 'status' => $status, 'method' => 'qr', 'marked_at' => Util::now(),
                    'token_jti' => $p['jti'], 'device_uid' => $deviceUid ?: null, 'lat' => $lat, 'lng' => $lng,
                ]);
            });
        } catch (\PDOException $e) {
            if (Db::isDuplicate($e)) {
                throw new ApiException(409, 'Your attendance is already recorded.', 'already_marked');
            }
            throw $e;
        }
        $subject = (string)Db::val('SELECT sub.name FROM courses c JOIN subjects sub ON sub.id=c.subject_id WHERE c.id=?', [$s['course_id']]);
        Notifier::toUsers([$u->id], 'Attendance recorded', "You were marked $status in $subject.", 'attendance_recorded', ['session_id' => (int)$s['id']], 'student_attendance.view');
        return ['status' => $status, 'subject' => $subject, 'marked_at' => Util::now()];
    }

    public static function closeSession(int $sid): array
    {
        $s = self::session($sid);
        $course = Db::one('SELECT * FROM courses WHERE id=?', [$s['course_id']]);
        $absent = 0;
        $excused = 0;
        Db::tx(function () use ($s, $course, $sid, &$absent, &$excused) {
            foreach (self::enrolledStudents($course) as $st) {
                if (Db::val('SELECT id FROM student_attendance WHERE session_id=? AND student_id=?', [$sid, $st['id']])) {
                    continue;
                }
                $leave = Db::val("SELECT id FROM leave_applications WHERE user_id=? AND status='approved' AND ? BETWEEN from_date AND to_date", [$st['user_id'], $s['lecture_date']]);
                Db::insert('student_attendance', ['session_id' => $sid, 'student_id' => $st['id'], 'status' => $leave ? 'excused' : 'absent', 'method' => 'auto', 'marked_at' => Util::now(), 'note' => $leave ? 'Approved leave' : null]);
                $leave ? $excused++ : $absent++;
            }
            Db::update('attendance_sessions', ['status' => 'closed', 'ended_at' => Util::now()], "id=? AND status='active'", [$sid]);
            Db::delete('attendance_qr_tokens', 'session_id=?', [$sid]);
        });
        return ['absent' => $absent, 'excused' => $excused] + self::stats($sid);
    }

    public static function stats(int $sid): array
    {
        $s = self::session($sid);
        $course = Db::one('SELECT * FROM courses WHERE id=?', [$s['course_id']]);
        $counts = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];
        foreach (Db::all('SELECT status, COUNT(*) AS n FROM student_attendance WHERE session_id=? GROUP BY status', [$sid]) as $r) {
            $counts[$r['status']] = (int)$r['n'];
        }
        $total = count(self::enrolledStudents($course));
        $marked = array_sum($counts);
        return ['total' => $total, 'counts' => $counts, 'not_marked' => max(0, $total - $marked), 'status' => $s['status']];
    }

    public static function live(AuthUser $u, int $sid): array
    {
        $s = self::session($sid);
        self::authorise($u, $s, false);
        $recent = Db::all('SELECT st.reg_no, u.full_name, sa.status, sa.marked_at FROM student_attendance sa JOIN students st ON st.id=sa.student_id JOIN users u ON u.id=st.user_id WHERE sa.session_id=? ORDER BY sa.marked_at DESC, sa.id DESC LIMIT 50', [$sid]);
        return self::stats($sid) + ['recent' => $recent, 'session' => $s];
    }

    public static function roster(AuthUser $u, int $sid): array
    {
        $s = self::session($sid);
        self::authorise($u, $s, false);
        $rows = Db::all(
            'SELECT st.id AS student_id, st.reg_no, u.full_name, sa.status, sa.method FROM enrollments e JOIN students st ON st.id=e.student_id JOIN users u ON u.id=st.user_id
             LEFT JOIN student_attendance sa ON sa.student_id=st.id AND sa.session_id=? WHERE e.class_id=? AND e.status=\'enrolled\'' . ($s['section_id'] ? ' AND e.section_id=' . (int)$s['section_id'] : '') . ' ORDER BY st.reg_no',
            [$sid, $s['class_id']]
        );
        return ['session' => $s, 'students' => $rows];
    }

    public static function mark(AuthUser $u, int $sid, int $studentId, string $status, ?string $note): array
    {
        $s = self::session($sid);
        self::authorise($u, $s);
        $course = Db::one('SELECT * FROM courses WHERE id=?', [$s['course_id']]);
        if (!self::isEnrolled($studentId, $course)) {
            throw new ApiException(422, 'Student is not enrolled in this course.', 'not_enrolled');
        }
        Db::upsert('student_attendance', ['session_id' => $sid, 'student_id' => $studentId, 'status' => $status, 'method' => 'manual', 'marked_at' => Util::now(), 'marked_by' => $u->id, 'note' => $note], ['session_id', 'student_id'], ['status', 'method', 'marked_at', 'marked_by', 'note']);
        Audit::log($u->id, 'attendance_manual_mark', 'attendance_session', $sid, ['student_id' => $studentId, 'status' => $status]);
        return self::stats($sid);
    }

    /** attended = present + late; excused days are excluded from the denominator. */
    public static function percent(int $present, int $late, int $absent, int $excused): ?float
    {
        $counted = $present + $late + $absent;
        return $counted > 0 ? round(($present + $late) * 100 / $counted, 2) : null;
    }

    public static function studentSummary(int $studentId): array
    {
        $rows = Db::all(
            'SELECT c.id AS course_id, sub.name AS subject, sub.code, sa.status, COUNT(*) AS n FROM student_attendance sa
             JOIN attendance_sessions s ON s.id=sa.session_id JOIN courses c ON c.id=s.course_id JOIN subjects sub ON sub.id=c.subject_id
             WHERE sa.student_id=? GROUP BY c.id, sub.name, sub.code, sa.status',
            [$studentId]
        );
        $by = [];
        $tot = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];
        foreach ($rows as $r) {
            $by[$r['course_id']] ??= ['course_id' => (int)$r['course_id'], 'subject' => $r['subject'], 'code' => $r['code'], 'present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];
            $by[$r['course_id']][$r['status']] = (int)$r['n'];
            $tot[$r['status']] += (int)$r['n'];
        }
        $min = (float)Settings::get('min_attendance_percent');
        $subjects = array_values(array_map(function ($s) use ($min) {
            $s['percentage'] = self::percent($s['present'], $s['late'], $s['absent'], $s['excused']);
            $s['below_minimum'] = $s['percentage'] !== null && $s['percentage'] < $min;
            return $s;
        }, $by));
        $overall = self::percent($tot['present'], $tot['late'], $tot['absent'], $tot['excused']);
        return ['overall_percentage' => $overall, 'minimum_required' => $min, 'totals' => $tot, 'subjects' => $subjects];
    }
}

/** Teacher check-in / check-out via permanent station QR + GPS geofence. */
final class TeacherAttSvc
{
    private static function audit(?int $uid, ?int $station, string $action, string $result, ?string $reason, array $in, ?float $dist = null): void
    {
        Db::insert('attendance_audit', [
            'user_id' => $uid, 'station_id' => $station, 'action' => $action, 'result' => $result, 'reason' => $reason,
            'lat' => $in['lat'] ?? null, 'lng' => $in['lng'] ?? null, 'accuracy' => $in['accuracy'] ?? null, 'distance' => $dist,
            'device_uid' => isset($in['device_uid']) ? substr((string)$in['device_uid'], 0, 100) : null, 'ip' => Util::ip(), 'created_at' => Util::now(),
        ]);
    }

    private static function reject(?int $uid, ?int $station, string $action, array $in, int $status, string $code, string $msg, ?float $dist = null): never
    {
        self::audit($uid, $station, $action, 'rejected', $code, $in, $dist);
        throw new ApiException($status, $msg, $code, $dist !== null ? ['distance_m' => round($dist, 1)] : []);
    }

    /** @param array{code:string,lat?:mixed,lng?:mixed,accuracy?:mixed,device_id?:mixed,mock?:mixed,action?:string} $in */
    public static function scan(AuthUser $u, array $in): array
    {
        $action = in_array($in['action'] ?? 'auto', ['auto', 'check_in', 'check_out'], true) ? ($in['action'] ?? 'auto') : 'auto';
        $log = ['lat' => isset($in['lat']) && is_numeric($in['lat']) ? (float)$in['lat'] : null, 'lng' => isset($in['lng']) && is_numeric($in['lng']) ? (float)$in['lng'] : null,
            'accuracy' => isset($in['accuracy']) && is_numeric($in['accuracy']) ? (float)$in['accuracy'] : null, 'device_uid' => $in['device_id'] ?? null];
        if (!$u->is('teacher') || !($tid = $u->teacherId())) {
            self::reject($u->id, null, $action, $log, 403, 'not_teacher', 'Only teachers can use station attendance.');
        }
        Perm::need($u, 'teacher_attendance.create');
        RateLimit::hit('tscan:' . $u->id, 20, 300);
        $teacher = Db::one('SELECT status FROM teachers WHERE id=?', [$tid]);
        if (!$teacher || $teacher['status'] !== 'active') {
            self::reject($u->id, null, $action, $log, 403, 'teacher_inactive', 'Your teacher profile is not active.');
        }
        $code = QrTokens::parseStation((string)($in['code'] ?? ''));
        $st = $code ? Db::one('SELECT * FROM attendance_stations WHERE code=?', [$code]) : null;
        if (!$st) {
            self::reject($u->id, null, $action, $log, 400, 'invalid_station_code', 'Invalid or replaced station QR code.');
        }
        $sid = (int)$st['id'];
        if ($st['status'] !== 'active') {
            self::reject($u->id, $sid, $action, $log, 403, 'station_inactive', 'This attendance station is inactive.');
        }
        $nowT = date('H:i:s');
        if (!in_array((string)Util::dayOfWeek(Util::today()), explode(',', $st['allowed_days']), true)) {
            self::reject($u->id, $sid, $action, $log, 403, 'outside_allowed_days', 'Attendance is not allowed at this station today.');
        }
        if (($st['allowed_from'] && $nowT < $st['allowed_from']) || ($st['allowed_to'] && $nowT > $st['allowed_to'])) {
            self::reject($u->id, $sid, $action, $log, 403, 'outside_allowed_time', 'Attendance is not allowed at this time.');
        }
        if ($log['lat'] === null || $log['lng'] === null || abs($log['lat']) > 90 || abs($log['lng']) > 180) {
            self::reject($u->id, $sid, $action, $log, 422, 'location_required', 'Valid GPS location is required.');
        }
        $dist = Util::haversine((float)$st['lat'], (float)$st['lng'], $log['lat'], $log['lng']);
        $flags = [];
        if (!empty($in['mock']) && filter_var($in['mock'], FILTER_VALIDATE_BOOLEAN)) {
            if (Settings::get('reject_mock_location') === '1') {
                self::reject($u->id, $sid, $action, $log, 403, 'mock_location', 'Mock/fake GPS location detected.', $dist);
            }
            $flags[] = 'mock_location';
        }
        if ($log['accuracy'] !== null && $log['accuracy'] > (int)$st['max_accuracy_m']) {
            $flags[] = 'low_accuracy';
        }
        if ($dist > (int)$st['radius_m']) {
            if ($st['outside_policy'] === 'reject') {
                self::reject($u->id, $sid, $action, $log, 403, 'outside_geofence', sprintf('You are %d m from the station (allowed %d m).', (int)round($dist), (int)$st['radius_m']), $dist);
            }
            $flags[] = 'outside_geofence';
        }
        // Heuristics: impossible travel between two accepted scans, device shared by several teachers on the same day.
        $last = Db::one('SELECT a.lat, a.lng, a.created_at FROM attendance_audit a WHERE a.user_id=? AND a.result<>\'rejected\' AND a.lat IS NOT NULL ORDER BY a.id DESC LIMIT 1', [$u->id]);
        if ($last && ($dt = time() - strtotime($last['created_at'])) > 0 && $dt < 7200) {
            $kmh = (Util::haversine((float)$last['lat'], (float)$last['lng'], $log['lat'], $log['lng']) / 1000) / ($dt / 3600);
            if ($kmh > (float)Settings::get('impossible_travel_kmh') && $dt > 60) {
                $flags[] = 'impossible_travel';
            }
        }
        if ($log['device_uid'] && Db::val('SELECT a.id FROM attendance_audit a WHERE a.device_uid=? AND a.user_id<>? AND a.result<>\'rejected\' AND a.created_at >= ? LIMIT 1', [$log['device_uid'], $u->id, Util::today() . ' 00:00:00'])) {
            $flags[] = 'shared_device';
        }
        $today = Util::today();
        $rec = Db::one('SELECT * FROM teacher_attendance WHERE teacher_id=? AND attendance_date=?', [$tid, $today]);
        if ($action === 'auto') {
            $action = !$rec ? 'check_in' : ($rec['check_out_time'] === null ? 'check_out' : 'check_out_done');
        }
        if ($action === 'check_in') {
            if ($rec) {
                self::reject($u->id, $sid, 'check_in', $log, 409, 'duplicate_check_in', 'You have already checked in today.', $dist);
            }
            $status = $nowT > Settings::get('teacher_late_after') . ':00' ? 'late' : 'present';
            try {
                Db::insert('teacher_attendance', [
                    'teacher_id' => $tid, 'station_id' => $sid, 'attendance_date' => $today, 'check_in_time' => Util::now(), 'status' => $status,
                    'in_lat' => $log['lat'], 'in_lng' => $log['lng'], 'in_accuracy' => $log['accuracy'], 'in_distance' => round($dist, 2), 'in_device_uid' => $log['device_uid'],
                    'verification_status' => $flags ? 'flagged' : 'verified', 'flags' => $flags ? implode(',', $flags) : null,
                ]);
            } catch (\PDOException $e) {
                if (Db::isDuplicate($e)) {
                    self::reject($u->id, $sid, 'check_in', $log, 409, 'duplicate_check_in', 'You have already checked in today.', $dist);
                }
                throw $e;
            }
            self::audit($u->id, $sid, 'check_in', $flags ? 'flagged' : 'accepted', $flags ? implode(',', $flags) : null, $log, $dist);
            return ['action' => 'check_in', 'status' => $status, 'time' => Util::now(), 'distance_m' => round($dist, 1), 'verification_status' => $flags ? 'flagged' : 'verified', 'flags' => $flags, 'station' => $st['name']];
        }
        if (!$rec) {
            self::reject($u->id, $sid, 'check_out', $log, 409, 'check_in_required', 'You must check in before checking out.', $dist);
        }
        if ($rec['check_out_time'] !== null) {
            self::reject($u->id, $sid, 'check_out', $log, 409, 'duplicate_check_out', 'You have already checked out today.', $dist);
        }
        $all = array_unique(array_filter(array_merge(explode(',', (string)$rec['flags']), $flags)));
        Db::update('teacher_attendance', [
            'check_out_time' => Util::now(), 'out_lat' => $log['lat'], 'out_lng' => $log['lng'], 'out_accuracy' => $log['accuracy'], 'out_distance' => round($dist, 2),
            'out_device_uid' => $log['device_uid'], 'verification_status' => $all ? 'flagged' : 'verified', 'flags' => $all ? implode(',', $all) : null,
        ], 'id=? AND check_out_time IS NULL', [$rec['id']]);
        self::audit($u->id, $sid, 'check_out', $flags ? 'flagged' : 'accepted', $flags ? implode(',', $flags) : null, $log, $dist);
        return ['action' => 'check_out', 'status' => $rec['status'], 'time' => Util::now(), 'distance_m' => round($dist, 1), 'verification_status' => $all ? 'flagged' : 'verified', 'flags' => array_values($all), 'station' => $st['name']];
    }

    public static function newStationCode(): string
    {
        return Util::token(16);
    }
}
