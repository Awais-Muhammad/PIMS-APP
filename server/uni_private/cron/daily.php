<?php
// cPanel cron (once a day):  /usr/local/bin/php /home/USER/uni_private/cron/daily.php
// Creates a backup, prunes old backups, purges expired tokens/rate-limit rows, flushes queued push messages.
require dirname(__DIR__) . '/bin/_cli.php';
use Uni\{Db, Backup, Notifier};
try { $b = Backup::create(); Backup::prune(14); echo "backup: {$b['file']}\n"; } catch (Throwable $e) { echo "backup failed: ", $e->getMessage(), "\n"; }
$now = date('Y-m-d H:i:s');
Db::exec('DELETE FROM attendance_qr_tokens WHERE expires_at < ?', [date('Y-m-d H:i:s', time() - 86400)]);
Db::exec('DELETE FROM rate_limits WHERE window_start < ?', [time() - 86400]);
Db::exec('DELETE FROM user_sessions WHERE expires_at < ?', [date('Y-m-d H:i:s', time() - 86400 * 30)]);
$n = Notifier::flushPush(500);
echo "purged; push flushed: ", json_encode($n), "\n";
