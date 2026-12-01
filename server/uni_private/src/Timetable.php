<?php
declare(strict_types=1);

namespace Uni;

/** Timetable rules: conflict detection, publishing, cancellations/reschedules. */
final class TimetableSvc
{
    private const ENTRY_SQL = 'SELECT te.*, t.class_id, t.section_id, t.name AS timetable_name, t.status AS timetable_status,
            u.full_name AS teacher_name, cr.name AS room_name, sub.name AS subject_name, sub.code AS subject_code
        FROM timetable_entries te
        JOIN timetables t ON t.id=te.timetable_id
        JOIN teachers th ON th.id=te.teacher_id JOIN users u ON u.id=th.user_id
        LEFT JOIN classrooms cr ON cr.id=te.classroom_id
        JOIN courses c ON c.id=te.course_id JOIN subjects sub ON sub.id=c.subject_id';

    public static function workingDays(): array
    {
        return array_map('intval', array_filter(explode(',', Settings::get('working_days'))));
    }

    private static function sectionsCompatible(?int $a, ?int $b): bool
    {
        return $a === null || $b === null || $a === $b;
    }

    /**
     * Returns ['conflicts'=>[...], 'warnings'=>[...]] for placing $e in timetable $tt.
     * Each conflict: {type, message, entry_id?}.
     */
    public static function check(array $tt, array $e, ?int $ignoreEntryId = null): array
    {
        $c = [];
        $w = [];
        $day = (int)$e['day_of_week'];
        $s = $e['start_time'];
        $en = $e['end_time'];
        if ($day < 1 || $day > 7) {
            $c[] = ['type' => 'invalid_time', 'message' => 'Invalid day of week.'];
        } elseif (!in_array($day, self::workingDays(), true)) {
            $c[] = ['type' => 'non_working_day', 'message' => 'Selected day is not a working day.'];
        }
        if (Util::minutes($s) >= Util::minutes($en)) {
            $c[] = ['type' => 'invalid_time', 'message' => 'Start time must be before end time.'];
            return ['conflicts' => $c, 'warnings' => $w];
        }
        if (Util::minutes($en) - Util::minutes($s) < 20 || Util::minutes($en) - Util::minutes($s) > 240) {
            $w[] = ['type' => 'unusual_duration', 'message' => 'Period length is unusual (outside 20 minutes - 4 hours).'];
        }
        foreach (Db::all('SELECT name, start_time, end_time FROM time_periods WHERE is_break=1') as $b) {
            if (Util::overlap($s, $en, $b['start_time'], $b['end_time'])) {
                $c[] = ['type' => 'break_conflict', 'message' => 'Overlaps the break "' . $b['name'] . '".'];
            }
        }
        $course = Db::one('SELECT c.*, sub.name AS subject_name FROM courses c JOIN subjects sub ON sub.id=c.subject_id WHERE c.id=?', [$e['course_id']]);
        if (!$course) {
            $c[] = ['type' => 'invalid_course', 'message' => 'Course not found.'];
        } else {
            if ((int)$course['class_id'] !== (int)$tt['class_id'] || ($course['section_id'] !== null && (int)$course['section_id'] !== (int)($tt['section_id'] ?? 0))) {
                $c[] = ['type' => 'course_mismatch', 'message' => 'Course does not belong to this timetable\'s class/section.'];
            }
            if (!Db::val('SELECT id FROM teacher_assignments WHERE teacher_id=? AND course_id=?', [$e['teacher_id'], $e['course_id']])) {
                $c[] = ['type' => 'teacher_not_assigned', 'message' => 'Teacher is not assigned to ' . $course['subject_name'] . '.'];
            }
        }
        $teacher = Db::one('SELECT status FROM teachers WHERE id=?', [$e['teacher_id']]);
        if (!$teacher || $teacher['status'] !== 'active') {
            $c[] = ['type' => 'teacher_inactive', 'message' => 'Teacher is not active.'];
        }
        if (!empty($e['classroom_id'])) {
            $room = Db::one('SELECT name, status, capacity FROM classrooms WHERE id=?', [$e['classroom_id']]);
            if (!$room || $room['status'] !== 'active') {
                $c[] = ['type' => 'room_inactive', 'message' => 'Classroom is not available.'];
            } elseif ($course) {
                $size = (int)Db::val("SELECT COUNT(*) FROM enrollments WHERE class_id=? AND status='enrolled'" . ($tt['section_id'] ? ' AND section_id=' . (int)$tt['section_id'] : ''), [$tt['class_id']]);
                if ($size > (int)$room['capacity']) {
                    $w[] = ['type' => 'capacity', 'message' => "Room capacity {$room['capacity']} is less than the $size enrolled students."];
                }
            }
        }
        foreach (Db::all('SELECT start_time, end_time, note FROM teacher_availability WHERE teacher_id=? AND day_of_week=?', [$e['teacher_id'], $day]) as $a) {
            if (Util::overlap($s, $en, $a['start_time'], $a['end_time'])) {
                $c[] = ['type' => 'teacher_unavailable', 'message' => 'Teacher is unavailable at this time' . ($a['note'] ? ' (' . $a['note'] . ')' : '') . '.'];
            }
        }
        $others = Db::all(self::ENTRY_SQL . " WHERE te.day_of_week=? AND t.status<>'archived' AND te.id<>?", [$day, $ignoreEntryId ?? 0]);
        foreach ($others as $o) {
            if (!Util::overlap($s, $en, $o['start_time'], $o['end_time'])) {
                continue;
            }
            $when = substr($o['start_time'], 0, 5) . '-' . substr($o['end_time'], 0, 5);
            if ((int)$o['teacher_id'] === (int)$e['teacher_id']) {
                $c[] = ['type' => 'teacher_conflict', 'entry_id' => (int)$o['id'], 'message' => "{$o['teacher_name']} is already teaching {$o['subject_name']} ($when) in \"{$o['timetable_name']}\"."];
            }
            if (!empty($e['classroom_id']) && (int)$o['classroom_id'] === (int)$e['classroom_id']) {
                $c[] = ['type' => 'room_conflict', 'entry_id' => (int)$o['id'], 'message' => "Room {$o['room_name']} is already used for {$o['subject_name']} ($when)."];
            }
            if ((int)$o['class_id'] === (int)$tt['class_id'] && self::sectionsCompatible($o['section_id'] === null ? null : (int)$o['section_id'], $tt['section_id'] === null ? null : (int)$tt['section_id'])) {
                $c[] = ['type' => 'section_conflict', 'entry_id' => (int)$o['id'], 'message' => "This class/section already has {$o['subject_name']} at $when."];
            }
        }
        return ['conflicts' => $c, 'warnings' => $w];
    }

    public static function normalizeEntry(array $d, ?array $existing = null): array
    {
        $e = $existing ? array_merge($existing, $d) : $d;
        if (!empty($e['period_id'])) {
            $p = Db::one('SELECT * FROM time_periods WHERE id=?', [$e['period_id']]);
            if (!$p) {
                throw new ApiException(422, 'Period not found.', 'validation_failed', ['fields' => ['period_id' => 'Unknown period']]);
            }
            if ((int)$p['is_break']) {
                throw new ApiException(409, 'Cannot schedule a class in a break period.', 'timetable_conflict', ['conflicts' => [['type' => 'break_conflict', 'message' => 'Selected period is a break.']]]);
            }
            $e['start_time'] = $p['start_time'];
            $e['end_time'] = $p['end_time'];
        }
        foreach (['day_of_week', 'start_time', 'end_time', 'course_id', 'teacher_id'] as $f) {
            if (empty($e[$f])) {
                throw new ApiException(422, 'Validation failed', 'validation_failed', ['fields' => [$f => 'This field is required.']]);
            }
        }
        return $e;
    }

    public static function saveEntry(int $ttId, array $d, ?int $userId, ?int $entryId = null): array
    {
        $tt = Db::one('SELECT * FROM timetables WHERE id=?', [$ttId]);
        if (!$tt) {
            throw new ApiException(404, 'Timetable not found', 'not_found');
        }
        if ($tt['status'] !== 'draft') {
            throw new ApiException(409, 'This timetable is published. Revert it to draft, or use cancel/reschedule for single periods.', 'timetable_published');
        }
        $existing = $entryId ? Db::one('SELECT * FROM timetable_entries WHERE id=? AND timetable_id=?', [$entryId, $ttId]) : null;
        if ($entryId && !$existing) {
            throw new ApiException(404, 'Entry not found', 'not_found');
        }
        $e = self::normalizeEntry($d, $existing);
        $res = self::check($tt, $e, $entryId);
        if ($res['conflicts']) {
            throw new ApiException(409, 'Timetable conflict: ' . $res['conflicts'][0]['message'], 'timetable_conflict', $res);
        }
        $row = [
            'timetable_id' => $ttId, 'day_of_week' => (int)$e['day_of_week'], 'start_time' => $e['start_time'], 'end_time' => $e['end_time'],
            'period_id' => $e['period_id'] ?? null, 'course_id' => (int)$e['course_id'], 'teacher_id' => (int)$e['teacher_id'],
            'classroom_id' => !empty($e['classroom_id']) ? (int)$e['classroom_id'] : null, 'note' => $e['note'] ?? null,
        ];
        if ($entryId) {
            Db::update('timetable_entries', $row, 'id=?', [$entryId]);
            $id = $entryId;
        } else {
            $id = Db::insert('timetable_entries', $row);
        }
        Db::update('timetables', ['updated_at' => Util::now()], 'id=?', [$ttId]);
        Audit::log($userId, $entryId ? 'timetable_entry_updated' : 'timetable_entry_created', 'timetable_entry', $id);
        return ['id' => $id, 'warnings' => $res['warnings']];
    }

    public static function deleteEntry(int $entryId, ?int $userId): void
    {
        $e = Db::one('SELECT te.id, t.status FROM timetable_entries te JOIN timetables t ON t.id=te.timetable_id WHERE te.id=?', [$entryId]);
        if (!$e) {
            throw new ApiException(404, 'Entry not found', 'not_found');
        }
        if ($e['status'] !== 'draft') {
            throw new ApiException(409, 'Timetable is published. Revert it to draft first.', 'timetable_published');
        }
        Db::delete('timetable_entries', 'id=?', [$entryId]);
        Audit::log($userId, 'timetable_entry_deleted', 'timetable_entry', $entryId);
    }

    public static function entries(int $ttId): array
    {
        return Db::all(self::ENTRY_SQL . ' WHERE te.timetable_id=? ORDER BY te.day_of_week, te.start_time', [$ttId]);
    }

    public static function publish(int $ttId, AuthUser $user): array
    {
        $user->need('timetable.publish');
        $tt = Db::one('SELECT * FROM timetables WHERE id=?', [$ttId]);
        if (!$tt) {
            throw new ApiException(404, 'Timetable not found', 'not_found');
        }
        if ($tt['status'] === 'published') {
            throw new ApiException(409, 'Already published.', 'already_published');
        }
        $entries = self::entries($ttId);
        if (!$entries) {
            throw new ApiException(422, 'Add at least one period before publishing.', 'validation_failed');
        }
        $all = [];
        foreach ($entries as $e) {
            $r = self::check($tt, $e, (int)$e['id']);
            foreach ($r['conflicts'] as $c) {
                $all[] = $c + ['entry_id' => (int)$e['id']];
            }
        }
        if ($all) {
            throw new ApiException(409, 'Timetable has conflicts and cannot be published.', 'timetable_conflict', ['conflicts' => $all]);
        }
        $version = (int)$tt['version'] + 1;
        Db::tx(function () use ($tt, $ttId, $version, $entries, $user) {
            // retire the previous published timetable for the same class/section/semester
            Db::exec("UPDATE timetables SET status='archived' WHERE id<>? AND class_id=? AND semester_id=? AND COALESCE(section_id,0)=? AND status='published'", [$ttId, $tt['class_id'], $tt['semester_id'], (int)($tt['section_id'] ?? 0)]);
            Db::update('timetables', ['status' => 'published', 'version' => $version, 'published_at' => Util::now(), 'published_by' => $user->id, 'updated_at' => Util::now()], 'id=?', [$ttId]);
            Db::insert('timetable_versions', ['timetable_id' => $ttId, 'version' => $version, 'snapshot' => Util::jsonEncode($entries), 'published_by' => $user->id, 'published_at' => Util::now()]);
        });
        Audit::log($user->id, 'timetable_published', 'timetable', $ttId, ['version' => $version]);
        $n = self::notify($tt, $entries, $version > 1 ? 'timetable_changed' : 'timetable_published', $version > 1 ? 'Timetable updated' : 'Timetable published', $tt['name'] . ' is now available.');
        return ['version' => $version, 'notified' => $n];
    }

    public static function unpublish(int $ttId, AuthUser $user): void
    {
        $user->need('timetable.publish');
        if (!Db::update('timetables', ['status' => 'draft', 'updated_at' => Util::now()], "id=? AND status='published'", [$ttId])) {
            throw new ApiException(409, 'Timetable is not published.', 'not_published');
        }
        Audit::log($user->id, 'timetable_unpublished', 'timetable', $ttId);
    }

    public static function notify(array $tt, array $entries, string $type, string $title, string $body): int
    {
        $teachers = array_unique(array_column($entries, 'teacher_id'));
        $tUsers = $teachers ? array_column(Db::all('SELECT user_id FROM teachers WHERE id IN ' . Db::in($teachers), array_values($teachers)), 'user_id') : [];
        $sUsers = Notifier::studentsOfClass((int)$tt['class_id'], $tt['section_id'] ? (int)$tt['section_id'] : null);
        return Notifier::toUsers(array_merge($tUsers, $sUsers), $title, $body, $type, ['timetable_id' => (int)$tt['id']], 'timetable.view');
    }

    /** Cancel or reschedule one occurrence of a weekly entry. */
    public static function addException(int $entryId, string $date, string $action, array $d, ?int $userId): array
    {
        $e = Db::one(self::ENTRY_SQL . ' WHERE te.id=?', [$entryId]);
        if (!$e) {
            throw new ApiException(404, 'Entry not found', 'not_found');
        }
        if ($date < Util::today()) {
            throw new ApiException(422, 'Cannot change a past date.', 'validation_failed');
        }
        if (Util::dayOfWeek($date) !== (int)$e['day_of_week']) {
            throw new ApiException(422, 'Date does not fall on this period\'s weekday.', 'validation_failed');
        }
        if ($h = Db::val('SELECT title FROM holidays WHERE holiday_date=?', [$date])) {
            throw new ApiException(409, "That date is a holiday ($h); no class is held.", 'timetable_conflict', ['conflicts' => [['type' => 'holiday', 'message' => "Holiday: $h"]]]);
        }
        $row = ['entry_id' => $entryId, 'exc_date' => $date, 'action' => $action, 'note' => $d['note'] ?? null, 'created_by' => $userId, 'created_at' => Util::now(), 'new_start' => null, 'new_end' => null, 'new_classroom_id' => null];
        if ($action === 'reschedule') {
            $ns = $d['new_start'] ?? null;
            $ne = $d['new_end'] ?? null;
            if (!$ns || !$ne || Util::minutes($ns) >= Util::minutes($ne)) {
                throw new ApiException(422, 'Valid new start and end times are required.', 'validation_failed');
            }
            $room = !empty($d['new_classroom_id']) ? (int)$d['new_classroom_id'] : ($e['classroom_id'] ? (int)$e['classroom_id'] : null);
            $conf = [];
            foreach (self::effectiveForDate($date) as $o) {
                if ((int)$o['id'] === $entryId || !Util::overlap($ns, $ne, $o['start_time'], $o['end_time'])) {
                    continue;
                }
                if ((int)$o['teacher_id'] === (int)$e['teacher_id']) {
                    $conf[] = ['type' => 'teacher_conflict', 'message' => "{$o['teacher_name']} already teaches {$o['subject_name']} at that time."];
                }
                if ($room && (int)($o['classroom_id'] ?? 0) === $room) {
                    $conf[] = ['type' => 'room_conflict', 'message' => "Room is already used for {$o['subject_name']} at that time."];
                }
                if ((int)$o['class_id'] === (int)$e['class_id'] && self::sectionsCompatible($o['section_id'] === null ? null : (int)$o['section_id'], $e['section_id'] === null ? null : (int)$e['section_id'])) {
                    $conf[] = ['type' => 'section_conflict', 'message' => "Class already has {$o['subject_name']} at that time."];
                }
            }
            if ($conf) {
                throw new ApiException(409, 'Reschedule conflict: ' . $conf[0]['message'], 'timetable_conflict', ['conflicts' => $conf]);
            }
            $row['new_start'] = $ns;
            $row['new_end'] = $ne;
            $row['new_classroom_id'] = $room;
        }
        Db::upsert('timetable_exceptions', $row, ['entry_id', 'exc_date']);
        Audit::log($userId, 'timetable_' . $action, 'timetable_entry', $entryId, ['date' => $date]);
        $tt = Db::one('SELECT * FROM timetables WHERE id=?', [$e['timetable_id']]);
        $msg = $e['subject_name'] . ' on ' . $date . ($action === 'cancel' ? ' is cancelled.' : ' moved to ' . substr((string)$row['new_start'], 0, 5) . '.');
        Notifier::toUsers(
            array_merge([(int)Db::val('SELECT user_id FROM teachers WHERE id=?', [$e['teacher_id']])], Notifier::studentsOfClass((int)$tt['class_id'], $tt['section_id'] ? (int)$tt['section_id'] : null)),
            $action === 'cancel' ? 'Class cancelled' : 'Class rescheduled', $msg, 'timetable_changed', ['timetable_id' => (int)$tt['id'], 'date' => $date], 'timetable.view'
        );
        return ['ok' => true];
    }

    /** All published entries for a date with cancel/reschedule applied (holidays => none). */
    public static function effectiveForDate(string $date, ?int $teacherId = null, ?array $enrollment = null): array
    {
        if (Db::val('SELECT id FROM holidays WHERE holiday_date=?', [$date])) {
            return [];
        }
        $sql = self::ENTRY_SQL . " WHERE t.status='published' AND te.day_of_week=?";
        $p = [Util::dayOfWeek($date)];
        if ($teacherId) {
            $sql .= ' AND te.teacher_id=?';
            $p[] = $teacherId;
        }
        if ($enrollment) {
            $sql .= ' AND t.class_id=? AND (t.section_id IS NULL OR t.section_id=?)';
            $p[] = $enrollment['class_id'];
            $p[] = (int)($enrollment['section_id'] ?? 0);
            if ($enrollment['section_id'] ?? null) {
                $sql .= ' AND (c.section_id IS NULL OR c.section_id=' . (int)$enrollment['section_id'] . ')';
            }
        }
        $out = [];
        foreach (Db::all($sql . ' ORDER BY te.start_time', $p) as $e) {
            $x = Db::one('SELECT * FROM timetable_exceptions WHERE entry_id=? AND exc_date=?', [$e['id'], $date]);
            if ($x) {
                if ($x['action'] === 'cancel') {
                    continue;
                }
                $e['start_time'] = $x['new_start'];
                $e['end_time'] = $x['new_end'];
                if ($x['new_classroom_id']) {
                    $e['classroom_id'] = $x['new_classroom_id'];
                    $e['room_name'] = Db::val('SELECT name FROM classrooms WHERE id=?', [$x['new_classroom_id']]);
                }
                $e['rescheduled'] = true;
            }
            $e['date'] = $date;
            $out[] = $e;
        }
        usort($out, fn($a, $b) => strcmp($a['start_time'], $b['start_time']));
        return $out;
    }

    /** Current enrollment (class/section) of a student for the current semester, falling back to latest. */
    public static function enrollmentOf(int $studentId): ?array
    {
        return Db::one("SELECT e.* FROM enrollments e JOIN semesters s ON s.id=e.semester_id WHERE e.student_id=? AND e.status='enrolled' ORDER BY s.is_current DESC, s.start_date DESC LIMIT 1", [$studentId]);
    }

    /** Weekly timetable + exceptions + holidays for the logged-in teacher/student. */
    public static function forUser(AuthUser $u, ?string $from = null, ?string $to = null): array
    {
        $from ??= Util::today();
        $to ??= date('Y-m-d', strtotime($from . ' +13 days'));
        $days = [];
        $enr = null;
        $tid = null;
        if ($u->is('teacher')) {
            $tid = $u->requireTeacher();
        } elseif ($u->is('student')) {
            $enr = self::enrollmentOf($u->requireStudent());
            if (!$enr) {
                return ['days' => [], 'holidays' => []];
            }
        } else {
            throw new ApiException(403, 'Personal timetable is for teachers and students.', 'role_forbidden');
        }
        $span = (int)((strtotime($to) - strtotime($from)) / 86400);
        for ($i = 0; $i <= min($span, 60); $i++) {
            $d = date('Y-m-d', strtotime($from . " +$i days"));
            $days[] = ['date' => $d, 'weekday' => Util::dayOfWeek($d), 'entries' => self::effectiveForDate($d, $tid, $enr)];
        }
        $hol = Db::all('SELECT holiday_date, title FROM holidays WHERE holiday_date BETWEEN ? AND ?', [$from, $to]);
        return ['days' => $days, 'holidays' => $hol, 'generated_at' => Util::now()];
    }
}
