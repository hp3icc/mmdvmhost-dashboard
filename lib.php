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
    $files = glob(cfg('DASH_LOGDIR', '/var/log/mmdvmh') . '/' . cfg('DASH_LOGPREFIX', 'MMDVMH') . '*.log') ?: [];
    sort($files);
    foreach (array_slice($files, -2) as $f) foreach (tail_lines($f) as $line) {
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
        'temp' => $temp ? round($temp / 1000, 1) : null,
    ];
}

// El firmware solo se anuncia al arrancar MMDVMHost, por eso se guarda en caché
function firmware($source) {
    $cache = sys_get_temp_dir() . '/mmdvm-firmware.txt';
    $found = null;
    if ($source === 'mqtt') {
        foreach (tail_lines(cfg('DASH_MQTT_FILE', '/tmp/mmdvm-mqtt.jsonl')) as $line) {
            $p = explode("\t", $line, 2);
            $j = isset($p[1]) ? json_decode($p[1], true) : null;
            if (isset($j['Modem']['description'])) $found = $j['Modem']['description'];
        }
    } else {
        $files = glob(cfg('DASH_LOGDIR', '/var/log/mmdvmh') . '/' . cfg('DASH_LOGPREFIX', 'MMDVMH') . '*.log') ?: [];
        rsort($files);
        foreach ($files as $f) {
            $h = @fopen($f, 'rb');
            if (!$h) continue;
            while (($l = fgets($h)) !== false) {
                if (preg_match('/MMDVM protocol version: \d+, description: (.+)/', $l, $m)) $found = trim($m[1]);
            }
            fclose($h);
            if ($found !== null) break;
        }
    }
    if ($found === null) return @file_get_contents($cache) ?: '';
    @file_put_contents($cache, $found);
    return $found;
}

// Cambia los ID numéricos de NXDN por indicativos usando un CSV local (id,indicativo,...)
function nxdn_callsigns(array &$list) {
    $want = [];
    foreach ($list as $t) if ($t['mode'] === 'NXDN' && ctype_digit($t['from'])) $want[(int) $t['from']] = null;
    if (!$want) return;
    $h = @fopen(cfg('DASH_NXDN_CSV', '/opt/data-files/NXDN.csv'), 'rb');
    if (!$h) return;
    while (($line = fgets($h)) !== false) {
        $p = preg_split('/[,;\t]/', $line);
        if (count($p) < 2) $p = preg_split('/\s+/', trim($line));
        $id = trim($p[0], " \"\xEF\xBB\xBF");
        if (!ctype_digit($id) || !array_key_exists((int) $id, $want)) continue;
        $call = strtoupper(trim($p[1] ?? '', " \"\r\n"));
        if (preg_match('/^[A-Z0-9\/-]{3,10}$/', $call)) $want[(int) $id] = $call;
    }
    fclose($h);
    foreach ($list as &$t) {
        if ($t['mode'] === 'NXDN' && ctype_digit($t['from']) && isset($want[(int) $t['from']])) $t['from'] = $want[(int) $t['from']];
    }
    unset($t);
}
