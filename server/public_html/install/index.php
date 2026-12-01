<?php
declare(strict_types=1);
/**
 * One-time web installer for cPanel. Upload, open https://yourdomain/install/, fill the form,
 * then DELETE this folder (the installer also locks itself after a successful run).
 */
$private = require __DIR__ . '/../_path.php';
define('UNI_PRIVATE', $private);
$lock = $private . '/storage/install.lock';
header('X-Robots-Tag: noindex');
header('Content-Type: text/html; charset=utf-8');
session_start();
if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(16)); }
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

function page(string $body): void {
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Installer</title>
<style>body{font:15px system-ui;background:#f3f5f9;margin:0;padding:20px}main{max-width:620px;margin:auto;background:#fff;padding:24px;border-radius:12px;box-shadow:0 2px 12px #0001}
h1{margin-top:0;font-size:22px}label{display:block;margin:12px 0 4px;font-weight:600}input{width:100%;padding:10px;border:1px solid #bbb;border-radius:8px;box-sizing:border-box}
button{margin-top:18px;padding:12px 20px;background:#1a56db;color:#fff;border:0;border-radius:8px;font-size:16px;cursor:pointer}.ok{color:#0a7d33}.bad{color:#b00020}.box{background:#fff4e5;padding:10px;border-radius:8px}</style><main>' . $body . '</main>';
    exit;
}

if (is_file($lock)) {
    page('<h1>Already installed</h1><p>The installer is locked. For safety, delete the <code>install</code> folder from <code>public_html</code>.</p>');
}

$checks = [
    'PHP 8.0 or newer (found ' . PHP_VERSION . ')' => version_compare(PHP_VERSION, '8.0.0', '>='),
    'pdo_mysql extension' => extension_loaded('pdo_mysql'),
    'mbstring extension' => extension_loaded('mbstring'),
    'fileinfo extension' => extension_loaded('fileinfo'),
    'zip extension (for XLSX export and APK checks)' => extension_loaded('zip'),
    'uni_private/storage is writable' => is_writable($private . '/storage'),
    'uni_private is writable (to create .env)' => is_writable($private) || (is_file($private . '/.env') && is_writable($private . '/.env')),
];
$allOk = !in_array(false, $checks, true);
$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) { throw new RuntimeException('Session expired, reload the page.'); }
        if (!$allOk) { throw new RuntimeException('Fix the failed requirements first.'); }
        $f = fn($k) => trim((string)($_POST[$k] ?? ''));
        foreach (['db_host', 'db_name', 'db_user', 'admin_user', 'admin_name', 'admin_pass'] as $k) {
            if ($f($k) === '') { throw new RuntimeException("Field $k is required."); }
        }
        if ($_POST['admin_pass'] !== ($_POST['admin_pass2'] ?? '')) { throw new RuntimeException('Passwords do not match.'); }
        if (!preg_match('/^[A-Za-z0-9._-]{3,40}$/', $f('admin_user'))) { throw new RuntimeException('Admin username: 3-40 letters/digits . _ -'); }
        $tz = $f('timezone') ?: 'Asia/Karachi';
        if (!in_array($tz, timezone_identifiers_list(), true)) { throw new RuntimeException('Unknown timezone.'); }
        // test the DB connection before writing anything
        try {
            new PDO('mysql:host=' . $f('db_host') . ';dbname=' . $f('db_name') . ';charset=utf8mb4', $f('db_user'), (string)$_POST['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        } catch (PDOException $e) {
            throw new RuntimeException('Database connection failed: ' . $e->getMessage());
        }
        $envFile = $private . '/.env';
        $key = bin2hex(random_bytes(32));
        $q = fn($v) => '"' . str_replace(['"', "\n", "\r"], '', $v) . '"';
        $env = "APP_ENV=production\nAPP_KEY=$key\nTIMEZONE=$tz\nDB_DRIVER=mysql\nDB_HOST=" . $q($f('db_host')) . "\nDB_NAME=" . $q($f('db_name')) . "\nDB_USER=" . $q($f('db_user')) . "\nDB_PASS=" . $q((string)$_POST['db_pass']) . "\nFCM_SERVICE_ACCOUNT=\n";
        if (is_file($envFile) && filesize($envFile) > 10) { throw new RuntimeException('A .env file already exists. Delete it first if you really want to reinstall.'); }
        file_put_contents($envFile, $env, LOCK_EX);
        @chmod($envFile, 0640);

        require $private . '/src/bootstrap.php';
        \Uni\Setup::migrate($private . '/database/migrations');
        \Uni\Setup::seed();
        if ((int)\Uni\Db::val("SELECT COUNT(*) FROM users u JOIN roles r ON r.id=u.role_id WHERE r.code='super_admin'") > 0) {
            throw new RuntimeException('A Super Admin already exists in this database.');
        }
        \Uni\Setup::createSuperAdmin($f('admin_user'), (string)$_POST['admin_pass'], $f('admin_name'), $f('admin_email') ?: null);
        if ($f('institution') !== '') { \Uni\Settings::set('institution_name', $f('institution')); }
        file_put_contents($lock, date('c'));
        page('<h1 class="ok">Installation complete</h1><p>Super Admin <b>' . $h($f('admin_user')) . '</b> created.</p>
        <ol><li><b>Delete the <code>install</code> folder</b> from public_html now.</li><li>Open <a href="../admin/">/admin/</a> and sign in.</li><li>Add the cron jobs (see DEPLOY_CPANEL.md).</li></ol>');
    } catch (Throwable $e) {
        $err = $e->getMessage();
        if (isset($envFile) && is_file($envFile) && !is_file($lock) && isset($key) && str_contains((string)@file_get_contents($envFile), $key)) {
            // roll back our own half-written .env so the installer can be retried
            if (!isset($migrated)) { @unlink($envFile); }
        }
    }
}
$in = fn($n, $l, $t = 'text', $v = '', $x = '') => '<label>' . $l . '</label><input name="' . $n . '" type="' . $t . '" value="' . $h($_POST[$n] ?? $v) . '" ' . $x . '>';
$list = '';
foreach ($checks as $k => $v) { $list .= '<div class="' . ($v ? 'ok' : 'bad') . '">' . ($v ? '✔' : '✘') . ' ' . $h($k) . '</div>'; }
page('<h1>University Management - Installer</h1>' . $list . ($err ? '<p class="bad box">' . $h($err) . '</p>' : '') . '
<form method="post" autocomplete="off"><input type="hidden" name="csrf" value="' . $h($_SESSION['csrf']) . '">
<h3>MySQL (create DB + user in cPanel &gt; MySQL Databases first)</h3>' . $in('db_host', 'Host', 'text', 'localhost') . $in('db_name', 'Database name') . $in('db_user', 'Database user') . $in('db_pass', 'Database password', 'password') . '
<h3>Institution &amp; first Super Admin</h3>' . $in('institution', 'Institution name') . $in('timezone', 'Timezone', 'text', 'Asia/Karachi') . $in('admin_name', 'Admin full name') . $in('admin_user', 'Admin username') . $in('admin_email', 'Admin email (optional)', 'email') . $in('admin_pass', 'Password (10+ chars, upper, lower, digit)', 'password') . $in('admin_pass2', 'Repeat password', 'password') . '
<button' . ($allOk ? '' : ' disabled') . '>Install</button></form>');
