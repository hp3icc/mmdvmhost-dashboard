<?php
// Compatible con PHP 7.4 y 8.x
function cfg($k, $d) { $v = getenv($k); return ($v === false || $v === '') ? $d : $v; }

// Devuelve solo las líneas completas añadidas desde $offset (que avanza); como máximo, las últimas $max bytes
function new_lines($file, &$offset, $max = 524288) {
    $h = @fopen($file, 'rb');
    if (!$h) return [];
    $size = fstat($h)['size'];
    if ($size - $offset > $max) { $offset = $size - $max; fseek($h, $offset); $offset += strlen((string) fgets($h)); }
    fseek($h, $offset);
    $data = (string) stream_get_contents($h);
    fclose($h);
    $end = strrpos($data, "\n");
    if ($end === false) return [];
    $offset += $end + 1;
    return preg_split('/\R/', substr($data, 0, $end), -1, PREG_SPLIT_NO_EMPTY);
}

// Un "start" abre una transmisión; un "end" cierra la del mismo modo y slot
// Sin mensaje de cierre: los datos (GPS, SMS) caducan a los 15 s del último aviso; la voz, a los 200 s
function expired(array $r, $now) {
    return empty($r['data']) ? $now - $r['time'] > 200 : $now - $r['last'] > 15;
}

function push_event(array &$list, array &$open, $key, $end, array $d) {
    $d = array_filter($d, function ($v) { return $v !== null && $v !== ''; });
    $d['last'] = $d['time'];
    // Un inicio de otra estación, o muy posterior, indica que la anterior quedó sin cierre (p. ej. un reinicio)
    if (isset($open[$key]) && !$end && isset($d['from'])) {
        $o = $list[$open[$key]];
        if ($d['from'] !== $o['from'] || empty($d['data']) !== empty($o['data']) || expired($o, $d['time'])) { $list[$open[$key]]['active'] = false; unset($open[$key]); }
    }
    if (isset($open[$key])) {
        $i = $open[$key];
        $list[$i] = array_merge($list[$i], $d, ['time' => $list[$i]['time']]);
        if ($end) { $list[$i]['active'] = false; unset($open[$key]); }
    } elseif (!$end && isset($d['from'])) {
        $list[] = $d + ['active' => true];
        $open[$key] = count($list) - 1;
    }
}

function parse_log(array $lines, array &$list, array &$open, &$mode) {
    foreach ($lines as $line) {
        if (strncmp($line, 'D:', 2) === 0) continue;  // depuración: no aporta nada a la página
        if (!preg_match('/^\w: (\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\.\d+ (.*)$/', $line, $m)) continue;
        list(, $ts, $msg) = $m;
        if (preg_match('/^Mode set to (.+)$/', $msg, $x)) {
            $mode = trim($x[1]);
            if (strtolower($mode) === 'idle') {  // en reposo no hay nada en el aire: cierra lo que quedó abierto
                foreach ($open as $i) $list[$i]['active'] = false;
                $open = [];
            }
            continue;
        }
        if (!preg_match('/^(DMR Slot (\d)|D-Star|YSF|P25|NXDN|M17), (.*)$/', $msg, $x)) continue;
        $name = $x[2] !== '' ? 'DMR' : $x[1];
        $text = $x[3];
        $end = (bool) preg_match('/end of|ended (?:RF|network) |transmission lost|watchdog has expired/', $text);
        $d = ['time' => strtotime("$ts UTC"), 'mode' => $name, 'slot' => $x[2]];
        if (preg_match('/(RF|network) .*?from (.+?) to (.+?)(?:,| via |$)/', $text, $y)) {
            $d += ['src' => $y[1] === 'RF' ? 'RF' : 'RED', 'from' => trim($y[2]), 'to' => trim($y[3])];
        }
        if (preg_match('/([\d.]+) seconds/', $text, $y)) $d['secs'] = (float) $y[1];
        if (preg_match('/BER: ([\d.]+)%/', $text, $y)) $d['ber'] = (float) $y[1];
        if (preg_match('/([\d.]+)% packet loss/', $text, $y)) $d['loss'] = (float) $y[1];
        if (preg_match('~RSSI: -?\d+/-?\d+/(-\d+)~', $text, $y)) $d['rssi'] = (int) $y[1];
        $key = $name . $x[2];
        if (preg_match('/data header|ended (?:RF|network) data|data transmission lost|CSBK/', $text)) $d['data'] = true;
        if (strpos($text, 'CSBK') !== false && strpos($text, 'Preamble') === false) {  // señal suelta: no tiene mensaje de cierre
            if (!isset($open[$key])) {
                push_event($list, $open, $key, false, $d);
                if (isset($open[$key])) { $list[$open[$key]]['active'] = false; unset($open[$key]); }
            }
            continue;
        }
        push_event($list, $open, $key, $end, $d);
    }
}

function pick(array $a, array $keys) {
    foreach ($keys as $k) if (isset($a[$k]) && is_scalar($a[$k]) && $a[$k] !== '') return trim((string) $a[$k]);
    return null;
}

// Líneas "epoch<TAB>json" guardadas por mqtt-collector.sh
function parse_mqtt(array $lines, array &$list, array &$open, &$mode, &$fw) {
    $names = ['DMR' => 'DMR', 'D-Star' => 'D-Star', 'DStar' => 'D-Star', 'YSF' => 'YSF', 'P25' => 'P25', 'NXDN' => 'NXDN', 'M17' => 'M17'];
    foreach ($lines as $line) {
        $p = explode("\t", $line, 2);
        $j = isset($p[1]) ? json_decode($p[1], true) : null;
        if (!is_array($j)) continue;
        if (isset($j['Modem']['description'])) $fw = $j['Modem']['description'];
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
                'rssi' => isset($e['rssi']) && is_array($e['rssi']) ? pick($e['rssi'], ['ave']) : null,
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

function read_ini() {
    $ini = []; $s = '';
    foreach (@file(cfg('DASH_INI', '/opt/MMDVMHost/MMDVM.ini'), FILE_IGNORE_NEW_LINES) ?: [] as $l) {
        $l = trim($l);
        if (preg_match('/^\[(.+)\]$/', $l, $m)) $s = $m[1];
        elseif ($l !== '' && $l[0] !== '#' && strpos($l, '=') !== false) {
            list($k, $v) = explode('=', $l, 2);
            $ini[$s][trim($k)] = trim($v, " \t\"");
        }
    }
    return $ini;
}

// Solo se publican claves concretas: el .ini puede contener contraseñas
function station() {
    $ini = read_ini();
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
        'sfr' => ($ini['DMR']['SFR'] ?? '') === '1',
        'control' => false,  // el interruptor necesita el recolector
        'temp' => $temp ? round($temp / 1000, 1) : null,
    ];
}

function log_files() {
    $files = glob(cfg('DASH_LOGDIR', '/var/log/mmdvmh') . '/' . cfg('DASH_LOGPREFIX', 'MMDVMH') . '*.log') ?: [];
    sort($files);
    return $files;
}

function read_json($file) {
    $c = json_decode((string) @file_get_contents($file), true);
    return is_array($c) ? $c : [];
}

// Escritura atómica: quien lea a la vez ve el archivo anterior o el nuevo, nunca uno a medias
function write_file($file, $data) {
    $tmp = $file . '.' . getmypid();
    if (@file_put_contents($tmp, $data) === strlen($data) && @rename($tmp, $file)) return true;
    @unlink($tmp);
    return false;
}

// Si nada cambió responde desde la caché; si el log (o MQTT) creció, procesa solo las líneas nuevas
function parsed_events($source) {
    $files = $source === 'mqtt' ? [cfg('DASH_MQTT_FILE', '/tmp/mmdvm-mqtt.jsonl')] : array_slice(log_files(), -2);
    $cache = sys_get_temp_dir() . "/mmdvm-events2-$source.json";
    $stamp = events_stamp($files);
    $c = read_json($cache);
    if (($c['stamp'] ?? '') === $stamp) return [$c['list'], $c['mode'], $c['fw']];

    // Con varios navegadores abiertos trabaja uno solo; los demás esperan y usan su resultado
    $lock = @fopen("$cache.lock", 'c');
    if ($lock) {
        flock($lock, LOCK_EX);
        clearstatcache();
        $stamp = events_stamp($files);
        $c = read_json($cache);
        if (($c['stamp'] ?? '') === $stamp) return [$c['list'], $c['mode'], $c['fw']];
    }

    $raw = []; $open = []; $mode = 'IDLE'; $fw = $c['fw'] ?? ''; $offset = 0;
    $at = isset($c['raw'], $c['file']) ? array_search($c['file'], $files, true) : false;
    if ($at !== false && @fileinode($c['file']) === $c['inode'] && @filesize($c['file']) >= $c['offset']) {
        $raw = $c['raw']; $open = $c['open']; $mode = $c['mode']; $offset = $c['offset'];
    } else {
        $at = 0;  // primera vez, o el archivo fue reemplazado o recortado
    }
    $file = '';
    foreach (array_slice($files, $at) as $i => $file) {
        if ($i > 0) $offset = 0;
        $lines = new_lines($file, $offset);
        if ($source === 'mqtt') parse_mqtt($lines, $raw, $open, $mode, $fw); else parse_log($lines, $raw, $open, $mode);
    }
    $drop = max(0, count($raw) - 200);
    if ($drop) {
        $raw = array_slice($raw, $drop);
        foreach ($open as $k => $i) { if ($i < $drop) unset($open[$k]); else $open[$k] = $i - $drop; }
    }
    $list = add_names(nxdn_callsigns($raw));
    write_file($cache, json_encode(['stamp' => $stamp, 'list' => $list, 'mode' => $mode, 'fw' => $fw, 'raw' => $raw, 'open' => $open,
        'file' => $file, 'inode' => @fileinode($file), 'offset' => $offset], JSON_INVALID_UTF8_SUBSTITUTE));
    return [$list, $mode, $fw];
}

function events_stamp(array $files) {
    $s = '';
    foreach (array_merge($files, [index_file('dmr'), index_file('nxdn')]) as $f) {
        $s .= $f . '|' . @fileinode($f) . '|' . @filemtime($f) . '|' . @filesize($f) . ';';
    }
    return md5($s);
}

// El firmware solo se anuncia al arrancar MMDVMHost: se lee solo lo nuevo del log y se guarda en caché
function firmware() {
    $cache = sys_get_temp_dir() . '/mmdvm-firmware.json';
    $c = read_json($cache);
    $value = $c['value'] ?? '';
    $files = array_reverse(log_files());
    if (!$files) return $value;
    $size = (int) @filesize($files[0]);
    $known = isset($c['size']) ? $c['file'] : '';
    if ($known === $files[0] && $c['size'] === $size) return $value;
    foreach ($files as $f) {
        // Retrocede 300 bytes por si la última lectura terminó a mitad de una línea
        $from = $f === $known && $c['size'] <= @filesize($f) ? max(0, $c['size'] - 300) : 0;
        $found = scan_firmware($f, $from);
        if ($found !== null) $value = $found;
        if ($found !== null || $f === $known) break;
    }
    write_file($cache, json_encode(['file' => $files[0], 'size' => $size, 'value' => $value], JSON_INVALID_UTF8_SUBSTITUTE));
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

/* Índice de nombres. Los listados (DMRIds.dat, NXDN.csv) se leen completos una sola vez para crear un índice
   en /tmp; después cada indicativo se busca leyendo unos pocos KB. Formato: md5 de los listados (32 bytes),
   INDEX_SLOTS + 1 posiciones de 4 bytes y los grupos de líneas "clave<TAB>valor".
   Claves: indicativo => nombre y, en NXDN, "#id" => indicativo. */
const INDEX_SLOTS = 1024;  // potencia de 2
const INDEX_HEAD = 32 + 4 * (INDEX_SLOTS + 1);

function index_file($group) { return sys_get_temp_dir() . "/mmdvm-names-$group.idx"; }

// Dónde buscar un listado: la variable, DASH_DATADIR, el File= de MMDVM.ini y la carpeta de MMDVM.ini
function index_sources($group) {
    $nxdn = $group === 'nxdn';
    $names = $nxdn ? ['NXDN.csv'] : ['DMRIds.dat', 'DMRId.dat'];
    $home = dirname(cfg('DASH_INI', '/opt/MMDVMHost/MMDVM.ini'));
    $own = read_ini()[$nxdn ? 'NXDN Id Lookup' : 'DMR Id Lookup']['File'] ?? '';
    $files = [cfg($nxdn ? 'DASH_NXDN_CSV' : 'DASH_DMR_FILE', '')];
    foreach ($names as $n) $files[] = cfg('DASH_DATADIR', '/opt/data-files') . "/$n";
    if ($own !== '') $files[] = $own[0] === '/' ? $own : "$home/$own";
    foreach ($names as $n) $files[] = "$home/$n";
    return array_values(array_filter(array_unique($files), function ($f) { return $f !== '' && is_file($f) && is_readable($f) && filesize($f) > 0; }));
}

// Crea el índice si falta; si existe, lo rehace solo cuando el listado cambió y pasaron DASH_NAMES_HOURS horas
function refresh_indexes($missing_only) {
    foreach (['dmr', 'nxdn'] as $group) {
        $idx = index_file($group);
        $size = (int) @filesize($idx);
        if ($size > INDEX_HEAD) {
            if ($missing_only || time() - filemtime($idx) < 3600 * (float) cfg('DASH_NAMES_HOURS', '24')) continue;
        }
        $files = index_sources($group);
        if (!$files) continue;
        $stamp = ''; $newest = 0;
        foreach ($files as $f) { $stamp .= $f . '|' . filemtime($f) . '|' . filesize($f) . ';'; $newest = max($newest, filemtime($f)); }
        $stamp = md5($stamp);
        if ($size && @file_get_contents($idx, false, null, 0, 32) === $stamp) continue;
        if (abs(time() - $newest) < 10) continue;  // puede estar descargándose todavía
        // Como máximo un intento cada 10 minutos, aunque el índice no se pueda guardar (disco lleno, permisos)
        if (is_file("$idx.lock") && time() - filemtime("$idx.lock") < 600) continue;
        $lock = @fopen("$idx.lock", 'c');
        if ($lock && flock($lock, LOCK_EX | LOCK_NB) && @touch("$idx.lock")) build_index($group, $files, $stamp, $idx, $size);
    }
}

function build_index($group, array $files, $stamp, $idx, $size) {
    foreach ($files as $f) {  // vale el primero que contenga nombres
        $slots = array_fill(0, INDEX_SLOTS, ''); $found = false;
        $h = @fopen($f, 'rb');
        if (!$h) continue;
        $csv = substr($f, -4) === '.csv';
        while (($line = fgets($h, 4096)) !== false) {
            if ($group === 'nxdn' && preg_match('/^(?:\xEF\xBB\xBF)?[\s"]*(\d+)"?[\s,;|]+"?([A-Za-z0-9\/-]{3,10})(?![^\s",;|])/', $line, $m)) {
                $k = '#' . (int) $m[1];
                $slots[crc32($k) & (INDEX_SLOTS - 1)] .= $k . "\t" . strtoupper($m[2]) . "\n";
            }
            // id, indicativo y nombre separados por tabulaciones, espacios, comas, punto y coma o barras
            if (!preg_match('/^(?:\xEF\xBB\xBF)?[\s"]*\d+"?[\s,;|]+"?([A-Za-z0-9]{3,10})"?(?: *[,;|]|\s+)(.*)/', $line, $m)) continue;
            $p = preg_split('/[,;|\t]/', $m[2]);
            $name = trim(str_replace('"', '', $p[0] . ($csv ? ' ' . ($p[1] ?? '') : '')));
            if ($name === '') continue;
            $k = strtoupper($m[1]);
            $slots[crc32($k) & (INDEX_SLOTS - 1)] .= $k . "\t" . $name . "\n";
            $found = true;
        }
        fclose($h);
        if ($found) break;
    }
    if (!isset($slots)) return;
    $pos = INDEX_HEAD; $head = $stamp;
    foreach ($slots as $b) { $head .= pack('V', $pos); $pos += strlen($b); }
    if ($pos === INDEX_HEAD && $size > INDEX_HEAD) { @touch($idx); return; }  // listado dañado: conserva el índice anterior
    write_file($idx, $head . pack('V', $pos) . implode('', $slots));
}

// Busca varias claves en el índice; devuelve solo las encontradas
function index_lookup($group, array $keys) {
    $h = $keys ? @fopen(index_file($group), 'rb') : false;
    if (!$h) return [];
    $out = [];
    $pos = unpack('V*', substr((string) fread($h, INDEX_HEAD), 32));
    foreach (count($pos) === INDEX_SLOTS + 1 ? $keys : [] as $k) {
        $n = (crc32($k) & (INDEX_SLOTS - 1)) + 1;  // unpack numera desde 1
        if ($pos[$n + 1] <= $pos[$n]) continue;
        fseek($h, $pos[$n]);
        $b = "\n" . stream_get_contents($h, $pos[$n + 1] - $pos[$n]);
        $i = strpos($b, "\n$k\t");
        if ($i === false) continue;
        $i += strlen($k) + 2;
        $out[$k] = substr($b, $i, strpos($b, "\n", $i) - $i);
    }
    fclose($h);
    return $out;
}

// NXDN: cambia el ID por el indicativo según NXDN.csv; sin coincidencia deja el ID
function nxdn_callsigns(array $list) {
    $ids = [];
    foreach ($list as $i => $t) {
        if ($t['mode'] === 'NXDN' && preg_match('/^[0-9]+$/', (string) $t['from'])) $ids[$i] = '#' . (int) $t['from'];
    }
    $calls = index_lookup('nxdn', array_unique($ids));
    foreach ($ids as $i => $k) if (isset($calls[$k])) $list[$i]['from'] = $calls[$k];
    return $list;
}

function add_names(array $list) {
    $base = [];
    foreach ($list as $i => $t) {
        $b = strtoupper((string) (preg_split('/[\s\/-]/', trim($t['from']))[0] ?? ''));
        if (preg_match('/^[A-Z0-9]{1,3}[0-9][A-Z]{1,4}$/', $b)) $base[$i] = $b;
    }
    $calls = array_unique($base);
    $dmr = index_lookup('dmr', $calls);
    $nxdn = index_lookup('nxdn', $calls);
    foreach ($base as $i => $b) {
        $name = $list[$i]['mode'] === 'NXDN' ? ($nxdn[$b] ?? $dmr[$b] ?? '') : ($dmr[$b] ?? '');
        if ($name !== '') $list[$i]['name'] = $name;
    }
    return $list;
}