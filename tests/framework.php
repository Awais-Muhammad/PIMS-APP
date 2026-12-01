<?php
declare(strict_types=1);

use Uni\{Db, Env, Request, Response, App, Setup, Passwords, Util, Settings, Perm, Grades, Fcm};

define('UNI_PRIVATE', sys_get_temp_dir() . '/uni_test_' . getmypid());
@mkdir(UNI_PRIVATE . '/storage/cache', 0775, true);
@mkdir(UNI_PRIVATE . '/storage/uploads', 0775, true);
@mkdir(UNI_PRIVATE . '/storage/apk', 0775, true);
@mkdir(UNI_PRIVATE . '/storage/backups', 0775, true);
require dirname(__DIR__) . '/server/uni_private/src/bootstrap.php';
require __DIR__ . '/SchemaConverter.php';

Env::set('APP_KEY', 'test-key-0123456789-abcdefghijklmnopqrstuvwxyz');
Env::set('APP_ENV', 'testing');
date_default_timezone_set('Asia/Karachi');

$GLOBALS['__tests'] = [];
$GLOBALS['__fail'] = 0;
$GLOBALS['__pass'] = 0;

function test(string $name, callable $fn): void { $GLOBALS['__tests'][] = [$name, $fn]; }

final class AssertionFailed extends Exception {}

function ok(bool $cond, string $msg = 'assertion failed'): void { if (!$cond) { throw new AssertionFailed($msg); } }
function eq(mixed $expected, mixed $actual, string $msg = ''): void {
    if ($expected != $actual) { throw new AssertionFailed(($msg ? $msg . ': ' : '') . 'expected ' . json_encode($expected) . ' got ' . json_encode($actual)); }
}
function status(Response $r, int $code, string $msg = ''): Response {
    if ($r->status !== $code) {
        throw new AssertionFailed(($msg ? "$msg: " : '') . "expected HTTP $code got {$r->status} body=" . substr($r->body, 0, 300));
    }
    return $r;
}
function errCode(Response $r, int $http, string $code): void {
    status($r, $http);
    $d = $r->data();
    eq($code, $d['error']['code'] ?? null, 'error code');
}

final class Fx
{
    public static array $ids = [];
    public static string $hash = '';
    public const PW = 'Passw0rd!';

    public static function fresh(): array
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA foreign_keys=ON');
        Db::setPdo($pdo);
        Settings::reset();
        Grades::reset();
        Fcm::$transport = null;
        Perm::$useCache = true;
        array_map('unlink', glob(UNI_PRIVATE . '/storage/cache/*') ?: []);
        Setup::migrate(dirname(__DIR__) . '/server/uni_private/database/migrations', fn($s) => SchemaConverter::convert($s));
        Setup::seed();
        self::$hash = self::$hash ?: Passwords::hash(self::PW);
        $role = fn($c) => (int)Db::val('SELECT id FROM roles WHERE code=?', [$c]);
        $user = function (string $username, string $role_, string $name) use ($role) {
            return Db::insert('users', ['role_id' => $role($role_), 'username' => $username, 'email' => "$username@example.com", 'password_hash' => self::$hash, 'full_name' => $name, 'status' => 'active', 'perm_version' => 1, 'created_at' => Util::now(), 'updated_at' => Util::now()]);
        };
        $i = [];
        $i['admin'] = $user('admin', 'super_admin', 'Admin User');
        $i['coord_u'] = $user('coord', 'coordinator', 'Coord User');
        Db::insert('departments', ['code' => 'CS', 'name' => 'Computer Science']);
        $i['dept'] = (int)Db::val('SELECT id FROM departments');
        $i['program'] = Db::insert('programs', ['department_id' => $i['dept'], 'code' => 'BSCS', 'name' => 'BS Computer Science', 'duration_semesters' => 8]);
        $i['session'] = Db::insert('academic_sessions', ['name' => '2026-27', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_current' => 1]);
        $i['sem'] = Db::insert('semesters', ['session_id' => $i['session'], 'name' => 'Fall 2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_current' => 1]);
        $i['class1'] = Db::insert('classes', ['program_id' => $i['program'], 'semester_id' => $i['sem'], 'name' => 'BSCS-1']);
        $i['class2'] = Db::insert('classes', ['program_id' => $i['program'], 'semester_id' => $i['sem'], 'name' => 'BSCS-2']);
        $i['secA'] = Db::insert('sections', ['class_id' => $i['class1'], 'name' => 'A']);
        $i['sub1'] = Db::insert('subjects', ['department_id' => $i['dept'], 'code' => 'CS101', 'name' => 'Programming', 'credit_hours' => 3]);
        $i['sub2'] = Db::insert('subjects', ['department_id' => $i['dept'], 'code' => 'CS102', 'name' => 'Databases', 'credit_hours' => 3]);
        $i['course1'] = Db::insert('courses', ['subject_id' => $i['sub1'], 'class_id' => $i['class1']]);
        $i['course2'] = Db::insert('courses', ['subject_id' => $i['sub2'], 'class_id' => $i['class1']]);
        $i['course3'] = Db::insert('courses', ['subject_id' => $i['sub1'], 'class_id' => $i['class2']]);
        foreach (['t1' => ['teacher1', 'Teacher One'], 't2' => ['teacher2', 'Teacher Two']] as $k => [$un, $nm]) {
            $uid = $user($un, 'teacher', $nm);
            $i[$k . '_u'] = $uid;
            $i[$k] = Db::insert('teachers', ['user_id' => $uid, 'employee_no' => strtoupper($k), 'department_id' => $i['dept']]);
        }
        foreach (['s1' => ['student1', 'Student One', 'S-001'], 's2' => ['student2', 'Student Two', 'S-002'], 's3' => ['student3', 'Student Three', 'S-003']] as $k => [$un, $nm, $reg]) {
            $uid = $user($un, 'student', $nm);
            $i[$k . '_u'] = $uid;
            $i[$k] = Db::insert('students', ['user_id' => $uid, 'reg_no' => $reg, 'program_id' => $i['program']]);
        }
        $i['coord'] = Db::insert('coordinators', ['user_id' => $i['coord_u'], 'employee_no' => 'C1', 'department_id' => $i['dept']]);
        Db::insert('enrollments', ['student_id' => $i['s1'], 'class_id' => $i['class1'], 'section_id' => $i['secA'], 'semester_id' => $i['sem']]);
        Db::insert('enrollments', ['student_id' => $i['s2'], 'class_id' => $i['class1'], 'section_id' => $i['secA'], 'semester_id' => $i['sem']]);
        Db::insert('enrollments', ['student_id' => $i['s3'], 'class_id' => $i['class2'], 'semester_id' => $i['sem']]);
        foreach ([[$i['t1'], $i['course1']], [$i['t1'], $i['course2']], [$i['t1'], $i['course3']], [$i['t2'], $i['course3']], [$i['t2'], $i['course2']]] as [$t, $c]) {
            Db::insert('teacher_assignments', ['teacher_id' => $t, 'course_id' => $c, 'created_at' => Util::now()]);
        }
        $i['room1'] = Db::insert('classrooms', ['name' => 'R1', 'capacity' => 60]);
        $i['room2'] = Db::insert('classrooms', ['name' => 'R2', 'capacity' => 60]);
        Db::insert('time_periods', ['name' => 'Lunch', 'start_time' => '12:00:00', 'end_time' => '12:30:00', 'is_break' => 1, 'sort_order' => 5]);
        self::$ids = $i;
        return $i;
    }
}

function api(string $method, string $path, array $body = [], ?string $token = null, array $files = [], array $query = []): Response
{
    $headers = $token ? ['Authorization' => 'Bearer ' . $token] : [];
    $req = new Request($method, $path, $query, $body, $headers, '10.0.0.' . random_int(1, 250), 'phpunit');
    $req->files = $files;
    return App::handle($req);
}

function login(string $user, string $device = 'dev-' . 'x'): string
{
    $r = api('POST', '/auth/login', ['username' => $user, 'password' => Fx::PW, 'device' => ['id' => $device . '-' . $user, 'name' => 'Test', 'platform' => 'android', 'app_version' => '1.0.0']]);
    status($r, 200, "login $user");
    return $r->data()['access_token'];
}

function tmpfile_with(string $content, string $ext = 'bin'): string
{
    $p = tempnam(sys_get_temp_dir(), 'ut') . '.' . $ext;
    file_put_contents($p, $content);
    return $p;
}

function upload(string $name, string $content): array
{
    $p = tmpfile_with($content);
    return ['name' => $name, 'tmp_name' => $p, 'size' => strlen($content), 'error' => 0];
}

function minimalPdf(): string { return "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF"; }

function tinyPng(): string { return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='); }

function fakeApk(): string
{
    $p = tempnam(sys_get_temp_dir(), 'apk') . '.zip';
    $z = new ZipArchive();
    $z->open($p, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('AndroidManifest.xml', 'binary-manifest');
    $z->addFromString('classes.dex', str_repeat('x', 2000));
    $z->close();
    $d = file_get_contents($p);
    unlink($p);
    return $d;
}

/** Next calendar date (>= tomorrow) that falls on ISO weekday $dow. */
function nextDate(int $dow): string
{
    for ($i = 1; $i < 9; $i++) {
        $d = date('Y-m-d', strtotime("+$i days"));
        if ((int)date('N', strtotime($d)) === $dow) {
            return $d;
        }
    }
    return date('Y-m-d');
}

function run_tests(?string $filter = null): int
{
    foreach ($GLOBALS['__tests'] as [$name, $fn]) {
        if ($filter && stripos($name, $filter) === false) {
            continue;
        }
        try {
            Fx::fresh();
            $fn(Fx::$ids);
            $GLOBALS['__pass']++;
            echo "  \033[32mPASS\033[0m $name\n";
        } catch (Throwable $e) {
            $GLOBALS['__fail']++;
            echo "  \033[31mFAIL\033[0m $name\n        " . get_class($e) . ': ' . $e->getMessage() . "\n        at " . basename($e->getFile()) . ':' . $e->getLine() . "\n";
        }
    }
    echo "\n" . $GLOBALS['__pass'] . ' passed, ' . $GLOBALS['__fail'] . " failed\n";
    return $GLOBALS['__fail'] ? 1 : 0;
}
