<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('UNI_PRIVATE', dirname(__DIR__));
require UNI_PRIVATE . '/src/bootstrap.php';
