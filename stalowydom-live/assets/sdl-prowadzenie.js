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
  function start() { document.querySelectorAll('.sdl-prow').forEach(init); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
