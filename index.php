<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>MMDVMHost Dashboard</title>
<style>
:root{color-scheme:light;--bg:#e9eef2;--card:#fff;--ink:#17252f;--mute:#5d707d;--line:#d3dde4;--bar:#12466b;--ok:#1d7a4c;--air:#b3261e}
@media(prefers-color-scheme:dark){:root{color-scheme:dark;--bg:#101920;--card:#18242d;--ink:#e3ebf0;--mute:#93a7b4;--line:#2b3b47;--bar:#0d3552;--ok:#2e9c66;--air:#d0433a}}
body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 system-ui,sans-serif}
header{background:var(--bar);color:#fff;padding:16px}
.wrap{max-width:1100px;margin:auto}
h1{margin:0;font-size:1.7rem}h2{font-size:1.05rem;margin:0 0 8px}
main{padding:12px}
section{background:var(--card);border:1px solid var(--line);border-radius:6px;padding:12px;margin-bottom:12px}
#air{font-size:1.3rem;font-weight:600}#air.on{background:var(--air);border-color:var(--air);color:#fff}
.chips span{display:inline-block;border:1px solid var(--line);border-radius:4px;padding:2px 10px;margin:0 6px 6px 0;color:var(--mute)}
.chips .on{background:var(--ok);border-color:var(--ok);color:#fff}
.scroll{overflow-x:auto}
table{border-collapse:collapse;width:100%;white-space:nowrap}
th,td{text-align:left;padding:5px 8px;border-bottom:1px solid var(--line)}
th{color:var(--mute);font-weight:600}
a{color:inherit}
</style>
</head>
<body>
<header><div class="wrap"><h1 id="call">MMDVMHost</h1><div id="info">Cargando…</div></div></header>
<main class="wrap">
<section id="air" aria-live="polite">En espera</section>
<section><h2>Modos</h2><div class="chips" id="modes"></div></section>
<section><h2>Actividad por RF (local)</h2><div class="scroll"><table id="rf"></table></div></section>
<section><h2>Últimas estaciones escuchadas</h2><div class="scroll"><table id="heard"></table></div></section>
</main>
<script>
const $ = id => document.getElementById(id);
function el(tag, text, cls) {
  const e = document.createElement(tag);
  if (text !== undefined) e.textContent = text;
  if (cls) e.className = cls;
  return e;
}
function station(cs) {
  const base = cs.split(/[\s\/-]/)[0];
  if (!/^[A-Z0-9]{1,3}\d[A-Z]{1,4}$/i.test(base)) return el('td', cs);
  const td = el('td'), a = el('a', cs);
  a.href = 'https://www.qrz.com/db/' + base; a.target = '_blank'; a.rel = 'noopener';
  td.append(a); return td;
}
const val = (v, unit = '') => v === undefined ? '' : v + unit;
function table(id, rows) {
  const head = el('tr');
  ['Hora','Modo','Indicativo','Destino','Origen','Duración','Pérdida','BER','RSSI'].forEach(h => head.append(el('th', h)));
  $(id).replaceChildren(head, ...rows.map(r => {
    const tr = el('tr');
    tr.append(el('td', new Date(r.time * 1000).toLocaleTimeString()),
      el('td', r.mode + (r.slot ? ' TS' + r.slot : '')), station(r.from),
      el('td', val(r.to)), el('td', val(r.src)),
      el('td', r.active ? 'en el aire' : val(r.secs, ' s')),
      el('td', val(r.loss, '%')), el('td', val(r.ber, '%')), el('td', val(r.rssi, ' dBm')));
    return tr;
  }));
  if (!rows.length) { const td = el('td', 'Aún no hay actividad registrada.'); td.colSpan = 9; const tr = el('tr'); tr.append(td); $(id).append(tr); }
}
async function refresh() {
  try {
    const d = await (await fetch('api.php', {cache: 'no-store'})).json(), s = d.station;
    const mhz = f => (f / 1e6).toFixed(4) + ' MHz';
    $('call').textContent = s.call;
    $('info').textContent = [s.location, 'ID ' + s.id, 'RX ' + mhz(s.rx), 'TX ' + mhz(s.tx),
      s.temp === null ? '' : 'CPU ' + s.temp + ' °C', 'Fuente: ' + d.source].filter(Boolean).join(' | ');
    $('modes').replaceChildren(...Object.entries(s.modes).map(([n, on]) =>
      el('span', n + (on ? '' : ' (apagado)'), on ? 'on' : '')));
    const live = d.heard.filter(r => r.active);
    $('air').className = live.length ? 'on' : '';
    $('air').textContent = live.length
      ? live.map(r => `${r.from} → ${r.to || ''} (${r.mode}${r.slot ? ' TS' + r.slot : ''}, ${r.src || ''})`).join(' | ')
      : 'En espera. Modo actual: ' + d.mode;
    table('rf', d.heard.filter(r => r.src === 'RF').slice(0, 10));
    const seen = new Set();
    table('heard', d.heard.filter(r => !seen.has(r.from) && seen.add(r.from)).slice(0, 30));
  } catch (e) {
    $('info').textContent = 'No se pudo leer api.php. Se reintentará.';
  }
  setTimeout(refresh, 2000);
}
refresh();
</script>
</body>
</html>
