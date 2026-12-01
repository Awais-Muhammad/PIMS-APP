<?php
declare(strict_types=1);

namespace Uni;

/** Examinations & results, fees, assignments/materials/files, leaves and reports. */
final class LearningCtl
{
    // ------------------------------------------------------------------ helpers

    private static function paper(int $id): array
    {
        $p = Db::one('SELECT ep.*, e.name AS exam_name, e.class_id, e.semester_id, e.results_published, sub.name AS subject, sub.code FROM exam_papers ep JOIN examinations e ON e.id=ep.examination_id JOIN courses c ON c.id=ep.course_id JOIN subjects sub ON sub.id=c.subject_id WHERE ep.id=?', [$id]);
        if (!$p) {
            throw new ApiException(404, 'Exam paper not found', 'not_found');
        }
        return $p;
    }

    private static function teacherOfCourse(AuthUser $u, int $courseId): bool
    {
        return $u->is('teacher') && (bool)Db::val('SELECT id FROM teacher_assignments WHERE teacher_id=? AND course_id=?', [$u->teacherId() ?? 0, $courseId]);
    }

    private static function paperStudents(array $paper): array
    {
        return Db::all("SELECT s.id AS student_id, s.reg_no, u.full_name, m.obtained_marks, m.is_absent FROM enrollments e JOIN students s ON s.id=e.student_id JOIN users u ON u.id=s.user_id
            LEFT JOIN marks m ON m.paper_id=? AND m.student_id=s.id WHERE e.class_id=? AND e.semester_id=? AND e.status<>'dropped' ORDER BY s.reg_no", [$paper['id'], $paper['class_id'], $paper['semester_id']]);
    }

    private static function resultCardPdf(array $c): Response
    {
        $pdf = new Pdf('Result Card - ' . Settings::get('institution_name'));
        $pdf->keyValue('Name', (string)$c['student']['full_name']);
        $pdf->keyValue('Reg. No', (string)$c['student']['reg_no']);
        $pdf->keyValue('Program', (string)$c['student']['program']);
        $pdf->keyValue('Examination', (string)$c['examination']['name']);
        $pdf->keyValue('Class / Semester', $c['examination']['class_name'] . ' / ' . $c['examination']['semester_name']);
        $pdf->paragraph(' ');
        $rows = array_map(fn($s) => [$s['code'], $s['subject'], $s['credit_hours'], $s['total'], $s['absent'] ? 'ABS' : $s['obtained'], $s['percentage'] . '%', $s['grade'], $s['status']], $c['subjects']);
        $pdf->table(['Code', 'Subject', 'Cr.Hr', 'Total', 'Obtained', '%', 'Grade', 'Result'], $rows, [1.2, 3.2, 0.8, 1, 1.1, 1, 0.9, 1]);
        $pdf->paragraph(' ');
        $s = $c['summary'];
        $pdf->keyValue('Total / Obtained', $s['total_marks'] . ' / ' . $s['obtained_marks']);
        $pdf->keyValue('Percentage', $s['percentage'] . '%  Grade: ' . $s['grade']);
        $pdf->keyValue('GPA', (string)$s['gpa']);
        $pdf->keyValue('CGPA', $c['cgpa']['cgpa'] === null ? '-' : (string)$c['cgpa']['cgpa']);
        $pdf->keyValue('Result', strtoupper((string)$s['result_status']));
        return Response::raw($pdf->output(), 'application/pdf', 'result_' . $c['student']['reg_no'] . '.pdf');
    }

    private static function voucherPdf(array $v, array $student, array $payments): Response
    {
        $c = Fees::compute($v);
        $pdf = new Pdf('Fee Voucher ' . $v['voucher_no']);
        $pdf->keyValue('Student', $student['full_name'] . ' (' . $student['reg_no'] . ')');
        $pdf->keyValue('Fee', (string)$v['title'] . ($v['period_label'] ? ' - ' . $v['period_label'] : ''));
        $pdf->keyValue('Issue / Due date', $v['issue_date'] . ' / ' . $v['due_date']);
        $pdf->paragraph(' ');
        foreach (['Amount' => $c['gross'], 'Discount' => -$c['discount'], 'Scholarship' => -$c['scholarship'], 'Late fine' => $c['fine'], 'Total payable' => $c['total'], 'Paid' => $c['paid'], 'Outstanding' => $c['outstanding']] as $k => $val) {
            $pdf->keyValue($k, number_format((float)$val, 2));
        }
        $pdf->keyValue('Status', strtoupper((string)$v['status']));
        if ($payments) {
            $pdf->paragraph(' ');
            $pdf->heading('Payments');
            $pdf->table(['Date', 'Amount', 'Method', 'Reference'], array_map(fn($p) => [$p['paid_at'], number_format((float)$p['amount'], 2), $p['method'], $p['reference'] ?? ''], $payments), [2, 1.2, 1, 2]);
        }
        return Response::raw($pdf->output(), 'application/pdf', $v['voucher_no'] . '.pdf');
    }

    private static function relatedToCourse(AuthUser $u, int $courseId): bool
    {
        $c = Db::one('SELECT * FROM courses WHERE id=?', [$courseId]);
        if (!$c) {
            return false;
        }
        if (self::teacherOfCourse($u, $courseId)) {
            return true;
        }
        if ($u->is('student') && ($sid = $u->studentId())) {
            return AttendanceSvc::isEnrolled($sid, $c);
        }
        return $u->is('super_admin', 'coordinator') || $u->can('assignments.manage');
    }

    private static function assignmentRow(int $id): array
    {
        $a = Db::one('SELECT a.*, sub.name AS subject, f.original_name AS file_name FROM assignments a JOIN courses c ON c.id=a.course_id JOIN subjects sub ON sub.id=c.subject_id LEFT JOIN files f ON f.id=a.file_id WHERE a.id=?', [$id]);
        if (!$a) {
            throw new ApiException(404, 'Assignment not found', 'not_found');
        }
        return $a;
    }

    private static function ownsAssignment(AuthUser $u, array $a): bool
    {
        return ($u->is('teacher') && (int)$a['teacher_id'] === $u->teacherId()) || $u->can('assignments.manage');
    }

    private static function fileAllowed(AuthUser $u, array $f): bool
    {
        if ((int)$f['owner_id'] === $u->id || $u->isSuper()) {
            return true;
        }
        if (!$u->can('assignments.view')) {
            return false;
        }
        if ($a = Db::one('SELECT course_id FROM assignments WHERE file_id=?', [$f['id']])) {
            return self::relatedToCourse($u, (int)$a['course_id']);
        }
        if ($m = Db::one('SELECT course_id FROM materials WHERE file_id=?', [$f['id']])) {
            return self::relatedToCourse($u, (int)$m['course_id']);
        }
        if ($s = Db::one('SELECT a.teacher_id, st.user_id FROM assignment_submissions s JOIN assignments a ON a.id=s.assignment_id JOIN students st ON st.id=s.student_id WHERE s.file_id=?', [$f['id']])) {
            return ($u->is('teacher') && (int)$s['teacher_id'] === $u->teacherId()) || (int)$s['user_id'] === $u->id || $u->can('assignments.manage');
        }
        return false;
    }

    private static function fmt(Request $q, string $perm = 'reports.export'): string
    {
        $f = (string)$q->input('format', 'json');
        if ($f !== 'json') {
            if (!in_array($f, ['csv', 'xlsx', 'pdf'], true)) {
                throw new ApiException(422, 'format must be json, csv, xlsx or pdf', 'validation_failed');
            }
            Perm::need(Auth::require($q), $perm);
        }
        return $f;
    }

    // ------------------------------------------------------------------ routes

    public static function routes(Router $r): void
    {
        self::examRoutes($r);
        self::feeRoutes($r);
        self::assignmentRoutes($r);
        self::leaveRoutes($r);
        self::reportRoutes($r);
    }

    private static function examRoutes(Router $r): void
    {
        $r->get('/me/exams', function (Request $q) {
            $u = Auth::require($q);
            Perm::need($u, 'exams.view');
            $sql = "SELECT ep.id, e.name AS exam, e.exam_type, sub.name AS subject, ep.exam_date, ep.start_time, ep.end_time, ep.room, ep.total_marks FROM exam_papers ep JOIN examinations e ON e.id=ep.examination_id JOIN courses c ON c.id=ep.course_id JOIN subjects sub ON sub.id=c.subject_id";
            if ($u->is('student')) {
                $en = TimetableSvc::enrollmentOf($u->requireStudent());
                return ['data' => $en ? Db::all($sql . " WHERE e.class_id=? AND e.status<>'draft' AND (c.section_id IS NULL OR c.section_id=?) ORDER BY ep.exam_date, ep.start_time", [$en['class_id'], (int)($en['section_id'] ?? 0)]) : []];
            }
            if ($u->is('teacher')) {
                return ['data' => Db::all($sql . ' JOIN teacher_assignments ta ON ta.course_id=c.id WHERE ta.teacher_id=? ORDER BY ep.exam_date', [$u->requireTeacher()])];
            }
            return ['data' => Db::all($sql . ' ORDER BY ep.exam_date DESC LIMIT 200')];
        });
        $r->get('/papers/{id}/marks', function (Request $q, array $p) {
            $u = Auth::require($q);
            $paper = self::paper((int)$p['id']);
            if (!self::teacherOfCourse($u, (int)$paper['course_id'])) {
                Perm::need($u, 'results.manage');
            } else {
                Perm::need($u, 'results.view');
            }
            return ['paper' => $paper, 'students' => self::paperStudents($paper)];
        });
        $r->put('/papers/{id}/marks', function (Request $q, array $p) {
            $u = Auth::require($q);
            $paper = self::paper((int)$p['id']);
            if (!self::teacherOfCourse($u, (int)$paper['course_id'])) {
                Perm::need($u, 'results.manage');
            }
            if (!$u->can('results.create') && !$u->can('results.edit')) {
                Perm::need($u, 'results.create');
            }
            if ((int)$paper['results_published']) {
                throw new ApiException(409, 'Results are already published. Ask an administrator to unpublish first.', 'results_published');
            }
            $entries = $q->body['entries'] ?? null;
            if (!is_array($entries) || !$entries) {
                throw new ApiException(422, 'entries is required', 'validation_failed');
            }
            $enrolled = array_column(self::paperStudents($paper), 'student_id');
            $errors = [];
            $rows = [];
            foreach ($entries as $i => $e) {
                $sid = (int)($e['student_id'] ?? 0);
                $abs = !empty($e['is_absent']) && filter_var($e['is_absent'], FILTER_VALIDATE_BOOLEAN);
                $obt = isset($e['obtained_marks']) && $e['obtained_marks'] !== '' && is_numeric($e['obtained_marks']) ? (float)$e['obtained_marks'] : null;
                if (!in_array($sid, array_map('intval', $enrolled), true)) {
                    $errors[$i] = 'Student is not enrolled in this class.';
                    continue;
                }
                try {
                    Grades::validateMark($obt, $abs, (float)$paper['total_marks']);
                } catch (ApiException $ex) {
                    $errors[$i] = $ex->getMessage();
                    continue;
                }
                $rows[] = [$sid, $abs ? null : $obt, $abs ? 1 : 0];
            }
            if ($errors) {
                throw new ApiException(422, 'Some marks are invalid.', 'validation_failed', ['entries' => $errors]);
            }
            Db::tx(function () use ($rows, $p, $u) {
                foreach ($rows as [$sid, $obt, $abs]) {
                    Db::upsert('marks', ['paper_id' => (int)$p['id'], 'student_id' => $sid, 'obtained_marks' => $obt, 'is_absent' => $abs, 'entered_by' => $u->id, 'updated_at' => Util::now()], ['paper_id', 'student_id']);
                }
            });
            Audit::log($u->id, 'marks_saved', 'exam_paper', $p['id'], ['count' => count($rows)]);
            return ['saved' => count($rows)];
        });
        $r->post('/examinations/{id}/publish-results', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'results.publish');
            return Grades::publish((int)$p['id'], $u->id);
        });
        $r->post('/examinations/{id}/unpublish-results', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'results.publish');
            Grades::unpublish((int)$p['id'], $u->id);
            return ['ok' => true];
        });
        $r->get('/examinations/{id}/report', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'results.view');
            if ($u->is('student')) {
                throw new ApiException(403, 'Not allowed', 'role_forbidden');
            }
            $format = self::fmt($q, 'results.export');
            $exam = Db::one('SELECT * FROM examinations WHERE id=?', [(int)$p['id']]);
            if (!$exam) {
                throw new ApiException(404, 'Examination not found', 'not_found');
            }
            $students = Db::all("SELECT s.id, s.reg_no, u.full_name FROM enrollments e JOIN students s ON s.id=e.student_id JOIN users u ON u.id=s.user_id WHERE e.class_id=? AND e.semester_id=? AND e.status<>'dropped' ORDER BY s.reg_no", [$exam['class_id'], $exam['semester_id']]);
            $rows = [];
            foreach ($students as $s) {
                $papers = Db::all('SELECT ep.total_marks, ep.passing_marks, sub.credit_hours, m.obtained_marks, m.is_absent FROM exam_papers ep JOIN courses c ON c.id=ep.course_id JOIN subjects sub ON sub.id=c.subject_id LEFT JOIN marks m ON m.paper_id=ep.id AND m.student_id=? WHERE ep.examination_id=?', [$s['id'], $exam['id']]);
                $sum = Grades::summarise(array_map(fn($x) => ['obtained' => (float)($x['obtained_marks'] ?? 0), 'total' => (float)$x['total_marks'], 'passing' => (float)$x['passing_marks'], 'credit' => (float)$x['credit_hours'], 'absent' => (bool)(int)($x['is_absent'] ?? 0)], $papers));
                $rows[] = [$s['reg_no'], $s['full_name'], $sum['total'], $sum['obtained'], $sum['percentage'], $sum['grade'], $sum['gpa'], strtoupper($sum['status'])];
            }
            return Export::table($format, 'Class result ' . $exam['name'], ['Reg No', 'Name', 'Total', 'Obtained', '%', 'Grade', 'GPA', 'Result'], $rows, [1.3, 3, 1, 1, 0.9, 0.9, 0.9, 1]);
        });
        $r->get('/me/results', function (Request $q) {
            $u = Auth::require($q);
            Perm::need($u, 'results.view');
            $sid = $u->requireStudent();
            return ['data' => Db::all('SELECT r.examination_id, e.name AS exam, e.exam_type, sem.name AS semester, r.total_marks, r.obtained_marks, r.percentage, r.grade, r.gpa, r.result_status, r.published_at
                FROM results r JOIN examinations e ON e.id=r.examination_id JOIN semesters sem ON sem.id=e.semester_id WHERE r.student_id=? AND e.results_published=1 ORDER BY r.published_at DESC', [$sid]), 'cgpa' => Grades::cgpa($sid)];
        });
        $r->get('/me/results/{exam}', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'results.view');
            $card = self::publishedCard((int)$p['exam'], $u->requireStudent());
            return $card;
        });
        $r->get('/me/results/{exam}/pdf', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'results.view');
            return self::resultCardPdf(self::publishedCard((int)$p['exam'], $u->requireStudent()));
        });
        $r->get('/students/{sid}/result-card/{exam}', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'results.view');
            if ($u->is('student')) {
                throw new ApiException(403, 'Not allowed', 'role_forbidden');
            }
            $card = Grades::card((int)$p['exam'], (int)$p['sid']);
            return $q->input('format') === 'pdf' ? self::resultCardPdf($card) : $card;
        });
    }

    private static function publishedCard(int $examId, int $studentId): array
    {
        $e = Db::one('SELECT results_published FROM examinations WHERE id=?', [$examId]);
        if (!$e || !(int)$e['results_published']) {
            throw new ApiException(404, 'Result not published', 'not_found');
        }
        return Grades::card($examId, $studentId);
    }

    private static function feeRoutes(Router $r): void
    {
        $staff = function (Request $q, string $perm): AuthUser {
            $u = Auth::require($q);
            if ($u->is('student', 'teacher')) {
                throw new ApiException(403, 'Not allowed', 'role_forbidden');
            }
            Perm::need($u, $perm);
            return $u;
        };
        $r->get('/me/fees', function (Request $q) {
            $u = Auth::require($q);
            Perm::need($u, 'fees.view');
            return Fees::studentSummary($u->requireStudent());
        });
        $r->get('/me/fees/{id}/pdf', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'fees.view');
            $sid = $u->requireStudent();
            $v = Db::one('SELECT * FROM fee_vouchers WHERE id=? AND student_id=?', [(int)$p['id'], $sid]);
            if (!$v) {
                throw new ApiException(404, 'Voucher not found', 'not_found');
            }
            $st = Db::one('SELECT s.reg_no, u.full_name FROM students s JOIN users u ON u.id=s.user_id WHERE s.id=?', [$sid]);
            return self::voucherPdf($v, $st, Db::all("SELECT * FROM payments WHERE voucher_id=? AND status='valid'", [$v['id']]));
        });
        $r->get('/fees/vouchers', function (Request $q) use ($staff) {
            $staff($q, 'fees.view');
            $w = [];
            $p = [];
            foreach (['student_id' => 'v.student_id', 'status' => 'v.status'] as $k => $col) {
                if (($x = $q->input($k)) !== null && $x !== '') {
                    $w[] = "$col=?";
                    $p[] = $x;
                }
            }
            if ($cid = (int)$q->input('class_id', 0)) {
                $w[] = "EXISTS (SELECT 1 FROM enrollments e WHERE e.student_id=v.student_id AND e.class_id=? AND e.status='enrolled')";
                $p[] = $cid;
            }
            if (($s = trim((string)$q->input('q', ''))) !== '') {
                $w[] = '(v.voucher_no LIKE ? OR st.reg_no LIKE ? OR u.full_name LIKE ?)';
                $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $s) . '%';
                array_push($p, $like, $like, $like);
            }
            $page = max(1, $q->int('page', 1));
            $per = max(1, min(100, $q->int('per_page', 25)));
            $from = 'FROM fee_vouchers v JOIN students st ON st.id=v.student_id JOIN users u ON u.id=st.user_id' . ($w ? ' WHERE ' . implode(' AND ', $w) : '');
            $rows = Db::all("SELECT v.*, st.reg_no, u.full_name $from ORDER BY v.id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $p);
            return ['data' => array_map([Fees::class, 'decorate'], $rows), 'meta' => ['page' => $page, 'per_page' => $per, 'total' => (int)Db::val("SELECT COUNT(*) $from", $p)]];
        });
        $r->post('/fees/vouchers', function (Request $q) use ($staff) {
            $u = $staff($q, 'fees.create');
            $v = Validator::check($q->body, ['student_id' => 'required|int', 'title' => 'required|string|max:190', 'amount' => 'required|numeric|min:0.01', 'discount' => 'nullable|numeric|min:0', 'scholarship' => 'nullable|numeric|min:0',
                'issue_date' => 'nullable|date', 'due_date' => 'nullable|date', 'period_label' => 'nullable|string|max:60', 'late_fine_per_day' => 'nullable|numeric|min:0', 'max_fine' => 'nullable|numeric|min:0', 'structure_id' => 'nullable|int']);
            if (!Db::val('SELECT id FROM students WHERE id=?', [$v['student_id']])) {
                throw new ApiException(422, 'Student not found', 'validation_failed');
            }
            $id = Fees::createVoucher((int)$v['student_id'], $v, $u->id);
            Audit::log($u->id, 'voucher_created', 'fee_voucher', $id);
            return Response::json(Fees::decorate(Db::one('SELECT * FROM fee_vouchers WHERE id=?', [$id])), 201);
        });
        $r->post('/fees/generate', function (Request $q) use ($staff) {
            $u = $staff($q, 'fees.create');
            $v = Validator::check($q->body, ['structure_id' => 'required|int', 'class_id' => 'required|int', 'section_id' => 'nullable|int', 'due_date' => 'nullable|date', 'period_label' => 'nullable|string|max:60']);
            $res = Fees::generate((int)$v['structure_id'], (int)$v['class_id'], $v['section_id'] ?? null, $v['due_date'] ?? null, $v['period_label'] ?? null, $u->id);
            Audit::log($u->id, 'vouchers_generated', 'fee_structure', $v['structure_id'], $res);
            return $res;
        });
        $r->get('/fees/vouchers/{id}', function (Request $q, array $p) use ($staff) {
            $staff($q, 'fees.view');
            $v = Db::one('SELECT v.*, st.reg_no, u.full_name FROM fee_vouchers v JOIN students st ON st.id=v.student_id JOIN users u ON u.id=st.user_id WHERE v.id=?', [(int)$p['id']]);
            if (!$v) {
                throw new ApiException(404, 'Voucher not found', 'not_found');
            }
            return Fees::decorate($v) + ['payments' => Db::all('SELECT * FROM payments WHERE voucher_id=? ORDER BY id', [$v['id']])];
        });
        $r->put('/fees/vouchers/{id}', function (Request $q, array $p) use ($staff) {
            $u = $staff($q, 'fees.edit');
            $v = Db::one('SELECT * FROM fee_vouchers WHERE id=?', [(int)$p['id']]);
            if (!$v) {
                throw new ApiException(404, 'Voucher not found', 'not_found');
            }
            if (in_array($v['status'], ['paid', 'cancelled'], true)) {
                throw new ApiException(409, 'A ' . $v['status'] . ' voucher cannot be edited.', 'voucher_closed');
            }
            $d = Validator::check($q->body, ['discount' => 'numeric|min:0', 'scholarship' => 'numeric|min:0', 'due_date' => 'date', 'late_fine_per_day' => 'numeric|min:0', 'max_fine' => 'nullable|numeric|min:0'], true);
            $disc = (float)($d['discount'] ?? $v['discount']);
            $sch = (float)($d['scholarship'] ?? $v['scholarship']);
            if ($disc + $sch > (float)$v['amount']) {
                throw new ApiException(422, 'Discount + scholarship cannot exceed the amount.', 'validation_failed');
            }
            Db::update('fee_vouchers', $d, 'id=?', [$v['id']]);
            Audit::log($u->id, 'voucher_updated', 'fee_voucher', $v['id'], $d);
            return Fees::decorate(Db::one('SELECT * FROM fee_vouchers WHERE id=?', [$v['id']]));
        });
        $r->post('/fees/vouchers/{id}/cancel', function (Request $q, array $p) use ($staff) {
            $u = $staff($q, 'fees.edit');
            $v = Db::one('SELECT * FROM fee_vouchers WHERE id=?', [(int)$p['id']]);
            if (!$v) {
                throw new ApiException(404, 'Voucher not found', 'not_found');
            }
            if ((float)$v['paid_amount'] > 0) {
                throw new ApiException(409, 'A voucher with payments cannot be cancelled. Void the payments first.', 'voucher_has_payments');
            }
            Db::update('fee_vouchers', ['status' => 'cancelled'], 'id=?', [$v['id']]);
            Audit::log($u->id, 'voucher_cancelled', 'fee_voucher', $v['id']);
            return ['ok' => true];
        });
        $r->post('/fees/vouchers/{id}/payments', function (Request $q, array $p) use ($staff) {
            $u = $staff($q, 'fees.manage');
            $v = Validator::check($q->body, ['amount' => 'required|numeric|min:0.01', 'method' => 'nullable|string|in:cash,bank,online,other', 'reference' => 'nullable|string|max:100', 'note' => 'nullable|string|max:190']);
            return Response::json(Fees::pay((int)$p['id'], (float)$v['amount'], $v['method'] ?? 'cash', $v['reference'] ?? null, $u->id, $v['note'] ?? null), 201);
        });
        $r->post('/fees/payments/{id}/void', function (Request $q, array $p) use ($staff) {
            $u = $staff($q, 'fees.manage');
            return Fees::voidPayment((int)$p['id'], $u->id);
        });
        $r->get('/fees/vouchers/{id}/pdf', function (Request $q, array $p) use ($staff) {
            $staff($q, 'fees.view');
            $v = Db::one('SELECT * FROM fee_vouchers WHERE id=?', [(int)$p['id']]);
            if (!$v) {
                throw new ApiException(404, 'Voucher not found', 'not_found');
            }
            $st = Db::one('SELECT s.reg_no, u.full_name FROM students s JOIN users u ON u.id=s.user_id WHERE s.id=?', [$v['student_id']]);
            return self::voucherPdf($v, $st, Db::all("SELECT * FROM payments WHERE voucher_id=? AND status='valid'", [$v['id']]));
        });
    }

    private static function assignmentRoutes(Router $r): void
    {
        $r->get('/assignments', function (Request $q) {
            $u = Auth::require($q);
            Perm::need($u, 'assignments.view');
            $base = 'SELECT a.id, a.course_id, a.title, a.instructions, a.due_at, a.max_marks, a.status, a.file_id, sub.name AS subject, f.original_name AS file_name FROM assignments a JOIN courses c ON c.id=a.course_id JOIN subjects sub ON sub.id=c.subject_id LEFT JOIN files f ON f.id=a.file_id';
            $cid = (int)$q->input('course_id', 0);
            if ($u->is('student')) {
                $sid = $u->requireStudent();
                $en = TimetableSvc::enrollmentOf($sid);
                if (!$en) {
                    return ['data' => []];
                }
                $rows = Db::all($base . " WHERE a.status<>'draft' AND c.class_id=? AND (c.section_id IS NULL OR c.section_id=?)" . ($cid ? ' AND a.course_id=' . $cid : '') . ' ORDER BY a.due_at DESC LIMIT 200', [$en['class_id'], (int)($en['section_id'] ?? 0)]);
                foreach ($rows as &$a) {
                    $a['submission'] = Db::one('SELECT id, submitted_at, is_late, status, marks, feedback FROM assignment_submissions WHERE assignment_id=? AND student_id=?', [$a['id'], $sid]);
                }
                return ['data' => $rows];
            }
            if ($u->is('teacher')) {
                $rows = Db::all($base . ' WHERE a.teacher_id=?' . ($cid ? ' AND a.course_id=' . $cid : '') . ' ORDER BY a.due_at DESC LIMIT 200', [$u->requireTeacher()]);
            } else {
                $rows = Db::all($base . ($cid ? ' WHERE a.course_id=' . $cid : '') . ' ORDER BY a.due_at DESC LIMIT 200');
            }
            foreach ($rows as &$a) {
                $a['submissions'] = (int)Db::val('SELECT COUNT(*) FROM assignment_submissions WHERE assignment_id=?', [$a['id']]);
            }
            return ['data' => $rows];
        });
        $r->post('/assignments', function (Request $q) {
            $u = Auth::require($q);
            Perm::need($u, 'assignments.create');
            $tid = $u->requireTeacher();
            $v = Validator::check($q->body, ['course_id' => 'required|int', 'title' => 'required|string|max:190', 'instructions' => 'nullable|string|max:5000', 'due_at' => 'required|datetime', 'max_marks' => 'nullable|numeric|min:1|max:1000', 'status' => 'nullable|string|in:draft,published']);
            if (!self::teacherOfCourse($u, (int)$v['course_id'])) {
                throw new ApiException(403, 'You are not assigned to this course.', 'not_assigned');
            }
            if ($v['due_at'] <= Util::now()) {
                throw new ApiException(422, 'Deadline must be in the future.', 'validation_failed', ['fields' => ['due_at' => 'Must be in the future']]);
            }
            $fileId = null;
            if (!empty($q->files['file']['name'])) {
                $fileId = (int)Files::store($q->files['file'], 'assignment', $u->id)['id'];
            }
            $status = $v['status'] ?? 'published';
            $id = Db::insert('assignments', ['course_id' => $v['course_id'], 'teacher_id' => $tid, 'title' => $v['title'], 'instructions' => $v['instructions'] ?? null, 'due_at' => $v['due_at'], 'max_marks' => $v['max_marks'] ?? 10, 'file_id' => $fileId, 'status' => $status, 'created_at' => Util::now()]);
            if ($status === 'published') {
                Notifier::toUsers(Notifier::studentsOfCourse((int)$v['course_id']), 'New assignment', $v['title'] . ' - due ' . $v['due_at'], 'assignment_new', ['assignment_id' => $id], 'assignments.view');
            }
            Audit::log($u->id, 'assignment_created', 'assignment', $id);
            return Response::json(self::assignmentRow($id), 201);
        });
        $r->get('/assignments/{id}', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'assignments.view');
            $a = self::assignmentRow((int)$p['id']);
            if (!self::relatedToCourse($u, (int)$a['course_id']) || ($u->is('student') && $a['status'] === 'draft')) {
                throw new ApiException(403, 'Not allowed', 'permission_denied');
            }
            if ($u->is('student')) {
                $a['submission'] = Db::one('SELECT id, submitted_at, is_late, status, marks, feedback, answer_text, file_id FROM assignment_submissions WHERE assignment_id=? AND student_id=?', [$a['id'], $u->requireStudent()]);
            }
            return $a;
        });
        $r->put('/assignments/{id}', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'assignments.edit');
            $a = self::assignmentRow((int)$p['id']);
            if (!self::ownsAssignment($u, $a)) {
                throw new ApiException(403, 'Not your assignment.', 'permission_denied');
            }
            $v = Validator::check($q->body, ['title' => 'string|max:190', 'instructions' => 'nullable|string|max:5000', 'due_at' => 'datetime', 'max_marks' => 'numeric|min:1|max:1000', 'status' => 'string|in:draft,published,closed'], true);
            Db::update('assignments', $v, 'id=?', [$a['id']]);
            return self::assignmentRow((int)$a['id']);
        });
        $r->delete('/assignments/{id}', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'assignments.delete');
            $a = self::assignmentRow((int)$p['id']);
            if (!self::ownsAssignment($u, $a)) {
                throw new ApiException(403, 'Not your assignment.', 'permission_denied');
            }
            foreach (Db::all('SELECT file_id FROM assignment_submissions WHERE assignment_id=? AND file_id IS NOT NULL', [$a['id']]) as $s) {
                Files::delete((int)$s['file_id']);
            }
            Db::delete('assignments', 'id=?', [$a['id']]);
            Files::delete($a['file_id'] ? (int)$a['file_id'] : null);
            return ['deleted' => true];
        });
        $r->get('/assignments/{id}/submissions', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'assignments.view');
            $a = self::assignmentRow((int)$p['id']);
            if (!self::ownsAssignment($u, $a)) {
                throw new ApiException(403, 'Not your assignment.', 'permission_denied');
            }
            $course = Db::one('SELECT * FROM courses WHERE id=?', [$a['course_id']]);
            $rows = [];
            foreach (AttendanceSvc::enrolledStudents($course) as $s) {
                $sub = Db::one('SELECT id, submitted_at, is_late, status, marks, feedback, answer_text, file_id FROM assignment_submissions WHERE assignment_id=? AND student_id=?', [$a['id'], $s['id']]);
                $rows[] = ['student_id' => (int)$s['id'], 'reg_no' => $s['reg_no'], 'full_name' => $s['full_name'], 'submission' => $sub];
            }
            return ['assignment' => $a, 'data' => $rows];
        });
        $r->post('/assignments/{id}/submit', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'assignments.create');
            $sid = $u->requireStudent();
            $a = self::assignmentRow((int)$p['id']);
            if ($a['status'] !== 'published' || !self::relatedToCourse($u, (int)$a['course_id'])) {
                throw new ApiException(409, 'This assignment is not open for submission.', 'assignment_closed');
            }
            $text = isset($q->body['answer_text']) ? trim((string)$q->body['answer_text']) : '';
            $hasFile = !empty($q->files['file']['name']);
            if ($text === '' && !$hasFile) {
                throw new ApiException(422, 'Attach a PDF/image or write an answer.', 'validation_failed');
            }
            if (mb_strlen($text) > 10000) {
                throw new ApiException(422, 'Answer text is too long.', 'validation_failed');
            }
            $old = Db::one('SELECT * FROM assignment_submissions WHERE assignment_id=? AND student_id=?', [$a['id'], $sid]);
            if ($old && $old['status'] !== 'submitted') {
                throw new ApiException(409, 'Your submission has already been graded.', 'already_graded');
            }
            $fileId = $old['file_id'] ?? null;
            if ($hasFile) {
                $fileId = (int)Files::store($q->files['file'], 'submission', $u->id)['id'];
            }
            $late = Util::now() > $a['due_at'] ? 1 : 0;
            Db::upsert('assignment_submissions', ['assignment_id' => $a['id'], 'student_id' => $sid, 'file_id' => $fileId, 'answer_text' => $text ?: null, 'submitted_at' => Util::now(), 'is_late' => $late, 'status' => 'submitted'], ['assignment_id', 'student_id'], ['file_id', 'answer_text', 'submitted_at', 'is_late']);
            if ($hasFile && $old && $old['file_id']) {
                Files::delete((int)$old['file_id']);
            }
            return Response::json(['submitted' => true, 'late' => (bool)$late], 201);
        });
        $r->put('/submissions/{id}/grade', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'assignments.edit');
            $s = Db::one('SELECT s.*, a.teacher_id, a.max_marks, a.title, st.user_id FROM assignment_submissions s JOIN assignments a ON a.id=s.assignment_id JOIN students st ON st.id=s.student_id WHERE s.id=?', [(int)$p['id']]);
            if (!$s) {
                throw new ApiException(404, 'Submission not found', 'not_found');
            }
            if (!(($u->is('teacher') && (int)$s['teacher_id'] === $u->teacherId()) || $u->can('assignments.manage'))) {
                throw new ApiException(403, 'Not your assignment.', 'permission_denied');
            }
            $v = Validator::check($q->body, ['marks' => 'required|numeric|min:0', 'feedback' => 'nullable|string|max:255']);
            if ((float)$v['marks'] > (float)$s['max_marks']) {
                throw new ApiException(422, 'Marks cannot exceed ' . $s['max_marks'] . '.', 'validation_failed');
            }
            Db::update('assignment_submissions', ['marks' => $v['marks'], 'feedback' => $v['feedback'] ?? null, 'status' => 'graded'], 'id=?', [$s['id']]);
            Notifier::toUsers([(int)$s['user_id']], 'Assignment graded', $s['title'] . ': ' . $v['marks'] . '/' . $s['max_marks'], 'assignment_graded', ['assignment_id' => (int)$s['assignment_id']], 'assignments.view');
            return ['ok' => true];
        });

        // study material
        $r->get('/materials', function (Request $q) {
            $u = Auth::require($q);
            Perm::need($u, 'assignments.view');
            $cid = (int)$q->input('course_id', 0);
            $base = 'SELECT m.id, m.course_id, m.title, m.description, m.kind, m.file_id, m.created_at, f.original_name AS file_name, f.size_bytes, sub.name AS subject FROM materials m JOIN files f ON f.id=m.file_id JOIN courses c ON c.id=m.course_id JOIN subjects sub ON sub.id=c.subject_id';
            if ($u->is('student')) {
                $en = TimetableSvc::enrollmentOf($u->requireStudent());
                return ['data' => $en ? Db::all($base . ' WHERE c.class_id=? AND (c.section_id IS NULL OR c.section_id=?)' . ($cid ? ' AND m.course_id=' . $cid : '') . ' ORDER BY m.id DESC LIMIT 200', [$en['class_id'], (int)($en['section_id'] ?? 0)]) : []];
            }
            if ($u->is('teacher')) {
                return ['data' => Db::all($base . ' WHERE m.teacher_id=?' . ($cid ? ' AND m.course_id=' . $cid : '') . ' ORDER BY m.id DESC LIMIT 200', [$u->requireTeacher()])];
            }
            return ['data' => Db::all($base . ($cid ? ' WHERE m.course_id=' . $cid : '') . ' ORDER BY m.id DESC LIMIT 200')];
        });
        $r->post('/materials', function (Request $q) {
            $u = Auth::require($q);
            Perm::need($u, 'assignments.create');
            $tid = $u->requireTeacher();
            $v = Validator::check($q->body, ['course_id' => 'required|int', 'title' => 'required|string|max:190', 'description' => 'nullable|string|max:255', 'kind' => 'nullable|string|in:notes,material']);
            if (!self::teacherOfCourse($u, (int)$v['course_id'])) {
                throw new ApiException(403, 'You are not assigned to this course.', 'not_assigned');
            }
            if (empty($q->files['file']['name'])) {
                throw new ApiException(422, 'A file is required.', 'validation_failed', ['fields' => ['file' => 'Required']]);
            }
            $f = Files::store($q->files['file'], 'material', $u->id);
            $id = Db::insert('materials', ['course_id' => $v['course_id'], 'teacher_id' => $tid, 'title' => $v['title'], 'description' => $v['description'] ?? null, 'file_id' => $f['id'], 'kind' => $v['kind'] ?? 'notes', 'created_at' => Util::now()]);
            Notifier::toUsers(Notifier::studentsOfCourse((int)$v['course_id']), 'New study material', $v['title'], 'material_new', ['material_id' => $id], 'assignments.view');
            return Response::json(['id' => $id, 'file_id' => (int)$f['id']], 201);
        });
        $r->delete('/materials/{id}', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'assignments.delete');
            $m = Db::one('SELECT * FROM materials WHERE id=?', [(int)$p['id']]);
            if (!$m) {
                throw new ApiException(404, 'Not found', 'not_found');
            }
            if (!(($u->is('teacher') && (int)$m['teacher_id'] === $u->teacherId()) || $u->can('assignments.manage'))) {
                throw new ApiException(403, 'Not your material.', 'permission_denied');
            }
            Db::delete('materials', 'id=?', [$m['id']]);
            Files::delete((int)$m['file_id']);
            return ['deleted' => true];
        });
        $r->get('/files/{id}', function (Request $q, array $p) {
            $u = Auth::require($q);
            $f = Files::find((int)$p['id']);
            if (!$f || $f['purpose'] === 'apk' || !self::fileAllowed($u, $f)) {
                throw new ApiException(404, 'File not found', 'not_found');
            }
            return Files::response($f, (bool)$q->input('inline'));
        });
    }

    private static function leaveRoutes(Router $r): void
    {
        $r->get('/leaves', function (Request $q) {
            $u = Auth::require($q);
            Perm::need($u, 'leaves.view');
            $all = $q->input('scope') === 'all';
            $sql = 'SELECT l.*, u.full_name, ro.code AS role FROM leave_applications l JOIN users u ON u.id=l.user_id JOIN roles ro ON ro.id=u.role_id';
            $w = [];
            $p = [];
            if ($all) {
                Perm::need($u, 'leaves.approve');
            } else {
                $w[] = 'l.user_id=?';
                $p[] = $u->id;
            }
            if ($st = $q->input('status')) {
                $w[] = 'l.status=?';
                $p[] = $st;
            }
            return ['data' => Db::all($sql . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY l.id DESC LIMIT 200', $p)];
        });
        $r->post('/leaves', function (Request $q) {
            $u = Auth::require($q);
            Perm::need($u, 'leaves.create');
            if (!$u->is('student', 'teacher', 'coordinator')) {
                throw new ApiException(403, 'Leave applications are for students and staff.', 'role_forbidden');
            }
            $v = Validator::check($q->body, ['leave_type' => 'nullable|string|in:casual,sick,other', 'from_date' => 'required|date', 'to_date' => 'required|date', 'reason' => 'required|string|min:5|max:500']);
            if ($v['to_date'] < $v['from_date']) {
                throw new ApiException(422, 'End date must not be before start date.', 'validation_failed', ['fields' => ['to_date' => 'Before start date']]);
            }
            if ((strtotime($v['to_date']) - strtotime($v['from_date'])) / 86400 > 60) {
                throw new ApiException(422, 'Leave cannot exceed 60 days.', 'validation_failed');
            }
            if (Db::val("SELECT id FROM leave_applications WHERE user_id=? AND status IN ('pending','approved') AND from_date <= ? AND to_date >= ?", [$u->id, $v['to_date'], $v['from_date']])) {
                throw new ApiException(409, 'You already have a leave request overlapping these dates.', 'overlap');
            }
            $id = Db::insert('leave_applications', ['user_id' => $u->id, 'leave_type' => $v['leave_type'] ?? 'casual', 'from_date' => $v['from_date'], 'to_date' => $v['to_date'], 'reason' => $v['reason'], 'status' => 'pending', 'created_at' => Util::now()]);
            $approvers = array_filter(Notifier::usersByRole('coordinator', 'super_admin'), fn($id2) => $id2 !== $u->id);
            Notifier::toUsers($approvers, 'Leave request', $u->fullName . ' requested leave ' . $v['from_date'] . ' to ' . $v['to_date'], 'leave_request', ['leave_id' => $id], 'leaves.approve');
            return Response::json(Db::one('SELECT * FROM leave_applications WHERE id=?', [$id]), 201);
        });
        $r->post('/leaves/{id}/decide', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'leaves.approve');
            $v = Validator::check($q->body, ['decision' => 'required|string|in:approved,rejected', 'note' => 'nullable|string|max:255']);
            $l = Db::one('SELECT * FROM leave_applications WHERE id=?', [(int)$p['id']]);
            if (!$l) {
                throw new ApiException(404, 'Leave not found', 'not_found');
            }
            if ((int)$l['user_id'] === $u->id) {
                throw new ApiException(403, 'You cannot decide your own leave request.', 'permission_denied');
            }
            if ($l['status'] !== 'pending') {
                throw new ApiException(409, 'This request was already ' . $l['status'] . '.', 'already_decided');
            }
            Db::update('leave_applications', ['status' => $v['decision'], 'decided_by' => $u->id, 'decided_at' => Util::now(), 'decision_note' => $v['note'] ?? null], "id=? AND status='pending'", [$l['id']]);
            Notifier::toUsers([(int)$l['user_id']], 'Leave ' . $v['decision'], 'Your leave from ' . $l['from_date'] . ' to ' . $l['to_date'] . ' was ' . $v['decision'] . '.', 'leave_decision', ['leave_id' => (int)$l['id']], 'leaves.view');
            Audit::log($u->id, 'leave_' . $v['decision'], 'leave_application', $l['id']);
            return ['ok' => true];
        });
        $r->post('/leaves/{id}/cancel', function (Request $q, array $p) {
            $u = Auth::require($q);
            Perm::need($u, 'leaves.create');
            if (!Db::update('leave_applications', ['status' => 'cancelled'], "id=? AND user_id=? AND status='pending'", [(int)$p['id'], $u->id])) {
                throw new ApiException(409, 'Only your own pending requests can be cancelled.', 'validation_failed');
            }
            return ['ok' => true];
        });
    }

    private static function reportRoutes(Router $r): void
    {
        $guard = function (Request $q): AuthUser {
            $u = Auth::require($q);
            if ($u->is('student')) {
                throw new ApiException(403, 'Not allowed', 'role_forbidden');
            }
            Perm::need($u, 'reports.view');
            return $u;
        };
        $r->get('/reports/attendance', function (Request $q) use ($guard) {
            $u = $guard($q);
            Perm::need($u, 'student_attendance.view');
            $format = self::fmt($q);
            $courseId = (int)$q->input('course_id', 0);
            $classId = (int)$q->input('class_id', 0);
            if ($u->is('teacher')) {
                if (!$courseId || !self::teacherOfCourse($u, $courseId)) {
                    throw new ApiException(403, 'Teachers can only report on their own courses (course_id).', 'permission_denied');
                }
            }
            if ($courseId) {
                $c = Db::one('SELECT * FROM courses WHERE id=?', [$courseId]);
                if (!$c) {
                    throw new ApiException(404, 'Course not found', 'not_found');
                }
                $classId = (int)$c['class_id'];
                $courses = [$c];
            } elseif ($classId) {
                $courses = Db::all("SELECT * FROM courses WHERE class_id=? AND status='active'", [$classId]);
            } else {
                throw new ApiException(422, 'class_id or course_id is required', 'validation_failed');
            }
            $from = (string)$q->input('from', '1970-01-01');
            $to = (string)$q->input('to', '2999-12-31');
            $ids = array_column($courses, 'id');
            $agg = [];
            if ($ids) {
                foreach (Db::all('SELECT sa.student_id, sa.status, COUNT(*) AS n FROM student_attendance sa JOIN attendance_sessions s ON s.id=sa.session_id WHERE s.course_id IN ' . Db::in($ids) . ' AND s.lecture_date BETWEEN ? AND ? GROUP BY sa.student_id, sa.status', array_merge($ids, [$from, $to])) as $x) {
                    $agg[$x['student_id']][$x['status']] = (int)$x['n'];
                }
            }
            $rows = [];
            $min = (float)Settings::get('min_attendance_percent');
            foreach (Db::all("SELECT s.id, s.reg_no, u.full_name FROM enrollments e JOIN students s ON s.id=e.student_id JOIN users u ON u.id=s.user_id WHERE e.class_id=? AND e.status='enrolled' ORDER BY s.reg_no", [$classId]) as $s) {
                $a = $agg[$s['id']] ?? [];
                $pr = $a['present'] ?? 0; $la = $a['late'] ?? 0; $ab = $a['absent'] ?? 0; $ex = $a['excused'] ?? 0;
                $pct = AttendanceSvc::percent($pr, $la, $ab, $ex);
                $rows[] = [$s['reg_no'], $s['full_name'], $pr, $la, $ab, $ex, $pct === null ? '-' : $pct, ($pct !== null && $pct < $min) ? 'Below ' . $min . '%' : ''];
            }
            return Export::table($format, 'Attendance report', ['Reg No', 'Name', 'Present', 'Late', 'Absent', 'Excused', '%', 'Remark'], $rows, [1.3, 3, 1, 0.8, 1, 1, 0.8, 1.6]);
        });
        $r->get('/reports/teacher-workload', function (Request $q) use ($guard) {
            $u = $guard($q);
            Perm::need($u, 'teachers.view');
            $format = self::fmt($q);
            $rows = [];
            foreach (Db::all('SELECT t.id, t.employee_no, u.full_name FROM teachers t JOIN users u ON u.id=t.user_id WHERE t.status=\'active\' ORDER BY u.full_name') as $t) {
                $courses = (int)Db::val('SELECT COUNT(*) FROM teacher_assignments WHERE teacher_id=?', [$t['id']]);
                $mins = 0;
                $periods = 0;
                foreach (Db::all("SELECT te.start_time, te.end_time FROM timetable_entries te JOIN timetables tt ON tt.id=te.timetable_id WHERE te.teacher_id=? AND tt.status='published'", [$t['id']]) as $e) {
                    $mins += Util::minutes($e['end_time']) - Util::minutes($e['start_time']);
                    $periods++;
                }
                $rows[] = [$t['employee_no'], $t['full_name'], $courses, $periods, round($mins / 60, 1)];
            }
            return Export::table($format, 'Teacher workload', ['Emp No', 'Teacher', 'Courses', 'Periods / week', 'Hours / week'], $rows, [1.3, 3, 1, 1.3, 1.3]);
        });
        $r->get('/reports/teacher-attendance', function (Request $q) use ($guard) {
            $u = $guard($q);
            Perm::need($u, 'teacher_attendance.view');
            $format = self::fmt($q);
            $from = (string)$q->input('from', date('Y-m-01'));
            $to = (string)$q->input('to', date('Y-m-t'));
            $rows = [];
            foreach (Db::all('SELECT t.id, t.employee_no, u.full_name FROM teachers t JOIN users u ON u.id=t.user_id WHERE t.status=\'active\' ORDER BY u.full_name') as $t) {
                $a = Db::one("SELECT COUNT(*) AS days, SUM(CASE WHEN status='late' THEN 1 ELSE 0 END) AS late, SUM(CASE WHEN verification_status='flagged' THEN 1 ELSE 0 END) AS flagged FROM teacher_attendance WHERE teacher_id=? AND attendance_date BETWEEN ? AND ?", [$t['id'], $from, $to]);
                $rows[] = [$t['employee_no'], $t['full_name'], (int)$a['days'], (int)$a['late'], (int)$a['flagged']];
            }
            return Export::table($format, 'Teacher attendance', ['Emp No', 'Teacher', 'Days present', 'Late', 'Flagged'], $rows, [1.3, 3, 1.2, 0.8, 1]);
        });
        $r->get('/reports/fees', function (Request $q) use ($guard) {
            $u = $guard($q);
            Perm::need($u, 'fees.view');
            $format = self::fmt($q);
            $w = ["v.status<>'cancelled'"];
            $p = [];
            if ($cid = (int)$q->input('class_id', 0)) {
                $w[] = "EXISTS (SELECT 1 FROM enrollments e WHERE e.student_id=v.student_id AND e.class_id=? AND e.status='enrolled')";
                $p[] = $cid;
            }
            $by = [];
            foreach (Db::all('SELECT v.*, st.reg_no, u.full_name FROM fee_vouchers v JOIN students st ON st.id=v.student_id JOIN users u ON u.id=st.user_id WHERE ' . implode(' AND ', $w) . ' ORDER BY st.reg_no', $p) as $v) {
                $c = Fees::compute($v);
                $k = $v['student_id'];
                $by[$k] ??= [$v['reg_no'], $v['full_name'], 0.0, 0.0, 0.0];
                $by[$k][2] += $c['total'];
                $by[$k][3] += $c['paid'];
                $by[$k][4] += $c['outstanding'];
            }
            $rows = array_values(array_map(fn($r) => [$r[0], $r[1], round($r[2], 2), round($r[3], 2), round($r[4], 2)], $by));
            return Export::table($format, 'Fee report', ['Reg No', 'Student', 'Billed', 'Paid', 'Outstanding'], $rows, [1.3, 3, 1.2, 1.2, 1.3]);
        });
    }
}
