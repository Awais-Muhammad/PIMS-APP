<?php
// Locates the private folder (src/, storage/, .env). Keep it OUTSIDE the web root: /home/<cpanel-user>/uni_private
foreach ([__DIR__ . '/../uni_private', __DIR__ . '/../../uni_private', __DIR__ . '/../../../uni_private', __DIR__ . '/uni_private'] as $p) {
    if (is_file($p . '/src/bootstrap.php')) {
        return realpath($p);
    }
}
http_response_code(500);
header('Content-Type: application/json');
echo '{"error":{"code":"server_misconfigured","message":"uni_private folder not found. See DEPLOY_CPANEL.md"}}';
exit;
