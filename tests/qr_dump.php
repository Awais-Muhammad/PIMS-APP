<?php
// Prints QR matrices (JSON) for sample payloads so tests/qr_decode_check.py can decode them with OpenCV.
define('UNI_PRIVATE', dirname(__DIR__) . '/server/uni_private');
require UNI_PRIVATE . '/src/bootstrap.php';
$texts = [
    'UMST1:' . bin2hex(random_bytes(16)),
    'UMA1.12.' . bin2hex(random_bytes(8)) . '.' . (time() + 45) . '.' . bin2hex(random_bytes(16)),
    'Hello, University!', str_repeat('A1b2', 30), 'اردو متن',
];
$out = [];
foreach ($texts as $t) { $out[] = ['text' => $t, 'matrix' => \Uni\Qr::matrix($t, 'M')]; }
echo json_encode($out);
