(function () {
  'use strict';
  var C = { accent: '#f97316', grid: '#334150', tick: '#9aa5b1', top: '#ef4444', mid: '#f97316', bot: '#3b82f6', supply: '#e5e7eb', cwu: '#38bdf8', rest: '#7c8794' };
  var nf = function (v, d) { return v == null || isNaN(v) ? '–' : Number(v).toLocaleString('pl-PL', { minimumFractionDigits: d, maximumFractionDigits: d }); };
  /* Hosting odrzuca (500/403) wiele równoczesnych zapytań – najwyżej 2 naraz i do 3 prób z odstępem. */
  var queue = [], active = 0;
  var pump = function () {
    while (active < 2 && queue.length) {
      var job = queue.shift(); active++;
      job().then(function () { active--; pump(); }, function () { active--; pump(); });
    }
  };
  var once = function (path) { return fetch(SDL.api + path, { credentials: 'omit' }).then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); }); };
  var get = function (path) {
    return new Promise(function (resolve, reject) {
      var tries = 0;
      var run = function () {
        return once(path).then(resolve, function (e) {
          if (++tries >= 3) { reject(e); return; }
          setTimeout(function () { queue.push(run); pump(); }, 600 * tries);
        });
      };
      queue.push(run); pump();
    });
  };

  var MONTHS = ['styczeń', 'luty', 'marzec', 'kwiecień', 'maj', 'czerwiec', 'lipiec', 'sierpień', 'wrzesień', 'październik', 'listopad', 'grudzień'];
  function monthSums(rows) {
    var now = new Date(), cy = now.getFullYear(), cm = now.getMonth();
    var py = cm === 0 ? cy - 1 : cy, pm = cm === 0 ? 11 : cm - 1;
    var key = function (y, m) { return y + '-' + String(m + 1).padStart(2, '0'); };
    var sum = function (k) { var f = rows.filter(function (x) { return x[0].slice(0, 7) === k; }); return f.length ? f.reduce(function (a, x) { return a + x[1]; }, 0) : null; };
    return { cur: sum(key(cy, cm)), prev: sum(key(py, pm)), curName: MONTHS[cm], prevName: MONTHS[pm] };
  }

  function tempColor(t) {
    if (t == null) return '#3a4654';
    var stops = [[20, [59, 130, 246]], [35, [234, 179, 8]], [45, [249, 115, 22]], [55, [239, 68, 68]]];
    if (t <= stops[0][0]) return 'rgb(' + stops[0][1] + ')';
    for (var i = 1; i < stops.length; i++) {
      if (t <= stops[i][0]) {
        var a = stops[i - 1], b = stops[i], k = (t - a[0]) / (b[0] - a[0]);
        return 'rgb(' + a[1].map(function (c, j) { return Math.round(c + (b[1][j] - c) * k); }).join(',') + ')';
      }
    }
    return 'rgb(' + stops[stops.length - 1][1] + ')';
  }

  function label(ts, range) {
    var d = new Date(ts * 1000);
    return range === '24h'
      ? d.toLocaleTimeString('pl-PL', { hour: '2-digit', minute: '2-digit' })
      : d.toLocaleDateString('pl-PL', { day: '2-digit', month: '2-digit' }) + (range === '7d' ? ' ' + d.toLocaleTimeString('pl-PL', { hour: '2-digit' }) + ':00' : '');
  }

  function baseOpts(unit) {
    return {
      responsive: true, maintainAspectRatio: false, animation: { duration: 400 },
      interaction: { mode: 'index', intersect: false },
      plugins: { legend: { display: false }, tooltip: { callbacks: { label: function (c) { return ' ' + (c.dataset.label ? c.dataset.label + ': ' : '') + nf(c.parsed.y, 1) + ' ' + unit; } } } },
      scales: {
        x: { grid: { display: false }, ticks: { color: C.tick, maxTicksLimit: 8, maxRotation: 0 } },
        y: { grid: { color: C.grid }, afterFit: function (s) { s.width = 62; }, ticks: { color: C.tick, callback: function (v) { return v + ' ' + unit; } } }
      }
    };
  }

  var labelPlugin = {
    id: 'sdlLabels',
    afterDatasetsDraw: function (chart) {
      var ctx = chart.ctx;
      chart.data.datasets.forEach(function (ds, i) {
        var cfg = ds.sdlLabels; if (!cfg) return;
        var meta = chart.getDatasetMeta(i); if (meta.hidden) return;
        if (cfg.totals) { /* suma nad słupkiem złożonym */
          var n0 = meta.data.length; if (!n0) return;
          var sz = chart.chartArea.width / n0 < 22 ? 0 : chart.chartArea.width / n0 < 34 ? 10 : 12; if (!sz) return;
          ctx.save(); ctx.font = '600 ' + sz + 'px ' + Chart.defaults.font.family; ctx.fillStyle = '#e5e7eb'; ctx.textAlign = 'center'; ctx.textBaseline = 'bottom';
          cfg.totals.forEach(function (tv, j) {
            if (tv == null) return;
            var top = Infinity, x = meta.data[j].x;
            chart.data.datasets.forEach(function (d2, k) { var m2 = chart.getDatasetMeta(k); if (!m2.hidden && d2.data[j] > 0 && m2.data[j]) top = Math.min(top, m2.data[j].y); });
            if (top !== Infinity) ctx.fillText(nf(tv, cfg.d), x, top - 6);
          });
          ctx.restore(); return;
        }
        var n = meta.data.length; if (!n) return;
        var step = chart.chartArea.width / n;
        var size = step < 22 ? 0 : step < 34 ? 10 : 12;
        if (!size) return;
        ctx.save();
        ctx.font = '600 ' + size + 'px ' + Chart.defaults.font.family;
        ctx.fillStyle = '#e5e7eb'; ctx.textAlign = 'center';
        meta.data.forEach(function (el, j) {
          var v = ds.data[j]; if (v == null || isNaN(v)) return;
          var below = cfg.pos === 'below';
          ctx.textBaseline = below ? 'top' : 'bottom';
          ctx.fillText(nf(v, cfg.d) + cfg.unit, el.x, el.y + (below ? 6 : -6));
        });
        ctx.restore();
      });
    }
  };

  function init(root) {
    var device = root.getAttribute('data-sdl-device');
    var charts = {};
    var range = '24h';
    var $ = function (s) { return root.querySelector(s); };
    var setK = function (k, v) { var el = $('[data-k="' + k + '"]'); if (el) el.textContent = v; };

    function loadLatest() {
      return get('latest?device=' + device).then(function (d) {
        var v = d.values || {};
        var txt = $('.sdl-status-text');
        if (!d.ts) { txt.textContent = 'Brak danych – czekam na pierwszy odczyt z Home Assistant'; return; }
        var ageMin = (Date.now() / 1000 - d.ts) / 60;
        var time = new Date(d.ts * 1000).toLocaleTimeString('pl-PL', { hour: '2-digit', minute: '2-digit' });
        root.classList.toggle('is-live', ageMin < 20);
        txt.textContent = ageMin < 20 ? 'Na żywo · ostatni odczyt ' + time : 'Ostatni odczyt ' + new Date(d.ts * 1000).toLocaleString('pl-PL');
        setK('today', nf(d.today_kwh, 1));
        setK('today_split', d.today_co != null && d.today_cwu != null ? 'CO ' + nf(d.today_co, 1) + ' · CWU ' + nf(d.today_cwu, 1) + ' kWh' : '');
        if (v.power != null) {
          if (v.power >= 1000) { setK('power', nf(v.power / 1000, 2)); setK('power_unit', 'kW'); }
          else { setK('power', nf(v.power, 0)); setK('power_unit', 'W'); }
        }
        if (d.today_standby != null) {
          if (d.today_standby >= 1) { setK('standby', nf(d.today_standby, 2)); setK('standby_unit', 'kWh'); }
          else { setK('standby', nf(d.today_standby * 1000, 0)); setK('standby_unit', 'Wh'); }
        }
        setK('circ', nf(v.circ_starts, 0));
        /* tryb pracy i harmonogram (Heiko) */
        if (v.mode != null) {
          var mn = { 0: 'Postój', 1: 'Grzanie CWU', 2: 'Ogrzewanie (CO)' }[Math.round(v.mode)] || '–';
          var me = $('[data-k="mode_now"]');
          if (me) { me.textContent = mn; me.className = 'sdl-mode-val sdl-mode-m' + Math.round(v.mode); }
        }
        if (v.hz != null) setK('hz', nf(v.hz, 0));
        if (v.sel_mode != null) setK('mode_sel', ['Ogrzewanie (CO)', 'Auto (CO + CWU)', 'Tylko CWU', 'Chłodzenie'][Math.round(v.sel_mode)] || '–');
        if (v.sched_on != null) {
          var hm = function (m) { m = Math.round(m); return Math.floor(m / 60) + ':' + ('0' + (m % 60)).slice(-2); };
          var st = { 0: 'wyłączony', 1: 'wg harmonogramu', 2: 'czeka na grzanie CWU', 3: 'grzeje CWU, potem ogrzewanie' }[Math.round(v.sched_status)];
          setK('sched', v.sched_on ? 'Włączony' + (st && v.sched_status > 0 ? ' · ' + st : '') : 'Wyłączony');
          setK('sched_sub', v.sched_on && v.auto_from != null && v.co_from != null ? 'Auto (CO + CWU) od ' + hm(v.auto_from) + ' · tylko ogrzewanie od ' + hm(v.co_from) : '');
        }
        if (v.run_h != null) {
          var rm = Math.round(v.run_h * 60), rel = $('[data-k="run"]');
          if (rel) rel.innerHTML = rm < 60 ? rm + ' <small>min</small>' : Math.floor(rm / 60) + ' <small>h</small> ' + (rm % 60) + ' <small>min</small>';
        }
        setK('st_today', nf(v.starts, 0));
        setK('st_today_sub', v.starts_co != null ? 'CO ' + nf(v.starts_co, 0) + ' · CWU ' + nf(v.starts_cwu, 0) : '');
        setK('st_yday', nf(d.starts_yday, 0));
        setK('st_yday_sub', d.starts_co_yday != null ? 'CO ' + nf(d.starts_co_yday, 0) + ' · CWU ' + nf(d.starts_cwu_yday, 0) : '');
        if (v.outdoor != null && v.wind != null) {
          /* temperatura odczuwalna (wind chill, Environment Canada) – ma sens przy T ≤ 10 °C i wietrze > 4,8 km/h */
          var fl = v.outdoor <= 10 && v.wind > 4.8 ? 13.12 + 0.6215 * v.outdoor - 11.37 * Math.pow(v.wind, 0.16) + 0.3965 * v.outdoor * Math.pow(v.wind, 0.16) : v.outdoor;
          setK('feels', 'odczuwalna ' + nf(fl, 1) + ' °C · wiatr ' + nf(v.wind, 0) + ' km/h');
        }
        setK('st_week', nf(d.starts_week_avg, 1));
        /* tendencje: strzałka tylko przy wyraźnej zmianie; kolor wg znaczenia (więcej prądu/startów = pomarańczowy) */
        var TR = d.trend || {};
        var arrow = function (key, html, cls, tip) { var el = $('[data-t="' + key + '"]'); if (!el) return; el.innerHTML = html || ''; el.className = 'sdl-trend' + (cls ? ' ' + cls : ''); if (tip && html) { el.setAttribute('data-tip', tip); el.setAttribute('tabindex', '0'); el.setAttribute('aria-label', el.textContent + '. ' + tip); } else { el.removeAttribute('data-tip'); el.removeAttribute('tabindex'); el.removeAttribute('aria-label'); } };
        var pct = function (a, b) { return b ? (a - b) / b * 100 : null; };
        var rel = function (key, pair, thr, unit, dec, label) {
          if (!pair || pair[0] == null || pair[1] == null) return arrow(key, '');
          var p = pct(pair[0], pair[1]); if (p == null || Math.abs(p) < thr) return arrow(key, '');
          arrow(key, (p > 0 ? '▲ ' : '▼ ') + nf(Math.abs(p), 0) + ' %', p > 0 ? 'is-up' : 'is-down', label + nf(pair[1], dec) + (unit ? ' ' + unit : ''));
        };
        rel('today_kwh', TR.today_kwh, 5, 'kWh', 1, 'Wczoraj o tej porze: ');
        rel('run_h', TR.run_h, 8, 'h', 1, 'Wczoraj o tej porze: ');
        rel('st_week', TR.st_week, 10, 'startu na dobę', 1, 'Poprzedni tydzień: ');
        if (TR.starts && TR.starts[0] != null && TR.starts[1] != null && Math.abs(TR.starts[0] - TR.starts[1]) >= 2) {
          var ds = TR.starts[0] - TR.starts[1];
          arrow('starts', (ds > 0 ? '▲ ' : '▼ ') + Math.abs(Math.round(ds)), ds > 0 ? 'is-up' : 'is-down', 'Wczoraj o tej porze: ' + nf(TR.starts[1], 0) + ' startów');
        } else arrow('starts', '');
        if (TR.yday_kpd) {
          var pk = pct(TR.yday_kpd[0], TR.yday_kpd[1]);
          if (pk != null && Math.abs(pk) >= 4) arrow('yday_kpd', (pk > 0 ? '▲ ' : '▼ ') + nf(Math.abs(pk), 0) + ' % <small>na stopień</small>', pk > 0 ? 'is-up' : 'is-down',
            'Zużycie na stopień różnicy (20 °C − śr. temp. zewn.): wczoraj ' + nf(TR.yday_kpd[0], 2) + ' kWh/K przy ' + nf(TR.yday_kpd[2], 1) + ' °C, przedwczoraj ' + nf(TR.yday_kpd[1], 2) + ' kWh/K przy ' + nf(TR.yday_kpd[3], 1) + ' °C');
          else arrow('yday_kpd', '');
        }
        if (TR.outdoor && TR.outdoor[0] != null && TR.outdoor[1] != null && Math.abs(TR.outdoor[0] - TR.outdoor[1]) >= 0.5) {
          var dt = TR.outdoor[0] - TR.outdoor[1];
          arrow('outdoor', (dt > 0 ? '▲ ' : '▼ ') + nf(Math.abs(dt), 1) + ' K <small>/ 3 h</small>', 'is-neutral', '3 godziny temu: ' + nf(TR.outdoor[1], 1) + ' °C');
        } else arrow('outdoor', '');
        setK('st_month', nf(d.starts_month_avg, 1));
        (d.months || []).forEach(function (m, j) {
          var nm = new Date(m[0] + '-15T12:00:00').toLocaleDateString('pl-PL', { month: 'long' });
          setK('m' + j + '_name', nm.charAt(0).toUpperCase() + nm.slice(1) + (j === 0 ? ' (do dziś)' : ''));
          setK('m' + j, nf(m[1], 0));
          var yy = +m[0].slice(0, 4), mo = +m[0].slice(5, 7), now = new Date();
          var nd = j === 0 ? now.getDate() : new Date(yy, mo, 0).getDate();
          setK('m' + j + '_sub', m[1] != null ? 'średnio ' + nf(m[1] / nd, 1) + ' kWh na dzień' : '');
          var nmc = nm.charAt(0).toUpperCase() + nm.slice(1);
          setK('r' + j + '_name', 'Praca sprężarki – ' + (j === 0 ? nm + ' (do dziś)' : nmc));
          var re = $('[data-k="r' + j + '"]');
          if (re) re.innerHTML = m[2] != null ? nf(Math.round(m[2]), 0) + ' <small>h</small>' : '–';
          setK('r' + j + '_sub', m[2] != null ? 'średnio ' + nf(m[2] / nd, 1) + ' h na dzień' : '');
        });
        setK('y_kwh', nf(d.year_kwh, 0));
        setK('y_starts', nf(d.year_starts, 0));
        setK('y_starts_avg', nf(d.year_starts_avg, 1));
        var yr = $('[data-k="y_run"]');
        if (yr && d.year_run_h != null) yr.innerHTML = nf(Math.round(d.year_run_h), 0) + ' <small>h</small>';
        setK('y_run_sub', d.year_run_h != null ? 'to ok. ' + nf(d.year_run_h / 24, 0) + ' pełnych dób pracy' : '');
        if (d.year_since && d.year_since.slice(5) !== '01-01') {
          var ylab = 'Od ' + new Date(d.year_since + 'T12:00:00').toLocaleDateString('pl-PL', { day: 'numeric', month: 'numeric' });
          ['y_label', 'y_label2', 'y_label3', 'y_label4'].forEach(function (k) { setK(k, ylab); });
        }
        setK('outdoor', nf(v.outdoor, 1));
        ['noel_top', 'noel_mid', 'noel_bot', 'supply'].forEach(function (m) {
          var t = root.querySelector('[data-t="' + m + '"]'); if (t) t.textContent = nf(v[m], 1);
          var stop = root.querySelector('[data-stop="' + m + '"]'); if (stop && v[m] != null) stop.setAttribute('stop-color', tempColor(v[m]));
        });
        root.classList.toggle('is-running', v.power != null && v.power > 300);
      });
    }

    function draw(key, cfg) {
      if (charts[key]) charts[key].destroy();
      charts[key] = new Chart(root.querySelector('[data-chart="' + key + '"]'), cfg);
    }

    function loadSeries() {
      return get('series?device=' + device + '&range=' + range + '&metrics=power,noel_top,noel_mid,noel_bot,supply').then(function (s) {
        var p = s.power || [];
        var o = baseOpts('kW');
        o.scales.y.beginAtZero = true;
        draw('power', { type: 'line', options: o, data: {
          labels: p.map(function (x) { return label(x[0], range); }),
          datasets: [{ data: p.map(function (x) { return x[1] / 1000; }), borderColor: C.accent, backgroundColor: 'rgba(249,115,22,.15)', fill: true, borderWidth: 2, pointRadius: 0, tension: .3 }]
        } });

        var times = {};
        ['noel_top', 'noel_mid', 'noel_bot', 'supply'].forEach(function (m) { (s[m] || []).forEach(function (x) { times[x[0]] = 1; }); });
        var ts = Object.keys(times).map(Number).sort(function (a, b) { return a - b; });
        var series = function (m) { var map = {}; (s[m] || []).forEach(function (x) { map[x[0]] = x[1]; }); return ts.map(function (t) { return map[t] != null ? map[t] : null; }); };
        var ds = function (m, name, color, dash) { return { label: name, data: series(m), borderColor: color, borderWidth: 2, pointRadius: 0, tension: .3, spanGaps: true, borderDash: dash || [] }; };
        draw('temps', { type: 'line', options: baseOpts('°C'), data: {
          labels: ts.map(function (t) { return label(t, range); }),
          datasets: [ds('noel_top', 'Góra', C.top), ds('noel_mid', 'Środek', C.mid), ds('noel_bot', 'Dół', C.bot), ds('supply', 'Zasilanie z PC', C.supply, [5, 4])]
        } });
      });
    }

    function loadDaily() {
      return Promise.all([
        get('daily?device=' + device + '&metric=energy_total&days=30'),
        get('daily?device=' + device + '&metric=outdoor&agg=stats&days=30'),
        get('daily?device=' + device + '&metric=energy_co&days=30').catch(function () { return []; }),
        get('daily?device=' + device + '&metric=energy_cwu&days=30').catch(function () { return []; }),
        get('seasons').catch(function () { return null; })
      ]).then(function (r) {
        var kwh = r[0].slice(), out = {}, co = {}, cwu = {};
        r[2].forEach(function (x) { co[x[0]] = x[1]; });
        r[3].forEach(function (x) { cwu[x[0]] = x[1]; });
        while (kwh.length && !kwh[0][1]) kwh.shift(); /* bez pustych dni na początku historii */
        r[1].forEach(function (x) { out[x[0]] = { avg: x[1], min: x[2], max: x[3] }; });
        var sum = kwh.reduce(function (a, x) { return a + x[1]; }, 0);
        var yd = new Date(); yd.setDate(yd.getDate() - 1);
        var ykey = yd.getFullYear() + '-' + String(yd.getMonth() + 1).padStart(2, '0') + '-' + String(yd.getDate()).padStart(2, '0');
        var yrow = kwh.filter(function (x) { return x[0] === ykey; })[0];
        setK('yesterday', yrow ? nf(yrow[1], 1) : '–');
        /* podział CO / CWU dnia – tylko gdy liczniki CO/CWU pokrywają (prawie) całe zużycie */
        var split = function (day, total) {
          var a = co[day], b = cwu[day];
          if (a == null || b == null || !total) return null;
          return (a + b) >= 0.95 * total ? { co: a, cwu: b } : null;
        };
        var ys = yrow ? split(ykey, yrow[1]) : null;
        setK('yesterday_split', ys ? 'CO ' + nf(ys.co, 1) + ' · CWU ' + nf(ys.cwu, 1) + ' kWh' : '');
        var days = kwh.map(function (x) { return x[0]; });
        var labels = days.map(function (d) { var p = d.split('-'); return p[2] + '.' + p[1]; });
        var tempLines = function (i) {
          var t = out[days[i]];
          return t ? [' Na zewnątrz: min ' + nf(t.min, 1) + ' °C · maks. ' + nf(t.max, 1) + ' °C'] : [];
        };
        var kwhLine = function (i) {
          var a = co[days[i]], b = cwu[days[i]], l = [' Zużycie: ' + nf(kwh[i][1], 1) + ' kWh'];
          if (a != null && b != null && (a + b) > 0) {
            l.push(' CO (ogrzewanie): ' + nf(a, 1) + ' kWh', ' CWU (ciepła woda): ' + nf(b, 1) + ' kWh');
            if (kwh[i][1] - a - b > 0.05) l.push(' Bez podziału: ' + nf(kwh[i][1] - a - b, 1) + ' kWh');
          }
          return l;
        };
        var vCo = days.map(function (d) { return co[d] != null && cwu[d] != null ? co[d] : null; });
        var vCwu = days.map(function (d) { return co[d] != null && cwu[d] != null ? cwu[d] : null; });
        var vRest = kwh.map(function (x, i) { return vCo[i] == null ? x[1] : Math.max(0, x[1] - vCo[i] - vCwu[i]); });

        var o = baseOpts('kWh');
        o.plugins.tooltip.callbacks.label = function (c) { return kwhLine(c.dataIndex); };
        o.plugins.tooltip.callbacks.afterLabel = function (c) { return tempLines(c.dataIndex); };
        o.plugins.tooltip.filter = function (item, idx, items) { return item === items[0]; };
        o.plugins.legend = { display: true, position: 'bottom', labels: { color: C.tick, boxWidth: 12, boxHeight: 12, padding: 14,
          filter: function (it, data) { return it.datasetIndex < 2 || data.datasets[2].data.some(function (v, i) { return v > 0.05 && vCo[i] == null; }); } } };
        o.scales.x.stacked = true;
        o.scales.y.stacked = true;
        o.scales.y.beginAtZero = true;
        o.layout = { padding: { top: 18 } };
        var bar = { maxBarThickness: 34, borderSkipped: false, borderRadius: 0 };
        draw('daily', { type: 'bar', options: o, data: {
          labels: labels,
          datasets: [
            Object.assign({ label: 'CO – ogrzewanie', data: vCo, backgroundColor: C.accent }, bar),
            Object.assign({ label: 'CWU – ciepła woda', data: vCwu, backgroundColor: C.cwu }, bar),
            Object.assign({ label: 'Przed podziałem na CO/CWU', data: vRest, backgroundColor: C.rest,
              sdlLabels: { totals: kwh.map(function (x) { return x[1]; }), d: 1 } }, bar)
          ]
        } });

        /* kWh na stopień: zużycie doby / (20 °C − średnia temperatura zewnętrzna), tylko doby ze średnią ≤ 12 °C (sezon grzewczy) */
        var KD_IN = 20, KD_MAX = 12, nd = new Date(), todayKey = nd.getFullYear() + '-' + String(nd.getMonth() + 1).padStart(2, '0') + '-' + String(nd.getDate()).padStart(2, '0');
        var kd = function (k, t) { return t != null && t <= KD_MAX && k > 0 ? k / (KD_IN - t) : null; };
        var vKd = days.map(function (d, i) { var t = out[d]; return d >= todayKey ? null : kd(kwh[i][1], t ? t.avg : null); });
        var vAvg = vKd.map(function (v, i) { var a = vKd.slice(Math.max(0, i - 6), i + 1).filter(function (x) { return x != null; }); return v == null || a.length < 3 ? null : a.reduce(function (s, x) { return s + x; }, 0) / a.length; });
        var ref = null, refName = '', se = r[4];
        if (se && se.points) {
          var cur = se.compare ? se.compare.new : null, by = {};
          se.points.forEach(function (p) { var v = kd(p[2], p[1]); if (v != null && p[3] !== cur) { (by[p[3]] = by[p[3]] || []).push(v); } });
          var ks = Object.keys(by).sort();
          if (ks.length) { refName = ks[ks.length - 1]; ref = by[refName].reduce(function (s, x) { return s + x; }, 0) / by[refName].length; }
        }
        var okd = baseOpts('kWh/°C');
        okd.plugins.tooltip.callbacks.label = function (c) {
          if (c.datasetIndex === 2) return ' Zeszła zima (' + refName + '): średnio ' + nf(c.raw, 2) + ' kWh/°C';
          if (c.raw == null) return null;
          return c.datasetIndex === 0 ? ' ' + nf(c.raw, 2) + ' kWh na każdy stopień różnicy' : ' Średnia z 7 dni: ' + nf(c.raw, 2) + ' kWh/°C';
        };
        okd.plugins.tooltip.callbacks.afterLabel = function (c) { if (c.datasetIndex !== 0) return ''; var t = out[days[c.dataIndex]]; return t ? ' Średnio na zewnątrz ' + nf(t.avg, 1) + ' °C · zużycie ' + nf(kwh[c.dataIndex][1], 1) + ' kWh' : ''; };
        okd.plugins.legend = { display: true, position: 'bottom', labels: { color: C.tick, boxWidth: 12, boxHeight: 12, padding: 14 } };
        okd.scales.y.beginAtZero = true;
        okd.scales.y.ticks.maxTicksLimit = 5;
        okd.scales.y.ticks.callback = function (v) { return nf(v, 1); };
        okd.layout = { padding: { top: 18 } };
        var kdSets = [
          { label: 'Doba', data: vKd, borderColor: C.accent, backgroundColor: C.accent, borderWidth: 0, pointRadius: 4, showLine: false, sdlLabels: { pos: 'above', d: 2, unit: '' } },
          { label: 'Średnia z 7 dni', data: vAvg, borderColor: C.supply, backgroundColor: C.supply, borderWidth: 2, pointRadius: 0, tension: 0.3, spanGaps: true }
        ];
        if (ref != null) kdSets.push({ label: 'Zeszła zima (' + refName + ') – średnio ' + nf(ref, 2), data: days.map(function () { return ref; }), borderColor: C.bot, backgroundColor: C.bot, borderWidth: 2, borderDash: [6, 4], pointRadius: 0 });
        if (vKd.some(function (v) { return v != null; })) {
          draw('dailykd', { type: 'line', options: okd, data: { labels: labels, datasets: kdSets } });
          var last = vAvg.filter(function (v) { return v != null; }).pop();
          var noteEl = root.querySelector('[data-kd-note]');
          if (noteEl && last != null && ref != null) {
            var pct = Math.round((last - ref) / ref * 100);
            noteEl.textContent = 'Ostatnie 7 dni: średnio ' + nf(last, 2) + ' kWh na stopień. Niebieska przerywana linia to średnia z zeszłej zimy (' + refName + '): ' + nf(ref, 2) + ' kWh – teraz ' + (pct > 0 ? '+' : '') + pct + '%. ';
          }
        }

        var ot = baseOpts('°C');
        ot.plugins.tooltip.callbacks.label = function (c) { return c.datasetIndex === 0 ? tempLines(c.dataIndex) : null; };
        ot.plugins.tooltip.callbacks.afterLabel = function (c) { return c.datasetIndex === 0 ? kwhLine(c.dataIndex) : ''; };
        ot.plugins.tooltip.filter = function (item) { return item.datasetIndex === 0; };
        ot.scales.y.ticks.maxTicksLimit = 5;
        ot.layout = { padding: { top: 16, bottom: 4 } };
        var pt = function (k) { return days.map(function (d) { var t = out[d]; return t ? t[k] : null; }); };
        draw('dailytemp', { type: 'line', options: ot, data: {
          labels: labels,
          datasets: [
            { label: 'Maks.', data: pt('max'), borderColor: C.mid, backgroundColor: C.mid, borderWidth: 2, pointRadius: 3, tension: 0, spanGaps: true, sdlLabels: { unit: '°', pos: 'above', d: 1 } },
            { label: 'Min.', data: pt('min'), borderColor: C.bot, backgroundColor: C.bot, borderWidth: 2, pointRadius: 3, tension: 0, spanGaps: true, sdlLabels: { unit: '°', pos: 'below', d: 1 } }
          ]
        } });
      });
    }

    root.querySelectorAll('[data-range]').forEach(function (b) {
      b.addEventListener('click', function () {
        range = b.getAttribute('data-range');
        root.querySelectorAll('[data-range]').forEach(function (x) { x.classList.toggle('on', x === b); });
        loadSeries().catch(function () {});
      });
    });

    var fail = function () { $('.sdl-status-text').textContent = 'Nie udało się pobrać danych'; };
    loadLatest().catch(fail);
    loadSeries().catch(function () {});
    loadDaily().catch(function () {});
    setInterval(function () { loadLatest().catch(fail); if (range === '24h') loadSeries().catch(function () {}); }, 300000);
  }

  function start() {
    if (typeof Chart === 'undefined' || typeof SDL === 'undefined') return;
    Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;
    Chart.register(labelPlugin);
    document.querySelectorAll('.sdl-wrap[data-sdl-device]').forEach(init);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
