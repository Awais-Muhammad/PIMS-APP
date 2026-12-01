<?php
// php bin/migrate.php  -> creates/updates all tables and seeds roles, modules, permissions, default grants, grade scale.
require __DIR__ . '/_cli.php';
$r = \Uni\Setup::migrate(UNI_PRIVATE . '/database/migrations');
\Uni\Setup::seed();
echo "Migrations applied: ", json_encode($r), PHP_EOL, "Seed OK", PHP_EOL;
