<?php
declare(strict_types=1);

namespace Uni;

final class App
{
    public static function router(): Router
    {
        $r = new Router();
        $r->get('/health', fn() => ['status' => 'ok', 'time' => date('c')]);
        AuthCtl::routes($r);
        AdminCtl::routes($r);
        AcademicCtl::routes($r);
        LearningCtl::routes($r);
        return $r;
    }

    public static function handle(Request $req): Response
    {
        Auth::$current = null;
        try {
            $res = self::router()->dispatch($req);
        } catch (ApiException $e) {
            $body = ['error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]];
            if ($e->extra) {
                $body['error']['details'] = $e->extra;
            }
            $res = Response::json($body, $e->status);
            if (isset($e->extra['retry_after'])) {
                $res->headers['Retry-After'] = (string)$e->extra['retry_after'];
            }
        } catch (\PDOException $e) {
            Log::error('DB: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $res = Response::json(['error' => ['code' => 'database_error', 'message' => Env::bool('APP_DEBUG') ? $e->getMessage() : 'A database error occurred.']], 500);
        } catch (\Throwable $e) {
            Log::error(get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $res = Response::json(['error' => ['code' => 'server_error', 'message' => Env::bool('APP_DEBUG') ? $e->getMessage() : 'Unexpected server error.']], 500);
        }
        // Lets the mobile app notice permission changes immediately and re-fetch its menu.
        if (Auth::$current) {
            try {
                $res->headers['X-Perm-Version'] = Perm::version(Auth::$current);
            } catch (\Throwable) {
            }
        }
        return $res;
    }
}
