<?php
require __DIR__ . '/lib.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
$source = strtolower(cfg('DASH_SOURCE', 'log'));
refresh_indexes(true);
list($list, $mode, $fw) = parsed_events($source);
foreach ($list as &$t) {
    $t['active'] = $t['active'] && !expired($t, time());
    unset($t['last']);
}
unset($t);
echo json_encode(['firmware' => $source === 'mqtt' ? $fw : firmware(), 'station' => station(), 'mode' => $mode, 'source' => $source,
    'heard' => array_slice(array_reverse($list), 0, 200)], JSON_INVALID_UTF8_SUBSTITUTE);
// La renovación diaria del índice va después de responder
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
refresh_indexes(false);