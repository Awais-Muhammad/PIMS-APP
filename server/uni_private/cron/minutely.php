<?php
// cPanel cron (every 5 minutes): sends queued FCM push messages and auto-closes stale attendance sessions.
require dirname(__DIR__) . '/bin/_cli.php';
use Uni\{Db, Notifier};
Notifier::flushPush(200);
$stale = Db::all("SELECT id FROM attendance_sessions WHERE status='active' AND started_at < ?", [date('Y-m-d H:i:s', time() - 4 * 3600)]);
foreach ($stale as $s) { try { \Uni\AttendanceSvc::closeSession((int)$s['id']); } catch (Throwable $e) {} }
