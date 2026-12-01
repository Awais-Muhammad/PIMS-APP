<?php
declare(strict_types=1);

namespace Uni;

/** Courses, student QR attendance, teacher station attendance, stations, timetables. */
final class AcademicCtl
{
    private static function staffView(AuthUser $u): bool
    {
        return $u->is('super_admin', 'coordinator') || $u->can('timetable.manage');
    }

    /** Courses relevant to the logged-in teacher (assigned) or student (their class/section). */
    public static function myCourses(AuthUser $u): array
    {
        $base = 'SELECT c.id, sub.code, sub.name AS subject, sub.credit_hours, cl.name AS class_name, sec.name AS section_name, c.class_id, c.section_id
                 FROM courses c JOIN subjects sub ON sub.id=c.subject_id JOIN classes cl ON cl.id=c.class_id LEFT JOIN sections sec ON sec.id=c.section_id';
        if ($u->is('teacher')) {
            return Db::all($base . " JOIN teacher_assignments ta ON ta.course_id=c.id WHERE ta.teacher_id=? AND c.status='active' ORDER BY sub.name", [$u->requireTeacher()]);
        }
        if ($u->is('student')) {
            $e = TimetableSvc::enrollmentOf($u->requireStudent());
            if (!$e) {
                return [];
            }
            $rows = Db::all($base . " WHERE c.class_id=? AND (c.section_id IS NULL OR c.section_id=?) AND c.status='active' ORDER BY sub.name", [$e['class_id'], (int)($e['section_id'] ?? 0)]);
            foreach ($rows as &$r) {
                $r['teachers'] = implode(', ', array_column(Db::all('SELECT u.full_name FROM teacher_assignments ta JOIN teachers t ON t.id=ta.teacher_id JOIN users u ON u.id=t.user_id WHERE ta.course_id=?', [$r['id']]), 'full_name'));
            }
            return $rows;
        }
        throw new ApiException(403, 'Courses list is for teachers and students.', 'role_forbidden');
    }

    public static function courseAccess(AuthUser $u, int $courseId): array
    {
        $c = Db::one('SELECT * FROM courses WHERE id=?', [$courseId]);
        if (!$c) {
            throw new ApiException(404, 'Course not found', 'not_found');
        }
        if ($u->is('teacher') && Db::val('SELECT id FROM teacher_assignments WHERE teacher_id=? AND course_id=?', [$u->teacherId() ?? 0, $courseId])) {
            return $c;
        }
        if ($u->is('student') && ($sid = $u->studentId()) && AttendanceSvc::isEnrolled($sid, $c)) {
            return $c;
        }
        Perm::need($u, 'students.view');
        return $c;
    }

    private static function ttVisible(AuthUser $u, array $tt): bool
    {
        if (self::staffView($u)) {
            return true;
        }
        if ($tt['status'] !== 'published') {
            return false;
        }
        if ($u->is('student')) {
            $e = TimetableSvc::enrollmentOf($u->requireStudent());
            return $e && (int)$e['class_id'] === (int)$tt['class_id'] && ($tt['section_id'] === null || (int)$tt['section_id'] === (int)($e['section_id'] ?? 0));
        }
        if ($u->is('teacher')) {
            return (bool)Db::val('SELECT id FROM timetable_entries WHERE timetable_id=? AND teacher_id=? LIMIT 1', [$tt['id'], $u->teacherId() ?? 0]);
        }
        return false;
    }

    private static function tt(int $id): array
    {
        $t = Db::one('SELECT t.*, c.name AS class_name, sec.name AS section_name, sem.name AS semester_name FROM timetables t JOIN classes c ON c.id=t.class_id LEFT JOIN sections sec ON sec.id=t.section_id JOIN semesters sem ON sem.id=t.semester_id WHERE t.id=?', [$id]);
        if (!$t) {
            throw new ApiException(404, 'Timetable not found', 'not_found');
        }
        return $t;
    }

    private static function entryRules(): array
    {
        return ['day_of_week' => 'int|min:1|max:7', 'start_time' => 'time', 'end_time' => 'time', 'period_id' => 'nullable|int', 'course_id' => 'int', 'teacher_id' => 'int', 'classroom_id' => 'nullable|int', 'note' => 'nullable|string|max:190'];
    }

    public static function routes(Router $r): void
    {
        $r->get('/me/courses', fn(Request $q) => ['data' => self::myCourses(Auth::require($q))]);
        $r->get('/courses/{id}/students', function (Request $q, array $p) {
            $u = Auth::require($q);
            $c = self::courseAccess($u, (int)$p['id']);
            if ($u->is('student')) {
                throw new ApiException(403, 'Not allowed', 'role_forbidden');
            }
            return ['data' => AttendanceSvc::enrolledStudents($c)];
        });

        // ---------- student attendance (dynamic QR) ----------
        $r->post('/attendance/sessions', function (Request $q) {
            $u = Auth::require($q);
            $u->requireTeacher();
            Perm::need($u, 'student_attendance.create');
            $v = Validator::check($q->body, ['course_id' => 'required|int', 'refresh_seconds' => 'nullable|int', 'expiry_seconds' => 'nullable|int', 'late_after_minutes' => 'nullable|int|min:0|max:240',
                'require_location' => 'nullable|bool', 'lat' => 'nullable|numeric|min:-90|max:90', 'lng' => 'nullable|numeric|min:-180|max:180', 'radius_m' => 'nullable|int|min:10|max:2000', 'topic' => 'nullable|string|max:190']);
            $res = AttendanceSvc::start($u, $v);
            return Response::json($res, $res['resumed'] ? 200 : 201);
        });
        $r->get('/attendance/sessions', function (Request $q) {
            $u = Auth::require($q);
            Perm::need($u, 'student_attendance.view');
            $w = [];
            $p = [];
            if ($u->is('teacher')) {
                $w[] = 's.teacher_id=?';
                $p[] = $u->requireTeacher();
            } elseif ($u->is('student')) {
                throw new ApiException(403, 'Use /me/attendance', 'role_forbidden');
            }
            foreach (['course_id' => 's.course_id', 'status' => 's.status', 'date' => 's.lecture_date'] as $k => $col) {
                if (($v = $q->input($k)) !== null && $v !== '') {
                    $w[] = "$col=?";
                    $p[] = $v;
                }
            }
            $rows = Db::all('SELECT s.id, s.course_id, s.lecture_date, s.started_at, s.ended_at, s.status, s.topic, sub.name AS subject FROM attendance_sessions s JOIN courses c ON c.id=s.course_id JOIN subjects sub ON sub.id=c.subject_id'
                . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY s.id DESC LIMIT 100', $p);
            return ['data' => $rows];
        });
        $r->get('/attendance/sessions/{id}/qr', fn(Request $q, array $p) => AttendanceSvc::qr(Auth::require($q), (int)$p['id']));
        $r->get('/attendance/sessions/{id}/live', fn(Request $q, array $p) => AttendanceSvc::live(Auth::require($q), (int)$p['id']));
        $r->get('/attendance/sessions/{id}/roster', fn(Request $q, array $p) => AttendanceSvc::roster(Auth::require($q), (int)$p['id']));
        $r->post('/attendance/sessions/{id}/close', function (Request $q, array $p) {
            $u = Auth::require($q);
            AttendanceSvc::authorise($u, AttendanceSvc::session((int)$p['id']));
            return AttendanceSvc::closeSession((int)$p['id']);
        });
        $r->post('/attendance/sessions/{id}/mark', function (Request $q, array $p) {
            $u = Auth::require($q);
            AttendanceSvc::authorise($u, AttendanceSvc::session((int)$p['id']));
            $v = Validator::check($q->body, ['student_id' => 'required|int', 'status' => 'required|string|in:present,absent,late,excused', 'note' => 'nullable|string|max:190']);
            return AttendanceSvc::mark($u, (int)$p['id'], $v['student_id'], $v['status'], $v['note'] ?? null);
        });
        $r->post('/attendance/scan', function (Request $q) {
            $u = Auth::require($q);
            $u->requireStudent();
            $v = Validator::check($q->body, ['token' => 'required|string|max:300', 'device_id' => 'nullable|string|max:100', 'lat' => 'nullable|numeric|min:-90|max:90', 'lng' => 'nullable|numeric|min:-180|max:180']);
            return AttendanceSvc::scan($u, $v['token'], $v['device_id'] ?? null, isset($v['lat']) ? (float)$v['lat'] : null, isset($v['lng']) ? (float)$v['lng'] : null);
        });
        $r->get('/me/attendance', function (Request $q) {
            $u = Auth::require($q);
            Perm::need($u, 'student_attendance.view');
            $sid = $u->requireStudent();
            $recent = Db::all('SELECT s.lecture_date, sub.name AS subject, sa.status, sa.marked_at FROM student_attendance sa JOIN attendance_sessions s ON s.id=sa.session_id JOIN courses c ON c.id=s.course_id JOIN subjects sub ON sub.id=c.subject_id WHERE sa.student_id=? ORDER BY s.lecture_date DESC, sa.id DESC LIMIT 60', [$sid]);
            return AttendanceSvc::studentSummary($sid) + ['recent' => $recent];
        });

        // ---------- teacher attendance (permanent QR + GPS) ----------
        $r->post('/teacher-attendance/scan', function (Request $q) {
            $u = Auth::require($q);
            $res = TeacherAttSvc::scan($u, $q->body);
            return $res;
        });
        $r->get('/teacher-attendance/me', function (Request $q) {
            $u = Auth::require($q);
            Perm::need($u, 'teacher_attendance.view');
            $tid = $u->requireTeacher();
            $from = (string)$q->input('from', date('Y-m-01'));
            $to = (string)$q->input('to', date('Y-m-t'));
            $rows = Db::all('SELECT ta.attendance_date, ta.check_in_time, ta.check_out_time, ta.status, ta.verification_status, ta.flags, st.name AS station FROM teacher_attendance ta JOIN attendance_stations st ON st.id=ta.station_id WHERE ta.teacher_id=? AND ta.attendance_date BETWEEN ? AND ? ORDER BY ta.attendance_date DESC', [$tid, $from, $to]);
            $today = array_values(array_filter($rows, fn($x) => $x['attendance_date'] === Util::today()))[0] ?? null;
            return ['data' => $rows, 'today' => $today];
        });
        $r->get('/teacher-attendance', function (Request $q) {
            $u = Auth::require($q);
            Perm::need($u, 'teacher_attendance.view');
            $w = ['ta.attendance_date BETWEEN ? AND ?'];
            $p = [(string)$q->input('from', Util::today()), (string)$q->input('to', Util::today())];
            if ($u->is('teacher')) {
                $w[] = 'ta.teacher_id=?';
                $p[] = $u->requireTeacher();
            } elseif ($tid = (int)$q->input('teacher_id', 0)) {
                $w[] = 'ta.teacher_id=?';
                $p[] = $tid;
            }
            if ($q->input('flagged')) {
                $w[] = "ta.verification_status='flagged'";
            }
            return ['data' => Db::all('SELECT ta.id, ta.attendance_date, t.employee_no, u.full_name, st.name AS station, ta.check_in_time, ta.check_out_time, ta.status, ta.in_distance, ta.in_accuracy, ta.verification_status, ta.flags
                FROM teacher_attendance ta JOIN teachers t ON t.id=ta.teacher_id JOIN users u ON u.id=t.user_id JOIN attendance_stations st ON st.id=ta.station_id WHERE ' . implode(' AND ', $w) . ' ORDER BY ta.attendance_date DESC, ta.check_in_time DESC LIMIT 500', $p)];
        });
        $r->get('/teacher-attendance/audit', function (Request $q) {
            Perm::need(Auth::require($q), 'teacher_attendance.manage');
            return ['data' => Db::all('SELECT a.*, u.full_name FROM attendance_audit a LEFT JOIN users u ON u.id=a.user_id ORDER BY a.id DESC LIMIT 200')];
        });
        $r->get('/stations/{id}/qr', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'qr_stations.view');
            $s = Db::one('SELECT id, name, code FROM attendance_stations WHERE id=?', [(int)$p['id']]);
            if (!$s) {
                throw new ApiException(404, 'Station not found', 'not_found');
            }
            $payload = QrTokens::stationPayload($s['code']);
            return ['station' => $s['name'], 'payload' => $payload, 'svg' => Qr::svg($payload, 8, 4, 'Q')];
        });
        $r->post('/stations/{id}/replace-code', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'qr_stations.manage');
            $n = Db::update('attendance_stations', ['code' => TeacherAttSvc::newStationCode(), 'replaced_at' => Util::now()], 'id=?', [(int)$p['id']]);
            if (!$n) {
                throw new ApiException(404, 'Station not found', 'not_found');
            }
            Audit::log($u->id, 'station_code_replaced', 'attendance_station', $p['id']);
            return ['ok' => true, 'message' => 'The old printed QR no longer works. Print the new one.'];
        });

        // ---------- timetables ----------
        $r->get('/timetables', function (Request $q) {
            $u = Auth::require($q);
            Perm::need($u, 'timetable.view');
            $w = [];
            $p = [];
            foreach (['class_id', 'status', 'semester_id'] as $c) {
                if (($v = $q->input($c)) !== null && $v !== '') {
                    $w[] = "t.$c=?";
                    $p[] = $v;
                }
            }
            $rows = Db::all('SELECT t.*, c.name AS class_name, sec.name AS section_name FROM timetables t JOIN classes c ON c.id=t.class_id LEFT JOIN sections sec ON sec.id=t.section_id' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY t.id DESC LIMIT 200', $p);
            return ['data' => array_values(array_filter($rows, fn($t) => self::ttVisible($u, $t)))];
        });
        $r->post('/timetables', function (Request $q) {
            $u = Auth::require($q);
            Perm::need($u, 'timetable.create');
            $v = Validator::check($q->body, ['class_id' => 'required|int', 'section_id' => 'nullable|int', 'name' => 'required|string|max:150']);
            $class = Db::one('SELECT semester_id FROM classes WHERE id=?', [$v['class_id']]);
            if (!$class) {
                throw new ApiException(422, 'Class not found', 'validation_failed');
            }
            if (!empty($v['section_id']) && (int)Db::val('SELECT class_id FROM sections WHERE id=?', [$v['section_id']]) !== (int)$v['class_id']) {
                throw new ApiException(422, 'Section does not belong to the class.', 'validation_failed');
            }
            $id = Db::insert('timetables', ['class_id' => $v['class_id'], 'section_id' => $v['section_id'] ?? null, 'semester_id' => $class['semester_id'], 'name' => $v['name'], 'status' => 'draft', 'version' => 0, 'created_by' => $u->id, 'created_at' => Util::now(), 'updated_at' => Util::now()]);
            Audit::log($u->id, 'timetable_created', 'timetable', $id);
            return Response::json(self::tt($id), 201);
        });
        $r->get('/timetables/{id}', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'timetable.view');
            $t = self::tt((int)$p['id']);
            if (!self::ttVisible($u, $t)) {
                throw new ApiException(403, 'You cannot view this timetable.', 'permission_denied');
            }
            return $t + ['entries' => TimetableSvc::entries((int)$p['id']), 'working_days' => TimetableSvc::workingDays()];
        });
        $r->put('/timetables/{id}', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'timetable.edit');
            $v = Validator::check($q->body, ['name' => 'string|max:150'], true);
            Db::update('timetables', $v + ['updated_at' => Util::now()], 'id=?', [(int)$p['id']]);
            return self::tt((int)$p['id']);
        });
        $r->delete('/timetables/{id}', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'timetable.delete');
            $t = self::tt((int)$p['id']);
            if ($t['status'] === 'published') {
                throw new ApiException(409, 'Unpublish the timetable before deleting it.', 'timetable_published');
            }
            Db::delete('timetables', 'id=?', [$t['id']]);
            Audit::log($u->id, 'timetable_deleted', 'timetable', $t['id']);
            return ['deleted' => true];
        });
        $r->post('/timetables/{id}/entries', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'timetable.create');
            $d = Validator::check($q->body, self::entryRules() + ['day_of_week' => 'required|int|min:1|max:7'], false);
            $res = TimetableSvc::saveEntry((int)$p['id'], $d, $u->id);
            return Response::json($res, 201);
        });
        $r->post('/timetables/{id}/check', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'timetable.edit');
            $tt = self::tt((int)$p['id']);
            $d = Validator::check($q->body, self::entryRules(), true);
            $e = TimetableSvc::normalizeEntry($d, !empty($q->body['entry_id']) ? Db::one('SELECT * FROM timetable_entries WHERE id=?', [(int)$q->body['entry_id']]) : null);
            return TimetableSvc::check($tt, $e, !empty($q->body['entry_id']) ? (int)$q->body['entry_id'] : null);
        });
        $r->put('/timetable-entries/{id}', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'timetable.edit');
            $e = Db::one('SELECT timetable_id FROM timetable_entries WHERE id=?', [(int)$p['id']]);
            if (!$e) {
                throw new ApiException(404, 'Entry not found', 'not_found');
            }
            return TimetableSvc::saveEntry((int)$e['timetable_id'], Validator::check($q->body, self::entryRules(), true), $u->id, (int)$p['id']);
        });
        $r->delete('/timetable-entries/{id}', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'timetable.edit');
            TimetableSvc::deleteEntry((int)$p['id'], $u->id);
            return ['deleted' => true];
        });
        $r->post('/timetables/{id}/publish', fn(Request $q, array $p) => TimetableSvc::publish((int)$p['id'], Auth::require($q)));
        $r->post('/timetables/{id}/unpublish', function (Request $q, array $p) {
            TimetableSvc::unpublish((int)$p['id'], Auth::require($q));
            return ['ok' => true];
        });
        $r->post('/timetables/{id}/share', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'timetable.publish');
            $t = self::tt((int)$p['id']);
            if ($t['status'] !== 'published') {
                throw new ApiException(409, 'Publish the timetable first.', 'not_published');
            }
            return ['notified' => TimetableSvc::notify($t, TimetableSvc::entries((int)$t['id']), 'timetable_published', 'Timetable', $t['name'] . ' timetable is available.')];
        });
        foreach (['cancel', 'reschedule'] as $act) {
            $r->post('/timetable-entries/{id}/' . $act, function (Request $q, array $p) use ($act) {
                $u = Auth::require($q);
                Perm::need($u, 'timetable.edit');
                $v = Validator::check($q->body, ['date' => 'required|date', 'note' => 'nullable|string|max:190', 'new_start' => 'nullable|time', 'new_end' => 'nullable|time', 'new_classroom_id' => 'nullable|int']);
                return TimetableSvc::addException((int)$p['id'], $v['date'], $act, $v, $u->id);
            });
        }
        $r->get('/timetables/{id}/export', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'timetable.export');
            $t = self::tt((int)$p['id']);
            if (!self::ttVisible($u, $t)) {
                throw new ApiException(403, 'You cannot view this timetable.', 'permission_denied');
            }
            $days = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
            $rows = array_map(fn($e) => [$days[$e['day_of_week']], substr($e['start_time'], 0, 5) . ' - ' . substr($e['end_time'], 0, 5), $e['subject_code'] . ' ' . $e['subject_name'], $e['teacher_name'], $e['room_name'] ?? '-'], TimetableSvc::entries((int)$t['id']));
            $title = 'Timetable ' . $t['class_name'] . ($t['section_name'] ? ' ' . $t['section_name'] : '');
            return Export::table((string)$q->input('format', 'pdf'), $title, ['Day', 'Time', 'Subject', 'Teacher', 'Room'], $rows, [1.2, 1.3, 3, 2.2, 1]);
        });
        $r->get('/me/timetable', function (Request $q) {
            $u = Auth::require($q);
            Perm::need($u, 'timetable.view');
            return TimetableSvc::forUser($u, $q->input('from'), $q->input('to'));
        });
    }
}
