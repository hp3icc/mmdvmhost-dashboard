#!/usr/bin/env python3
"""Lee el log de MMDVMHost (o el archivo MQTT) y envía el estado completo al navegador mediante SSE.
Es un proceso permanente: guarda todo en memoria y procesa solo las líneas nuevas, sin usar PHP.
Solo escucha en 127.0.0.1; lighttpd lo publica en /live/. Sin dependencias externas."""
import calendar
import glob
import hmac
import json
import os
import re
import shutil
import subprocess
import threading
import time
import zlib
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer


def cfg(key, default):
    return os.environ.get(key) or default


PORT = int(cfg('DASH_LIVE_PORT', '8765'))
SOURCE = cfg('DASH_SOURCE', 'log').lower()
LOGDIR = cfg('DASH_LOGDIR', '/var/log/mmdvmh')
PREFIX = cfg('DASH_LOGPREFIX', 'MMDVMH')
MQTT_FILE = cfg('DASH_MQTT_FILE', '/tmp/mmdvm-mqtt.jsonl')
INI = cfg('DASH_INI', '/opt/MMDVMHost/MMDVM.ini')
DATADIR = cfg('DASH_DATADIR', '/opt/data-files')
NAMES_HOURS = float(cfg('DASH_NAMES_HOURS', '24'))
MAX_TAIL = 524288
KEEP = 200
# Interruptor del SFR: sin contraseña la página solo muestra el estado
CONTROL_PASS = cfg('DASH_CONTROL_PASS', '')
RESTART = cfg('DASH_RESTART_CMD', 'pkill -x MMDVMHost')

cond = threading.Condition()
version = 0
payload = b''
sfr_log = []  # lo que MMDVMHost va diciendo del SFR: confirma que el módem aceptó el cambio


def stat_key(path):
    try:
        st = os.stat(path)
        return (path, st.st_ino, st.st_mtime_ns, st.st_size)
    except OSError:
        return (path, 0, 0, 0)


def read_ini():
    ini, sec = {}, ''
    try:
        with open(INI, encoding='utf-8', errors='replace') as h:
            for line in h:
                line = line.strip()
                if line.startswith('[') and line.endswith(']'):
                    sec = line[1:-1]
                elif line and line[0] != '#' and '=' in line:
                    k, v = line.split('=', 1)
                    ini.setdefault(sec, {})[k.strip()] = v.strip(' \t"')
    except OSError:
        pass
    return ini


def list_files(var, names, section):
    """Dónde buscar un listado: la variable, DASH_DATADIR, el File= de MMDVM.ini y la carpeta de MMDVM.ini."""
    home = os.path.dirname(INI)
    own = read_ini().get(section, {}).get('File', '')
    files = [cfg(var, '')] + [os.path.join(DATADIR, n) for n in names]
    files += [os.path.join(home, own) if own else ''] + [os.path.join(home, n) for n in names]
    return [f for i, f in enumerate(files) if f and f not in files[:i]]


# ---------- Nombres: los listados se leen una vez y quedan compactos en memoria (unos pocos MB) ----------
class Names:
    SLOTS = 1024
    # id, indicativo y nombre separados por tabulaciones, espacios, comas, punto y coma o barras
    LINE = re.compile(rb'^(?:\xEF\xBB\xBF)?[\s"]*\d+"?[\s,;|]+"?([A-Za-z0-9]{3,10})"?(?: *[,;|]|\s+)(.*)')
    NXDN = re.compile(rb'^(?:\xEF\xBB\xBF)?[\s"]*(\d+)"?[\s,;|]+"?([A-Za-z0-9/-]{3,10})(?![^\s",;|])')
    SEP = re.compile(rb'[,;|\t]')

    def __init__(self, label, files, nxdn):
        self.label, self.files, self.nxdn = label, files, nxdn
        self.slots, self.stamp, self.built = None, None, 0
        self.file, self.count, self.said = '', 0, None

    def say(self, text):
        if text != self.said:
            self.said = text
            print('Listado %s: %s' % (self.label, text), flush=True)

    def refresh(self):
        """Relee los listados solo si cambiaron y pasaron NAMES_HOURS horas. Devuelve True si hubo cambios."""
        if self.slots and time.monotonic() - self.built < NAMES_HOURS * 3600:
            return False
        tried = self.files()
        files = [f for f in tried if os.path.isfile(f) and os.access(f, os.R_OK) and os.path.getsize(f) > 0]
        if not files:
            self.say('no se encuentra o no se puede leer. Se buscó en ' + ', '.join(tried))
        stamp = [stat_key(f) for f in files]
        if not files or stamp == self.stamp:
            return False
        if abs(time.time() - max(s[2] for s in stamp) / 1e9) < 10:  # puede estar descargándose todavía
            return False
        self.stamp, self.built = stamp, time.monotonic()
        for f in files:  # vale el primero que contenga nombres
            slots = [bytearray() for _ in range(self.SLOTS)]
            count = self.load(f, slots)
            if count:
                self.slots, self.file, self.count = [bytes(b) for b in slots], f, count
                self.say('%d nombres de %s' % (count, f))
                return True
        self.say('sin nombres reconocibles en ' + ', '.join(files))  # conserva los anteriores, si había
        return False

    def load(self, path, slots):
        csv, count = path.endswith('.csv'), 0
        with open(path, 'rb') as h:
            for n, line in enumerate(h):
                if n % 1000 == 999:
                    time.sleep(0.01)  # reparte el trabajo para no crear un pico de CPU
                if self.nxdn:
                    m = self.NXDN.match(line)
                    if m:
                        self.add(slots, b'#%d' % int(m.group(1)), m.group(2).upper())
                m = self.LINE.match(line)
                if not m:
                    continue
                p = self.SEP.split(m.group(2))
                name = b' '.join(p[:2] if csv else p[:1]).replace(b'"', b'').strip()
                if name:
                    self.add(slots, m.group(1).upper(), name)
                    count += 1
        return count

    def add(self, slots, key, value):
        slots[zlib.crc32(key) % self.SLOTS] += b'\n' + key + b'\t' + value + b'\n'

    def get(self, key):
        if not self.slots:
            return ''
        key = key.encode()
        b = self.slots[zlib.crc32(key) % self.SLOTS]
        i = b.find(b'\n' + key + b'\t')
        if i < 0:
            return ''
        i += len(key) + 2
        return b[i:b.index(b'\n', i)].decode('utf-8', 'replace')


# NXDN tiene su propio listado; todos los demás modos usan el de DMR ID
DMR = Names('DMR', lambda: list_files('DASH_DMR_FILE', ['DMRIds.dat', 'DMRId.dat'], 'DMR Id Lookup'), False)
NXDN = Names('NXDN', lambda: list_files('DASH_NXDN_CSV', ['NXDN.csv'], 'NXDN Id Lookup'), True)
names_changed = threading.Event()


def names_loop():
    while True:
        for n in (DMR, NXDN):
            try:
                if n.refresh():
                    names_changed.set()
            except (OSError, ValueError):
                pass
        time.sleep(30)


CALL = re.compile(r'^[A-Z0-9]{1,3}[0-9][A-Z]{1,4}$')


def resolve(r):
    """Copia de la transmisión con el indicativo NXDN y el nombre ya buscados."""
    r = dict(r)
    nx = r['mode'] == 'NXDN'
    if nx and re.fullmatch('[0-9]+', r['from']):
        r['from'] = NXDN.get('#%d' % int(r['from'])) or r['from']
    base = re.split(r'[\s/-]', r['from'].strip())[0].upper()
    if CALL.match(base):
        name = (nx and NXDN.get(base)) or DMR.get(base)
        if name:
            r['name'] = name
    return r


# ---------- Transmisiones ----------
def expired(r, now):
    """Sin mensaje de cierre: los datos (GPS, SMS) caducan a los 15 s del último aviso; la voz, a los 200 s."""
    return now - r['last'] > 15 if r.get('data') else now - r['time'] > 200


class State:
    def __init__(self):
        self.list, self.open, self.mode, self.fw = [], {}, 'IDLE', ''
        self.file, self.inode, self.offset = '', 0, 0

    def close(self, key):
        self.open.pop(key)['active'] = False

    def push(self, key, end, d):
        """Un "start" abre una transmisión; un "end" cierra la del mismo modo y slot."""
        d = {k: v for k, v in d.items() if v is not None and v != ''}
        r = self.open.get(key)
        # Un inicio de otra estación, o muy posterior, indica que la anterior quedó sin cierre (p. ej. un reinicio)
        if r is not None and not end and 'from' in d and (d['from'] != r['from'] or d.get('data') != r.get('data') or expired(r, d['time'])):
            self.close(key)
            r = None
        d['last'] = d['time']
        if r is not None:
            del d['time']
            r.update(d)
            if end:
                self.close(key)
        elif not end and 'from' in d:
            d['active'] = True
            self.list.append(d)
            self.open[key] = d
            if len(self.list) > KEEP:
                old = self.list.pop(0)
                for k in [k for k, v in self.open.items() if v is old]:
                    del self.open[k]


LINE = re.compile(r'^\w: (\d{4})-(\d\d)-(\d\d) (\d\d):(\d\d):(\d\d)\.\d+ (.*)$')
MODE = re.compile(r'^(DMR Slot (\d)|D-Star|YSF|P25|NXDN|M17), (.*)$')
END = re.compile(r'end of|ended (?:RF|network) |transmission lost|watchdog has expired')
DATA = re.compile(r'data header|ended (?:RF|network) data|data transmission lost|CSBK')
ROUTE = re.compile(r'(RF|network) .*?from (.+?) to (.+?)(?:,| via |$)')
FW = re.compile(r'MMDVM protocol version: \d+, description: (.+)')
SFR = re.compile(r'^DMR SFR: (on|off)$')
# RSSI viene como mínimo/máximo/promedio: se usa el promedio
VALUES = (('secs', re.compile(r'([\d.]+) seconds'), float), ('ber', re.compile(r'BER: ([\d.]+)%'), float),
          ('loss', re.compile(r'([\d.]+)% packet loss'), float), ('rssi', re.compile(r'RSSI: -?\d+/-?\d+/(-\d+)'), int))


def parse_log(st, line):
    if line.startswith('D:'):  # depuración (una por trama de audio): no aporta nada a la página
        return
    m = LINE.match(line)
    if not m:
        return
    msg = m.group(7)
    if msg.startswith('Mode set to '):
        st.mode = msg[12:].strip()
        if st.mode.lower() == 'idle':  # en reposo no hay nada en el aire: cierra lo que quedó abierto
            for key in list(st.open):
                st.close(key)
        return
    x = MODE.match(msg)
    if not x:
        f = FW.search(msg)
        if f:
            st.fw = f.group(1).strip()
        f = SFR.match(msg)
        if f:
            sfr_log.append(f.group(1) == 'on')
        return
    slot, text = x.group(2) or '', x.group(3)
    name = 'DMR' if slot else x.group(1)
    d = {'time': calendar.timegm(tuple(int(m.group(i)) for i in range(1, 7))), 'mode': name, 'slot': slot}
    y = ROUTE.search(text)
    if y:
        d.update(src='RF' if y.group(1) == 'RF' else 'RED', to=y.group(3).strip())
        d['from'] = y.group(2).strip()
    for k, rx, conv in VALUES:
        y = rx.search(text)
        if y:
            d[k] = conv(y.group(1))
    key = name + slot
    if DATA.search(text):
        d['data'] = True
    if 'CSBK' in text and 'Preamble' not in text:  # señal suelta (alerta, radio check): no tiene mensaje de cierre
        if key not in st.open:
            st.push(key, False, d)
            if key in st.open:
                st.close(key)
        return
    st.push(key, bool(END.search(text)), d)


def pick(a, *keys):
    for k in keys:
        v = a.get(k)
        if isinstance(v, (str, int, float)) and v != '':
            return str(int(v) if isinstance(v, float) and v.is_integer() else v).strip()
    return None


MQTT_MODES = (('DMR', 'DMR'), ('D-Star', 'D-Star'), ('DStar', 'D-Star'), ('YSF', 'YSF'), ('P25', 'P25'), ('NXDN', 'NXDN'), ('M17', 'M17'))


def parse_mqtt(st, line):
    """Líneas "epoch<TAB>json" guardadas por mqtt-collector.sh"""
    ts, _, data = line.partition('\t')
    j = json.loads(data)
    if not isinstance(j, dict):
        return
    if isinstance(j.get('Modem'), dict) and j['Modem'].get('description'):
        st.fw = str(j['Modem']['description'])
    if isinstance(j.get('MMDVM'), dict) and j['MMDVM'].get('mode'):
        st.mode = str(j['MMDVM']['mode'])
    for key, name in MQTT_MODES:
        e = j.get(key)
        action = e.get('action') if isinstance(e, dict) else None
        if action not in ('start', 'late_entry', 'end', 'lost'):
            continue
        slot = pick(e, 'slot')
        to = pick(e, 'destination_cs', 'destination_callsign', 'destination_info', 'dst_info', 'reflector')
        if to is None:
            to = pick(e, 'destination_id', 'dst_id', 'dg_id')
            if to is not None and pick(e, 'destination_type') != 'individual':
                to = ('DG-ID ' if name == 'YSF' else 'TG ') + to
        src = pick(e, 'source')
        rssi = e.get('rssi')
        st.push(name + (slot or ''), action in ('end', 'lost'), {
            'time': int(ts), 'mode': name, 'slot': slot,
            'src': None if src is None else 'RF' if src.lower() == 'rf' else 'RED',
            'from': pick(e, 'source_cs', 'source_callsign', 'source_info', 'src_info', 'source_id', 'src_id'),
            'to': to, 'secs': pick(e, 'duration'), 'ber': pick(e, 'ber'), 'loss': pick(e, 'loss', 'packet_loss'),
            'rssi': pick(rssi, 'ave') if isinstance(rssi, dict) else None})


# ---------- Lectura incremental ----------
def log_files():
    return sorted(glob.glob(os.path.join(glob.escape(LOGDIR), glob.escape(PREFIX) + '*.log')))


def read_new(st, path):
    try:
        with open(path, 'rb') as h:
            size = os.fstat(h.fileno()).st_size
            if size - st.offset > MAX_TAIL:
                h.seek(size - MAX_TAIL)
                h.readline()
                st.offset = h.tell()
            h.seek(st.offset)
            data = h.read()
    except OSError:
        return
    end = data.rfind(b'\n') + 1  # una línea a medias espera a la siguiente lectura
    st.offset += end
    parse = parse_mqtt if SOURCE == 'mqtt' else parse_log
    for line in data[:end].splitlines():
        try:
            parse(st, line.decode('utf-8', 'replace'))
        except (ValueError, TypeError):
            pass


def update(st, files):
    """Procesa lo nuevo. Si el archivo fue reemplazado o recortado, empieza de cero."""
    key = stat_key(st.file) if st.file else None
    if st.file in files and key[1] == st.inode and key[3] >= st.offset:
        todo = files[files.index(st.file):]
    else:
        fw = st.fw
        st.__init__()
        st.fw, todo = fw, files
    for f in todo:
        if f != st.file:
            st.file, st.inode, st.offset = f, stat_key(f)[1], 0
        read_new(st, f)


def find_firmware():
    """MMDVMHost solo lo anuncia al arrancar: se busca una vez, del log más nuevo al más antiguo."""
    for f in reversed(log_files()):
        found = ''
        try:
            with open(f, 'rb') as h:
                for line in h:
                    if b'MMDVM protocol version' in line:
                        m = FW.search(line.decode('utf-8', 'replace'))
                        found = m.group(1).strip() if m else found
        except OSError:
            continue
        if found:
            return found
    return ''


# ---------- Datos de la estación: solo claves concretas, el .ini puede contener contraseñas ----------
def station():
    ini = read_ini()
    gen, info = ini.get('General', {}), ini.get('Info', {})

    def number(v):
        m = re.match(r'\d+', v)
        return int(m.group()) if m else 0
    ident, dev = ini.get('DMR', {}).get('Id', gen.get('Id', '')), cfg('DEVICEID', '')
    if len(ident) == 7 and re.fullmatch('[0-9]{2}', dev):
        ident += dev
    return {'call': gen.get('Callsign', cfg('CALLSIGN', 'NOCALL')), 'id': ident, 'location': info.get('Location', ''),
            'rx': number(info.get('RXFrequency', '')), 'tx': number(info.get('TXFrequency', '')),
            'modes': {n: ini.get(s, {}).get('Enable', '') not in ('', '0') for s, n in (
                ('D-Star', 'D-Star'), ('DMR', 'DMR'), ('System Fusion', 'YSF'), ('P25', 'P25'), ('NXDN', 'NXDN'), ('M17', 'M17'))},
            'duplex': gen.get('Duplex', '0').lower() in ('1', 'true'),
            'sfr': ini.get('DMR', {}).get('SFR', '') == '1', 'control': bool(CONTROL_PASS)}


def temperature():
    try:
        with open('/sys/class/thermal/thermal_zone0/temp') as h:
            return round(int(h.read()) / 1000, 1) or None
    except (OSError, ValueError):
        return None


def snapshot(st, info):
    """Solo las filas que la página muestra: activas, 10 de RF y 30 estaciones distintas."""
    now, rows, rf, seen = time.time(), [], 0, set()
    for r in reversed(st.list):
        r = resolve(r)
        r['active'] = r['active'] and not expired(r, now)
        del r['last']
        show = r['active']
        if r.get('src') == 'RF' and rf < 10:
            rf, show = rf + 1, True
        if r['from'] not in seen and len(seen) < 30:
            seen.add(r['from'])
            show = True
        if show:
            rows.append(r)
    return json.dumps({'firmware': st.fw, 'station': info, 'mode': st.mode, 'source': SOURCE, 'names': {'dmr': DMR.count, 'nxdn': NXDN.count},
                       'heard': rows},
                      ensure_ascii=False, separators=(',', ':')).encode('utf-8', 'replace')


def watch():
    global version, payload
    st, files, sigs, ini_sig, info = State(), [], None, None, {}
    if SOURCE != 'mqtt':
        st.fw = find_firmware()
    slow = temp_at = -1e9
    while True:
        now, dirty = time.monotonic(), False
        if now - slow >= 1:  # log del día siguiente, MMDVM.ini, nombres y transmisiones sin cierre
            slow = now
            files = [MQTT_FILE] if SOURCE == 'mqtt' else log_files()[-2:]
            sig = stat_key(INI)
            if sig != ini_sig:
                ini_sig, info, temp_at = sig, station(), -1e9
            if now - temp_at >= 10:
                temp_at, info['temp'], dirty = now, temperature(), True
            if names_changed.is_set():
                names_changed.clear()
                dirty = True
            dirty = dirty or bool(st.open)
        sig = [stat_key(f) for f in files[-1:]] + files
        if sig != sigs:
            sigs, dirty = sig, True
            update(st, files)
        if dirty:
            data = snapshot(st, info)
            if data != payload:  # las líneas que no cambian nada en pantalla no se envían
                with cond:
                    payload = data
                    version += 1
                    cond.notify_all()
        time.sleep(0.05)


# ---------- Interruptor del SFR ----------
sfr_lock = threading.Lock()


def write_sfr(on):
    """SFR= en [DMR] de MMDVM.ini: cambia la línea o la añade al principio de la sección."""
    with open(INI, encoding='utf-8', errors='surrogateescape', newline='') as h:
        lines = h.read().splitlines(True)
    new, sec, at = 'SFR=%d\n' % on, '', None
    for i, line in enumerate(lines):
        s = line.strip()
        if s.startswith('[') and s.endswith(']'):
            sec = s[1:-1]
            if sec == 'DMR':
                at = i + 1
        elif sec == 'DMR' and re.match(r'SFR\s*=', s):
            lines[i], at = new, None
            break
    else:
        if at is None:
            raise ValueError('MMDVM.ini sin [DMR]')
        lines.insert(at, new)
    tmp = INI + '.tmp'
    with open(tmp, 'w', encoding='utf-8', errors='surrogateescape', newline='') as h:
        h.writelines(lines)
    shutil.copymode(INI, tmp)
    os.replace(tmp, INI)


def set_sfr(on):
    """Devuelve el código HTTP. MMDVMHost solo lee el .ini al arrancar: hay que reiniciarlo."""
    info = json.loads(payload or b'{}')
    if any(r['active'] for r in info.get('heard', [])):
        return 409
    write_sfr(on)
    try:  # hay instalaciones que rehacen el .ini en cada arranque: aquí queda la elección, junto al valor inicial
        with open(os.path.join(DATADIR, 'sfr.conf'), 'w') as h:
            h.write('%s %d\n' % (cfg('SFR_DMR', '0'), on))
    except OSError:
        pass
    seen = len(sfr_log)
    subprocess.call(RESTART, shell=True)
    if SOURCE == 'mqtt':
        return 200
    for _ in range(100):
        time.sleep(0.2)
        if len(sfr_log) > seen:
            return 200 if sfr_log[-1] == on else 502
    return 504


# ---------- Servidor ----------
class Handler(BaseHTTPRequestHandler):
    protocol_version = 'HTTP/1.0'

    def log_message(self, *args):
        pass

    def reply(self, ctype, body=b''):
        self.send_response(200)
        self.send_header('Content-Type', ctype)
        self.send_header('Cache-Control', 'no-cache')
        self.send_header('X-Accel-Buffering', 'no')
        self.end_headers()
        self.wfile.write(body)

    def do_POST(self):
        # Con application/json otra web no puede enviar la orden desde el navegador del usuario
        if self.path.split('?')[0] != '/live/sfr' or not CONTROL_PASS:
            return self.send_error(404)
        if not self.headers.get('Content-Type', '').startswith('application/json'):
            return self.send_error(415)
        try:
            size = int(self.headers.get('Content-Length', ''))
            if not 0 < size <= 1024:
                raise ValueError
            data = json.loads(self.rfile.read(size))
            on, word = data['on'], str(data['pass'])
            if not isinstance(on, bool):
                raise ValueError
        except (ValueError, TypeError, KeyError):
            return self.send_error(400)
        if not sfr_lock.acquire(blocking=False):
            return self.send_error(429)
        try:
            if not hmac.compare_digest(word.encode('utf-8', 'replace'), CONTROL_PASS.encode('utf-8', 'replace')):
                time.sleep(2)  # frena los intentos
                return self.send_error(403)
            code = set_sfr(on)
        except (OSError, ValueError) as e:
            print('SFR:', repr(e), flush=True)
            code = 500
        finally:
            sfr_lock.release()
        if code != 200:
            return self.send_error(code)
        self.reply('application/json', b'{"ok":true}')

    def do_GET(self):
        path = self.path.split('?')[0]
        if path == '/live/health':
            return self.reply('text/plain', b'ok')
        if path == '/live/state':
            return self.reply('application/json', payload or b'{}')
        if path != '/live/stream':
            return self.send_error(404)
        seen = 0
        try:
            self.reply('text/event-stream')
            while True:
                with cond:
                    if version == seen:
                        cond.wait(15)
                    changed, seen, data = version != seen, version, payload
                self.wfile.write(b'event: state\ndata: ' + data + b'\n\n' if changed else b'event: ka\ndata: 1\n\n')
                self.wfile.flush()
        except OSError:
            pass


def watch_forever():
    while True:
        try:
            watch()
        except Exception as e:  # un error inesperado no debe dejar la página congelada
            print('watch:', repr(e), flush=True)
            time.sleep(2)


if __name__ == '__main__':
    threading.Thread(target=names_loop, daemon=True).start()
    threading.Thread(target=watch_forever, daemon=True).start()
    server = ThreadingHTTPServer(('127.0.0.1', PORT), Handler)
    server.daemon_threads = True
    server.serve_forever()