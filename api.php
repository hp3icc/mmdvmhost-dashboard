<?php
require __DIR__ . '/lib.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
$list = []; $open = []; $mode = 'IDLE';
$source = strtolower(cfg('DASH_SOURCE', 'log'));
if ($source === 'mqtt') parse_mqtt($list, $open, $mode); else parse_log($list, $open, $mode);
foreach ($list as &$t) if ($t['active'] && time() - $t['time'] > 200) $t['active'] = false;
unset($t);
$list = nxdn_callsigns($list);
$list = add_names(array_slice($list, -200));
echo json_encode(['firmware' => firmware($source), 'station' => station(), 'mode' => $mode, 'source' => $source,
    'heard' => array_slice(array_reverse($list), 0, 200)], JSON_INVALID_UTF8_SUBSTITUTE);
