<?php
declare(strict_types=1);

namespace Uni;

/** Marks -> percentage -> grade -> GPA/CGPA. Grade scale is configurable in the grade_scales table. */
final class Grades
{
    private static ?array $scale = null;

    public static function reset(): void
    {
        self::$scale = null;
    }

    /** @return array<int,array{min:float,grade:string,points:float,pass:bool}> highest first */
    public static function scale(): array
    {
        if (self::$scale === null) {
            self::$scale = [];
            foreach (Db::all('SELECT min_percentage, grade, grade_points, is_pass FROM grade_scales ORDER BY min_percentage DESC') as $r) {
                self::$scale[] = ['min' => (float)$r['min_percentage'], 'grade' => $r['grade'], 'points' => (float)$r['grade_points'], 'pass' => (bool)$r['is_pass']];
            }
        }
        return self::$scale;
    }

    public static function percentage(float $obtained, float $total): float
    {
        return $total > 0 ? round($obtained * 100 / $total, 2) : 0.0;
    }

    /** @return array{grade:string,points:float,pass:bool} */
    public static function forPercentage(float $pct): array
    {
        foreach (self::scale() as $s) {
            if ($pct + 1e-9 >= $s['min']) {
                return ['grade' => $s['grade'], 'points' => $s['points'], 'pass' => $s['pass']];
            }
        }
        return ['grade' => 'F', 'points' => 0.0, 'pass' => false];
    }

    /**
     * @param array<int,array{obtained:float,total:float,passing:float,credit:float,absent:bool}> $papers
     * @return array{total:float,obtained:float,percentage:float,grade:string,gpa:float,status:string}
     */
    public static function summarise(array $papers): array
    {
        $total = $obt = $cw = $credits = 0.0;
        $fail = false;
        foreach ($papers as $p) {
            $o = $p['absent'] ? 0.0 : $p['obtained'];
            $total += $p['total'];
            $obt += $o;
            $g = self::forPercentage(self::percentage($o, $p['total']));
            if ($p['absent'] || $o + 1e-9 < $p['passing'] || !$g['pass']) {
                $fail = true;
            }
            $pts = ($p['absent'] || $o + 1e-9 < $p['passing']) ? 0.0 : $g['points'];
            $cw += $pts * $p['credit'];
            $credits += $p['credit'];
        }
        $pct = self::percentage($obt, $total);
        return [
            'total' => round($total, 2), 'obtained' => round($obt, 2), 'percentage' => $pct,
            'grade' => $fail && !self::forPercentage($pct)['pass'] ? 'F' : self::forPercentage($pct)['grade'],
            'gpa' => $credits > 0 ? round($cw / $credits, 2) : 0.0,
            'status' => $fail ? 'fail' : 'pass',
        ];
    }

    public static function validateMark(?float $obtained, bool $absent, float $total): void
    {
        if ($absent) {
            return;
        }
        if ($obtained === null) {
            throw new ApiException(422, 'Marks are required unless the student is absent.', 'validation_failed');
        }
        if ($obtained < 0 || $obtained > $total) {
            throw new ApiException(422, "Marks must be between 0 and $total.", 'validation_failed', ['max' => $total]);
        }
    }

    private static function paperRows(int $examId, int $studentId): array
    {
        $rows = Db::all(
            'SELECT ep.id AS paper_id, ep.total_marks, ep.passing_marks, ep.exam_date, sub.name AS subject, sub.code, sub.credit_hours,
                    m.obtained_marks, m.is_absent
             FROM exam_papers ep
             JOIN courses c ON c.id=ep.course_id JOIN subjects sub ON sub.id=c.subject_id
             LEFT JOIN marks m ON m.paper_id=ep.id AND m.student_id=?
             WHERE ep.examination_id=? ORDER BY ep.exam_date, ep.id',
            [$studentId, $examId]
        );
        return $rows;
    }

    private static function toPapers(array $rows): array
    {
        return array_map(fn($r) => [
            'obtained' => (float)($r['obtained_marks'] ?? 0), 'total' => (float)$r['total_marks'], 'passing' => (float)$r['passing_marks'],
            'credit' => (float)$r['credit_hours'], 'absent' => (bool)($r['is_absent'] ?? 0),
        ], $rows);
    }

    /** Publish results for an examination. Fails (422) if any student/paper still has no marks. */
    public static function publish(int $examId, ?int $userId): array
    {
        $exam = Db::one('SELECT * FROM examinations WHERE id=?', [$examId]);
        if (!$exam) {
            throw new ApiException(404, 'Examination not found', 'not_found');
        }
        $papers = Db::all('SELECT id FROM exam_papers WHERE examination_id=?', [$examId]);
        if (!$papers) {
            throw new ApiException(422, 'Add at least one exam paper before publishing.', 'validation_failed');
        }
        $students = Db::all("SELECT s.id, s.user_id, s.reg_no FROM enrollments e JOIN students s ON s.id=e.student_id WHERE e.class_id=? AND e.semester_id=? AND e.status<>'dropped'", [$exam['class_id'], $exam['semester_id']]);
        if (!$students) {
            throw new ApiException(422, 'No students are enrolled in this class for the semester.', 'validation_failed');
        }
        $missing = [];
        $computed = [];
        foreach ($students as $s) {
            $rows = self::paperRows($examId, (int)$s['id']);
            foreach ($rows as $r) {
                if ($r['obtained_marks'] === null && !(int)($r['is_absent'] ?? 0)) {
                    $missing[] = ['reg_no' => $s['reg_no'], 'subject' => $r['subject']];
                }
            }
            $computed[] = [$s, self::summarise(self::toPapers($rows))];
        }
        if ($missing) {
            throw new ApiException(422, count($missing) . ' mark(s) are still missing; results cannot be published.', 'marks_incomplete', ['missing' => array_slice($missing, 0, 30)]);
        }
        Db::tx(function () use ($computed, $examId, $exam) {
            foreach ($computed as [$s, $r]) {
                Db::upsert('results', [
                    'examination_id' => $examId, 'student_id' => $s['id'], 'total_marks' => $r['total'], 'obtained_marks' => $r['obtained'],
                    'percentage' => $r['percentage'], 'grade' => $r['grade'], 'gpa' => $r['gpa'], 'result_status' => $r['status'], 'published_at' => Util::now(),
                ], ['examination_id', 'student_id']);
            }
            Db::update('examinations', ['results_published' => 1, 'status' => 'completed'], 'id=?', [$examId]);
        });
        Audit::log($userId, 'results_published', 'examination', $examId, ['students' => count($computed)]);
        Notifier::toUsers(array_column($students, 'user_id'), 'Result announced', $exam['name'] . ' results are now available.', 'results_published', ['examination_id' => $examId], 'results.view');
        return ['published' => count($computed)];
    }

    public static function unpublish(int $examId, ?int $userId): void
    {
        Db::tx(function () use ($examId) {
            Db::delete('results', 'examination_id=?', [$examId]);
            Db::update('examinations', ['results_published' => 0], 'id=?', [$examId]);
        });
        Audit::log($userId, 'results_unpublished', 'examination', $examId);
    }

    /** Result card for one student/exam (only meaningful if published). */
    public static function card(int $examId, int $studentId): array
    {
        $exam = Db::one('SELECT e.*, c.name AS class_name, sem.name AS semester_name FROM examinations e JOIN classes c ON c.id=e.class_id JOIN semesters sem ON sem.id=e.semester_id WHERE e.id=?', [$examId]);
        $res = Db::one('SELECT * FROM results WHERE examination_id=? AND student_id=?', [$examId, $studentId]);
        if (!$exam || !$res) {
            throw new ApiException(404, 'Result not published', 'not_found');
        }
        $lines = [];
        foreach (self::paperRows($examId, $studentId) as $r) {
            $o = (int)($r['is_absent'] ?? 0) ? 0.0 : (float)($r['obtained_marks'] ?? 0);
            $pct = self::percentage($o, (float)$r['total_marks']);
            $g = self::forPercentage($pct);
            $lines[] = ['subject' => $r['subject'], 'code' => $r['code'], 'credit_hours' => (float)$r['credit_hours'], 'total' => (float)$r['total_marks'],
                'passing' => (float)$r['passing_marks'], 'obtained' => $o, 'absent' => (bool)(int)($r['is_absent'] ?? 0), 'percentage' => $pct, 'grade' => $g['grade'],
                'points' => $g['points'], 'status' => ((int)($r['is_absent'] ?? 0) || $o + 1e-9 < (float)$r['passing_marks']) ? 'fail' : 'pass'];
        }
        $student = Db::one('SELECT s.reg_no, u.full_name, p.name AS program FROM students s JOIN users u ON u.id=s.user_id JOIN programs p ON p.id=s.program_id WHERE s.id=?', [$studentId]);
        return ['examination' => $exam, 'student' => $student, 'summary' => $res, 'subjects' => $lines, 'cgpa' => self::cgpa($studentId)];
    }

    /** Credit-weighted GPA per semester and overall CGPA across published exams flagged counts_for_gpa. */
    public static function cgpa(int $studentId): array
    {
        $rows = Db::all(
            'SELECT e.semester_id, sem.name AS semester, ep.total_marks, ep.passing_marks, m.obtained_marks, m.is_absent, sub.credit_hours
             FROM marks m
             JOIN exam_papers ep ON ep.id=m.paper_id
             JOIN examinations e ON e.id=ep.examination_id AND e.results_published=1 AND e.counts_for_gpa=1
             JOIN semesters sem ON sem.id=e.semester_id
             JOIN courses c ON c.id=ep.course_id JOIN subjects sub ON sub.id=c.subject_id
             WHERE m.student_id=? ORDER BY sem.start_date, e.semester_id',
            [$studentId]
        );
        $sem = [];
        $allW = $allC = 0.0;
        foreach ($rows as $r) {
            $o = (int)$r['is_absent'] ? 0.0 : (float)$r['obtained_marks'];
            $pts = ((int)$r['is_absent'] || $o + 1e-9 < (float)$r['passing_marks']) ? 0.0 : self::forPercentage(self::percentage($o, (float)$r['total_marks']))['points'];
            $cr = (float)$r['credit_hours'];
            $k = (int)$r['semester_id'];
            $sem[$k] ??= ['semester' => $r['semester'], 'w' => 0.0, 'c' => 0.0];
            $sem[$k]['w'] += $pts * $cr;
            $sem[$k]['c'] += $cr;
            $allW += $pts * $cr;
            $allC += $cr;
        }
        return [
            'cgpa' => $allC > 0 ? round($allW / $allC, 2) : null,
            'credit_hours' => $allC,
            'semesters' => array_values(array_map(fn($s) => ['semester' => $s['semester'], 'gpa' => round($s['w'] / $s['c'], 2), 'credit_hours' => $s['c']], $sem)),
        ];
    }

    public static function seedDefaultScale(): void
    {
        if ((int)Db::val('SELECT COUNT(*) FROM grade_scales') > 0) {
            return;
        }
        foreach ([[85, 'A', 4.0, 1], [80, 'A-', 3.66, 1], [75, 'B+', 3.33, 1], [70, 'B', 3.0, 1], [65, 'B-', 2.66, 1], [61, 'C+', 2.33, 1], [58, 'C', 2.0, 1], [54, 'C-', 1.66, 1], [50, 'D', 1.0, 1], [0, 'F', 0.0, 0]] as [$min, $g, $p, $pass]) {
            Db::insert('grade_scales', ['min_percentage' => $min, 'grade' => $g, 'grade_points' => $p, 'is_pass' => $pass]);
        }
        self::reset();
    }
}

/** Voucher maths: discounts, scholarships, late fines, partial payments. */
final class Fees
{
    private static function r2(float $v): float
    {
        return round($v + 1e-9, 2);
    }

    /** @return array{gross:float,discount:float,scholarship:float,fine:float,total:float,paid:float,outstanding:float,days_late:int,status:string} */
    public static function compute(array $v, ?string $asOf = null): array
    {
        $asOf ??= Util::today();
        $gross = (float)$v['amount'];
        $disc = (float)$v['discount'];
        $sch = (float)$v['scholarship'];
        $paid = (float)$v['paid_amount'];
        $net = max(0.0, $gross - $disc - $sch);
        $daysLate = max(0, (int)floor((strtotime($asOf) - strtotime($v['due_date'])) / 86400));
        if ($v['fine_frozen'] !== null) {
            $fine = (float)$v['fine_frozen'];
        } else {
            $fine = $daysLate * (float)$v['late_fine_per_day'];
            if ($v['max_fine'] !== null && $fine > (float)$v['max_fine']) {
                $fine = (float)$v['max_fine'];
            }
        }
        if ($v['status'] === 'cancelled') {
            $fine = 0.0;
        }
        $total = $net + $fine;
        $out = $v['status'] === 'cancelled' ? 0.0 : max(0.0, $total - $paid);
        return [
            'gross' => self::r2($gross), 'discount' => self::r2($disc), 'scholarship' => self::r2($sch), 'fine' => self::r2($fine),
            'total' => self::r2($total), 'paid' => self::r2($paid), 'outstanding' => self::r2($out), 'days_late' => $daysLate,
            'status' => $v['status'],
        ];
    }

    public static function decorate(array $v): array
    {
        return $v + ['calc' => self::compute($v)];
    }

    public static function newVoucherNo(): string
    {
        return 'FV' . date('y') . '-' . strtoupper(Util::token(4));
    }

    public static function createVoucher(int $studentId, array $d, ?int $userId): int
    {
        $issue = $d['issue_date'] ?? Util::today();
        $due = $d['due_date'] ?? date('Y-m-d', strtotime($issue . ' +' . (int)($d['due_days'] ?? 15) . ' days'));
        if ($due < $issue) {
            throw new ApiException(422, 'Due date cannot be before issue date.', 'validation_failed');
        }
        $amount = (float)$d['amount'];
        $disc = (float)($d['discount'] ?? 0);
        $sch = (float)($d['scholarship'] ?? 0);
        if ($amount <= 0 || $disc < 0 || $sch < 0 || $disc + $sch > $amount) {
            throw new ApiException(422, 'Invalid amount/discount/scholarship.', 'validation_failed');
        }
        return Db::insert('fee_vouchers', [
            'voucher_no' => self::newVoucherNo(), 'student_id' => $studentId, 'structure_id' => $d['structure_id'] ?? null,
            'title' => $d['title'], 'period_label' => $d['period_label'] ?? null, 'issue_date' => $issue, 'due_date' => $due,
            'amount' => $amount, 'discount' => $disc, 'scholarship' => $sch,
            'late_fine_per_day' => (float)($d['late_fine_per_day'] ?? 0), 'max_fine' => $d['max_fine'] ?? null,
            'paid_amount' => 0, 'status' => 'unpaid', 'created_by' => $userId, 'created_at' => Util::now(),
        ]);
    }

    /** Create one voucher per enrolled student for a fee structure. Skips students that already have it for the period. */
    public static function generate(int $structureId, int $classId, ?int $sectionId, ?string $dueDate, ?string $period, ?int $userId): array
    {
        $fs = Db::one('SELECT * FROM fee_structures WHERE id=?', [$structureId]);
        if (!$fs || $fs['status'] !== 'active') {
            throw new ApiException(404, 'Active fee structure not found', 'not_found');
        }
        $sql = "SELECT s.id, s.user_id FROM enrollments e JOIN students s ON s.id=e.student_id WHERE e.class_id=? AND e.status='enrolled'";
        $p = [$classId];
        if ($sectionId) {
            $sql .= ' AND e.section_id=?';
            $p[] = $sectionId;
        }
        $created = 0;
        $skipped = 0;
        $uids = [];
        Db::tx(function () use ($sql, $p, $fs, $structureId, $dueDate, $period, $userId, &$created, &$skipped, &$uids) {
            foreach (Db::all($sql, $p) as $s) {
                $dup = Db::val('SELECT id FROM fee_vouchers WHERE student_id=? AND structure_id=? AND COALESCE(period_label,\'\')=? AND status<>\'cancelled\'', [$s['id'], $structureId, (string)$period]);
                if ($dup) {
                    $skipped++;
                    continue;
                }
                self::createVoucher((int)$s['id'], [
                    'structure_id' => $structureId, 'title' => $fs['title'], 'period_label' => $period, 'amount' => $fs['amount'],
                    'due_date' => $dueDate, 'due_days' => $fs['due_days'], 'late_fine_per_day' => $fs['late_fine_per_day'], 'max_fine' => $fs['max_fine'],
                ], $userId);
                $created++;
                $uids[] = (int)$s['user_id'];
            }
        });
        Notifier::toUsers($uids, 'New fee voucher', $fs['title'] . ($period ? " ($period)" : '') . ' voucher has been issued.', 'fee_voucher', [], 'fees.view');
        return ['created' => $created, 'skipped' => $skipped];
    }

    public static function pay(int $voucherId, float $amount, string $method, ?string $ref, ?int $userId, ?string $note = null): array
    {
        if ($amount <= 0) {
            throw new ApiException(422, 'Payment amount must be greater than zero.', 'validation_failed');
        }
        return Db::tx(function () use ($voucherId, $amount, $method, $ref, $userId, $note) {
            $v = Db::one('SELECT * FROM fee_vouchers WHERE id=?' . Db::forUpdate(), [$voucherId]);
            if (!$v) {
                throw new ApiException(404, 'Voucher not found', 'not_found');
            }
            if ($v['status'] === 'cancelled' || $v['status'] === 'paid') {
                throw new ApiException(409, 'Voucher is already ' . $v['status'] . '.', 'voucher_closed');
            }
            $c = self::compute($v);
            if ($amount > $c['outstanding'] + 0.005) {
                throw new ApiException(422, 'Payment exceeds outstanding balance of ' . $c['outstanding'] . '.', 'overpayment', ['outstanding' => $c['outstanding']]);
            }
            $pid = Db::insert('payments', ['voucher_id' => $voucherId, 'student_id' => $v['student_id'], 'amount' => $amount, 'method' => $method, 'reference' => $ref, 'paid_at' => Util::now(), 'received_by' => $userId, 'note' => $note, 'status' => 'valid']);
            $paid = round((float)$v['paid_amount'] + $amount, 2);
            $remaining = round($c['total'] - $paid, 2);
            $upd = ['paid_amount' => $paid];
            if ($remaining <= 0.005) {
                $upd['status'] = 'paid';
                $upd['fine_frozen'] = $c['fine'];
            } else {
                $upd['status'] = 'partial';
            }
            Db::update('fee_vouchers', $upd, 'id=?', [$voucherId]);
            Audit::log($userId, 'payment_recorded', 'fee_voucher', $voucherId, ['amount' => $amount, 'method' => $method]);
            $uid = (int)Db::val('SELECT user_id FROM students WHERE id=?', [$v['student_id']]);
            Notifier::toUsers([$uid], 'Payment received', 'Payment of ' . number_format($amount, 2) . ' received for ' . $v['title'] . '.', 'payment_received', ['voucher_id' => $voucherId], 'fees.view');
            return ['payment_id' => $pid, 'voucher' => self::decorate(Db::one('SELECT * FROM fee_vouchers WHERE id=?', [$voucherId]))];
        });
    }

    public static function voidPayment(int $paymentId, ?int $userId): array
    {
        return Db::tx(function () use ($paymentId, $userId) {
            $p = Db::one('SELECT * FROM payments WHERE id=?' . Db::forUpdate(), [$paymentId]);
            if (!$p || $p['status'] !== 'valid') {
                throw new ApiException(404, 'Valid payment not found', 'not_found');
            }
            Db::update('payments', ['status' => 'void'], 'id=?', [$paymentId]);
            $v = Db::one('SELECT * FROM fee_vouchers WHERE id=?', [$p['voucher_id']]);
            $paid = max(0.0, round((float)$v['paid_amount'] - (float)$p['amount'], 2));
            Db::update('fee_vouchers', ['paid_amount' => $paid, 'status' => $paid > 0 ? 'partial' : 'unpaid', 'fine_frozen' => null], 'id=?', [$v['id']]);
            Audit::log($userId, 'payment_voided', 'payment', $paymentId);
            return self::decorate(Db::one('SELECT * FROM fee_vouchers WHERE id=?', [$v['id']]));
        });
    }

    public static function studentSummary(int $studentId): array
    {
        $vs = array_map([self::class, 'decorate'], Db::all('SELECT * FROM fee_vouchers WHERE student_id=? ORDER BY due_date DESC, id DESC', [$studentId]));
        $out = 0.0;
        $paid = 0.0;
        foreach ($vs as $v) {
            $out += $v['calc']['outstanding'];
            $paid += $v['calc']['paid'];
        }
        $pay = Db::all("SELECT p.*, v.voucher_no, v.title FROM payments p JOIN fee_vouchers v ON v.id=p.voucher_id WHERE p.student_id=? AND p.status='valid' ORDER BY p.paid_at DESC, p.id DESC", [$studentId]);
        return ['vouchers' => $vs, 'payments' => $pay, 'total_outstanding' => round($out, 2), 'total_paid' => round($paid, 2)];
    }
}
