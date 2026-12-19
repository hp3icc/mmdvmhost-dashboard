<?php const DASH_VERSION = '1.4.0'; $lang = strtolower((string) getenv('DASH_LANGUAGE')) === 'en' ? 'en' : 'es'; ?>
<!doctype html>
<html lang="<?= $lang ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>MMDVMHost Dashboard</title>
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' rx='6' fill='%23111635'/%3E%3Crect x='11' y='3' width='4' height='9' rx='2' fill='%23a3b18f'/%3E%3Crect x='7' y='11' width='18' height='18' rx='4' fill='%23a3b18f'/%3E%3Crect x='10' y='14' width='12' height='6' rx='2' fill='%231d2616'/%3E%3Ccircle cx='13' cy='24' r='2' fill='%231d2616'/%3E%3Ccircle cx='19' cy='24' r='2' fill='%23e5342b'/%3E%3C/svg%3E">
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
.who{flex:1;min-width:0}
#call{display:block;height:clamp(34px,8vw,58px);max-width:100%;fill:currentColor}
#dmrid{display:block;height:clamp(14px,3vw,22px);max-width:100%;fill:currentColor;opacity:.85;margin-top:2px}
.led{display:inline-block;border:1px solid #1d261655;border-radius:4px;padding:2px 12px;margin-left:6px;font-weight:700;opacity:.3}
.led.on{opacity:1;background:var(--lcdink);color:var(--lcd)}
#air{display:block;border:0;border-radius:5px;padding:10px 14px;margin:4px 0;font-size:1.25rem;font-weight:700;background:#1d261618}
.led.rx.on{background:#15803d;border-color:#15803d;color:#fff}
.led.tx.on{background:#c81e1e;border-color:#c81e1e;color:#fff}
#leds{display:inline-grid;grid-template-columns:auto auto;gap:4px 6px;vertical-align:middle}
#leds .led{margin:0;text-align:center}
.chip.rx{background:#15803d;color:#fff;opacity:1}
.chip.tx{background:#c81e1e;color:#fff;opacity:1}
#lang{font:inherit;font-weight:700;cursor:pointer;margin-left:14px;padding:2px 12px;border:1px solid #1d2616;border-radius:4px;background:transparent;color:inherit}
#sfr{font:inherit;font-weight:700;margin-left:12px;padding:1px 12px;border:1px solid #1d261655;border-radius:4px;background:transparent;color:inherit;opacity:.45}
#sfr.on{opacity:1;background:var(--lcdink);color:var(--lcd)}
#sfr.air{background:#c81e1e;border-color:#c81e1e;color:#fff}
#sfr:not(:disabled){cursor:pointer;opacity:1}
dialog{max-width:430px;border:1px solid #ffffff33;border-radius:12px;background:#1b2250;color:var(--ink);padding:20px}
dialog::backdrop{background:#000a}
dialog h3{margin:0 0 8px}dialog p{margin:0 0 12px;color:var(--mute)}
dialog label{display:block}dialog input{display:block;width:100%;font:inherit;padding:8px 10px;margin-top:4px;border-radius:6px;border:1px solid #ffffff44;background:#111635;color:inherit}
dialog .acts{display:flex;justify-content:flex-end;gap:10px;margin-top:16px}
dialog button{font:inherit;font-weight:700;cursor:pointer;padding:6px 16px;border-radius:6px;border:1px solid #ffffff44;background:transparent;color:inherit}
dialog #sfrGo{background:#0e8a9c;border-color:#0e8a9c}dialog button:disabled{opacity:.5;cursor:default}
#sfrMsg{min-height:1.5em;margin:10px 0 0;color:#fca5a5}
section{border-radius:12px;overflow:hidden;margin-bottom:14px;background:#1b2250e6;border:1px solid #ffffff1f}
h2{margin:0;padding:9px 16px;font-size:1.05rem;background:linear-gradient(90deg,var(--c),transparent)}
.chip{display:inline-block;border-radius:4px;padding:1px 10px;margin-right:8px;font-weight:700;background:var(--lcdink);color:var(--lcd)}
.chip.dual{color:#fff;opacity:1}
.chip.off{background:none;color:inherit;opacity:.35;font-weight:400}
.scroll{overflow-x:auto}
table{width:100%;border-collapse:collapse;white-space:nowrap}
th,td{text-align:left;padding:7px 12px}th{color:var(--mute);font-weight:600}
tr:nth-child(even){background:#ffffff0d}
a{color:#7dd3fc;font-weight:700}
footer{text-align:center;color:var(--mute);padding:6px 0 14px}footer p{margin:4px 0}
@media (max-width:600px){
  .row:first-child{flex-wrap:wrap;gap:8px}
  .freq{gap:2px}
  .freq>div{flex:1 1 100%}
  .who{flex:1 1 100%;width:100%;min-width:0}
  #call{height:84px;width:100%;max-width:none}
  #dmrid{height:36px;width:100%;max-width:none;margin-top:0}
}
</style>
</head>
<body>
<main>
<div class="bezel"><div class="lcd">
<div class="row"><div class="who"><svg id="call" role="img" preserveAspectRatio="xMinYMid meet"></svg><svg id="dmrid" role="img" preserveAspectRatio="xMinYMid meet"></svg></div><div><span id="leds"></span><button type="button" id="lang"></button></div></div>
<div class="row"><div><small data-t="state">Estado</small><b id="status">Cargando…</b></div><div id="info"></div></div>
<div class="row freq"><div><b id="duplex"></b><button type="button" id="sfr" hidden>SFR</button></div><div><small>TX</small><b id="ftx"></b></div><div><small>RX</small><b id="frx"></b></div></div>
<div class="row"><div><small data-t="modesT">Modos</small><span id="modes"></span></div></div>
<div id="air" aria-live="polite"></div>
<div class="row"><div><small>Firmware MMDVM</small><b id="fw"></b></div></div>
</div></div>
<section style="--c:#0e8a9c"><h2 data-t="heardT">Últimas estaciones escuchadas</h2><div class="scroll"><table id="heard"></table></div></section>
<section style="--c:#c2571a"><h2 data-t="rfT">Actividad por RF (local)</h2><div class="scroll"><table id="rf"></table></div></section>
<footer>
<p><a href="https://github.com/hp3icc/mmdvmhost-dashboard" target="_blank" rel="noopener noreferrer">MMDVMHost Dashboard</a> · Version: <?= DASH_VERSION ?> by HP3ICC · <span id="via"></span></p>
<?php if (is_file(__DIR__ . '/release.php')): include __DIR__ . '/release.php'; ?>
<p><a title="Script Project by HP3ICC © 2018-<?php echo date('Y'); ?>" href="https://gitlab.com/hp3icc/doker/" target="_blank" rel="noopener noreferrer">Script project: MMDVMHost Docker</a> Rev: <?= htmlspecialchars($release ?? '') ?></p>
<?php endif; ?>
</footer>
</main>
<dialog id="sfrBox" aria-labelledby="sfrT"><form method="dialog" id="sfrForm">
<h3 id="sfrT"></h3><p data-t="sfrHelp"></p>
<label><span data-t="sfrPass"></span><input type="password" id="sfrPass" autocomplete="current-password" required></label>
<p id="sfrMsg" role="status"></p>
<div class="acts"><button type="button" id="sfrNo" data-t="cancel"></button><button type="submit" id="sfrGo"></button></div>
</form></dialog>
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
function dots(text, target) {
  let out = '';
  [...text.toUpperCase()].forEach((c, n) => {
    for (let x = 0; x < 5; x++) {
      const bits = parseInt((F[c] || '0000000000').substr(x * 2, 2), 16);
      for (let y = 0; y < 7; y++) out += `<circle cx="${n * 6 + x + .5}" cy="${y + .5}" r=".46" opacity="${bits >> y & 1 ? 1 : .08}"/>`;
    }
  });
  target.setAttribute('viewBox', `0 0 ${text.length * 6 - 1} 7`);
  target.setAttribute('aria-label', text);
  target.innerHTML = out;
}
const T = {
  es: {state:'Estado', modesT:'Modos', rfT:'Actividad por RF (local)', heardT:'Últimas estaciones escuchadas', wait:'En espera', ready:'Listo', rxing:'Recibiendo', txing:'Transmitiendo', nofw:'sin datos todavía', loading:'Cargando…', error:'Sin respuesta de api.php, reintentando', onair:'en el aire', empty:'Aún no hay actividad registrada.', on:'Activo', off:'Apagado', net:'RED', button:'English', viaLive:'En vivo', noNames:'En vivo, sin listado de nombres DMR', viaPhp:'Sin recolector: consulta cada 5 s',
    rptg:'Repitiendo', sfrOn:'SFR activado: repetidor DMR de una sola frecuencia', sfrOff:'SFR apagado: repetidor DMR de una sola frecuencia', sfrAskOn:'Activar SFR', sfrAskOff:'Apagar SFR', sfrHelp:'El hotspot repite en el otro timeslot, al instante y en la misma frecuencia, lo que recibe en DMR con su código de color. Al cambiarlo, MMDVMHost se reinicia y tarda unos segundos.', sfrPass:'Contraseña de control', cancel:'Cancelar', go:{true:'Activar', false:'Apagar'}, wait2:'Aplicando…',
    sfrErr:{403:'Contraseña incorrecta', 409:'Hay una transmisión en curso, espera a que termine', 429:'Ya hay un cambio en marcha', 502:'El módem no aceptó el cambio', 504:'MMDVMHost no ha confirmado el cambio', 0:'No se pudo cambiar'},
    cols:['Hora','Modo','Indicativo','Nombre','Destino','Origen','Duración','Pérdida','BER','RSSI']},
  en: {state:'Status', modesT:'Modes', rfT:'Local RF activity', heardT:'Last heard', wait:'Standing by', ready:'Ready', rxing:'Receiving', txing:'Transmitting', nofw:'no data yet', loading:'Loading…', error:'No reply from api.php, retrying', onair:'on air', empty:'No activity recorded yet.', on:'Enabled', off:'Disabled', net:'NET', button:'Español', viaLive:'Live', noNames:'Live, DMR name list not loaded', viaPhp:'No collector: polling every 5 s',
    rptg:'Repeating', sfrOn:'SFR on: DMR single frequency repeater', sfrOff:'SFR off: DMR single frequency repeater', sfrAskOn:'Turn SFR on', sfrAskOff:'Turn SFR off', sfrHelp:'The hotspot repeats what it receives in DMR with its color code, at once, on the other timeslot of the same frequency. Changing it restarts MMDVMHost, which takes a few seconds.', sfrPass:'Control password', cancel:'Cancel', go:{true:'Turn on', false:'Turn off'}, wait2:'Applying…',
    sfrErr:{403:'Wrong password', 409:'There is a transmission in progress, wait for it to end', 429:'A change is already in progress', 502:'The modem refused the change', 504:'MMDVMHost has not confirmed the change', 0:'It could not be changed'},
    cols:['Time','Mode','Callsign','Name','Target','Source','Duration','Loss','BER','RSSI']}
};
let lang = '<?= $lang ?>', last = null, lastTxt = '';
try { const saved = localStorage.getItem('dashLang'); if (T[saved]) lang = saved; } catch (e) {}
const t = k => T[lang][k];
const origin = v => v === 'RED' ? t('net') : (v || '');
function translate() {
  document.documentElement.lang = lang;
  document.querySelectorAll('[data-t]').forEach(e => e.textContent = t(e.dataset.t));
  $('lang').textContent = t('button');
  if (last) render(last);
  else { $('status').textContent = t('loading'); $('air').textContent = t('wait'); }
}
function station(cs) {
  const base = cs.split(/[\s\/-]/)[0];
  if (!/^[A-Z0-9]{1,3}\d[A-Z]{1,4}$/i.test(base)) return el('td', cs);
  const td = el('td'), a = el('a', cs);
  a.href = 'https://www.qrz.com/db/' + base; a.target = '_blank'; a.rel = 'noopener';
  td.append(a); return td;
}
const target = r => (r.data ? 'DATA ' : '') + (r.to || '');
const val = (v, unit = '') => v === undefined ? '' : v + unit;
function table(id, rows) {
  const head = el('tr');
  t('cols').forEach(h => head.append(el('th', h)));
  $(id).replaceChildren(head, ...rows.map(r => {
    const tr = el('tr');
    tr.append(el('td', new Date(r.time * 1000).toLocaleTimeString(lang)),
      el('td', r.mode + (r.slot ? ' TS' + r.slot : '')), station(r.from), el('td', val(r.name)),
      el('td', target(r)), el('td', origin(r.src)),
      el('td', r.active ? t('onair') : val(r.secs, ' s')),
      el('td', val(r.loss, '%')), el('td', val(r.ber, '%')), el('td', val(r.rssi, ' dBm')));
    return tr;
  }));
  if (!rows.length) { const td = el('td', t('empty')); td.colSpan = 10; const tr = el('tr'); tr.append(td); $(id).append(tr); }
}
// Con duplex y DMR activo, RX y TX se separan por slot; el tráfico sin slot enciende ambos
let ledKey = '';
function leds(s, live) {
  const split = !!(s.duplex && s.modes.DMR);
  const spec = split ? [['tx', '1'], ['rx', '1'], ['tx', '2'], ['rx', '2']] : [['tx', null], ['rx', null]];
  const key = spec.join('|');
  if (key !== ledKey) {
    ledKey = key;
    $('leds').replaceChildren(...spec.map(([k, slot]) => {
      const e = el('span', k.toUpperCase() + (slot ? ' S' + slot : ''), 'led ' + k);
      if (slot) e.title = 'Slot ' + slot;
      return e;
    }));
  }
  [...$('leds').children].forEach((e, i) => {
    const [k, slot] = spec[i], dir = k === 'rx' ? 'RF' : 'RED';
    e.classList.toggle('on', live.some(r => r.src === dir && (slot === null || r.mode !== 'DMR' || r.slot === slot)));
  });
  $('duplex').textContent = s.duplex ? 'Duplex' : 'Simplex';
}
function render(d) {
    const s = d.station;
    document.title = `Hotspot: ${s.call} - ${s.id}   MMDVMHost Dashboard by HP3ICC`;
    const mhz = f => (f / 1e6).toFixed(4) + ' MHz';
    dots(s.call, $('call'));
    dots(String(s.id), $('dmrid'));
    $('info').textContent = [s.location, s.temp !== null && 'CPU ' + s.temp + ' °C'].filter(Boolean).join(' | ');
    $('ftx').textContent = mhz(s.tx);
    $('frx').textContent = mhz(s.rx);
    $('fw').textContent = d.firmware || t('nofw');
    $('modes').replaceChildren(...Object.entries(s.modes).map(([n, on]) => {
      const c = el('span', n, on ? 'chip' : 'chip off');
      c.title = on ? t('on') : t('off');
      const now = d.heard.filter(r => r.active && r.mode === n);
      const color = r => r ? (r.src === 'RF' ? '#15803d' : '#c81e1e') : null;
      const split = n === 'DMR' && s.duplex && s.modes.DMR;
      const a = split ? color(now.find(r => r.slot === '1')) : null;
      const b = split ? color(now.find(r => r.slot === '2')) : null;
      if (a && b && a !== b) {
        // Actividad distinta en los dos slots: bandera diagonal, slot 1 a la izquierda y slot 2 a la derecha
        c.className += ' dual';
        c.style.background = `linear-gradient(115deg, ${a} 50%, ${b} 50%)`;
      } else if (a || b || now.length) {
        const r = a || b ? (a ? now.find(x => x.slot === '1') : now.find(x => x.slot === '2')) : now[0];
        c.className += r.src === 'RF' ? ' rx' : ' tx';
      }
      return c;
    }));
    const live = d.heard.filter(r => r.active);
    leds(s, live);
    const rpt = sfr(s, d.firmware, live);
    $('status').textContent = live.length ? (live[0].src === 'RF' ? (rpt ? t('rptg') : t('rxing')) : t('txing')) + ' ' + live[0].mode : t('ready');
    $('air').textContent = live.length
      ? live.map(r => `${r.from}${r.name ? ' · ' + r.name : ''} → ${target(r)} (${r.mode}${r.slot ? ' TS' + r.slot : ''}, ${origin(r.src)})`).join(' | ')
      : t('wait');
    table('rf', d.heard.filter(r => r.src === 'RF').slice(0, 10));
    const seen = new Set();
    table('heard', d.heard.filter(r => !seen.has(r.from) && seen.add(r.from)).slice(0, 30));
}
// SFR: solo con firmware que lo anuncie, en simplex y con DMR. Es un botón si hay contraseña de control definida
function sfr(s, fw, live) {
  const b = $('sfr');
  b.hidden = !/\bSFR\b/.test(fw || '') || s.duplex || !s.modes.DMR;
  if (b.hidden) return false;
  const rpt = s.sfr && live.some(r => r.src === 'RF' && r.mode === 'DMR');
  b.disabled = !s.control;
  b.className = (s.sfr ? 'on' : '') + (rpt ? ' air' : '');
  b.title = s.sfr ? t('sfrOn') : t('sfrOff');
  b.setAttribute('aria-pressed', !!s.sfr);
  if (rpt) document.querySelector('#leds .tx').classList.add('on');
  return rpt;
}
function sfrTexts(on) { $('sfrT').textContent = t(on ? 'sfrAskOn' : 'sfrAskOff'); $('sfrGo').textContent = t('go')[on]; }
$('sfr').onclick = () => {
  sfrTexts(!last.station.sfr);
  $('sfrMsg').textContent = ''; $('sfrPass').value = '';
  $('sfrBox').showModal(); $('sfrPass').focus();
};
$('sfrNo').onclick = () => $('sfrBox').close();
$('sfrForm').onsubmit = async e => {
  e.preventDefault();
  const on = !last.station.sfr;
  $('sfrGo').disabled = true; $('sfrMsg').textContent = t('wait2');
  let code = 0;
  try {
    code = (await fetch('live/sfr', {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({on, pass: $('sfrPass').value})})).status;
  } catch (x) {}
  $('sfrGo').disabled = false;
  if (code === 200) $('sfrBox').close();
  else $('sfrMsg').textContent = t('sfrErr')[code] || t('sfrErr')[0];
};
// El recolector envía el estado completo y no se usa PHP. Solo si no responde se consulta api.php cada 5 s
let live = null, timer = 0, guard, busy = false;
function via(k) { $('via').dataset.t = k; $('via').textContent = t(k); }
function show(txt) {
  if (txt === lastTxt) return;
  last = JSON.parse(txt); lastTxt = txt;
  if (!document.hidden) render(last);
}
async function poll() {
  clearTimeout(timer); timer = 0;
  if (live) return;
  timer = setTimeout(poll, 5000);
  if (busy || document.hidden) return;
  busy = true;
  try {
    const txt = await (await fetch('api.php', {cache: 'no-store'})).text();
    if (!live) { show(txt); via('viaPhp'); }
  } catch (e) {
    lastTxt = '';
    if (!live) $('status').textContent = t('error');
  }
  busy = false;
}
function connectLive() {
  if (!window.EventSource) return poll();
  const es = new EventSource('live/stream');
  const fail = () => { es.close(); clearTimeout(guard); live = null; setTimeout(connectLive, 5000); if (!timer) poll(); };
  // El recolector da señal cada 15 s; si falta, la conexión murió sin avisar
  const alive = () => { clearTimeout(guard); guard = setTimeout(fail, 40000); };
  alive();
  es.addEventListener('ka', alive);
  es.addEventListener('state', e => { alive(); live = es; clearTimeout(timer); timer = 0; show(e.data); via(last.names && !last.names.dmr ? 'noNames' : 'viaLive'); });
  es.onerror = fail;
}
$('lang').onclick = () => {
  lang = lang === 'es' ? 'en' : 'es';
  try { localStorage.setItem('dashLang', lang); } catch (e) {}
  translate();
};
document.addEventListener('visibilitychange', () => { if (document.hidden) return; if (last) render(last); if (!live) poll(); });
translate();
connectLive();
</script>
</body>
</html>