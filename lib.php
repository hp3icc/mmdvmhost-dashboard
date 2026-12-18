<?php
// Compatible con PHP 7.4 y 8.x
function cfg($k, $d) { $v = getenv($k); return ($v === false || $v === '') ? $d : $v; }

function tail_lines($file, $max = 524288) {
    $h = @fopen($file, 'rb');
    if (!$h) return [];
    $size = fstat($h)['size'];
    if ($size > $max) { fseek($h, -$max, SEEK_END); fgets($h); }
    $data = (string) stream_get_contents($h);
    fclose($h);
    return preg_split('/\R/', $data, -1, PREG_SPLIT_NO_EMPTY);
}

// Un "start" abre una transmisión; un "end" cierra la del mismo modo y slot
function push_event(array &$list, array &$open, $key, $end, array $d) {
    $d = array_filter($d, function ($v) { return $v !== null && $v !== ''; });
    if (isset($open[$key])) {
        $i = $open[$key];
        $list[$i] = array_merge($list[$i], $d, ['time' => $list[$i]['time']]);
        if ($end) { $list[$i]['active'] = false; unset($open[$key]); }
    } elseif (!$end && isset($d['from'])) {
        $list[] = $d + ['active' => true];
        $open[$key] = count($list) - 1;
    }
}

function parse_log(array &$list, array &$open, &$mode) {
    foreach (array_slice(log_files(), -2) as $f) foreach (tail_lines($f) as $line) {
        if (!preg_match('/^\w: (\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\.\d+ (.*)$/', $line, $m)) continue;
        list(, $ts, $msg) = $m;
        if (preg_match('/^Mode set to (.+)$/', $msg, $x)) { $mode = trim($x[1]); continue; }
        if (!preg_match('/^(DMR Slot (\d)|D-Star|YSF|P25|NXDN|M17), (.*)$/', $msg, $x)) continue;
        $name = $x[2] !== '' ? 'DMR' : $x[1];
        $text = $x[3];
        $end = (bool) preg_match('/end of|transmission lost|watchdog has expired/', $text);
        $d = ['time' => strtotime("$ts UTC"), 'mode' => $name, 'slot' => $x[2]];
        if (preg_match('/(RF|network) .*?from (.+?) to (.+?)(?:,| via |$)/', $text, $y)) {
            $d += ['src' => $y[1] === 'RF' ? 'RF' : 'RED', 'from' => trim($y[2]), 'to' => trim($y[3])];
        }
        if (preg_match('/([\d.]+) seconds/', $text, $y)) $d['secs'] = (float) $y[1];
        if (preg_match('/BER: ([\d.]+)%/', $text, $y)) $d['ber'] = (float) $y[1];
        if (preg_match('/([\d.]+)% packet loss/', $text, $y)) $d['loss'] = (float) $y[1];
        if (preg_match('/RSSI: (-\d+)/', $text, $y)) $d['rssi'] = (int) $y[1];
        push_event($list, $open, $name . $x[2], $end, $d);
    }
}

function pick(array $a, array $keys) {
    foreach ($keys as $k) if (isset($a[$k]) && is_scalar($a[$k]) && $a[$k] !== '') return trim((string) $a[$k]);
    return null;
}

// Líneas "epoch<TAB>json" guardadas por mqtt-collector.sh
function parse_mqtt(array &$list, array &$open, &$mode) {
    $names = ['DMR' => 'DMR', 'D-Star' => 'D-Star', 'DStar' => 'D-Star', 'YSF' => 'YSF', 'P25' => 'P25', 'NXDN' => 'NXDN', 'M17' => 'M17'];
    foreach (tail_lines(cfg('DASH_MQTT_FILE', '/tmp/mmdvm-mqtt.jsonl')) as $line) {
        $p = explode("\t", $line, 2);
        $j = isset($p[1]) ? json_decode($p[1], true) : null;
        if (!is_array($j)) continue;
        if (isset($j['MMDVM']['mode'])) $mode = $j['MMDVM']['mode'];
        foreach ($names as $key => $name) {
            if (!isset($j[$key]['action'])) continue;
            $e = $j[$key];
            $action = $e['action'];
            $end = in_array($action, ['end', 'lost'], true);
            if (!$end && !in_array($action, ['start', 'late_entry'], true)) continue;
            $slot = pick($e, ['slot']);
            $to = pick($e, ['destination_cs', 'destination_callsign', 'destination_info', 'dst_info', 'reflector']);
            if ($to === null && ($id = pick($e, ['destination_id', 'dst_id', 'dg_id'])) !== null) {
                $to = (pick($e, ['destination_type']) === 'individual' ? '' : ($name === 'YSF' ? 'DG-ID ' : 'TG ')) . $id;
            }
            $src = pick($e, ['source']);
            push_event($list, $open, $name . $slot, $end, [
                'time' => (int) $p[0], 'mode' => $name, 'slot' => $slot,
                'src' => $src === null ? null : (strtolower($src) === 'rf' ? 'RF' : 'RED'),
                'from' => pick($e, ['source_cs', 'source_callsign', 'source_info', 'src_info', 'source_id', 'src_id']),
                'to' => $to, 'secs' => pick($e, ['duration']), 'ber' => pick($e, ['ber']),
                'loss' => pick($e, ['loss', 'packet_loss']),
            ]);
        }
    }
}

// ID de [DMR] o [General]; si tiene 7 dígitos se le añade DEVICEID (si existe)
function station_id(array $ini) {
    $id = $ini['DMR']['Id'] ?? $ini['General']['Id'] ?? '';
    $dev = cfg('DEVICEID', '');
    return strlen($id) === 7 && preg_match('/^\d\d$/', $dev) ? $id . $dev : $id;
}

// Solo se leen claves concretas: el .ini puede contener contraseñas
function station() {
    $ini = []; $s = '';
    foreach (@file(cfg('DASH_INI', '/opt/MMDVMHost/MMDVM.ini'), FILE_IGNORE_NEW_LINES) ?: [] as $l) {
        $l = trim($l);
        if (preg_match('/^\[(.+)\]$/', $l, $m)) $s = $m[1];
        elseif ($l !== '' && $l[0] !== '#' && strpos($l, '=') !== false) {
            list($k, $v) = explode('=', $l, 2);
            $ini[$s][trim($k)] = trim($v, " \t\"");
        }
    }
    $modes = [];
    foreach (['D-Star' => 'D-Star', 'DMR' => 'DMR', 'System Fusion' => 'YSF', 'P25' => 'P25', 'NXDN' => 'NXDN', 'M17' => 'M17'] as $sec => $n) {
        $modes[$n] = !empty($ini[$sec]['Enable']);
    }
    $temp = @file_get_contents('/sys/class/thermal/thermal_zone0/temp');
    return [
        'call' => $ini['General']['Callsign'] ?? cfg('CALLSIGN', 'NOCALL'),
        'id' => station_id($ini),
        'location' => $ini['Info']['Location'] ?? '',
        'rx' => (int) ($ini['Info']['RXFrequency'] ?? 0),
        'tx' => (int) ($ini['Info']['TXFrequency'] ?? 0),
        'modes' => $modes,
        'duplex' => in_array(strtolower($ini['General']['Duplex'] ?? '0'), ['1', 'true'], true),
        'temp' => $temp ? round($temp / 1000, 1) : null,
    ];
}

function log_files() {
    $files = glob(cfg('DASH_LOGDIR', '/var/log/mmdvmh') . '/' . cfg('DASH_LOGPREFIX', 'MMDVMH') . '*.log') ?: [];
    sort($files);
    return $files;
}

function file_stamp(array $files) {
    $s = '';
    foreach ($files as $f) $s .= $f . '|' . @filemtime($f) . '|' . @filesize($f) . ';';
    return $s;
}

// Analiza el log (o MQTT) solo cuando los archivos cambian; si no, responde desde la caché
function parsed_events($source) {
    $dir = cfg('DASH_DATADIR', '/opt/data-files');
    $files = $source === 'mqtt' ? [cfg('DASH_MQTT_FILE', '/tmp/mmdvm-mqtt.jsonl')] : array_slice(log_files(), -2);
    $stamp = md5(file_stamp($files) . file_stamp(["$dir/DMRIds.dat", "$dir/DMRId.dat", cfg('DASH_NXDN_CSV', "$dir/NXDN.csv")]));
    $cache = sys_get_temp_dir() . "/mmdvm-events-$source.json";
    $c = json_decode((string) @file_get_contents($cache), true);
    if (isset($c['stamp']) && $c['stamp'] === $stamp) return [$c['list'], $c['mode']];
    $list = []; $open = []; $mode = 'IDLE';
    if ($source === 'mqtt') parse_mqtt($list, $open, $mode); else parse_log($list, $open, $mode);
    $list = add_names(nxdn_callsigns(array_slice($list, -200)));
    $tmp = $cache . '.' . getmypid();
    if (@file_put_contents($tmp, json_encode(['stamp' => $stamp, 'list' => $list, 'mode' => $mode], JSON_INVALID_UTF8_SUBSTITUTE))) @rename($tmp, $cache);
    return [$list, $mode];
}

// El firmware solo se anuncia al arrancar MMDVMHost: se lee solo lo nuevo del log y se guarda en caché
function firmware($source) {
    $cache = sys_get_temp_dir() . '/mmdvm-firmware.json';
    $c = json_decode((string) @file_get_contents($cache), true) ?: [];
    $value = $c['value'] ?? '';
    if ($source === 'mqtt') {
        foreach (tail_lines(cfg('DASH_MQTT_FILE', '/tmp/mmdvm-mqtt.jsonl')) as $line) {
            $p = explode("\t", $line, 2);
            $j = isset($p[1]) ? json_decode($p[1], true) : null;
            if (isset($j['Modem']['description'])) $value = $j['Modem']['description'];
        }
        return $value;
    }
    $files = array_reverse(log_files());
    if (!$files) return $value;
    $newest = $files[0];
    $size = (int) @filesize($newest);
    $from = (($c['file'] ?? '') === $newest && ($c['offset'] ?? 0) <= $size) ? (int) $c['offset'] : 0;
    if ($from === $size && $value !== '') return $value;
    $found = scan_firmware($newest, $from);
    if ($found === null && $value === '') {
        foreach (array_slice($files, 1) as $f) { $found = scan_firmware($f, 0); if ($found !== null) break; }
    }
    if ($found !== null) $value = $found;
    @file_put_contents($cache, json_encode(['file' => $newest, 'offset' => max(0, $size - 300), 'value' => $value]));
    return $value;
}

function scan_firmware($file, $from) {
    $h = @fopen($file, 'rb');
    if (!$h) return null;
    if ($from > 0) fseek($h, $from);
    $found = null;
    while (($l = fgets($h)) !== false) {
        if (preg_match('/MMDVM protocol version: \d+, description: (.+)/', $l, $m)) $found = trim($m[1]);
    }
    fclose($h);
    return $found;
}

// NXDN: cambia el ID por el indicativo usando NXDN.csv; sin archivo o sin coincidencia deja el ID
function nxdn_callsigns(array $list) {
    $file = cfg('DASH_NXDN_CSV', '/opt/data-files/NXDN.csv');
    $want = [];
    foreach ($list as $t) {
        if ($t['mode'] === 'NXDN' && preg_match('/^[0-9]+$/', (string) $t['from'])) $want[(int) $t['from']] = true;
    }
    if (!$want || !is_file($file) || !is_readable($file)) return $list;
    $h = @fopen($file, 'rb');
    if (!$h) return $list;
    $calls = [];
    while (($line = fgets($h, 4096)) !== false) {
        if (!preg_match('/^(?:\xEF\xBB\xBF)?[\s"]*(\d+)"?[\s,;]+"?([A-Za-z0-9\/-]{3,10})(?![^\s",;])/', $line, $m)) continue;
        if (isset($want[(int) $m[1]])) $calls[(int) $m[1]] = strtoupper($m[2]);
    }
    fclose($h);
    foreach ($list as $i => $t) {
        if ($t['mode'] === 'NXDN' && preg_match('/^[0-9]+$/', (string) $t['from']) && isset($calls[(int) $t['from']])) {
            $list[$i]['from'] = $calls[(int) $t['from']];
        }
    }
    return $list;
}

// Indicativo => nombre según los listados (id, indicativo, nombre, apellido), con caché en /tmp
function lookup_names($group, array $files, array $calls) {
    $files = array_values(array_filter($files, 'is_readable'));
    if (!$files) return [];
    $stamp = implode(',', array_map(function ($f) { return $f . filemtime($f) . filesize($f); }, $files));
    $cache = sys_get_temp_dir() . "/mmdvm-names-$group.json";
    $c = json_decode((string) @file_get_contents($cache), true);
    if (!isset($c['stamp']) || $c['stamp'] !== $stamp) $c = ['stamp' => $stamp, 'names' => []];
    $want = array_diff_key($calls, $c['names']);
    if (!$want) return $c['names'];
    $found = [];
    foreach ($files as $f) {
        $h = @fopen($f, 'rb');
        if (!$h) continue;
        while (($line = fgets($h, 4096)) !== false) {
            if (!preg_match('/^[\s"]*\d+"?[\s,;]+"?([A-Za-z0-9]{3,10})/', $line, $m)) continue;
            $call = strtoupper($m[1]);
            if (!isset($want[$call]) || isset($found[$call])) continue;
            if (preg_match('/[,;\t]/', $line)) {
                $p = preg_split('/[,;\t]/', rtrim($line));
                $name = ($p[2] ?? '') . (substr($f, -4) === '.csv' ? ' ' . ($p[3] ?? '') : '');
            } else {
                $name = preg_split('/\s+/', trim($line), 3)[2] ?? '';
            }
            $name = trim($name, " \"\r\n");
            if ($name !== '') $found[$call] = $name;
        }
        fclose($h);
    }
    foreach ($want as $call => $x) $c['names'][$call] = $found[$call] ?? '';
    @file_put_contents($cache, json_encode($c, JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
    return $c['names'];
}

function add_names(array $list) {
    $calls = [];
    foreach ($list as $i => $t) {
        $base = strtoupper((string) (preg_split('/[\s\/-]/', trim($t['from']))[0] ?? ''));
        if (preg_match('/^[A-Z0-9]{1,3}[0-9][A-Z]{1,4}$/', $base)) { $calls[$base] = true; $list[$i]['base'] = $base; }
    }
    if (!$calls) return $list;
    $dir = cfg('DASH_DATADIR', '/opt/data-files');
    $dmr = lookup_names('dmr', ["$dir/DMRIds.dat", "$dir/DMRId.dat"], $calls);
    $nxdn = lookup_names('nxdn', [cfg('DASH_NXDN_CSV', "$dir/NXDN.csv")], $calls);
    foreach ($list as $i => $t) {
        if (!isset($t['base'])) continue;
        $b = $t['base'];
        $a = $t['mode'] === 'NXDN' ? $nxdn : $dmr;
        $z = $t['mode'] === 'NXDN' ? $dmr : $nxdn;
        $name = !empty($a[$b]) ? $a[$b] : ($z[$b] ?? '');
        if ($name !== '') $list[$i]['name'] = $name;
        unset($list[$i]['base']);
    }
    return $list;
}
