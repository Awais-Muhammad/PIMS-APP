<?php
declare(strict_types=1);
// Public landing page: shows the latest PUBLISHED APK and a short-lived signed download link.
$private = require __DIR__ . '/../_path.php';
define('UNI_PRIVATE', $private);
require $private . '/src/bootstrap.php';
use Uni\{Db, Util, Settings};
header('Content-Type: text/html; charset=utf-8');
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
try {
    $v = Db::one("SELECT * FROM app_versions WHERE status='published' AND file_id IS NOT NULL ORDER BY version_code DESC LIMIT 1");
    $name = Settings::get('institution_name', 'University');
} catch (Throwable $e) { $v = null; $name = 'University'; }
echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $h($name) . ' App</title>
<style>body{font:16px system-ui;background:#eef2f7;margin:0;padding:24px}main{max-width:480px;margin:40px auto;background:#fff;padding:28px;border-radius:16px;box-shadow:0 4px 20px #0002;text-align:center}
a.b{display:inline-block;margin:18px 0;padding:14px 28px;background:#1a56db;color:#fff;border-radius:10px;text-decoration:none;font-weight:600}small{color:#555;word-break:break-all}ol{text-align:left}</style><main>';
echo '<h2>' . $h($name) . '</h2>';
if (!$v) { echo '<p>No app version has been published yet.</p></main>'; exit; }
$exp = time() + 3600; $id = (int)$v['id'];
$sig = substr(hash_hmac('sha256', "dl|$id|$exp", Util::appKey()), 0, 40);
echo '<p>Version <b>' . $h($v['version_name']) . '</b> (' . round(((int)$v['size_bytes']) / 1048576, 1) . ' MB)</p>
<a class="b" href="../api/app/download/' . $id . '?exp=' . $exp . '&sig=' . $sig . '">Download APK</a>';
if ($v['release_notes']) { echo '<p>' . nl2br($h($v['release_notes'])) . '</p>'; }
echo '<small>SHA-256: ' . $h($v['sha256']) . '</small>
<ol><li>Open the downloaded file.</li><li>If Android asks, allow "Install unknown apps" for your browser/WhatsApp.</li><li>Tap Install, then open the app and sign in.</li></ol></main>';
