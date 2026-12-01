<?php
declare(strict_types=1);
require __DIR__ . '/framework.php';
foreach (glob(__DIR__ . '/suite_*.php') as $f) { require $f; }
exit(run_tests($argv[1] ?? null));
