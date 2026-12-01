<?php
declare(strict_types=1);

namespace Uni;

/**
 * Declarative CRUD engine. Every entity below gets list/read/create/update/delete endpoints
 * guarded by the dynamic permission "<module>.<action>", plus a schema endpoint the mobile app and
 * admin panel use to build forms - so adding a field here updates API, validation and UI together.
 */
final class Resources
{
    private static ?array $defs = null;

    private static function f(string $t, string $label, bool $req = true, array $x = []): array
    {
        return ['t' => $t, 'label' => $label, 'req' => $req] + $x;
    }

    public static function defs(): array
    {
        if (self::$defs !== null) {
            return self::$defs;
        }
        $str = fn(string $l, int $max = 100, bool $req = true) => self::f('string', $l, $req, ['max' => $max]);
        $text = fn(string $l, bool $req = false) => self::f('text', $l, $req, ['max' => 5000]);
        $int = fn(string $l, bool $req = true, int $min = 0, int $max = 100000) => self::f('int', $l, $req, ['min' => $min, 'max' => $max]);
        $dec = fn(string $l, bool $req = true, float $min = 0, float $max = 9999999) => self::f('decimal', $l, $req, ['min' => $min, 'max' => $max]);
        $date = fn(string $l, bool $req = true) => self::f('date', $l, $req);
        $time = fn(string $l, bool $req = true) => self::f('time', $l, $req);
        $dt = fn(string $l, bool $req = true) => self::f('datetime', $l, $req);
        $bool = fn(string $l) => self::f('bool', $l, false);
        $fk = fn(string $l, string $ref, bool $req = true) => self::f('fk', $l, $req, ['ref' => $ref]);
        $enum = fn(string $l, array $v, bool $req = true) => self::f('enum', $l, $req, ['values' => $v]);
        $active = fn() => $enum('Status', ['active', 'inactive'], false);

        $defs = [
            'departments' => ['table' => 'departments', 'module' => 'departments', 'title' => 'Departments', 'label' => ['code', 'name'], 'order' => 'name', 'search' => ['code', 'name'],
                'fields' => ['code' => $str('Code', 30), 'name' => $str('Name', 150), 'status' => $active()]],
            'programs' => ['table' => 'programs', 'module' => 'programs', 'title' => 'Academic Programs', 'label' => ['code', 'name'], 'order' => 'name', 'search' => ['code', 'name'],
                'fields' => ['department_id' => $fk('Department', 'departments'), 'code' => $str('Code', 30), 'name' => $str('Name', 150), 'duration_semesters' => $int('Semesters', false, 1, 20), 'status' => $active()]],
            'academic_sessions' => ['table' => 'academic_sessions', 'module' => 'sessions', 'title' => 'Academic Sessions', 'label' => ['name'], 'order' => '-start_date', 'search' => ['name'],
                'fields' => ['name' => $str('Name', 100), 'start_date' => $date('Start date'), 'end_date' => $date('End date'), 'is_current' => $bool('Current session')],
                'before' => 'checkDates', 'after' => 'exclusiveCurrent'],
            'semesters' => ['table' => 'semesters', 'module' => 'sessions', 'title' => 'Semesters', 'label' => ['name'], 'order' => '-start_date', 'search' => ['name'],
                'fields' => ['session_id' => $fk('Session', 'academic_sessions'), 'name' => $str('Name', 100), 'start_date' => $date('Start date'), 'end_date' => $date('End date'), 'is_current' => $bool('Current semester')],
                'before' => 'checkDates', 'after' => 'exclusiveCurrent'],
            'classes' => ['table' => 'classes', 'module' => 'classes', 'title' => 'Classes', 'label' => ['name'], 'order' => 'name', 'search' => ['name'],
                'fields' => ['program_id' => $fk('Program', 'programs'), 'semester_id' => $fk('Semester', 'semesters'), 'name' => $str('Name', 100), 'status' => $active()]],
            'sections' => ['table' => 'sections', 'module' => 'classes', 'title' => 'Sections', 'label' => ['name'], 'order' => 'name', 'search' => ['name'],
                'fields' => ['class_id' => $fk('Class', 'classes'), 'name' => $str('Name', 50), 'capacity' => $int('Capacity', false, 1, 500)]],
            'subjects' => ['table' => 'subjects', 'module' => 'subjects', 'title' => 'Subjects', 'label' => ['code', 'name'], 'order' => 'name', 'search' => ['code', 'name'],
                'fields' => ['department_id' => $fk('Department', 'departments'), 'code' => $str('Code', 30), 'name' => $str('Name', 150), 'credit_hours' => $dec('Credit hours', false, 0, 20), 'status' => $active()]],
            'courses' => ['table' => 'courses', 'module' => 'subjects', 'title' => 'Courses (subject offered to a class)', 'label' => ['id'], 'order' => '-id', 'search' => [],
                'fields' => ['subject_id' => $fk('Subject', 'subjects'), 'class_id' => $fk('Class', 'classes'), 'section_id' => $fk('Section (optional)', 'sections', false), 'status' => $active()],
                'before' => 'checkCourse'],
            'teacher_assignments' => ['table' => 'teacher_assignments', 'module' => 'teacher_assignments', 'title' => 'Teacher Assignments', 'label' => ['id'], 'order' => '-id', 'search' => [],
                'fields' => ['teacher_id' => $fk('Teacher', 'teachers'), 'course_id' => $fk('Course', 'courses')], 'before' => 'stampAssignment'],
            'teachers' => ['table' => 'teachers', 'module' => 'teachers', 'title' => 'Teachers', 'label' => ['employee_no'], 'order' => 'employee_no', 'search' => ['employee_no'], 'readonly' => true,
                'fields' => ['employee_no' => $str('Employee no', 50), 'department_id' => $fk('Department', 'departments'), 'designation' => $str('Designation', 100, false), 'status' => $active()]],
            'classrooms' => ['table' => 'classrooms', 'module' => 'classrooms', 'title' => 'Classrooms', 'label' => ['name'], 'order' => 'name', 'search' => ['name', 'building'],
                'fields' => ['name' => $str('Name', 100), 'building' => $str('Building', 100, false), 'capacity' => $int('Capacity', false, 1, 2000), 'room_type' => $enum('Type', ['lecture', 'lab', 'seminar'], false), 'status' => $active()]],
            'enrollments' => ['table' => 'enrollments', 'module' => 'students', 'title' => 'Enrollments', 'label' => ['id'], 'order' => '-id', 'search' => [],
                'fields' => ['student_id' => $fk('Student', 'students'), 'class_id' => $fk('Class', 'classes'), 'section_id' => $fk('Section', 'sections', false), 'semester_id' => $fk('Semester', 'semesters'), 'status' => $enum('Status', ['enrolled', 'dropped', 'completed'], false)],
                'before' => 'checkEnrollment'],
            'students' => ['table' => 'students', 'module' => 'students', 'title' => 'Students', 'label' => ['reg_no'], 'order' => 'reg_no', 'search' => ['reg_no'], 'readonly' => true,
                'fields' => ['reg_no' => $str('Reg no', 50), 'program_id' => $fk('Program', 'programs'), 'status' => $enum('Status', ['active', 'graduated', 'left'], false)]],
            'time_periods' => ['table' => 'time_periods', 'module' => 'timetable', 'title' => 'Periods & Breaks', 'label' => ['name'], 'order' => 'sort_order', 'search' => ['name'],
                'fields' => ['name' => $str('Name', 60), 'start_time' => $time('Start'), 'end_time' => $time('End'), 'is_break' => $bool('Is break'), 'sort_order' => $int('Order', false, 0, 100)], 'before' => 'checkTimes'],
            'holidays' => ['table' => 'holidays', 'module' => 'timetable', 'title' => 'Holidays', 'label' => ['holiday_date', 'title'], 'order' => '-holiday_date', 'search' => ['title'],
                'fields' => ['holiday_date' => $date('Date'), 'title' => $str('Title', 150)]],
            'teacher_availability' => ['table' => 'teacher_availability', 'module' => 'timetable', 'title' => 'Teacher Unavailability', 'label' => ['id'], 'order' => 'teacher_id', 'search' => ['note'],
                'fields' => ['teacher_id' => $fk('Teacher', 'teachers'), 'day_of_week' => $int('Day (1=Mon..7=Sun)', true, 1, 7), 'start_time' => $time('From'), 'end_time' => $time('To'), 'note' => $str('Note', 150, false)], 'before' => 'checkTimes'],
            'examinations' => ['table' => 'examinations', 'module' => 'exams', 'title' => 'Examinations', 'label' => ['name'], 'order' => '-id', 'search' => ['name'],
                'fields' => ['semester_id' => $fk('Semester', 'semesters'), 'class_id' => $fk('Class', 'classes'), 'name' => $str('Name', 150), 'exam_type' => $enum('Type', ['quiz', 'midterm', 'final', 'other'], false),
                    'start_date' => $date('Start date', false), 'end_date' => $date('End date', false), 'status' => $enum('Status', ['draft', 'scheduled', 'completed'], false), 'counts_for_gpa' => $bool('Counts for GPA/CGPA')],
                'before' => 'checkExam', 'protect' => ['results_published']],
            'exam_papers' => ['table' => 'exam_papers', 'module' => 'exams', 'title' => 'Exam Timetable (Papers)', 'label' => ['id'], 'order' => 'exam_date', 'search' => ['room'],
                'fields' => ['examination_id' => $fk('Examination', 'examinations'), 'course_id' => $fk('Course', 'courses'), 'exam_date' => $date('Date'), 'start_time' => $time('Start'), 'end_time' => $time('End'),
                    'room' => $str('Room', 100, false), 'total_marks' => $dec('Total marks', true, 1, 1000), 'passing_marks' => $dec('Passing marks', true, 0, 1000)], 'before' => 'checkPaper'],
            'grade_scales' => ['table' => 'grade_scales', 'module' => 'results', 'title' => 'Grade Scale', 'label' => ['grade'], 'order' => '-min_percentage', 'search' => ['grade'],
                'fields' => ['min_percentage' => $dec('Min %', true, 0, 100), 'grade' => $str('Grade', 4), 'grade_points' => $dec('Grade points', true, 0, 10), 'is_pass' => $bool('Is pass')], 'after' => 'resetGrades'],
            'fee_structures' => ['table' => 'fee_structures', 'module' => 'fees', 'title' => 'Fee Structures', 'label' => ['title'], 'order' => 'title', 'search' => ['title'],
                'fields' => ['title' => $str('Title', 150), 'fee_type' => $enum('Type', ['monthly', 'semester', 'admission', 'exam', 'other']), 'amount' => $dec('Amount', true, 0.01, 99999999),
                    'program_id' => $fk('Program', 'programs', false), 'class_id' => $fk('Class', 'classes', false), 'semester_id' => $fk('Semester', 'semesters', false),
                    'due_days' => $int('Due after (days)', false, 0, 365), 'late_fine_per_day' => $dec('Late fine / day', false, 0, 100000), 'max_fine' => $dec('Max fine', false, 0, 10000000), 'status' => $active()]],
            'announcements' => ['table' => 'announcements', 'module' => 'announcements', 'title' => 'Announcements', 'label' => ['title'], 'order' => '-id', 'search' => ['title', 'body'],
                'fields' => ['title' => $str('Title', 190), 'body' => $text('Message', true), 'audience' => $enum('Audience', ['all', 'students', 'teachers', 'coordinators'], false),
                    'class_id' => $fk('Class (optional)', 'classes', false), 'status' => $enum('Status', ['draft', 'published'], false), 'expires_at' => $dt('Expires at', false)],
                'before' => 'stampAnnouncement', 'after' => 'notifyAnnouncement'],
            'attendance_stations' => ['table' => 'attendance_stations', 'module' => 'qr_stations', 'title' => 'Attendance Stations (QR)', 'label' => ['name'], 'order' => 'name', 'search' => ['name'],
                'fields' => ['name' => $str('Station name', 150), 'lat' => self::f('decimal', 'Latitude', true, ['min' => -90, 'max' => 90]), 'lng' => self::f('decimal', 'Longitude', true, ['min' => -180, 'max' => 180]),
                    'radius_m' => $int('Radius (m)', false, 10, 5000), 'status' => $active(), 'allowed_from' => $time('Allowed from', false), 'allowed_to' => $time('Allowed to', false),
                    'allowed_days' => $str('Allowed days (1-7, comma)', 20, false), 'outside_policy' => $enum('Outside geofence', ['reject', 'flag'], false), 'max_accuracy_m' => $int('Max GPS accuracy (m)', false, 5, 1000)],
                'before' => 'stampStation', 'hidden' => ['code']],
        ];
        // set field defaults for non-required columns where the DB has NOT NULL defaults
        return self::$defs = $defs;
    }

    public static function def(string $name): array
    {
        $d = self::defs()[$name] ?? null;
        if (!$d) {
            throw new ApiException(404, 'Unknown resource', 'not_found');
        }
        return $d + ['name' => $name];
    }

    /** What clients need to render a form/list. */
    public static function schema(string $name): array
    {
        $d = self::def($name);
        $fields = [];
        foreach ($d['fields'] as $k => $f) {
            $fields[] = ['name' => $k] + $f;
        }
        return ['name' => $name, 'title' => $d['title'], 'module' => $d['module'], 'fields' => $fields, 'readonly' => (bool)($d['readonly'] ?? false)];
    }

    private static function nullable(array $f, string $name): bool
    {
        return !$f['req'] && (in_array($f['t'], ['fk', 'date', 'time', 'datetime'], true) || in_array($name, ['max_fine', 'building', 'designation', 'note', 'room', 'section_id'], true));
    }

    private static function rules(array $d, bool $partial): array
    {
        $rules = [];
        foreach ($d['fields'] as $k => $f) {
            $r = [];
            if ($f['req'] && !$partial) {
                $r[] = 'required';
            } elseif (self::nullable($f, $k)) {
                $r[] = 'nullable';
            }
            switch ($f['t']) {
                case 'string':
                case 'text':
                    $r[] = 'string';
                    $r[] = 'max:' . $f['max'];
                    break;
                case 'int':
                    $r[] = 'int';
                    $r[] = 'min:' . $f['min'];
                    $r[] = 'max:' . $f['max'];
                    break;
                case 'fk':
                    $r[] = 'int';
                    break;
                case 'decimal':
                    $r[] = 'numeric';
                    $r[] = 'min:' . $f['min'];
                    $r[] = 'max:' . $f['max'];
                    break;
                case 'bool':
                    $r[] = 'bool';
                    break;
                case 'enum':
                    $r[] = 'string';
                    $r[] = 'in:' . implode(',', $f['values']);
                    break;
                default:
                    $r[] = $f['t'];
            }
            $rules[$k] = $r;
        }
        return $rules;
    }

    private static function labelOf(string $resource, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if (!$ids) {
            return [];
        }
        $d = self::def($resource);
        $cols = $d['label'];
        $rows = Db::all('SELECT id, ' . implode(',', array_unique(array_merge(['id'], $cols))) . ' FROM ' . $d['table'] . ' WHERE id IN ' . Db::in($ids), $ids);
        $out = [];
        foreach ($rows as $r) {
            $out[$r['id']] = self::labelRow($d, $r);
        }
        return $out;
    }

    private static function labelRow(array $d, array $r): string
    {
        if ($d['table'] === 'courses') {
            return self::courseLabel((int)$r['id']);
        }
        if ($d['table'] === 'teacher_assignments') {
            $a = Db::one('SELECT u.full_name, ta.course_id FROM teacher_assignments ta JOIN teachers t ON t.id=ta.teacher_id JOIN users u ON u.id=t.user_id WHERE ta.id=?', [$r['id']]);
            return $a ? $a['full_name'] . ' -> ' . self::courseLabel((int)$a['course_id']) : '#' . $r['id'];
        }
        if ($d['table'] === 'enrollments') {
            $a = Db::one('SELECT s.reg_no, u.full_name, c.name AS class_name FROM enrollments e JOIN students s ON s.id=e.student_id JOIN users u ON u.id=s.user_id JOIN classes c ON c.id=e.class_id WHERE e.id=?', [$r['id']]);
            return $a ? $a['reg_no'] . ' ' . $a['full_name'] . ' / ' . $a['class_name'] : '#' . $r['id'];
        }
        if ($d['table'] === 'exam_papers') {
            $a = Db::one('SELECT e.name, ep.course_id FROM exam_papers ep JOIN examinations e ON e.id=ep.examination_id WHERE ep.id=?', [$r['id']]);
            return $a ? $a['name'] . ': ' . self::courseLabel((int)$a['course_id']) : '#' . $r['id'];
        }
        if (in_array($d['table'], ['teachers', 'students'], true)) {
            $n = Db::val('SELECT u.full_name FROM users u JOIN ' . $d['table'] . ' x ON x.user_id=u.id WHERE x.id=?', [$r['id']]);
            return $r[$d['label'][0]] . ' - ' . $n;
        }
        $parts = [];
        foreach ($d['label'] as $c) {
            $parts[] = (string)($r[$c] ?? '');
        }
        return implode(' - ', $parts);
    }

    public static function courseLabel(int $id): string
    {
        $r = Db::one('SELECT sub.code, sub.name, cl.name AS class_name, sec.name AS section_name FROM courses c JOIN subjects sub ON sub.id=c.subject_id JOIN classes cl ON cl.id=c.class_id LEFT JOIN sections sec ON sec.id=c.section_id WHERE c.id=?', [$id]);
        return $r ? $r['code'] . ' ' . $r['name'] . ' (' . $r['class_name'] . ($r['section_name'] ? '/' . $r['section_name'] : '') . ')' : "#$id";
    }

    private static function decorate(array $d, array $rows): array
    {
        $hidden = $d['hidden'] ?? [];
        foreach ($d['fields'] as $k => $f) {
            if ($f['t'] === 'fk') {
                $labels = self::labelOf($f['ref'], array_column($rows, $k));
                foreach ($rows as &$r) {
                    $r[$k . '_label'] = isset($r[$k]) ? ($labels[$r[$k]] ?? null) : null;
                }
                unset($r);
            }
        }
        foreach ($rows as &$r) {
            foreach ($hidden as $h) {
                unset($r[$h]);
            }
            $r['_label'] = self::labelRow($d, $r);
        }
        return $rows;
    }

    public static function list(AuthUser $u, string $name, Request $req): array
    {
        $d = self::def($name);
        Perm::need($u, $d['module'] . '.view');
        $page = max(1, $req->int('page', 1));
        $per = max(1, min(200, $req->int('per_page', 25)));
        $where = [];
        $p = [];
        if (($q = trim((string)$req->input('q', ''))) !== '' && !empty($d['search'])) {
            $or = [];
            foreach ($d['search'] as $c) {
                $or[] = "$c LIKE ?";
                $p[] = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
            }
            $where[] = '(' . implode(' OR ', $or) . ')';
        }
        $filters = is_array($req->query['filter'] ?? null) ? $req->query['filter'] : [];
        foreach ($filters as $col => $val) {
            if (isset($d['fields'][$col]) && in_array($d['fields'][$col]['t'], ['fk', 'enum', 'bool', 'int', 'date'], true) && is_scalar($val)) {
                $where[] = "$col = ?";
                $p[] = $val;
            }
        }
        $order = $d['order'];
        $sort = (string)$req->input('sort', '');
        if ($sort !== '') {
            $col = ltrim($sort, '-');
            if ($col === 'id' || isset($d['fields'][$col])) {
                $order = $sort;
            }
        }
        $orderSql = (str_starts_with($order, '-') ? substr($order, 1) . ' DESC' : $order . ' ASC') . ', id DESC';
        $w = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $total = (int)Db::val('SELECT COUNT(*) FROM ' . $d['table'] . $w, $p);
        $rows = Db::all('SELECT * FROM ' . $d['table'] . $w . ' ORDER BY ' . $orderSql . ' LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per), $p);
        return ['data' => self::decorate($d, $rows), 'meta' => ['page' => $page, 'per_page' => $per, 'total' => $total]];
    }

    public static function get(AuthUser $u, string $name, int $id): array
    {
        $d = self::def($name);
        Perm::need($u, $d['module'] . '.view');
        $r = Db::one('SELECT * FROM ' . $d['table'] . ' WHERE id=?', [$id]);
        if (!$r) {
            throw new ApiException(404, 'Record not found', 'not_found');
        }
        return self::decorate($d, [$r])[0];
    }

    public static function create(AuthUser $u, string $name, array $in): array
    {
        $d = self::def($name);
        if ($d['readonly'] ?? false) {
            throw new ApiException(405, 'Use the users endpoint to create this record.', 'method_not_allowed');
        }
        Perm::need($u, $d['module'] . '.create');
        $row = Validator::check($in, self::rules($d, false));
        if (!empty($d['before'])) {
            self::{$d['before']}('create', $row, null, $u);
        }
        try {
            $id = Db::insert($d['table'], $row);
        } catch (\PDOException $e) {
            self::translate($e);
        }
        if (!empty($d['after'])) {
            self::{$d['after']}('create', $id, $row, $u, $d);
        }
        Audit::log($u->id, $name . '_created', $d['table'], $id);
        return self::get($u, $name, $id);
    }

    public static function update(AuthUser $u, string $name, int $id, array $in): array
    {
        $d = self::def($name);
        if ($d['readonly'] ?? false) {
            Perm::need($u, $d['module'] . '.edit');
            // read-only resources only allow status changes
            $in = array_intersect_key($in, ['status' => 1]);
        }
        Perm::need($u, $d['module'] . '.edit');
        $old = Db::one('SELECT * FROM ' . $d['table'] . ' WHERE id=?', [$id]);
        if (!$old) {
            throw new ApiException(404, 'Record not found', 'not_found');
        }
        $fields = $d['readonly'] ?? false ? array_intersect_key($d['fields'], ['status' => 1]) : $d['fields'];
        $row = Validator::check($in, self::rules(['fields' => $fields] + $d, true), true);
        if (!$row) {
            throw new ApiException(422, 'Nothing to update.', 'validation_failed');
        }
        if (!empty($d['before'])) {
            self::{$d['before']}('update', $row, $old, $u);
        }
        try {
            Db::update($d['table'], $row, 'id=?', [$id]);
        } catch (\PDOException $e) {
            self::translate($e);
        }
        if (!empty($d['after'])) {
            self::{$d['after']}('update', $id, $row, $u, $d);
        }
        Audit::log($u->id, $name . '_updated', $d['table'], $id, array_diff_key($row, ['body' => 1]));
        return self::get($u, $name, $id);
    }

    public static function delete(AuthUser $u, string $name, int $id): array
    {
        $d = self::def($name);
        if ($d['readonly'] ?? false) {
            throw new ApiException(405, 'Use the users endpoint to delete this record.', 'method_not_allowed');
        }
        Perm::need($u, $d['module'] . '.delete');
        try {
            if (!Db::delete($d['table'], 'id=?', [$id])) {
                throw new ApiException(404, 'Record not found', 'not_found');
            }
        } catch (\PDOException $e) {
            if (Db::isFkViolation($e)) {
                throw new ApiException(409, 'This record is in use and cannot be deleted. Deactivate it instead.', 'in_use');
            }
            throw $e;
        }
        if ($name === 'grade_scales') {
            Grades::reset();
        }
        Audit::log($u->id, $name . '_deleted', $d['table'], $id);
        return ['deleted' => true];
    }

    private static function translate(\PDOException $e): never
    {
        if (Db::isDuplicate($e)) {
            throw new ApiException(409, 'A record with the same unique value already exists.', 'duplicate');
        }
        if (Db::isFkViolation($e)) {
            throw new ApiException(422, 'A referenced record does not exist.', 'invalid_reference');
        }
        throw $e;
    }

    // ---- per-resource hooks -------------------------------------------------

    private static function fail(string $field, string $msg): never
    {
        throw new ApiException(422, $msg, 'validation_failed', ['fields' => [$field => $msg]]);
    }

    private static function checkDates(string $op, array &$row, ?array $old, AuthUser $u): void
    {
        $s = $row['start_date'] ?? $old['start_date'] ?? null;
        $e = $row['end_date'] ?? $old['end_date'] ?? null;
        if ($s && $e && $e < $s) {
            self::fail('end_date', 'End date must not be before start date.');
        }
    }

    private static function checkTimes(string $op, array &$row, ?array $old, AuthUser $u): void
    {
        $s = $row['start_time'] ?? $old['start_time'] ?? null;
        $e = $row['end_time'] ?? $old['end_time'] ?? null;
        if ($s && $e && Util::minutes($e) <= Util::minutes($s)) {
            self::fail('end_time', 'End time must be after start time.');
        }
    }

    private static function exclusiveCurrent(string $op, int $id, array $row, AuthUser $u, array $d): void
    {
        if (!empty($row['is_current'])) {
            Db::exec('UPDATE ' . $d['table'] . ' SET is_current=0 WHERE id<>?', [$id]);
        }
    }

    private static function checkCourse(string $op, array &$row, ?array $old, AuthUser $u): void
    {
        $class = $row['class_id'] ?? $old['class_id'] ?? null;
        $sec = array_key_exists('section_id', $row) ? $row['section_id'] : ($old['section_id'] ?? null);
        if ($sec && (int)Db::val('SELECT class_id FROM sections WHERE id=?', [$sec]) !== (int)$class) {
            self::fail('section_id', 'Section does not belong to the selected class.');
        }
        $subj = $row['subject_id'] ?? $old['subject_id'] ?? null;
        $dup = Db::val('SELECT id FROM courses WHERE subject_id=? AND class_id=? AND COALESCE(section_id,0)=? AND id<>?', [$subj, $class, (int)$sec, $old['id'] ?? 0]);
        if ($dup) {
            throw new ApiException(409, 'This subject is already offered to that class/section.', 'duplicate');
        }
    }

    private static function stampAssignment(string $op, array &$row, ?array $old, AuthUser $u): void
    {
        if ($op === 'create') {
            $row['assigned_by'] = $u->id;
            $row['created_at'] = Util::now();
        }
    }

    private static function checkEnrollment(string $op, array &$row, ?array $old, AuthUser $u): void
    {
        $class = $row['class_id'] ?? $old['class_id'] ?? null;
        $sec = array_key_exists('section_id', $row) ? $row['section_id'] : ($old['section_id'] ?? null);
        $sem = $row['semester_id'] ?? $old['semester_id'] ?? null;
        if ($sec && (int)Db::val('SELECT class_id FROM sections WHERE id=?', [$sec]) !== (int)$class) {
            self::fail('section_id', 'Section does not belong to the selected class.');
        }
        if ($class && $sem && (int)Db::val('SELECT semester_id FROM classes WHERE id=?', [$class]) !== (int)$sem) {
            self::fail('semester_id', 'Class belongs to a different semester.');
        }
    }

    private static function checkExam(string $op, array &$row, ?array $old, AuthUser $u): void
    {
        self::checkDates($op, $row, $old, $u);
        $class = $row['class_id'] ?? $old['class_id'] ?? null;
        $sem = $row['semester_id'] ?? $old['semester_id'] ?? null;
        if ($class && $sem && (int)Db::val('SELECT semester_id FROM classes WHERE id=?', [$class]) !== (int)$sem) {
            self::fail('semester_id', 'Class belongs to a different semester.');
        }
        if ($op === 'create') {
            $row['created_by'] = $u->id;
        }
        if ($old && (int)$old['results_published'] === 1 && (isset($row['class_id']) || isset($row['semester_id']))) {
            self::fail('class_id', 'Results are published; unpublish before changing class or semester.');
        }
    }

    private static function checkPaper(string $op, array &$row, ?array $old, AuthUser $u): void
    {
        self::checkTimes($op, $row, $old, $u);
        $total = (float)($row['total_marks'] ?? $old['total_marks'] ?? 0);
        $pass = (float)($row['passing_marks'] ?? $old['passing_marks'] ?? 0);
        if ($pass > $total) {
            self::fail('passing_marks', 'Passing marks cannot exceed total marks.');
        }
        $exam = Db::one('SELECT class_id, start_date, end_date, results_published FROM examinations WHERE id=?', [$row['examination_id'] ?? $old['examination_id'] ?? 0]);
        $course = Db::one('SELECT class_id FROM courses WHERE id=?', [$row['course_id'] ?? $old['course_id'] ?? 0]);
        if ($exam && $course && (int)$exam['class_id'] !== (int)$course['class_id']) {
            self::fail('course_id', 'Course belongs to a different class than the examination.');
        }
        if ($exam && (int)$exam['results_published'] === 1) {
            throw new ApiException(409, 'Results are published for this examination; unpublish first.', 'results_published');
        }
        $date = $row['exam_date'] ?? $old['exam_date'] ?? null;
        if ($exam && $date && (($exam['start_date'] && $date < $exam['start_date']) || ($exam['end_date'] && $date > $exam['end_date']))) {
            self::fail('exam_date', 'Paper date is outside the examination period.');
        }
    }

    private static function resetGrades(string $op, int $id, array $row, AuthUser $u): void
    {
        Grades::reset();
    }

    private static function stampAnnouncement(string $op, array &$row, ?array $old, AuthUser $u): void
    {
        if ($op === 'create') {
            $row['created_by'] = $u->id;
            $row['publish_at'] = Util::now();
            $row['audience'] ??= 'all';
            $row['status'] = $row['status'] ?? 'published';
            if ($row['status'] === 'published') {
                $u->need('announcements.publish');
            }
        } elseif (($row['status'] ?? null) === 'published' && ($old['status'] ?? '') !== 'published') {
            $u->need('announcements.publish');
            $row['publish_at'] = Util::now();
        }
    }

    private static function notifyAnnouncement(string $op, int $id, array $row, AuthUser $u): void
    {
        $a = Db::one('SELECT * FROM announcements WHERE id=?', [$id]);
        if (!$a || $a['status'] !== 'published' || ($op === 'update' && !isset($row['publish_at']))) {
            return;
        }
        $roles = match ($a['audience']) { 'students' => ['student'], 'teachers' => ['teacher'], 'coordinators' => ['coordinator'], default => ['student', 'teacher', 'coordinator'] };
        $uids = $a['class_id'] ? array_merge(Notifier::studentsOfClass((int)$a['class_id']), Notifier::usersByRole('teacher', 'coordinator')) : Notifier::usersByRole(...$roles);
        if ($a['class_id'] && $a['audience'] === 'students') {
            $uids = Notifier::studentsOfClass((int)$a['class_id']);
        }
        Notifier::toUsers($uids, $a['title'], mb_substr($a['body'], 0, 200), 'announcement', ['announcement_id' => $id], 'announcements.view');
    }

    private static function stampStation(string $op, array &$row, ?array $old, AuthUser $u): void
    {
        if ($op === 'create') {
            $row['code'] = TeacherAttSvc::newStationCode();
            $row['created_by'] = $u->id;
            $row['created_at'] = Util::now();
            $row['radius_m'] ??= (int)Settings::get('station_default_radius_m');
            $row['allowed_days'] ??= '1,2,3,4,5,6,7';
            $row['outside_policy'] ??= 'reject';
            $row['max_accuracy_m'] ??= (int)Settings::get('station_max_accuracy_m');
        }
        if (isset($row['allowed_days']) && !preg_match('/^[1-7](,[1-7])*$/', (string)$row['allowed_days'])) {
            self::fail('allowed_days', 'Use day numbers 1-7 separated by commas.');
        }
        if (!empty($row['allowed_from']) && !empty($row['allowed_to']) && Util::minutes($row['allowed_to']) <= Util::minutes($row['allowed_from'])) {
            self::fail('allowed_to', 'Allowed-to must be after allowed-from.');
        }
    }
}
