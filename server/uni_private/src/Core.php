<?php
declare(strict_types=1);

namespace Uni;

use PDO;
use PDOException;

/** Error that is rendered to the client as JSON {error:{code,message,details}}. */
final class ApiException extends \RuntimeException
{
    public function __construct(public int $status, string $message, public string $errorCode = 'error', public array $extra = [])
    {
        parent::__construct($message);
    }
}

final class Env
{
    private static array $vars = [];

    public static function load(string $file): void
    {
        if (!is_file($file)) {
            return;
        }
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $line, 2);
            $v = trim($v);
            if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) {
                $v = substr($v, 1, -1);
            }
            self::$vars[trim($k)] = $v;
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        if (array_key_exists($key, self::$vars)) {
            return self::$vars[$key];
        }
        $e = getenv($key);
        return $e === false ? $default : $e;
    }

    public static function set(string $key, string $value): void
    {
        self::$vars[$key] = $value;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $v = self::get($key);
        return $v === null ? $default : in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
    }

    public static function int(string $key, int $default = 0): int
    {
        $v = self::get($key);
        return $v === null || !is_numeric($v) ? $default : (int)$v;
    }
}

final class Log
{
    public static function error(string $msg): void
    {
        $dir = (defined('UNI_PRIVATE') ? UNI_PRIVATE : sys_get_temp_dir()) . '/storage/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($dir . '/app-' . date('Ymd') . '.log', '[' . date('c') . '] ' . $msg . "\n", FILE_APPEND | LOCK_EX);
    }
}

/** Thin PDO wrapper. Works with MySQL/MariaDB in production and SQLite in the automated tests. */
final class Db
{
    private static ?PDO $pdo = null;

    public static function setPdo(?PDO $pdo): void
    {
        self::$pdo = $pdo;
    }

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $driver = Env::get('DB_DRIVER', 'mysql');
            if ($driver === 'sqlite') {
                $pdo = new PDO('sqlite:' . Env::get('DB_NAME', ':memory:'));
                $pdo->exec('PRAGMA foreign_keys = ON');
            } else {
                $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', Env::get('DB_HOST', 'localhost'), Env::int('DB_PORT', 3306), Env::get('DB_NAME', ''));
                $pdo = new PDO($dsn, Env::get('DB_USER', ''), Env::get('DB_PASS', ''), [
                    PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4, sql_mode='STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'",
                ]);
            }
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
            self::$pdo = $pdo;
        }
        return self::$pdo;
    }

    public static function isMysql(): bool
    {
        return self::pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    public static function q(string $sql, array $params = []): \PDOStatement
    {
        $st = self::pdo()->prepare($sql);
        $st->execute(array_values($params));
        return $st;
    }

    public static function all(string $sql, array $params = []): array
    {
        return self::q($sql, $params)->fetchAll();
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $r = self::q($sql, $params)->fetch();
        return $r === false ? null : $r;
    }

    public static function val(string $sql, array $params = []): mixed
    {
        $r = self::q($sql, $params)->fetchColumn();
        return $r === false ? null : $r;
    }

    public static function exec(string $sql, array $params = []): int
    {
        return self::q($sql, $params)->rowCount();
    }

    /** @return int new id */
    public static function insert(string $table, array $data): int
    {
        $cols = array_keys($data);
        $sql = 'INSERT INTO ' . $table . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
        self::q($sql, array_values($data));
        return (int)self::pdo()->lastInsertId();
    }

    public static function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        if (!$data) {
            return 0;
        }
        $set = implode(',', array_map(fn($c) => $c . '=?', array_keys($data)));
        return self::exec('UPDATE ' . $table . ' SET ' . $set . ' WHERE ' . $where, array_merge(array_values($data), $whereParams));
    }

    public static function delete(string $table, string $where, array $params = []): int
    {
        return self::exec('DELETE FROM ' . $table . ' WHERE ' . $where, $params);
    }

    public static function upsert(string $table, array $data, array $keyCols, ?array $updateCols = null): void
    {
        $cols = array_keys($data);
        $updateCols ??= array_values(array_diff($cols, $keyCols));
        $ph = implode(',', array_fill(0, count($cols), '?'));
        if (self::isMysql()) {
            $upd = $updateCols ? implode(',', array_map(fn($c) => "$c=VALUES($c)", $updateCols)) : $keyCols[0] . '=' . $keyCols[0];
            $sql = "INSERT INTO $table (" . implode(',', $cols) . ") VALUES ($ph) ON DUPLICATE KEY UPDATE $upd";
        } else {
            $upd = $updateCols ? 'DO UPDATE SET ' . implode(',', array_map(fn($c) => "$c=excluded.$c", $updateCols)) : 'DO NOTHING';
            $sql = "INSERT INTO $table (" . implode(',', $cols) . ") VALUES ($ph) ON CONFLICT(" . implode(',', $keyCols) . ") $upd";
        }
        self::q($sql, array_values($data));
    }

    public static function in(array $values): string
    {
        return '(' . implode(',', array_fill(0, max(1, count($values)), '?')) . ')';
    }

    public static function forUpdate(): string
    {
        return self::isMysql() ? ' FOR UPDATE' : '';
    }

    /** Run $fn inside a transaction (nested calls join the outer one). */
    public static function tx(callable $fn): mixed
    {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) {
            return $fn();
        }
        $pdo->beginTransaction();
        try {
            $r = $fn();
            $pdo->commit();
            return $r;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function isDuplicate(\Throwable $e): bool
    {
        if (!$e instanceof PDOException) {
            return false;
        }
        $m = $e->getMessage();
        return ($e->getCode() === '23000' && (str_contains($m, 'Duplicate') || str_contains($m, 'UNIQUE')))
            || str_contains($m, 'UNIQUE constraint failed') || str_contains($m, '1062');
    }

    public static function isFkViolation(\Throwable $e): bool
    {
        return $e instanceof PDOException && ($e->getCode() === '23000') && !self::isDuplicate($e);
    }
}

final class Util
{
    public static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    public static function today(): string
    {
        return date('Y-m-d');
    }

    public static function token(int $bytes = 16): string
    {
        return bin2hex(random_bytes($bytes));
    }

    public static function b64e(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    public static function b64d(string $s): string
    {
        $r = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
        return $r === false ? '' : $r;
    }

    /** Great-circle distance in metres. */
    public static function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371000.0;
        $p1 = deg2rad($lat1);
        $p2 = deg2rad($lat2);
        $dp = $p2 - $p1;
        $dl = deg2rad($lng2 - $lng1);
        $a = sin($dp / 2) ** 2 + cos($p1) * cos($p2) * sin($dl / 2) ** 2;
        return 2 * $r * asin(min(1.0, sqrt($a)));
    }

    public static function minutes(string $t): int
    {
        $p = explode(':', $t);
        return (int)$p[0] * 60 + (int)($p[1] ?? 0);
    }

    public static function overlap(string $a1, string $a2, string $b1, string $b2): bool
    {
        return self::minutes($a1) < self::minutes($b2) && self::minutes($b1) < self::minutes($a2);
    }

    public static function dayOfWeek(string $date): int
    {
        return (int)date('N', strtotime($date));
    }

    public static function ip(): string
    {
        if (Env::bool('TRUST_PROXY') && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            return trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
        }
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }

    public static function appKey(): string
    {
        $k = Env::get('APP_KEY', '');
        if (strlen((string)$k) < 32) {
            throw new ApiException(500, 'Server is not configured (APP_KEY missing).', 'server_misconfigured');
        }
        return (string)$k;
    }

    public static function jsonEncode(mixed $v): string
    {
        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: 'null';
    }

    public static function csvSafe(mixed $v): string
    {
        $s = (string)$v;
        return ($s !== '' && in_array($s[0], ['=', '+', '-', '@'], true) && !is_numeric($s)) ? "'" . $s : $s;
    }
}

final class Settings
{
    public const DEFAULTS = [
        'institution_name' => 'University',
        'qr_refresh_seconds' => '30',
        'qr_expiry_seconds' => '45',
        'attendance_late_minutes' => '15',
        'station_default_radius_m' => '100',
        'station_max_accuracy_m' => '100',
        'teacher_late_after' => '09:00',
        'working_days' => '1,2,3,4,5',
        'upload_max_mb' => '10',
        'access_token_ttl' => '900',
        'refresh_token_ttl_days' => '30',
        'min_attendance_percent' => '75',
        'impossible_travel_kmh' => '150',
        'reject_mock_location' => '1',
        'timezone' => 'Asia/Karachi',
        'perm_version' => '1',
        'maintenance_mode' => '0',
    ];

    private static ?array $cache = null;

    public static function all(): array
    {
        if (self::$cache === null) {
            self::$cache = self::DEFAULTS;
            foreach (Db::all('SELECT skey, svalue FROM settings') as $r) {
                self::$cache[$r['skey']] = (string)$r['svalue'];
            }
        }
        return self::$cache;
    }

    public static function get(string $key, ?string $default = null): string
    {
        $all = self::all();
        return $all[$key] ?? ($default ?? '');
    }

    public static function int(string $key): int
    {
        return (int)self::get($key);
    }

    public static function set(string $key, string $value): void
    {
        Db::upsert('settings', ['skey' => $key, 'svalue' => $value, 'updated_at' => Util::now()], ['skey']);
        self::$cache = null;
    }

    public static function reset(): void
    {
        self::$cache = null;
    }
}

final class Audit
{
    public static function log(?int $userId, string $action, ?string $entity = null, string|int|null $entityId = null, array $details = []): void
    {
        try {
            Db::insert('audit_logs', [
                'user_id' => $userId, 'action' => $action, 'entity' => $entity,
                'entity_id' => $entityId === null ? null : (string)$entityId,
                'details' => $details ? Util::jsonEncode($details) : null,
                'ip' => Util::ip(), 'created_at' => Util::now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('audit failed: ' . $e->getMessage());
        }
    }
}

final class Request
{
    public array $files = [];

    public function __construct(
        public string $method = 'GET',
        public string $path = '/',
        public array $query = [],
        public array $body = [],
        public array $headers = [],
        public string $ip = '127.0.0.1',
        public string $ua = ''
    ) {
        $this->method = strtoupper($method);
        $this->headers = array_change_key_case($headers, CASE_LOWER);
    }

    public static function fromGlobals(): self
    {
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $uri = rawurldecode($uri);
        $base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
        if ($base !== '' && str_starts_with($uri, $base)) {
            $uri = substr($uri, strlen($base));
        }
        $uri = preg_replace('#^/index\.php#', '', $uri);
        $uri = preg_replace('#^/v1(?=/|$)#', '', $uri);
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = (string)$v;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }
        if (empty($headers['authorization'])) {
            foreach (['REDIRECT_HTTP_AUTHORIZATION', 'HTTP_AUTHORIZATION'] as $k) {
                if (!empty($_SERVER[$k])) {
                    $headers['authorization'] = $_SERVER[$k];
                }
            }
        }
        $r = new self($_SERVER['REQUEST_METHOD'] ?? 'GET', $uri ?: '/', $_GET, [], $headers, Util::ip(), substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 190));
        $ct = strtolower($headers['content-type'] ?? '');
        if (str_contains($ct, 'application/json')) {
            $raw = file_get_contents('php://input', false, null, 0, 2 * 1024 * 1024 + 1);
            if ($raw !== '' && $raw !== false) {
                if (strlen($raw) > 2 * 1024 * 1024) {
                    throw new ApiException(413, 'Request body too large', 'too_large');
                }
                $d = json_decode($raw, true);
                if (!is_array($d)) {
                    throw new ApiException(400, 'Invalid JSON body', 'bad_json');
                }
                $r->body = $d;
            }
        } else {
            $r->body = $_POST;
            $r->files = $_FILES;
        }
        return $r;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function bearer(): ?string
    {
        $h = $this->header('authorization');
        if ($h && preg_match('/^Bearer\s+(\S+)$/i', $h, $m)) {
            return $m[1];
        }
        return $this->header('x-auth-token');
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $this->query[$key] ?? $default;
    }

    public function int(string $key, int $default = 0): int
    {
        $v = $this->input($key);
        return is_numeric($v) ? (int)$v : $default;
    }

    public function all(): array
    {
        return array_merge($this->query, $this->body);
    }
}

final class Response
{
    public function __construct(public int $status = 200, public string $body = '', public array $headers = [], public ?string $file = null)
    {
    }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self($status, Util::jsonEncode($data), ['Content-Type' => 'application/json; charset=utf-8']);
    }

    public static function raw(string $body, string $type, string $filename = '', bool $inline = false, int $status = 200): self
    {
        $h = ['Content-Type' => $type];
        if ($filename !== '') {
            $safe = preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename);
            $h['Content-Disposition'] = ($inline ? 'inline' : 'attachment') . '; filename="' . $safe . '"';
        }
        return new self($status, $body, $h);
    }

    public static function file(string $path, string $type, string $filename, bool $inline = false): self
    {
        $r = self::raw('', $type, $filename, $inline);
        $r->file = $path;
        $r->headers['Content-Length'] = (string)filesize($path);
        return $r;
    }

    public function data(): mixed
    {
        return json_decode($this->body, true);
    }

    public function send(): void
    {
        http_response_code($this->status);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        foreach ($this->headers as $k => $v) {
            header($k . ': ' . $v);
        }
        if ($this->file !== null) {
            readfile($this->file);
        } else {
            echo $this->body;
        }
    }
}

final class Router
{
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler): void
    {
        $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $pattern) . '/?$#';
        $this->routes[] = [$method, $regex, $handler];
    }

    public function get(string $p, callable $h): void { $this->add('GET', $p, $h); }
    public function post(string $p, callable $h): void { $this->add('POST', $p, $h); }
    public function put(string $p, callable $h): void { $this->add('PUT', $p, $h); }
    public function delete(string $p, callable $h): void { $this->add('DELETE', $p, $h); }

    public function dispatch(Request $req): Response
    {
        $methodMismatch = false;
        foreach ($this->routes as [$m, $regex, $h]) {
            if (preg_match($regex, $req->path, $mt)) {
                if ($m !== $req->method) {
                    $methodMismatch = true;
                    continue;
                }
                $params = array_filter($mt, 'is_string', ARRAY_FILTER_USE_KEY);
                $out = $h($req, $params);
                return $out instanceof Response ? $out : Response::json($out ?? ['ok' => true]);
            }
        }
        if ($methodMismatch) {
            throw new ApiException(405, 'Method not allowed', 'method_not_allowed');
        }
        throw new ApiException(404, 'Not found', 'not_found');
    }
}

/** Declarative request validation: 'field' => 'required|string|max:100|in:a,b'. */
final class Validator
{
    public static function check(array $data, array $rules, bool $partial = false): array
    {
        $out = [];
        $errors = [];
        foreach ($rules as $field => $ruleStr) {
            $rs = is_array($ruleStr) ? $ruleStr : explode('|', $ruleStr);
            $required = in_array('required', $rs, true);
            $nullable = in_array('nullable', $rs, true);
            $present = array_key_exists($field, $data);
            $val = $present ? $data[$field] : null;
            if (!$present || $val === '' || $val === null) {
                if ($present && $nullable) {
                    $out[$field] = null;
                } elseif ($required && !($partial && !$present)) {
                    $errors[$field] = 'This field is required.';
                }
                continue;
            }
            try {
                $out[$field] = self::cast($val, $rs);
            } catch (\InvalidArgumentException $e) {
                $errors[$field] = $e->getMessage();
            }
        }
        if ($errors) {
            throw new ApiException(422, 'Validation failed', 'validation_failed', ['fields' => $errors]);
        }
        return $out;
    }

    private static function cast(mixed $v, array $rs): mixed
    {
        $type = 'string';
        foreach ($rs as $r) {
            if (in_array($r, ['int', 'numeric', 'bool', 'date', 'time', 'datetime', 'email', 'string', 'array'], true)) {
                $type = $r;
            }
        }
        switch ($type) {
            case 'int':
                if (!is_numeric($v) || floor((float)$v) != (float)$v) {
                    throw new \InvalidArgumentException('Must be a whole number.');
                }
                $v = (int)$v;
                break;
            case 'numeric':
                if (!is_numeric($v)) {
                    throw new \InvalidArgumentException('Must be a number.');
                }
                $v = $v + 0;
                break;
            case 'bool':
                $v = in_array($v, [true, 1, '1', 'true', 'on', 'yes'], true) ? 1 : (in_array($v, [false, 0, '0', 'false', 'off', 'no'], true) ? 0 : throw new \InvalidArgumentException('Must be true or false.'));
                break;
            case 'date':
                $d = \DateTime::createFromFormat('!Y-m-d', (string)$v);
                if (!$d || $d->format('Y-m-d') !== (string)$v) {
                    throw new \InvalidArgumentException('Must be a date (YYYY-MM-DD).');
                }
                break;
            case 'time':
                if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)(:([0-5]\d))?$/', (string)$v)) {
                    throw new \InvalidArgumentException('Must be a time (HH:MM).');
                }
                $v = strlen((string)$v) === 5 ? $v . ':00' : $v;
                break;
            case 'datetime':
                $s = str_replace('T', ' ', (string)$v);
                $d = \DateTime::createFromFormat('Y-m-d H:i:s', strlen($s) === 16 ? $s . ':00' : $s);
                if (!$d) {
                    throw new \InvalidArgumentException('Must be a date and time.');
                }
                $v = $d->format('Y-m-d H:i:s');
                break;
            case 'email':
                if (!filter_var($v, FILTER_VALIDATE_EMAIL)) {
                    throw new \InvalidArgumentException('Must be a valid email address.');
                }
                break;
            case 'array':
                if (!is_array($v)) {
                    throw new \InvalidArgumentException('Must be a list.');
                }
                return $v;
            default:
                if (!is_scalar($v)) {
                    throw new \InvalidArgumentException('Invalid value.');
                }
                $v = trim((string)$v);
        }
        foreach ($rs as $r) {
            if (str_starts_with($r, 'max:')) {
                $n = (float)substr($r, 4);
                if (($type === 'string' || $type === 'email') ? mb_strlen((string)$v) > $n : (float)$v > $n) {
                    throw new \InvalidArgumentException('Too large (max ' . $n . ').');
                }
            } elseif (str_starts_with($r, 'min:')) {
                $n = (float)substr($r, 4);
                if (($type === 'string') ? mb_strlen((string)$v) < $n : (float)$v < $n) {
                    throw new \InvalidArgumentException('Too small (min ' . $n . ').');
                }
            } elseif (str_starts_with($r, 'in:')) {
                if (!in_array((string)$v, explode(',', substr($r, 3)), true)) {
                    throw new \InvalidArgumentException('Must be one of: ' . substr($r, 3));
                }
            }
        }
        return $v;
    }
}
