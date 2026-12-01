<?php
declare(strict_types=1);

$private = require __DIR__ . '/../_path.php';
require $private . '/src/bootstrap.php';

use Uni\{App, Request, Response, ApiException, Env, Notifier};

ini_set('display_errors', '0');
header_remove('X-Powered-By');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}
try {
    $req = Request::fromGlobals();
    $res = App::handle($req);
} catch (ApiException $e) {
    $res = Response::json(['error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]], $e->status);
} catch (Throwable $e) {
    $res = Response::json(['error' => ['code' => 'server_error', 'message' => 'Unexpected server error.']], 500);
}
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    header('Strict-Transport-Security: max-age=31536000');
}
$res->send();
// Push notifications are sent after the response is delivered so the user is not kept waiting.
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}
try {
    Notifier::flushPush(50);
} catch (Throwable $e) {
}
