<?php
// php bin/create_admin.php <username> "<Full Name>" [email]   (password is asked interactively or from env UNI_ADMIN_PASSWORD)
require __DIR__ . '/_cli.php';
[$s, $user, $name] = array_pad($argv, 3, null);
if (!$user || !$name) { fwrite(STDERR, "Usage: php bin/create_admin.php <username> \"<Full Name>\" [email]\n"); exit(1); }
$pw = getenv('UNI_ADMIN_PASSWORD') ?: '';
if ($pw === '') {
    fwrite(STDOUT, "Password (min 10 chars, upper/lower/digit): ");
    $pw = trim((string)fgets(STDIN));
}
try {
    $id = \Uni\Setup::createSuperAdmin($user, $pw, $name, $argv[3] ?? null);
    echo "Super Admin created (id $id)\n";
} catch (Throwable $e) { fwrite(STDERR, "Error: " . $e->getMessage() . "\n"); exit(1); }
