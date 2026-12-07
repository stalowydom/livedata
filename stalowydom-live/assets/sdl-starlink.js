/* [sdl_starlink] – opóźnienie, pobór prądu i przerwy w łączności (48 h / 7 dni / 30 dni) */
(function () {
  var nf = function (v, d) { return v == null || isNaN(v) ? '–' : Number(v).toLocaleString('pl-PL', { minimumFractionDigits: d, maximumFractionDigits: d }); };
  function get(url, tries) {
    return fetch(url, { credentials: 'omit' }).then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
      .catch(function (e) { if ((tries || 0) >= 2) throw e; return new Promise(function (res) { setTimeout(res, 800); }).then(function () { return get(url, (tries || 0) + 1); }); });
  }
  function pts(a) { return (a || []).map(function (p) { return { x: p[0] * 1000, y: p[1] }; }); }
  /* przerwa w kubełku = licznik przerw wzrósł względem poprzedniego kubełka (spadek = licznik wyzerowany, pomijamy) */
  function outages(a) {
    var out = [];
    for (var i = 1; i < (a || []).length; i++) if (a[i][1] > a[i - 1][1] + 0.001) out.push({ x: a[i][0] * 1000, y: 1 });
    return out;
  }
  function init(root) {
    var cv = root.querySelector('[data-sl="chart"]'); if (!cv || typeof Chart === 'undefined') return;
    var base = root.getAttribute('data-sl-url'), chart = null, grid = 'rgba(255,255,255,.06)', tick = '#9aa7b4';
    function load(range) {
      var url = base + (base.indexOf('?') < 0 ? '?' : '&') + 'device=starlink&metrics=ping,power,outages&range=' + range;
      get(url).then(function (S) {
        var xs = [].concat(S.ping || [], S.power || []).map(function (p) { return p[0] * 1000; });
        if (!xs.length) return;
        var x0 = Math.min.apply(null, xs), x1 = Math.max.apply(null, xs);
        var fmt = function (ms) { return new Date(ms).toLocaleString('pl-PL', range === '48h' ? { weekday: 'short', hour: '2-digit', minute: '2-digit' } : { day: 'numeric', month: 'numeric' }); };
        if (chart) chart.destroy();
        chart = new Chart(cv, {
          data: { datasets: [
            { type: 'bar', label: 'Przerwa w łączności', data: outages(S.outages), backgroundColor: 'rgba(239,68,68,.75)', barThickness: 3, yAxisID: 'yo' },
            { type: 'line', label: 'Ping [ms]', data: pts(S.ping), borderColor: '#f97316', borderWidth: 1.6, pointRadius: 0, tension: 0.2, yAxisID: 'y' },
            { type: 'line', label: 'Pobór prądu [W] (prawa oś)', data: pts(S.power), borderColor: '#eab308', borderWidth: 1.6, pointRadius: 0, tension: 0.2, yAxisID: 'y2' }
          ] },
          options: {
            responsive: true, maintainAspectRatio: false, animation: false, spanGaps: false,
            interaction: { mode: 'nearest', axis: 'x', intersect: false },
            scales: {
              x: { type: 'linear', min: x0, max: x1, ticks: { color: tick, maxTicksLimit: 7, callback: function (v) { return fmt(v); } }, grid: { color: grid } },
              y: { position: 'left', beginAtZero: true, suggestedMax: 50, title: { display: true, text: 'Ping [ms]', color: tick }, ticks: { color: tick }, grid: { color: grid } },
              y2: { position: 'right', beginAtZero: true, suggestedMax: 40, title: { display: true, text: 'Pobór [W]', color: tick }, ticks: { color: tick }, grid: { drawOnChartArea: false } },
              yo: { display: false, min: 0, max: 1 }
            },
            plugins: {
              legend: { position: 'bottom', labels: { color: '#e6edf3', boxWidth: 12, boxHeight: 12, padding: 14 } },
              tooltip: { callbacks: {
                title: function (it) { return it.length ? new Date(it[0].parsed.x).toLocaleString('pl-PL', { weekday: 'short', day: 'numeric', month: 'numeric', hour: '2-digit', minute: '2-digit' }) : ''; },
                label: function (c) {
                  if (c.dataset.yAxisID === 'yo') return ' przerwa w łączności';
                  return c.dataset.yAxisID === 'y' ? ' ping: ' + nf(c.parsed.y, 0) + ' ms' : ' pobór: ' + nf(c.parsed.y, 1) + ' W';
                }
              } }
            }
          }
        });
      }).catch(function () {});
    }
    root.querySelectorAll('[data-sl-range]').forEach(function (b) {
      b.addEventListener('click', function () {
        root.querySelectorAll('[data-sl-range]').forEach(function (x) { x.classList.toggle('on', x === b); });
        load(b.getAttribute('data-sl-range'));
      });
    });
    load('48h');
  }
  function start() { document.querySelectorAll('.sdl-sl-chart').forEach(init); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
