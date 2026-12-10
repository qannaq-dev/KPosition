<?php
/*
 * KPosition viewer
 * Reads all kposition* files in ../PgmData, merges the points and shows
 * them on a map with an adjustable timeline.
 *
 * Accepted file formats (one point per line):
 *   Export with header:  time,time_ms,lat,lng,accuracy_m,altitude_m,speed_ms
 *   Raw app format:      time_ms,lat,lng,accuracy_m,altitude_m,speed_ms
 */

// ---- Settings ----------------------------------------------------------
$dataDir  = __DIR__ . '/../PgmData';
$pattern  = 'kposition*';

// Location history is personal. Set a password to require a login.
// Leave empty only while testing - the page then shows a warning.
$PASSWORD = '';

// ------------------------------------------------------------------------

session_start();

if ($PASSWORD !== '') {
    if (isset($_GET['logout'])) {
        $_SESSION = [];
        session_destroy();
        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
        exit;
    }
    if (isset($_POST['password'])) {
        if (hash_equals($PASSWORD, (string)$_POST['password'])) {
            session_regenerate_id(true);
            $_SESSION['kpos_ok'] = true;
            header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
            exit;
        }
        sleep(1);                      // slow down guessing
        $loginError = true;
    }
    if (empty($_SESSION['kpos_ok'])) {
        ?><!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1"><title>KPosition</title>
        <style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#0e1116;color:#e6e9ee;font:15px system-ui,sans-serif}
        form{background:#171b22;padding:24px;border-radius:14px;display:grid;gap:10px;width:260px}
        input,button{font:inherit;padding:10px;border-radius:9px;border:1px solid #262c36;background:#0f1319;color:inherit}
        button{background:#4fd1a5;color:#05130e;font-weight:700;border:0}.e{color:#ff6b6b;font-size:13px}</style></head>
        <body><form method="post"><b>KPosition</b>
        <input type="password" name="password" placeholder="Password" autofocus>
        <?php if (!empty($loginError)) echo '<div class="e">Wrong password</div>'; ?>
        <button>Log in</button></form></body></html><?php
        exit;
    }
}

// ---- Read files ----------------------------------------------------------

function num($v) {
    $v = trim($v);
    return ($v === '' || !is_numeric($v)) ? null : $v + 0;
}

$files  = [];
$points = [];     // keyed by time_ms to drop duplicates
$skipped = 0;

$paths = glob($dataDir . '/' . $pattern) ?: [];
sort($paths);

foreach ($paths as $path) {
    if (!is_file($path) || !is_readable($path)) continue;
    $fi = count($files);
    $files[] = ['name' => basename($path), 'size' => filesize($path), 'points' => 0];

    $fh = fopen($path, 'r');
    if (!$fh) continue;
    $cols = null;                       // column map from a header line
    while (($line = fgets($fh)) !== false) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        $f = explode(',', $line);

        // Header line?
        if (!is_numeric(trim($f[0])) && stripos($line, 'lat') !== false) {
            $cols = array_flip(array_map(fn($c) => strtolower(trim($c)), $f));
            continue;
        }

        if ($cols && isset($cols['time_ms'], $cols['lat'], $cols['lng'])) {
            $t   = num($f[$cols['time_ms']] ?? '');
            $lat = num($f[$cols['lat']] ?? '');
            $lng = num($f[$cols['lng']] ?? '');
            $acc = isset($cols['accuracy_m']) ? num($f[$cols['accuracy_m']] ?? '') : null;
            $alt = isset($cols['altitude_m']) ? num($f[$cols['altitude_m']] ?? '') : null;
            $spd = isset($cols['speed_ms'])   ? num($f[$cols['speed_ms']] ?? '')   : null;
        } else {
            // Raw format; also accept an ISO time column in front
            if (!is_numeric(trim($f[0]))) array_shift($f);
            $t   = num($f[0] ?? '');
            $lat = num($f[1] ?? '');
            $lng = num($f[2] ?? '');
            $acc = num($f[3] ?? '');
            $alt = num($f[4] ?? '');
            $spd = num($f[5] ?? '');
        }

        if ($t === null || $lat === null || $lng === null
            || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180
            || $t < 946684800000 || $t > 4102444800000) {   // years 2000-2100
            $skipped++;
            continue;
        }
        $t = (int)$t;
        if (!isset($points[$t])) {
            $points[$t] = [$t, round($lat, 6), round($lng, 6),
                           $acc === null ? null : (int)round($acc),
                           $alt === null ? null : (int)round($alt),
                           $spd === null ? null : round($spd, 2), $fi];
            $files[$fi]['points']++;
        }
    }
    fclose($fh);
}

ksort($points);
$points = array_values($points);
$dataJson  = json_encode($points, JSON_UNESCAPED_SLASHES);
$filesJson = json_encode($files, JSON_UNESCAPED_SLASHES);
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>KPosition viewer</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.css">
<style>
  :root{--bg:#0e1116;--card:#171b22;--line:#262c36;--fg:#e6e9ee;--dim:#8a93a2;--acc:#4fd1a5;--warn:#f5b84f;--err:#ff6b6b;--blue:#4c8dff}
  *{box-sizing:border-box}
  html,body{height:100%;margin:0}
  body{background:var(--bg);color:var(--fg);font:14px/1.4 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;display:flex;flex-direction:column}
  header{display:flex;align-items:center;gap:14px;padding:8px 14px;flex-wrap:wrap;border-bottom:1px solid var(--line)}
  h1{font-size:17px;margin:0}
  .stats{display:flex;gap:16px;flex-wrap:wrap;color:var(--dim);font-size:13px}
  .stats b{color:var(--fg);font-variant-numeric:tabular-nums}
  header .sp{flex:1}
  a{color:var(--dim)}
  .warn{background:#3a2a10;color:var(--warn);padding:6px 14px;font-size:13px}
  main{flex:1;display:flex;min-height:0}
  #map{flex:1;background:#1b2028}
  aside{width:250px;overflow:auto;border-left:1px solid var(--line);padding:10px 12px;font-size:13px}
  aside h3{font-size:11px;color:var(--dim);text-transform:uppercase;letter-spacing:.06em;margin:14px 0 6px}
  aside h3:first-child{margin-top:0}
  label.row{display:flex;align-items:center;justify-content:space-between;gap:8px;margin:6px 0}
  input[type=number],select{width:80px;background:#0f1319;color:var(--fg);border:1px solid var(--line);border-radius:7px;padding:4px 6px;font:inherit}
  select{width:100%}
  .file{display:flex;gap:6px;align-items:flex-start;margin:4px 0;word-break:break-all}
  .file small{color:var(--dim)}
  .timeline{border-top:1px solid var(--line);padding:8px 14px 12px}
  .tl-top{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px}
  .tl-top .range{font-variant-numeric:tabular-nums}
  .tl-top .sp{flex:1}
  button{appearance:none;border:1px solid var(--line);background:var(--card);color:var(--fg);border-radius:8px;padding:5px 10px;font:inherit;cursor:pointer}
  button:hover{border-color:var(--dim)}
  button.on{background:var(--blue);border-color:var(--blue)}
  .track{position:relative;height:56px;user-select:none;touch-action:none}
  #hist{position:absolute;inset:0;width:100%;height:100%;border-radius:8px;background:#0f1319}
  .sel{position:absolute;top:0;bottom:0;background:rgba(76,141,255,.18);border-left:2px solid var(--blue);border-right:2px solid var(--blue);cursor:grab}
  .handle{position:absolute;top:0;bottom:0;width:16px;margin-left:-8px;cursor:ew-resize;z-index:2}
  .handle::after{content:"";position:absolute;left:5px;top:14px;bottom:14px;width:6px;border-radius:3px;background:var(--blue)}
  .cursor{position:absolute;top:-3px;bottom:-3px;width:2px;background:var(--warn);pointer-events:none;z-index:3}
  .ticks{position:relative;height:16px;font-size:11px;color:var(--dim)}
  .ticks span{position:absolute;transform:translateX(-50%);white-space:nowrap}
  .play{display:flex;align-items:center;gap:8px;margin-top:6px}
  .play input[type=range]{flex:1}
  #cursorInfo{font-variant-numeric:tabular-nums;color:var(--dim);min-width:260px;text-align:right}
  .legend{display:flex;gap:4px;align-items:center;font-size:11px;color:var(--dim)}
  .legend i{width:18px;height:6px;border-radius:2px;display:inline-block}
  .empty{padding:40px;text-align:center;color:var(--dim)}
  .cur{width:14px;height:14px;border-radius:50%;background:var(--warn);border:2px solid #fff;box-shadow:0 0 8px var(--warn)}
  @media (max-width:760px){ aside{display:none} main.showopts aside{display:block;position:absolute;right:0;top:46px;bottom:150px;background:var(--bg);z-index:1000} #cursorInfo{min-width:0} }
</style>
</head>
<body>
<header>
  <h1>KPosition</h1>
  <div class="stats">
    <span>Points <b id="sPts">0</b></span>
    <span>Distance <b id="sDist">–</b></span>
    <span>Duration <b id="sDur">–</b></span>
    <span>Moving <b id="sMove">–</b></span>
    <span>Max speed <b id="sMax">–</b></span>
  </div>
  <span class="sp"></span>
  <button id="optsBtn" style="display:none">Options</button>
  <?php if ($PASSWORD !== '') echo '<a href="?logout=1">Log out</a>'; ?>
</header>
<?php if ($PASSWORD === '') echo '<div class="warn">No password set - anyone who finds this page can see the location history. Set $PASSWORD at the top of kposition.php.</div>'; ?>

<main id="main">
  <div id="map"></div>
  <aside>
    <h3>Jump to</h3>
    <select id="daySel"><option value="">All data</option></select>
    <div style="display:flex;gap:6px;margin-top:6px">
      <button id="prevDay">◀ Day</button>
      <button id="nextDay">Day ▶</button>
      <button id="fitBtn">Fit map</button>
    </div>

    <h3>Display</h3>
    <label class="row">Colour by speed <input type="checkbox" id="optSpeed" checked></label>
    <div class="legend" id="legend"></div>
    <label class="row">Show points <input type="checkbox" id="optDots"></label>
    <label class="row">Follow cursor <input type="checkbox" id="optFollow" checked></label>
    <label class="row">Map <select id="optLayer" style="width:110px"><option value="streets">Streets</option><option value="satellite">Satellite</option></select></label>

    <h3>Filter</h3>
    <label class="row">Max accuracy (m) <input type="number" id="optAcc" value="50" min="1" step="5"></label>
    <label class="row">Remove jumps <input type="checkbox" id="optJumps" checked></label>
    <label class="row">Remove phantom speed <input type="checkbox" id="optPhantom" checked></label>
    <label class="row" style="padding-left:10px">faster than (km/h) <input type="number" id="optPhSpeed" value="15" min="1" step="1"></label>
    <label class="row" style="padding-left:10px">unless accuracy ≤ (m) <input type="number" id="optPhAcc" value="15" min="1" step="1"></label>
    <div id="jumpInfo" style="color:var(--dim);font-size:12px"></div>
    <label class="row">Break line after (min) <input type="number" id="optGap" value="5" min="1" step="1"></label>
    <label class="row">Speed scale max (km/h) <input type="number" id="optVmax" value="60" min="5" step="5"></label>

    <h3>Files</h3>
    <div id="fileList"></div>
    <div style="color:var(--dim);margin-top:8px"><?php echo (int)$skipped; ?> invalid lines skipped</div>
  </aside>
</main>

<div class="timeline">
  <div class="tl-top">
    <span class="range" id="rangeText">–</span>
    <span class="sp"></span>
    <button data-span="3600000">1 h</button>
    <button data-span="21600000">6 h</button>
    <button data-span="86400000">24 h</button>
    <button data-span="604800000">7 days</button>
    <button data-span="0">All</button>
  </div>
  <div class="track" id="track">
    <canvas id="hist"></canvas>
    <div class="sel" id="sel"></div>
    <div class="handle" id="hA"></div>
    <div class="handle" id="hB"></div>
    <div class="cursor" id="cursor"></div>
  </div>
  <div class="ticks" id="ticks"></div>
  <div class="play">
    <button id="playBtn">▶ Play</button>
    <select id="playSpeed" style="width:90px">
      <option value="60">60×</option><option value="300" selected>300×</option>
      <option value="1200">1200×</option><option value="6000">6000×</option>
    </select>
    <input type="range" id="cur" min="0" max="1000" value="1000">
    <span id="cursorInfo">–</span>
  </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.js"></script>
<script>
// [t, lat, lng, acc, alt, spd, fileIndex]
const ALL = <?php echo $dataJson; ?>;
const FILES = <?php echo $filesJson; ?>;
const $ = id => document.getElementById(id);

// ---------- helpers ----------
const pad = n => String(n).padStart(2, '0');
const fmtDate = t => { const d = new Date(t); return `${d.getFullYear()}-${pad(d.getMonth()+1)}-${pad(d.getDate())}`; };
const fmtTime = t => { const d = new Date(t); return `${pad(d.getHours())}:${pad(d.getMinutes())}`; };
const fmtDT = t => `${fmtDate(t)} ${fmtTime(t)}`;
const fmtDur = ms => { const m = Math.round(ms / 60000); return m < 60 ? `${m} min` : `${Math.floor(m/60)} h ${pad(m%60)} m`; };
const fmtDist = m => m < 1000 ? `${Math.round(m)} m` : `${(m/1000).toFixed(2)} km`;
function hav(a, b) {
  const R = 6371000, r = Math.PI / 180;
  const dLat = (b[1]-a[1])*r, dLng = (b[2]-a[2])*r;
  const x = Math.sin(dLat/2)**2 + Math.cos(a[1]*r)*Math.cos(b[1]*r)*Math.sin(dLng/2)**2;
  return 2 * R * Math.asin(Math.sqrt(x));
}
const startOfDay = t => { const d = new Date(t); d.setHours(0,0,0,0); return d.getTime(); };

// ---------- state ----------
const fileOn = FILES.map(() => true);
let pts = [];                 // filtered points (by file + accuracy)
let tMin = 0, tMax = 1;       // full span of filtered data
let selA = 0, selB = 1;       // selected range (ms)
let curT = 0;                 // cursor time

// ---------- map ----------
const map = L.map('map', { preferCanvas: true }).setView([56.0, 10.5], 6);
const layers = {
  streets: L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }),
  satellite: L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', { maxZoom: 19, attribution: 'Imagery &copy; Esri' })
};
layers.streets.addTo(map);
let trackLayer = L.layerGroup().addTo(map);
const curMarker = L.marker([0, 0], { icon: L.divIcon({ className: '', html: '<div class="cur"></div>', iconSize: [14,14], iconAnchor: [7,7] }), interactive: false });

$('optLayer').onchange = e => {
  Object.values(layers).forEach(l => map.removeLayer(l));
  layers[e.target.value].addTo(map);
};

// speed colour: blue (slow) -> green -> yellow -> red (fast)
const STOPS = ['#4c8dff', '#4fd1a5', '#f5d14f', '#ff8a3d', '#ff4d4d'];
function speedColor(kmh) {
  const v = Math.max(0, Math.min(1, kmh / (+$('optVmax').value || 60)));
  return STOPS[Math.min(STOPS.length - 1, Math.floor(v * STOPS.length))];
}
function drawLegend() {
  const vmax = +$('optVmax').value || 60, n = STOPS.length;
  $('legend').innerHTML = STOPS.map((c, i) => `<i style="background:${c}"></i>`).join('') +
    `&nbsp;0–${vmax}+ km/h`;
  $('legend').style.display = $('optSpeed').checked ? '' : 'none';
}

// speed of a point: reported speed, else from neighbour
function pointSpeed(i, arr) {
  const p = arr[i];
  if (p[5] != null) return p[5] * 3.6;
  if (i > 0) { const q = arr[i-1], dt = (p[0]-q[0]) / 1000; if (dt > 0) return hav(q, p) / dt * 3.6; }
  return 0;
}

// ---------- filtering ----------
// A "jump" is a single point that shoots out and straight back:
// both the step into it and the step out of it are much faster than
// the trip from the point before to the point after (and than the reported speed).
function removeJumps(arr) {
  let removed = 0;
  for (let pass = 0; pass < 2; pass++) {             // second pass catches double spikes
    const keep = [];
    for (let i = 0; i < arr.length; i++) {
      const p = arr[i], a = keep[keep.length - 1], b = arr[i + 1];
      if (!a || !b) { keep.push(p); continue; }
      const dtIn = (p[0] - a[0]) / 1000, dtOut = (b[0] - p[0]) / 1000, dtSkip = (b[0] - a[0]) / 1000;
      if (dtIn <= 0 || dtOut <= 0 || dtSkip > 120) { keep.push(p); continue; }
      const vIn = hav(a, p) / dtIn, vOut = hav(p, b) / dtOut, vSkip = hav(a, b) / dtSkip;
      const rep = Math.max(a[5] ?? 0, p[5] ?? 0, b[5] ?? 0);     // reported speed, m/s
      const ref = Math.max(vSkip, rep);
      const limit = Math.max(ref * 1.8, ref + 8);                // 8 m/s ≈ 29 km/h slack
      const detour = hav(a, p) + hav(p, b) - hav(a, b);
      const slack = 2 * Math.max(p[3] ?? 10, 10);                // allow for the point's accuracy
      if (vIn > limit && vOut > limit && detour > slack) { removed++; continue; }

      // Two bad points in a row: out at p, back after q
      const q = b, c = arr[i + 2];
      if (c && vIn > limit) {
        const dtBack = (c[0] - q[0]) / 1000, dtSkip2 = (c[0] - a[0]) / 1000;
        if (dtBack > 0 && dtSkip2 <= 120) {
          const vBack = hav(q, c) / dtBack, vSkip2 = hav(a, c) / dtSkip2;
          const ref2 = Math.max(vSkip2, rep, c[5] ?? 0);
          const limit2 = Math.max(ref2 * 1.8, ref2 + 8);
          if (vIn > limit2 && vBack > limit2 && hav(a, p) > slack && hav(q, c) > slack) {
            removed += 2; i++; continue;                         // drop p and q
          }
        }
      }
      keep.push(p);
    }
    arr = keep;
  }
  return { arr, removed };
}

function refilter() {
  const maxAcc = +$('optAcc').value || 1e9;
  pts = ALL.filter(p => fileOn[p[6]] && (p[3] == null || p[3] <= maxAcc));
  const info = [];
  // Phantom speed: weak GPS indoors makes the chip "drive" the position along at
  // 20-40 km/h for a few seconds. Real fast movement outdoors has good accuracy.
  if ($('optPhantom').checked) {
    const vLim = (+$('optPhSpeed').value || 15) / 3.6, aLim = +$('optPhAcc').value || 15;
    const keep = [];
    let removed = 0;
    for (const p of pts) {
      const prev = keep[keep.length - 1];
      let v = p[5];
      if (v == null && prev && p[0] > prev[0]) v = hav(prev, p) / ((p[0] - prev[0]) / 1000);
      if (v != null && v > vLim && (p[3] ?? 999) > aLim) { removed++; continue; }
      keep.push(p);
    }
    pts = keep;
    info.push(`${removed} phantom-speed point${removed === 1 ? '' : 's'} removed`);
  }
  if ($('optJumps').checked) {
    const r = removeJumps(pts);
    pts = r.arr;
    info.push(r.removed ? `${r.removed} jump${r.removed > 1 ? 's' : ''} removed` : 'no jumps found');
  }
  $('jumpInfo').innerHTML = info.join('<br>');
  if (pts.length) { tMin = pts[0][0]; tMax = pts[pts.length-1][0]; if (tMax === tMin) tMax = tMin + 60000; }
  else { tMin = 0; tMax = 1; }
  selA = Math.max(selA, tMin); selB = Math.min(selB, tMax);
  if (selA >= selB) { selA = tMin; selB = tMax; }
  buildDays();
  drawHist();
  render(true);
}

function inRange() {
  // binary search for speed
  const lo = lowerBound(selA), hi = lowerBound(selB + 1);
  return pts.slice(lo, hi);
}
function lowerBound(t) {
  let a = 0, b = pts.length;
  while (a < b) { const m = (a + b) >> 1; if (pts[m][0] < t) a = m + 1; else b = m; }
  return a;
}

// ---------- render map + stats ----------
let view = [];
function render(fit) {
  view = inRange();
  trackLayer.clearLayers();
  const gapMs = (+$('optGap').value || 5) * 60000;
  const bySpeed = $('optSpeed').checked;

  let dist = 0, moving = 0, vmax = 0;
  // Lines are split at time gaps, and (when colouring by speed) where the colour changes
  let seg = null, segColor = null;
  const flush = () => { if (seg && seg.length > 1) L.polyline(seg, { color: segColor, weight: 4, opacity: .9 }).addTo(trackLayer); };

  for (let i = 0; i < view.length; i++) {
    const p = view[i], ll = [p[1], p[2]];
    const kmh = pointSpeed(i, view);
    if (kmh > vmax && kmh < 400) vmax = kmh;
    const color = bySpeed ? speedColor(kmh) : '#4c8dff';
    if (i > 0) {
      const q = view[i-1], dt = p[0] - q[0];
      if (dt > gapMs) { flush(); seg = null; }
      else {
        const d = hav(q, p); dist += d;
        if (dt > 0 && d / (dt / 1000) > 0.5) moving += dt;
      }
    }
    if (!seg) { seg = [ll]; segColor = color; continue; }
    seg.push(ll);
    if (color !== segColor) { flush(); seg = [ll]; segColor = color; }
  }
  flush();

  if ($('optDots').checked && view.length < 20000) {
    for (const p of view) L.circleMarker([p[1], p[2]], { radius: 2.5, color: '#fff', weight: 1, fillColor: '#4c8dff', fillOpacity: 1 })
      .bindTooltip(() => `${fmtDT(p[0])}<br>±${p[3] ?? '?'} m${p[5] != null ? ' · ' + (p[5]*3.6).toFixed(1) + ' km/h' : ''}`).addTo(trackLayer);
  }

  $('sPts').textContent = view.length.toLocaleString();
  $('sDist').textContent = view.length > 1 ? fmtDist(dist) : '–';
  $('sDur').textContent = view.length > 1 ? fmtDur(view[view.length-1][0] - view[0][0]) : '–';
  $('sMove').textContent = view.length > 1 ? fmtDur(moving) : '–';
  $('sMax').textContent = view.length > 1 ? `${vmax.toFixed(0)} km/h` : '–';
  $('rangeText').textContent = pts.length ? `${fmtDT(selA)}  →  ${fmtDT(selB)}` : 'no data';

  if (fit && view.length) {
    map.invalidateSize();
    const b = L.latLngBounds(view.map(p => [p[1], p[2]]));
    map.fitBounds(b.pad(0.1), { maxZoom: 17, animate: false });
  }
  drawSel();
  setCursor(Math.min(Math.max(curT, selA), selB) || selB, false);
}

// ---------- timeline ----------
const track = $('track'), hist = $('hist');
const tToX = t => (t - tMin) / (tMax - tMin) * track.clientWidth;
const xToT = x => tMin + Math.max(0, Math.min(1, x / track.clientWidth)) * (tMax - tMin);

function drawHist() {
  const w = track.clientWidth, h = track.clientHeight, dpr = devicePixelRatio || 1;
  hist.width = w * dpr; hist.height = h * dpr;
  const g = hist.getContext('2d'); g.scale(dpr, dpr);
  g.clearRect(0, 0, w, h);
  if (!pts.length) return;
  const bins = Math.max(1, Math.floor(w / 3)), counts = new Array(bins).fill(0);
  for (const p of pts) counts[Math.min(bins - 1, Math.floor((p[0] - tMin) / (tMax - tMin) * bins))]++;
  const max = Math.max(...counts);
  g.fillStyle = '#4fd1a5';
  for (let i = 0; i < bins; i++) {
    if (!counts[i]) continue;
    const bh = Math.max(2, Math.sqrt(counts[i] / max) * (h - 8));
    g.fillRect(i * w / bins, h - bh - 2, Math.max(1, w / bins - 1), bh);
  }
  // day separators
  g.fillStyle = 'rgba(255,255,255,.12)';
  const ticks = [];
  const span = tMax - tMin;
  const step = span > 20 * 86400000 ? 7 * 86400000 : span > 2 * 86400000 ? 86400000 : span > 6 * 3600000 ? 3 * 3600000 : 3600000;
  let t = step >= 86400000 ? startOfDay(tMin) + 86400000 : Math.ceil(tMin / step) * step;
  for (; t < tMax; t += step) {
    const x = tToX(t);
    g.fillRect(x, 0, 1, h);
    ticks.push(`<span style="left:${x}px">${step >= 86400000 ? fmtDate(t).slice(5) : fmtTime(t)}</span>`);
  }
  $('ticks').innerHTML = ticks.join('');
}

function drawSel() {
  const a = tToX(selA), b = tToX(selB);
  $('sel').style.left = a + 'px'; $('sel').style.width = Math.max(2, b - a) + 'px';
  $('hA').style.left = a + 'px'; $('hB').style.left = b + 'px';
}

// drag handles / selection / click to set cursor
let drag = null;
function pointerX(e) { return e.clientX - track.getBoundingClientRect().left; }
track.addEventListener('pointerdown', e => {
  if (!pts.length) return;
  const x = pointerX(e);
  if (e.target.id === 'hA') drag = { kind: 'a' };
  else if (e.target.id === 'hB') drag = { kind: 'b' };
  else if (e.target.id === 'sel') drag = { kind: 'move', x0: x, a0: selA, b0: selB };
  else { drag = { kind: 'new', t0: xToT(x) }; }
  track.setPointerCapture(e.pointerId);
});
track.addEventListener('pointermove', e => {
  if (!drag) return;
  const x = pointerX(e), t = xToT(x), minSpan = 60000;
  if (drag.kind === 'a') selA = Math.min(t, selB - minSpan);
  else if (drag.kind === 'b') selB = Math.max(t, selA + minSpan);
  else if (drag.kind === 'move') {
    const dt = xToT(x) - xToT(drag.x0), span = drag.b0 - drag.a0;
    selA = Math.max(tMin, Math.min(tMax - span, drag.a0 + dt)); selB = selA + span;
  } else if (drag.kind === 'new') {
    if (Math.abs(t - drag.t0) > (tMax - tMin) / 200) { selA = Math.min(t, drag.t0); selB = Math.max(t, drag.t0); drag.moved = true; }
  }
  drawSel();
  $('rangeText').textContent = `${fmtDT(selA)}  →  ${fmtDT(selB)}`;
});
track.addEventListener('pointerup', e => {
  if (!drag) return;
  if (drag.kind === 'new' && !drag.moved) {           // a click: move cursor there
    const t = xToT(pointerX(e));
    if (t < selA || t > selB) { const span = selB - selA; selA = Math.max(tMin, t - span/2); selB = Math.min(tMax, selA + span); }
    drag = null; render(false); setCursor(t, true); return;
  }
  drag = null;
  $('daySel').value = '';
  render(true);
});

// quick spans (ending at the cursor / end of data)
document.querySelectorAll('[data-span]').forEach(b => b.onclick = () => {
  const span = +b.dataset.span;
  if (!span) { selA = tMin; selB = tMax; }
  else { selB = Math.min(tMax, Math.max(curT || tMax, tMin + span)); selA = Math.max(tMin, selB - span); }
  $('daySel').value = '';
  render(true);
});

// ---------- days ----------
let days = [];
function buildDays() {
  const set = new Map();
  for (const p of pts) { const d = startOfDay(p[0]); set.set(d, (set.get(d) || 0) + 1); }
  days = [...set.keys()].sort((a, b) => a - b);
  const cur = $('daySel').value;
  $('daySel').innerHTML = '<option value="">All data</option>' +
    days.map(d => `<option value="${d}">${fmtDate(d)} (${set.get(d)} pts)</option>`).join('');
  $('daySel').value = cur;
}
function showDay(d) {
  // from the day's first point to its last
  const a = lowerBound(d), b = lowerBound(d + 86400000) - 1;
  if (b >= a) { selA = pts[a][0]; selB = Math.max(pts[b][0], selA + 60000); }
  else { selA = Math.max(tMin, d); selB = Math.min(tMax, d + 86400000 - 1); }
  $('daySel').value = String(d);
  render(true);
}
$('daySel').onchange = e => { e.target.value ? showDay(+e.target.value) : (selA = tMin, selB = tMax, render(true)); };
$('prevDay').onclick = () => { const cur = startOfDay(selA); const d = [...days].reverse().find(x => x < cur); if (d != null) showDay(d); else if (days.length) showDay(days[0]); };
$('nextDay').onclick = () => { const cur = startOfDay(selA); const d = days.find(x => x > cur); if (d != null) showDay(d); else if (days.length) showDay(days[days.length-1]); };
$('fitBtn').onclick = () => render(true);

// ---------- cursor / playback ----------
function setCursor(t, fromUser) {
  curT = t;
  const span = selB - selA || 1;
  $('cur').value = Math.round((t - selA) / span * 1000);
  $('cursor').style.left = tToX(t) + 'px';
  if (!view.length) { $('cursorInfo').textContent = '–'; map.removeLayer(curMarker); return; }
  // nearest point at or before t
  let a = 0, b = view.length - 1;
  while (a < b) { const m = (a + b + 1) >> 1; if (view[m][0] <= t) a = m; else b = m - 1; }
  const p = view[a];
  curMarker.setLatLng([p[1], p[2]]).addTo(map);
  const kmh = pointSpeed(a, view);
  $('cursorInfo').textContent = `${fmtDT(p[0])} · ${kmh.toFixed(1)} km/h${p[4] != null ? ' · ' + p[4] + ' m' : ''} · ±${p[3] ?? '?'} m`;
  if (fromUser && $('optFollow').checked && !map.getBounds().pad(-0.15).contains(curMarker.getLatLng())) map.panTo(curMarker.getLatLng());
}
$('cur').oninput = e => setCursor(selA + (selB - selA) * (+e.target.value / 1000), true);

let playing = false, lastFrame = 0;
function frame(ts) {
  if (!playing) return;
  const dt = lastFrame ? ts - lastFrame : 0; lastFrame = ts;
  let t = curT + dt * (+$('playSpeed').value);
  // skip long gaps quickly
  const i = lowerBound(t);
  if (i < pts.length && pts[i][0] - t > ((+$('optGap').value || 5) * 60000)) t = pts[i][0];
  if (t >= selB) { t = selB; togglePlay(false); }
  setCursor(t, true);
  requestAnimationFrame(frame);
}
function togglePlay(on) {
  playing = on ?? !playing;
  $('playBtn').textContent = playing ? '❚❚ Pause' : '▶ Play';
  if (playing) { if (curT >= selB) curT = selA; lastFrame = 0; requestAnimationFrame(frame); }
}
$('playBtn').onclick = () => togglePlay();

// ---------- options ----------
['optSpeed', 'optDots', 'optGap', 'optVmax'].forEach(id => $(id).onchange = () => { drawLegend(); render(false); });
$('optAcc').onchange = refilter;
['optJumps', 'optPhantom', 'optPhSpeed', 'optPhAcc'].forEach(id => $(id).onchange = refilter);
$('optsBtn').onclick = () => $('main').classList.toggle('showopts');
if (matchMedia('(max-width:760px)').matches) $('optsBtn').style.display = '';

$('fileList').innerHTML = FILES.length ? FILES.map((f, i) =>
  `<label class="file"><input type="checkbox" data-f="${i}" checked><span>${f.name.replace(/</g, '&lt;')}<br><small>${f.points} pts · ${(f.size/1024).toFixed(1)} KB</small></span></label>`
).join('') : '<div style="color:var(--dim)">No kposition* files found in PgmData.</div>';
document.querySelectorAll('[data-f]').forEach(c => c.onchange = () => { fileOn[+c.dataset.f] = c.checked; refilter(); });

addEventListener('resize', () => { map.invalidateSize(); drawHist(); drawSel(); setCursor(curT, false); });

// ---------- start: show the most recent day ----------
drawLegend();
refilter();
if (days.length) showDay(days[days.length - 1]);
else if (!ALL.length) $('rangeText').textContent = 'No data yet - put kposition*.csv files in PgmData';
</script>
</body>
</html>
