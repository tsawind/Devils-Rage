{{-- 18 Dec (Tsa): a planet's scans of one raw over time: how its hot spots drained and grew
     back, and (where the heads clearly tie the scan to EVE's map) where the corp extracted. --}}
<section class="pane" id="pane-history" aria-label="Scan history">
  <section class="card">
    <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
      <b>Scan history</b>
      <select id="hist-pick" style="min-width:280px"><option value="">Loading…</option></select>
      <span class="muted small" id="hist-said"></span>
    </div>
    <p class="muted small" style="margin:6px 0 0">Every scan of 80 %+ (the newest of each day), lined up with the newest one. Hot spots are circled; the table shows how hot each spot read on each date. Red on the change map: cooler than the date before; green: warmer.</p>
    <div id="hist-maps" style="display:flex;flex-wrap:wrap;gap:12px;margin-top:10px"></div>
    <div id="hist-table" style="margin-top:12px;overflow-x:auto"></div>
    <p class="muted small" id="hist-tie" style="margin-bottom:0"></p>
  </section>
</section>
<script>
(() => {
  const pick = document.getElementById('hist-pick');
  if (!pick) return;
  const said = document.getElementById('hist-said');
  const maps = document.getElementById('hist-maps');
  const table = document.getElementById('hist-table');
  const tieNote = document.getElementById('hist-tie');
  const url = @json(route('devilsrage.pi.history'));
  let loaded = false;
  const heatColour = (h) => {
    // Blue (0.2) → green → yellow → red → white (1), like EVE's scan colours.
    const stops = [[0, [20, 30, 60]], [0.2, [40, 80, 220]], [0.4, [40, 200, 80]], [0.6, [240, 220, 40]], [0.8, [230, 50, 40]], [1, [255, 255, 255]]];
    for (let i = 1; i < stops.length; i++) {
      if (h <= stops[i][0]) {
        const [a, ca] = stops[i - 1], [b, cb] = stops[i], t = (h - a) / (b - a);
        return ca.map((v, k) => Math.round(v + (cb[k] - v) * t));
      }
    }
    return [255, 255, 255];
  };
  const decode = (b64) => Uint8Array.from(atob(b64), (c) => c.charCodeAt(0));
  const draw = (title, sub, paint, marks) => {
    const box = document.createElement('div');
    const cv = document.createElement('canvas');
    cv.width = 360; cv.height = 180;
    cv.style.cssText = 'width:360px;height:180px;border-radius:6px;background:#111;display:block';
    const ctx = cv.getContext('2d');
    const img = ctx.createImageData(360, 180);
    for (let i = 0; i < 360 * 180; i++) {
      const c = paint(i);
      img.data.set(c ? [c[0], c[1], c[2], 255] : [17, 17, 17, 255], i * 4);
    }
    ctx.putImageData(img, 0, 0);
    for (const m of marks || []) {
      ctx.beginPath();
      ctx.strokeStyle = m.colour; ctx.lineWidth = m.width || 1.5;
      ctx.arc(m.col + 0.5, m.row + 0.5, m.r || 5, 0, Math.PI * 2);
      ctx.stroke();
      if (m.label) { ctx.fillStyle = m.colour; ctx.font = '10px sans-serif'; ctx.fillText(m.label, m.col + 7, m.row + 3); }
    }
    box.innerHTML = '<div class="small"><b>' + title + '</b> <span class="muted">' + sub + '</span></div>';
    box.appendChild(cv);
    maps.appendChild(box);
  };
  const show = async () => {
    const [planet, resource] = pick.value.split('|');
    if (!planet) return;
    said.textContent = 'Lining the scans up… (the first time takes a few seconds)';
    maps.innerHTML = ''; table.innerHTML = ''; tieNote.textContent = '';
    const r = await fetch(url + '?planet=' + planet + '&resource=' + encodeURIComponent(resource), { headers: { Accept: 'application/json' } }).then((x) => x.json()).catch(() => null);
    if (!r || !r.dates || !r.dates.length) { said.textContent = 'No scans to show.'; return; }
    said.textContent = r.name + ' · ' + r.resource + ': ' + r.dates.length + ' date' + (r.dates.length === 1 ? '' : 's');
    const grids = r.dates.map((d) => decode(d.cells));
    const label = (i) => String.fromCharCode(65 + i);
    const placeMarks = (r.places || []).map((p, i) => ({ row: p.row, col: p.col, colour: '#fff', label: label(i), r: 6 }));
    r.dates.forEach((d, k) => {
      const g = grids[k];
      const line = k === 0 ? 'newest' : 'lined up ' + (d.line.mirrored ? 'mirrored, ' : '') + d.line.shift + '° (fit ' + d.line.corr.toFixed(2) + (d.line.corr - d.line.next < 0.15 ? ', unsure' : '') + ')';
      const marks = placeMarks.slice();
      if (k === 0 && r.tie_clear) {
        for (const h of r.heads_now || []) marks.push({ row: h.row, col: h.col, colour: '#00e5ff', r: 2, width: 1 });
      }
      draw(d.day, Math.round(d.coverage * 100) + '% · ' + line, (i) => (g[i] ? heatColour((g[i] - 1) / 250) : null), marks);
      if (k + 1 < r.dates.length) {
        const older = grids[k + 1];
        draw(r.dates[k + 1].day + ' → ' + d.day, 'change', (i) => {
          if (!g[i] || !older[i]) return null;
          const dh = (g[i] - older[i]) / 250;
          const a = Math.min(1, Math.abs(dh) / 0.4);
          return dh < 0 ? [Math.round(40 + 215 * a), 40, 40] : [40, Math.round(40 + 200 * a), 60];
        }, placeMarks);
      }
    });
    // Table: each spot's heat on each date (newest first).
    let html = '<table class="opt-table small"><tr><th>Spot</th>' + r.dates.map((d) => '<th>' + d.day.slice(5) + '</th>').join('') + '<th>Change</th></tr>';
    (r.places || []).forEach((p, i) => {
      const hs = p.heat;
      const first = [...hs].reverse().find((h) => h !== null), last = hs.find((h) => h !== null);
      const change = first != null && last != null ? Math.round((last - first) * 100) : null;
      html += '<tr><td>' + label(i) + '</td>' + hs.map((h) => '<td>' + (h === null ? '·' : Math.round(h * 100)) + '</td>').join('') + '<td style="color:' + (change < -10 ? 'var(--bad,#e55)' : change > 10 ? 'var(--ok,#5c5)' : 'inherit') + '">' + (change === null ? '' : (change > 0 ? '+' : '') + change) + '</td></tr>';
    });
    table.innerHTML = html + '</table>';
    if (r.tie) {
      tieNote.textContent = r.tie_clear
        ? 'Corp extractor heads (cyan dots, now) tie this scan to EVE’s map: ' + (r.tie.mirrored ? 'mirrored, ' : '') + r.tie.shift + '° (clear: ' + r.tie.z + ' vs ' + r.tie.next_z + '). ' + (r.programs || []).length + ' programs in the last 180 days.'
        : 'Where the corp’s heads sit on this scan isn’t clear yet (' + r.tie.z + ' vs ' + r.tie.next_z + ' from ' + r.tie.heads + ' heads), so they aren’t drawn.';
    }
  };
  const load = async () => {
    if (loaded) return;
    loaded = true;
    const r = await fetch(url, { headers: { Accept: 'application/json' } }).then((x) => x.json()).catch(() => null);
    const list = (r && r.list || []).filter((x) => x.days >= 1);
    pick.innerHTML = '<option value="">Pick a planet and raw…</option>' + list.map((x) => '<option value="' + x.planet + '|' + x.resource.replace(/"/g, '&quot;') + '">' + x.name + ' · ' + x.resource + ' (' + x.days + ' date' + (x.days === 1 ? '' : 's') + ')</option>').join('');
  };
  pick.addEventListener('change', show);
  document.querySelector('[data-tab="history"]').addEventListener('click', load);
  if (location.hash === '#history') load();
})();
</script>
