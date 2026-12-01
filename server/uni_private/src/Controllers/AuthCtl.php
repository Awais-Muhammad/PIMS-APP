<?php
declare(strict_types=1);

namespace Uni;

/** Server-driven navigation so permission changes alter the app menu without rebuilding the APK. */
final class Menu
{
    public static function build(AuthUser $u): array
    {
        $items = [];
        $add = function (string $key, string $title, string $icon, string $screen, ?string $perm) use (&$items, $u) {
            if ($perm === null || $u->can($perm)) {
                $items[] = ['key' => $key, 'title' => $title, 'icon' => $icon, 'screen' => $screen, 'permission' => $perm];
            }
        };
        if ($u->is('student')) {
            $add('my_timetable', 'My Timetable', 'calendar-clock', 'my_timetable', 'timetable.view');
            $add('scan_attendance', 'Scan Attendance', 'qrcode-scan', 'scan_attendance', 'student_attendance.create');
            $add('my_attendance', 'My Attendance', 'chart-donut', 'my_attendance', 'student_attendance.view');
            $add('assignments', 'Assignments', 'file-document-edit', 'assignments', 'assignments.view');
            $add('materials', 'Lecture Notes', 'book-open-variant', 'materials', 'assignments.view');
            $add('exams', 'Exam Schedule', 'clipboard-text-clock', 'exams_schedule', 'exams.view');
            $add('results', 'Results & GPA', 'school', 'results', 'results.view');
            $add('fees', 'Fees', 'cash', 'fees', 'fees.view');
            $add('leaves', 'Leave', 'calendar-remove', 'leaves', 'leaves.view');
        } elseif ($u->is('teacher')) {
            $add('start_attendance', 'Take Attendance', 'qrcode', 'teacher_courses', 'student_attendance.create');
            $add('station_scan', 'Check In / Out', 'map-marker-check', 'station_scan', 'teacher_attendance.create');
            $add('my_teacher_attendance', 'My Attendance', 'clock-check', 'my_teacher_attendance', 'teacher_attendance.view');
            $add('my_timetable', 'My Timetable', 'calendar-clock', 'my_timetable', 'timetable.view');
            $add('assignments', 'Assignments', 'file-document-edit', 'assignments', 'assignments.view');
            $add('materials', 'Lecture Notes', 'book-open-variant', 'materials', 'assignments.view');
            $add('marks', 'Enter Marks', 'pencil-box', 'marks', 'results.create');
            $add('leaves', 'Leave', 'calendar-remove', 'leaves', 'leaves.view');
        }
        // management tiles: staff roles, or anyone who was explicitly granted the module's "manage" action
        $staff = $u->is('super_admin', 'coordinator');
        $mgmt = function (string $key, string $title, string $icon, string $screen, string $module, string $action = 'view') use ($add, $u, $staff) {
            if ($u->can("$module.$action") && ($staff || $u->can("$module.manage"))) {
                $add($key, $title, $icon, $screen, "$module.$action");
            }
        };
        $mgmt('u_students', 'Students', 'account-school', 'users:student', 'students');
        $mgmt('u_teachers', 'Teachers', 'human-male-board', 'users:teacher', 'teachers');
        $mgmt('u_coordinators', 'Coordinators', 'account-tie', 'users:coordinator', 'coordinators');
        foreach (Resources::defs() as $name => $d) {
            if (in_array($name, ['students', 'teachers', 'announcements'], true)) {
                continue;
            }
            $mgmt('r_' . $name, $d['title'], 'folder-table', 'resource:' . $name, $d['module']);
        }
        $mgmt('timetable_manager', 'Timetables', 'calendar-edit', 'timetable_manager', 'timetable');
        $mgmt('announcements_admin', 'Announcements', 'bullhorn', 'resource:announcements', 'announcements');
        $mgmt('att_reports', 'Attendance Reports', 'chart-bar', 'reports', 'reports');
        $mgmt('teacher_att_admin', 'Teacher Attendance', 'clock-check', 'teacher_attendance_admin', 'teacher_attendance');
        $mgmt('results_admin', 'Results', 'school', 'results_admin', 'results');
        $mgmt('fees_admin', 'Fee Vouchers', 'cash-multiple', 'fees_admin', 'fees');
        $mgmt('leaves_admin', 'Leave Requests', 'calendar-check', 'leaves_admin', 'leaves', 'approve');
        $mgmt('broadcast', 'Send Notification', 'bell-plus', 'broadcast', 'notifications', 'create');
        $mgmt('devices', 'Devices & Sessions', 'cellphone-lock', 'devices', 'devices');
        $mgmt('backup', 'Backups', 'database-export', 'backups', 'backup');
        $mgmt('settings', 'System Settings', 'cog', 'settings', 'settings');
        $mgmt('audit', 'Audit Logs', 'text-box-search', 'audit', 'audit');
        $mgmt('apk', 'APK Versions', 'android', 'apk_versions', 'app_versions');
        if ($u->isSuper()) {
            $items[] = ['key' => 'permissions', 'title' => 'Roles & Permissions', 'icon' => 'shield-key', 'screen' => 'permissions', 'permission' => null];
        }
        return $items;
    }
}

final class Dashboard
{
    public static function forUser(AuthUser $u): array
    {
        $out = ['role' => $u->role, 'unread_notifications' => (int)Db::val('SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0', [$u->id])];
        $today = Util::today();
        if ($u->is('student') && ($sid = $u->studentId())) {
            $enr = TimetableSvc::enrollmentOf($sid);
            $out['attendance'] = Perm::can($u, 'student_attendance.view') ? AttendanceSvc::studentSummary($sid)['overall_percentage'] : null;
            $out['today_classes'] = $u->can('timetable.view') ? array_map(fn($e) => ['subject' => $e['subject_name'], 'start' => substr($e['start_time'], 0, 5), 'end' => substr($e['end_time'], 0, 5), 'room' => $e['room_name'], 'teacher' => $e['teacher_name']], TimetableSvc::effectiveForDate($today, null, $enr ?: ['class_id' => 0, 'section_id' => null])) : [];
            if ($u->can('assignments.view') && $enr) {
                $out['pending_assignments'] = (int)Db::val(
                    "SELECT COUNT(*) FROM assignments a JOIN courses c ON c.id=a.course_id WHERE a.status='published' AND a.due_at >= ? AND c.class_id=? AND (c.section_id IS NULL OR c.section_id=?)
                     AND NOT EXISTS (SELECT 1 FROM assignment_submissions s WHERE s.assignment_id=a.id AND s.student_id=?)",
                    [Util::now(), $enr['class_id'], (int)($enr['section_id'] ?? 0), $sid]
                );
            }
            if ($u->can('fees.view')) {
                $out['fees_outstanding'] = Fees::studentSummary($sid)['total_outstanding'];
            }
            $out['cgpa'] = $u->can('results.view') ? Grades::cgpa($sid)['cgpa'] : null;
        } elseif ($u->is('teacher') && ($tid = $u->teacherId())) {
            $out['today_classes'] = $u->can('timetable.view') ? array_map(fn($e) => ['subject' => $e['subject_name'], 'start' => substr($e['start_time'], 0, 5), 'end' => substr($e['end_time'], 0, 5), 'room' => $e['room_name'], 'course_id' => (int)$e['course_id']], TimetableSvc::effectiveForDate($today, $tid)) : [];
            $out['active_sessions'] = (int)Db::val("SELECT COUNT(*) FROM attendance_sessions WHERE teacher_id=? AND status='active'", [$tid]);
            $rec = Db::one('SELECT check_in_time, check_out_time, status FROM teacher_attendance WHERE teacher_id=? AND attendance_date=?', [$tid, $today]);
            $out['checked_in'] = $rec ? ['in' => $rec['check_in_time'], 'out' => $rec['check_out_time'], 'status' => $rec['status']] : null;
            $out['courses'] = (int)Db::val('SELECT COUNT(*) FROM teacher_assignments WHERE teacher_id=?', [$tid]);
        } else {
            $out['counts'] = [];
            foreach (['students' => 'students.view', 'teachers' => 'teachers.view'] as $t => $p) {
                if ($u->can($p)) {
                    $out['counts'][$t] = (int)Db::val("SELECT COUNT(*) FROM $t WHERE status='active'");
                }
            }
            if ($u->can('leaves.view')) {
                $out['pending_leaves'] = (int)Db::val("SELECT COUNT(*) FROM leave_applications WHERE status='pending'");
            }
            if ($u->can('teacher_attendance.view')) {
                $out['teachers_present_today'] = (int)Db::val('SELECT COUNT(*) FROM teacher_attendance WHERE attendance_date=?', [$today]);
                $out['flagged_today'] = (int)Db::val("SELECT COUNT(*) FROM teacher_attendance WHERE attendance_date=? AND verification_status='flagged'", [$today]);
            }
            if ($u->can('student_attendance.view')) {
                $out['attendance_sessions_today'] = (int)Db::val('SELECT COUNT(*) FROM attendance_sessions WHERE lecture_date=?', [$today]);
            }
            if ($u->can('fees.view')) {
                $out['unpaid_vouchers'] = (int)Db::val("SELECT COUNT(*) FROM fee_vouchers WHERE status IN ('unpaid','partial')");
            }
        }
        return $out;
    }
}

final class AuthCtl
{
    private static function signedUrl(int $id): string
    {
        $exp = time() + 3600;
        return '/app/download/' . $id . '?exp=' . $exp . '&sig=' . substr(hash_hmac('sha256', "dl|$id|$exp", Util::appKey()), 0, 40);
    }

    public static function latestVersion(int $currentCode): array
    {
        $latest = Db::one("SELECT * FROM app_versions WHERE status='published' AND file_id IS NOT NULL ORDER BY version_code DESC LIMIT 1");
        if (!$latest || (int)$latest['version_code'] <= $currentCode) {
            return ['update_available' => false, 'mandatory' => false, 'current_code' => $currentCode];
        }
        $mandatory = (bool)Db::val("SELECT 1 FROM app_versions WHERE status='published' AND is_mandatory=1 AND version_code > ? LIMIT 1", [$currentCode]);
        return [
            'update_available' => true, 'mandatory' => $mandatory, 'current_code' => $currentCode,
            'latest' => [
                'version_name' => $latest['version_name'], 'version_code' => (int)$latest['version_code'], 'release_notes' => $latest['release_notes'],
                'size_bytes' => $latest['size_bytes'] === null ? null : (int)$latest['size_bytes'], 'sha256' => $latest['sha256'],
                'published_at' => $latest['published_at'], 'download_path' => self::signedUrl((int)$latest['id']),
            ],
        ];
    }

    public static function routes(Router $r): void
    {
        $r->post('/auth/login', function (Request $q) {
            $v = Validator::check($q->body, ['username' => 'required|string|max:190', 'password' => 'required|string|max:200', 'device' => 'nullable|array']);
            return Auth::login($v['username'], $v['password'], $v['device'] ?? [], $q->ip, $q->ua);
        });
        $r->post('/auth/refresh', function (Request $q) {
            $v = Validator::check($q->body, ['refresh_token' => 'required|string|max:200']);
            return Auth::refresh($v['refresh_token'], $q->ip, $q->ua);
        });
        $r->post('/auth/logout', function (Request $q) {
            Auth::logout(Auth::require($q));
            return ['ok' => true];
        });
        $r->post('/auth/change-password', function (Request $q) {
            $u = Auth::require($q);
            $v = Validator::check($q->body, ['current_password' => 'required|string|max:200', 'new_password' => 'required|string|max:200']);
            $hash = (string)Db::val('SELECT password_hash FROM users WHERE id=?', [$u->id]);
            if (!Passwords::verify($v['current_password'], $hash)) {
                throw new ApiException(403, 'Current password is incorrect.', 'invalid_credentials');
            }
            Passwords::assertStrong($v['new_password']);
            Db::update('users', ['password_hash' => Passwords::hash($v['new_password']), 'must_change_password' => 0, 'updated_at' => Util::now()], 'id=?', [$u->id]);
            Db::update('user_sessions', ['revoked_at' => Util::now()], 'user_id=? AND id<>? AND revoked_at IS NULL', [$u->id, $u->sessionId]);
            Audit::log($u->id, 'password_changed', 'user', $u->id);
            return ['ok' => true];
        });
        $r->get('/auth/me', function (Request $q) {
            $u = Auth::require($q);
            return ['user' => Auth::publicUser($u->row), 'permissions' => Perm::effective($u)];
        });
        $r->get('/me/bootstrap', function (Request $q) {
            $u = Auth::require($q);
            $s = Settings::all();
            return [
                'user' => Auth::publicUser($u->row), 'permissions' => Perm::effective($u), 'menu' => Menu::build($u),
                'settings' => ['institution_name' => $s['institution_name'], 'min_attendance_percent' => $s['min_attendance_percent'], 'qr_refresh_seconds' => $s['qr_refresh_seconds']],
                'server_time' => time(),
            ];
        });
        $r->get('/me/permissions', function (Request $q) {
            $u = Auth::require($q);
            return ['permissions' => Perm::effective($u), 'menu' => Menu::build($u)];
        });
        $r->get('/me/dashboard', function (Request $q) {
            $u = Auth::require($q);
            Perm::need($u, 'dashboard.view');
            return Dashboard::forUser($u);
        });
        $r->put('/me/device', function (Request $q) {
            $u = Auth::require($q);
            $v = Validator::check($q->body, ['fcm_token' => 'nullable|string|max:512', 'app_version' => 'nullable|string|max:30']);
            if ($u->deviceId) {
                Db::update('devices', array_filter(['fcm_token' => $v['fcm_token'] ?? null, 'app_version' => $v['app_version'] ?? null, 'last_seen_at' => Util::now()], fn($x) => $x !== null), 'id=?', [$u->deviceId]);
            }
            return ['ok' => true];
        });
        $r->get('/me/profile', function (Request $q) {
            $u = Auth::require($q);
            $p = Auth::publicUser($u->row);
            if ($u->is('student')) {
                $p['profile'] = Db::one('SELECT s.reg_no, s.admission_date, s.guardian_name, s.guardian_phone, p.name AS program FROM students s JOIN programs p ON p.id=s.program_id WHERE s.user_id=?', [$u->id]);
                $e = TimetableSvc::enrollmentOf($u->requireStudent());
                $p['enrollment'] = $e ? Db::one('SELECT c.name AS class_name, sec.name AS section_name, sem.name AS semester FROM enrollments e JOIN classes c ON c.id=e.class_id LEFT JOIN sections sec ON sec.id=e.section_id JOIN semesters sem ON sem.id=e.semester_id WHERE e.id=?', [$e['id']]) : null;
            } elseif ($u->is('teacher')) {
                $p['profile'] = Db::one('SELECT t.employee_no, t.designation, t.qualification, d.name AS department FROM teachers t JOIN departments d ON d.id=t.department_id WHERE t.user_id=?', [$u->id]);
            }
            return $p;
        });

        // ---- notifications & announcements ----
        $r->get('/notifications', function (Request $q) {
            $u = Auth::require($q);
            $page = max(1, $q->int('page', 1));
            $per = max(1, min(100, $q->int('per_page', 30)));
            $w = 'user_id=?' . ($q->input('unread') ? ' AND is_read=0' : '');
            return [
                'data' => Db::all("SELECT id, title, body, type, data, is_read, created_at FROM notifications WHERE $w ORDER BY id DESC LIMIT $per OFFSET " . (($page - 1) * $per), [$u->id]),
                'meta' => ['page' => $page, 'per_page' => $per, 'unread' => (int)Db::val('SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0', [$u->id])],
            ];
        });
        $r->post('/notifications/read-all', function (Request $q) {
            $u = Auth::require($q);
            Db::update('notifications', ['is_read' => 1], 'user_id=? AND is_read=0', [$u->id]);
            return ['ok' => true];
        });
        $r->post('/notifications/{id}/read', function (Request $q, array $p) {
            $u = Auth::require($q);
            Db::update('notifications', ['is_read' => 1], 'id=? AND user_id=?', [(int)$p['id'], $u->id]);
            return ['ok' => true];
        });
        $r->get('/announcements', function (Request $q) {
            $u = Auth::require($q);
            Perm::need($u, 'announcements.view');
            $aud = ['all'];
            $classIds = [];
            if ($u->is('student')) {
                $aud[] = 'students';
                $e = TimetableSvc::enrollmentOf($u->requireStudent());
                $classIds = $e ? [(int)$e['class_id']] : [];
            } elseif ($u->is('teacher')) {
                $aud[] = 'teachers';
            } elseif ($u->is('coordinator')) {
                $aud[] = 'coordinators';
            } else {
                $aud = ['all', 'students', 'teachers', 'coordinators'];
            }
            $sql = "SELECT id, title, body, audience, class_id, publish_at, expires_at FROM announcements WHERE status='published' AND (expires_at IS NULL OR expires_at > ?) AND audience IN " . Db::in($aud);
            $p = array_merge([Util::now()], $aud);
            if (!$u->isSuper()) {
                $sql .= $classIds ? ' AND (class_id IS NULL OR class_id IN ' . Db::in($classIds) . ')' : ' AND class_id IS NULL';
                $p = array_merge($p, $classIds);
            }
            return ['data' => Db::all($sql . ' ORDER BY publish_at DESC, id DESC LIMIT 100', $p)];
        });

        // ---- public APK update check & signed download ----
        $r->get('/app/version', function (Request $q) {
            RateLimit::hit('appver:' . $q->ip, 120, 600);
            return self::latestVersion(max(0, $q->int('code', 0)));
        });
        $r->get('/app/download/{id}', function (Request $q, array $p) {
            $id = (int)$p['id'];
            $exp = (int)$q->input('exp', 0);
            $sig = (string)$q->input('sig', '');
            if ($exp < time() || !hash_equals(substr(hash_hmac('sha256', "dl|$id|$exp", Util::appKey()), 0, 40), $sig)) {
                throw new ApiException(403, 'Download link is invalid or expired.', 'link_expired');
            }
            $v = Db::one("SELECT * FROM app_versions WHERE id=? AND status='published'", [$id]);
            $f = $v && $v['file_id'] ? Files::find((int)$v['file_id']) : null;
            if (!$f) {
                throw new ApiException(404, 'Not found', 'not_found');
            }
            $f['original_name'] = 'UniversityManagement-' . preg_replace('/[^0-9A-Za-z.]/', '', $v['version_name']) . '.apk';
            return Files::response($f);
        });
    }
}
