#!/usr/bin/env python3
"""Avisa al dashboard, mediante SSE, en cuanto MMDVMHost escribe en su log (o en el archivo MQTT).
Solo escucha en 127.0.0.1; lighttpd lo publica en /live/stream. Sin dependencias externas."""
import glob
import os
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

PORT = int(os.environ.get('DASH_LIVE_PORT', '8765'))
SOURCE = os.environ.get('DASH_SOURCE', 'log').lower()
LOGDIR = os.environ.get('DASH_LOGDIR', '/var/log/mmdvmh')
PREFIX = os.environ.get('DASH_LOGPREFIX', 'MMDVMH')
MQTT_FILE = os.environ.get('DASH_MQTT_FILE', '/tmp/mmdvm-mqtt.jsonl')

cond = threading.Condition()
version = 0


def watched():
    if SOURCE == 'mqtt':
        return [MQTT_FILE]
    return sorted(glob.glob(os.path.join(LOGDIR, PREFIX + '*.log')))[-1:]


def signature(files):
    sig = []
    for f in files:
        try:
            st = os.stat(f)
            sig.append((f, st.st_mtime_ns, st.st_size))
        except OSError:
            sig.append((f, 0, 0))
    return tuple(sig)


def watch():
    global version
    files = watched()
    last = signature(files)
    scanned = time.monotonic()
    while True:
        time.sleep(0.05)
        if time.monotonic() - scanned >= 1:  # detecta el log nuevo del día siguiente
            files, scanned = watched(), time.monotonic()
        sig = signature(files)
        if sig != last:
            last = sig
            with cond:
                version += 1
                cond.notify_all()


class Handler(BaseHTTPRequestHandler):
    protocol_version = 'HTTP/1.0'

    def log_message(self, *args):
        pass

    def do_GET(self):
        path = self.path.split('?')[0]
        if path == '/live/health':
            self.send_response(200)
            self.end_headers()
            self.wfile.write(b'ok')
            return
        if path != '/live/stream':
            self.send_error(404)
            return
        self.send_response(200)
        self.send_header('Content-Type', 'text/event-stream')
        self.send_header('Cache-Control', 'no-cache')
        self.send_header('X-Accel-Buffering', 'no')
        self.end_headers()
        seen = -1
        try:
            while True:
                with cond:
                    if version == seen:
                        cond.wait(15)
                    current = version
                if current != seen:
                    msg = 'event: change\ndata: %d\n\n' % current
                else:
                    msg = ': ka\n\n'  # mantiene viva la conexión
                seen = current
                self.wfile.write(msg.encode())
                self.wfile.flush()
        except OSError:
            pass


if __name__ == '__main__':
    threading.Thread(target=watch, daemon=True).start()
    server = ThreadingHTTPServer(('127.0.0.1', PORT), Handler)
    server.daemon_threads = True
    server.serve_forever()
