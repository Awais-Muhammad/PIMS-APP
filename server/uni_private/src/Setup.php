<?php
declare(strict_types=1);

namespace Uni;

/** Migrations, seeding of roles/modules/permissions, first Super Admin, and SQL backups (no mysqldump needed). */
final class Setup
{
    public const ROLES = ['super_admin' => 'Super Admin', 'coordinator' => 'University Coordinator', 'teacher' => 'Teacher', 'student' => 'Student'];

    /** Initial grants per role: module => actions. Seeded into MySQL once and editable by the Super Admin afterwards. */
    private const DEFAULT_GRANTS = [
        'coordinator' => [
            'dashboard' => ['view'], 'students' => ['view'], 'teachers' => ['view'], 'departments' => ['view'], 'programs' => ['view'], 'sessions' => ['view'],
            'classes' => ['view', 'create', 'edit', 'export'], 'subjects' => ['view', 'create', 'edit'], 'teacher_assignments' => ['view', 'create', 'edit'],
            'classrooms' => ['view', 'create', 'edit'], 'timetable' => ['view', 'create', 'edit', 'export'], 'student_attendance' => ['view', 'export'],
            'teacher_attendance' => ['view', 'export'], 'exams' => ['view'], 'results' => ['view'], 'announcements' => ['view', 'create', 'edit'],
            'notifications' => ['view', 'create'], 'reports' => ['view', 'export'], 'leaves' => ['view', 'approve'],
        ],
        'teacher' => [
            'dashboard' => ['view'], 'student_attendance' => ['view', 'create'], 'teacher_attendance' => ['view', 'create'], 'assignments' => ['view', 'create', 'edit', 'delete'],
            'results' => ['view', 'create', 'edit'], 'exams' => ['view'], 'timetable' => ['view'], 'leaves' => ['view', 'create'], 'announcements' => ['view'],
            'notifications' => ['view'], 'reports' => ['view'],
        ],
        'student' => [
            'dashboard' => ['view'], 'student_attendance' => ['view', 'create'], 'timetable' => ['view'], 'assignments' => ['view', 'create'], 'results' => ['view'],
            'exams' => ['view'], 'fees' => ['view'], 'leaves' => ['view', 'create'], 'announcements' => ['view'], 'notifications' => ['view'],
        ],
    ];

    public static function migrate(string $dir, ?callable $transform = null): array
    {
        $pdo = Db::pdo();
        $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version VARCHAR(100) NOT NULL PRIMARY KEY, applied_at VARCHAR(30) NOT NULL)');
        $done = array_column(Db::all('SELECT version FROM schema_migrations'), 'version');
        $applied = [];
        $files = glob(rtrim($dir, '/') . '/*.sql') ?: [];
        sort($files);
        foreach ($files as $f) {
            $ver = basename($f, '.sql');
            if (in_array($ver, $done, true)) {
                continue;
            }
            $sql = (string)file_get_contents($f);
            $stmts = $transform ? $transform($sql) : self::split($sql);
            foreach ($stmts as $st) {
                $pdo->exec($st); // MySQL DDL auto-commits, so migrations are applied statement by statement
            }
            Db::insert('schema_migrations', ['version' => $ver, 'applied_at' => date('Y-m-d H:i:s')]);
            $applied[] = $ver;
        }
        return $applied;
    }

    /** @return string[] */
    public static function split(string $sql): array
    {
        $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
        return array_values(array_filter(array_map('trim', preg_split('/;\s*\n/', $sql) ?: []), fn($s) => $s !== ''));
    }

    public static function seed(): void
    {
        foreach (self::ROLES as $code => $name) {
            if (!Db::val('SELECT id FROM roles WHERE code=?', [$code])) {
                Db::insert('roles', ['code' => $code, 'name' => $name]);
            }
        }
        $order = 0;
        foreach (Perm::MODULES as $code => $name) {
            $order++;
            $mid = Db::val('SELECT id FROM modules WHERE code=?', [$code]);
            if (!$mid) {
                $mid = Db::insert('modules', ['code' => $code, 'name' => $name, 'sort_order' => $order]);
            } else {
                Db::update('modules', ['name' => $name, 'sort_order' => $order], 'id=?', [$mid]);
            }
            foreach (Perm::ACTIONS as $a) {
                if (!Db::val('SELECT id FROM permissions WHERE code=?', [$code . '.' . $a])) {
                    Db::insert('permissions', ['module_id' => $mid, 'action' => $a, 'code' => $code . '.' . $a]);
                }
            }
        }
        if ((int)Db::val('SELECT COUNT(*) FROM role_modules') === 0) {
            $mods = array_column(Db::all('SELECT id, code FROM modules'), 'id', 'code');
            $perms = array_column(Db::all('SELECT id, code FROM permissions'), 'id', 'code');
            foreach (self::DEFAULT_GRANTS as $role => $grants) {
                $rid = (int)Db::val('SELECT id FROM roles WHERE code=?', [$role]);
                foreach ($grants as $mod => $actions) {
                    Db::insert('role_modules', ['role_id' => $rid, 'module_id' => $mods[$mod], 'enabled' => 1]);
                    foreach ($actions as $a) {
                        Db::insert('role_permissions', ['role_id' => $rid, 'permission_id' => $perms[$mod . '.' . $a], 'allowed' => 1]);
                    }
                }
            }
        }
        Grades::seedDefaultScale();
        Grades::reset();
    }

    public static function createSuperAdmin(string $username, string $password, string $fullName, ?string $email = null): int
    {
        Passwords::assertStrong($password);
        $rid = (int)Db::val("SELECT id FROM roles WHERE code='super_admin'");
        if (!$rid) {
            throw new \RuntimeException('Run seed first.');
        }
        return Db::insert('users', [
            'role_id' => $rid, 'username' => $username, 'email' => $email, 'password_hash' => Passwords::hash($password), 'full_name' => $fullName,
            'status' => 'active', 'perm_version' => 1, 'must_change_password' => 0, 'created_at' => Util::now(), 'updated_at' => Util::now(),
        ]);
    }
}

final class Backup
{
    public static function dir(): string
    {
        $d = UNI_PRIVATE . '/storage/backups';
        if (!is_dir($d)) {
            @mkdir($d, 0775, true);
        }
        return $d;
    }

    /** Dump every table to a gzip-compressed SQL file using PDO only (works where exec()/mysqldump is disabled). */
    public static function create(): array
    {
        $pdo = Db::pdo();
        $mysql = Db::isMysql();
        $name = 'uni_' . date('Ymd_His') . '.sql.gz';
        $path = self::dir() . '/' . $name;
        $gz = gzopen($path, 'wb9');
        if (!$gz) {
            throw new ApiException(500, 'Cannot write backup file.', 'storage_error');
        }
        gzwrite($gz, "-- University Management System backup " . date('c') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");
        $tables = $mysql ? array_map('current', $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_NUM)) : array_column(Db::all("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'"), 'name');
        $rows = 0;
        foreach ($tables as $t) {
            if ($mysql) {
                $create = $pdo->query('SHOW CREATE TABLE `' . $t . '`')->fetch(\PDO::FETCH_NUM)[1];
                gzwrite($gz, "DROP TABLE IF EXISTS `$t`;\n$create;\n\n");
            }
            $offset = 0;
            while (true) {
                $chunk = Db::all('SELECT * FROM ' . ($mysql ? "`$t`" : $t) . ' LIMIT 500 OFFSET ' . $offset);
                if (!$chunk) {
                    break;
                }
                $cols = '`' . implode('`,`', array_keys($chunk[0])) . '`';
                $vals = [];
                foreach ($chunk as $r) {
                    $vals[] = '(' . implode(',', array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), $r)) . ')';
                }
                gzwrite($gz, "INSERT INTO `$t` ($cols) VALUES\n" . implode(",\n", $vals) . ";\n");
                $rows += count($chunk);
                $offset += 500;
            }
            gzwrite($gz, "\n");
        }
        gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
        gzclose($gz);
        @chmod($path, 0640);
        return ['file' => $name, 'size' => filesize($path), 'tables' => count($tables), 'rows' => $rows];
    }

    public static function list(): array
    {
        $out = [];
        foreach (glob(self::dir() . '/uni_*.sql.gz') ?: [] as $f) {
            $out[] = ['file' => basename($f), 'size' => filesize($f), 'created_at' => date('Y-m-d H:i:s', (int)filemtime($f))];
        }
        usort($out, fn($a, $b) => strcmp($b['file'], $a['file']));
        return $out;
    }

    public static function path(string $name): string
    {
        if (!preg_match('/^uni_\d{8}_\d{6}\.sql\.gz$/', $name) || !is_file(self::dir() . '/' . $name)) {
            throw new ApiException(404, 'Backup not found', 'not_found');
        }
        return self::dir() . '/' . $name;
    }

    public static function prune(int $keep = 14): void
    {
        foreach (array_slice(self::list(), $keep) as $b) {
            @unlink(self::dir() . '/' . $b['file']);
        }
    }
}
