/* [sdl_plan] – „Prowadzenie pompy”: moc i częstotliwość sprężarki z ostatnich 12 h (odczyty co 5 min) */
(function () {
  var nf = function (v, d) { return v == null || isNaN(v) ? '–' : Number(v).toLocaleString('pl-PL', { minimumFractionDigits: d, maximumFractionDigits: d }); };
  function get(url, tries) {
    return fetch(url, { credentials: 'omit' }).then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
      .catch(function (e) { if ((tries || 0) >= 2) throw e; return new Promise(function (res) { setTimeout(res, 800); }).then(function () { return get(url, (tries || 0) + 1); }); });
  }
  function pts(a, k) { return (a || []).map(function (p) { return { x: p[0] * 1000, y: p[1] * (k || 1) }; }); }
  function init(root) {
    var cv = root.querySelector('[data-prow="chart"]'); if (!cv || typeof Chart === 'undefined' || typeof SDLPROW === 'undefined') return;
    get(SDLPROW.url).then(function (H) {
      var xs = [].concat(H.power || [], H.hz || []).map(function (p) { return p[0] * 1000; });
      if (!xs.length) return;
      var x0 = Math.min.apply(null, xs), x1 = Math.max.apply(null, xs), grid = 'rgba(255,255,255,.06)', tick = '#9aa7b4';
      var fmt = function (ms) { return new Date(ms).toLocaleTimeString('pl-PL', { hour: '2-digit', minute: '2-digit' }); };
      new Chart(cv, {
        type: 'line',
        data: { datasets: [
          { label: 'Moc pobierana [kW]', data: pts(H.power, 0.001), borderColor: '#ff9830', backgroundColor: 'rgba(255,152,48,.15)', fill: true, borderWidth: 2, pointRadius: 0, tension: 0.2, yAxisID: 'y' },
          { label: 'Częstotliwość sprężarki [Hz] (prawa oś)', data: pts(H.hz), borderColor: '#5794f2', borderWidth: 2, pointRadius: 0, stepped: true, yAxisID: 'y2' }
        ] },
        options: {
          responsive: true, maintainAspectRatio: false, animation: false, spanGaps: true,
          interaction: { mode: 'index', intersect: false },
          scales: {
            x: { type: 'linear', min: x0, max: x1, ticks: { color: tick, maxTicksLimit: 8, callback: function (v) { return fmt(v); } }, grid: { color: grid } },
            y: { position: 'left', min: 0, suggestedMax: 3.5, title: { display: true, text: 'Moc [kW]', color: tick }, ticks: { color: tick }, grid: { color: grid } },
            y2: { position: 'right', min: 0, suggestedMax: 80, title: { display: true, text: 'Sprężarka [Hz]', color: tick }, ticks: { color: tick }, grid: { drawOnChartArea: false } }
          },
          plugins: {
            legend: { position: 'bottom', labels: { color: '#e6edf3', boxWidth: 12, boxHeight: 12, padding: 14 } },
            tooltip: { callbacks: {
              title: function (it) { return it.length ? fmt(it[0].parsed.x) : ''; },
              label: function (c) { return c.datasetIndex === 0 ? ' Moc: ' + nf(c.parsed.y, 2) + ' kW' : ' Sprężarka: ' + nf(c.parsed.y, 0) + ' Hz'; }
            } }
          }
        }
      });
    }).catch(function () {});
  }
  function initCurve(root) {
    var cv = root.querySelector('[data-prow="curve"]'); if (!cv || typeof Chart === 'undefined' || typeof SDLPROW === 'undefined' || !SDLPROW.curve) return;
    var K = SDLPROW.curve, sh = +K.shift || 0, st = +K.start || 0, sp = +K.stop || 0;
    var line = K.pts.map(function (p) { return { x: +p[0], y: +p[1] + sh }; });
    var ext = [{ x: -25, y: line[0].y }].concat(line).concat([{ x: 15, y: line[line.length - 1].y }]);
    var up = ext.map(function (p) { return { x: p.x, y: p.y + sp }; }), lo = ext.map(function (p) { return { x: p.x, y: p.y - st }; });
    var grid = 'rgba(255,255,255,.06)', tick = '#9aa7b4';
    var ds = [
      { label: 'Stop (krzywa + ' + sp + ' K)', data: up, borderColor: 'rgba(255,152,48,.45)', borderDash: [5, 4], borderWidth: 1, pointRadius: 0, fill: '+1', backgroundColor: 'rgba(255,152,48,.08)' },
      { label: 'Start (krzywa − ' + st + ' K)', data: lo, borderColor: 'rgba(87,148,242,.55)', borderDash: [5, 4], borderWidth: 1, pointRadius: 0, fill: false },
      { label: 'Krzywa grzewcza', data: ext, borderColor: '#ff9830', borderWidth: 2.5, pointRadius: ext.map(function (p, i) { return i === 0 || i === ext.length - 1 ? 0 : 4; }), pointBackgroundColor: '#ff9830', fill: false },
      { label: 'Zadana – ostatnie 48 h', data: [], showLine: false, pointRadius: 2, pointBackgroundColor: 'rgba(230,237,243,.35)', borderColor: 'rgba(230,237,243,.35)' },
      { label: 'Teraz', data: [], showLine: false, pointRadius: 7, pointBackgroundColor: '#6ee79a', borderColor: '#0d1117', borderWidth: 2 }
    ];
    var ch = new Chart(cv, {
      type: 'line', data: { datasets: ds },
      options: {
        responsive: true, maintainAspectRatio: false, animation: false, parsing: false,
        scales: {
          x: { type: 'linear', min: -25, max: 15, title: { display: true, text: 'Temperatura na zewnątrz [°C]', color: tick }, ticks: { color: tick, stepSize: 5 }, grid: { color: grid } },
          y: { min: 25, max: 50, title: { display: true, text: 'Woda w zbiorniku [°C]', color: tick }, ticks: { color: tick }, grid: { color: grid } }
        },
        plugins: {
          legend: { position: 'bottom', labels: { color: '#e6edf3', boxWidth: 12, boxHeight: 12, padding: 12, filter: function (i) { return i.datasetIndex !== 1 || true; } } },
          tooltip: { callbacks: { label: function (c) { return ' ' + c.dataset.label + ': ' + nf(c.parsed.x, 1) + ' °C → ' + nf(c.parsed.y, 1) + ' °C'; } } }
        }
      }
    });
    if (!SDLPROW.curveUrl) return;
    get(SDLPROW.curveUrl).then(function (H) {
      var o = H.outdoor || [], s = H.setpoint || [], j = 0, pts = [];
      s.forEach(function (p) {
        if (p[1] == null || p[1] >= 46) return;
        while (j < o.length - 1 && Math.abs(o[j + 1][0] - p[0]) <= Math.abs(o[j][0] - p[0])) j++;
        if (o[j] && Math.abs(o[j][0] - p[0]) < 900 && o[j][1] != null) pts.push({ x: +o[j][1], y: +p[1] });
      });
      ds[3].data = pts; if (pts.length) ds[4].data = [pts[pts.length - 1]];
      ch.update();
    }).catch(function () {});
  }
  function start() { document.querySelectorAll('.sdl-prow').forEach(function (r) { init(r); initCurve(r); }); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
