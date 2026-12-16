<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>MMDVMHost Dashboard</title>
<style>
:root{color-scheme:dark;--ink:#eef2ff;--mute:#a9b4e0;--lcd:#a3b18f;--lcdink:#1d2616;--air:#e5342b}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;color:var(--ink);font:15px/1.5 "Barlow","Segoe UI",system-ui,sans-serif;background:radial-gradient(900px 500px at 10% 0,#3b2a8c,transparent),radial-gradient(900px 600px at 100% 20%,#0b6e86,transparent),#111635;background-attachment:fixed}
main{max-width:1150px;margin:auto;padding:18px 12px}
.bezel{background:#34363a;border:1px solid #55585e;border-radius:14px;padding:10px;box-shadow:0 18px 50px #0009}
.lcd{background:linear-gradient(#aebc9a,var(--lcd));color:var(--lcdink);border-radius:6px;padding:10px 18px;box-shadow:inset 0 2px 10px #0006}
.row{display:flex;flex-wrap:wrap;gap:8px 28px;align-items:center;padding:8px 0;border-top:1px solid #1d261630}
.row:first-child{border:0;justify-content:space-between}
.row small{text-transform:uppercase;margin-right:8px}.row b{font-size:1.15rem}
#call{height:clamp(34px,8vw,58px);max-width:65%;fill:currentColor}
.led{display:inline-block;border:1px solid #1d261655;border-radius:4px;padding:2px 12px;margin-left:6px;font-weight:700;opacity:.3}
.led.on{opacity:1;background:var(--lcdink);color:var(--lcd)}
#air{margin:14px 0;padding:14px 20px;border-radius:10px;font-size:1.35rem;font-weight:700;background:linear-gradient(90deg,#14805e,#0e7490)}
#air.on{background:var(--air);animation:glow 1.2s ease-in-out infinite alternate}
@keyframes glow{to{box-shadow:0 0 30px var(--air)}}
@media(prefers-reduced-motion:reduce){#air.on{animation:none}}
section{border-radius:12px;overflow:hidden;margin-bottom:14px;background:#1b2250e6;border:1px solid #ffffff1f}
h2{margin:0;padding:9px 16px;font-size:1.05rem;background:linear-gradient(90deg,var(--c),transparent)}
.pad{padding:12px 16px}
.chip{display:inline-block;border-radius:6px;padding:4px 14px;margin:0 8px 6px 0;font-weight:700;background:var(--c);color:#10142e}
.chip.off{background:#ffffff14;color:var(--mute);font-weight:400}
.scroll{overflow-x:auto}
table{width:100%;border-collapse:collapse;white-space:nowrap}
th,td{text-align:left;padding:7px 12px}th{color:var(--mute);font-weight:600}
tr:nth-child(even){background:#ffffff0d}
a{color:#7dd3fc;font-weight:700}
</style>
</head>
<body>
<main>
<div class="bezel"><div class="lcd">
<div class="row"><svg id="call" role="img"></svg><div><span class="led" id="tx">TX</span><span class="led" id="rx">RX</span></div></div>
<div class="row"><div><small>Estado</small><b id="status">Cargando…</b></div><div id="info"></div></div>
<div class="row"><div><small>TX</small><b id="ftx"></b></div><div><small>RX</small><b id="frx"></b></div></div>
<div class="row"><div><small>Firmware MMDVM</small><b id="fw"></b></div></div>
</div></div>
<div id="air" aria-live="polite">En espera</div>
<section style="--c:#6d4fe0"><h2>Modos</h2><div class="pad" id="modes"></div></section>
<section style="--c:#c2571a"><h2>Actividad por RF (local)</h2><div class="scroll"><table id="rf"></table></div></section>
<section style="--c:#0e8a9c"><h2>Últimas estaciones escuchadas</h2><div class="scroll"><table id="heard"></table></div></section>
</main>
<script>
const $ = id => document.getElementById(id);
function el(tag, text, cls) {
  const e = document.createElement(tag);
  if (text !== undefined) e.textContent = text;
  if (cls) e.className = cls;
  return e;
}
// Letras de matriz de puntos 5x7 (una columna por byte), sin fuentes externas
const F = {}, G = '3E5149453E 00427F4000 4261514946 2141454B31 1814127F10 2745454539 3C4A494930 0171090503 3649494936 064949291E 7E1111117E 7F49494936 3E41414122 7F4141221C 7F49494941 7F09090901 3E4149497A 7F0808087F 00417F4100 2040413F01 7F08142241 7F40404040 7F020C027F 7F0408107F 3E4141413E 7F09090906 3E4151215E 7F09192946 4649494931 01017F0101 3F4040403F 1F2040201F 3F4038403F 6314081463 0708700807 6151494543 0808080808 2010080402'.split(' ');
[...'0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ-/'].forEach((c, i) => F[c] = G[i]);
function dots(text) {
  let out = '';
  [...text.toUpperCase()].forEach((c, n) => {
    for (let x = 0; x < 5; x++) {
      const bits = parseInt((F[c] || '0000000000').substr(x * 2, 2), 16);
      for (let y = 0; y < 7; y++) out += `<circle cx="${n * 6 + x + .5}" cy="${y + .5}" r=".46" opacity="${bits >> y & 1 ? 1 : .08}"/>`;
    }
  });
  $('call').setAttribute('viewBox', `0 0 ${text.length * 6 - 1} 7`);
  $('call').setAttribute('aria-label', text);
  $('call').innerHTML = out;
}
const COLORS = {'D-Star':'#60a5fa', DMR:'#f472b6', YSF:'#fbbf24', P25:'#34d399', NXDN:'#c4b5fd', M17:'#fb923c'};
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
    dots(s.call);
    $('info').textContent = [s.location, s.id && 'ID ' + s.id, s.temp !== null && 'CPU ' + s.temp + ' °C'].filter(Boolean).join(' | ');
    $('ftx').textContent = mhz(s.tx);
    $('frx').textContent = mhz(s.rx);
    $('fw').textContent = d.firmware || 'sin datos todavía';
    $('modes').replaceChildren(...Object.entries(s.modes).map(([n, on]) => {
      const c = el('span', n, on ? 'chip' : 'chip off');
      c.style.setProperty('--c', COLORS[n]);
      c.title = on ? 'Activo' : 'Apagado';
      return c;
    }));
    const live = d.heard.filter(r => r.active);
    $('rx').classList.toggle('on', live.some(r => r.src === 'RF'));
    $('tx').classList.toggle('on', live.some(r => r.src === 'RED'));
    $('status').textContent = live.length ? (live[0].src === 'RF' ? 'Recibiendo ' : 'Transmitiendo ') + live[0].mode : 'Listo';
    $('air').className = live.length ? 'on' : '';
    $('air').textContent = live.length
      ? live.map(r => `${r.from} → ${r.to || ''} (${r.mode}${r.slot ? ' TS' + r.slot : ''}, ${r.src || ''})`).join(' | ')
      : 'En espera';
    table('rf', d.heard.filter(r => r.src === 'RF').slice(0, 10));
    const seen = new Set();
    table('heard', d.heard.filter(r => !seen.has(r.from) && seen.add(r.from)).slice(0, 30));
  } catch (e) {
    $('status').textContent = 'Sin respuesta de api.php, reintentando';
  }
  setTimeout(refresh, 2000);
}
refresh();
</script>
</body>
</html>
