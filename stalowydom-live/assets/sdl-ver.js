(function () {
  'use strict';
  function init(el) {
    var key = 'sdl_ver_' + el.getAttribute('data-sdl-page');
    var ver = el.getAttribute('data-sdl-ver');
    var seen = null;
    try { seen = localStorage.getItem(key); localStorage.setItem(key, ver); } catch (e) {}
    if (seen && seen !== ver) { var n = el.querySelector('.sdl-ver-new'); if (n) n.hidden = false; }
    var btn = el.querySelector('.sdl-ver-btn'), log = el.querySelector('.sdl-ver-log');
    if (!log) { btn.disabled = true; return; }
    /* okienko musi przykryć całą stronę: sekcje Divi tworzą własne warstwy (z-index),
       więc na czas otwarcia podnosimy wszystkich przodków okienka ponad resztę strony */
    var lifted = [];
    function lift() {
      for (var p = el; p && p !== document.body; p = p.parentElement) {
        lifted.push([p, p.style.zIndex, p.style.position]);
        if (getComputedStyle(p).position === 'static') p.style.position = 'relative';
        p.style.zIndex = '99990';
      }
    }
    function drop() { lifted.forEach(function (x) { x[0].style.zIndex = x[1]; x[0].style.position = x[2]; }); lifted = []; }
    function setOpen(open) {
      if (open === !log.hidden) return;
      log.hidden = !open;
      btn.setAttribute('aria-expanded', String(open));
      if (open) lift(); else drop();
    }
    btn.addEventListener('click', function () { setOpen(log.hidden); });
    log.querySelectorAll('a.sdl-ver-go').forEach(function (a) {
      a.addEventListener('click', function (e) {
        var id = a.getAttribute('href').slice(1);
        if (!document.getElementById(id)) return;
        e.preventDefault(); setOpen(false); goTo(id, true);
      });
    });
    document.addEventListener('click', function (e) { if (!el.contains(e.target)) setOpen(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') setOpen(false); });
  }
  /* przejście do fragmentu strony: otwiera zwinięty rozdział (układ z ramkami) i przewija z zapasem na nagłówek */
  function topOffset() {
    var h = document.querySelector('.et-l--header, #main-header, header'), adm = document.getElementById('wpadminbar');
    return (h && getComputedStyle(h).position === 'fixed' ? h.offsetHeight : 0) + (adm ? adm.offsetHeight : 0);
  }
  function goTo(id, push) {
    var t = document.getElementById(id); if (!t) return;
    var box = t.closest('.sdl-demo-box');
    if (box && t.closest('.sdl-demo-hide')) { var bar = box.querySelector('.sdl-demo-bar'); if (bar && bar.getAttribute('aria-expanded') !== 'true') bar.click(); }
    setTimeout(function () {
      window.scrollTo({ top: t.getBoundingClientRect().top + window.scrollY - topOffset() - 24, behavior: 'smooth' });
      t.classList.add('sdl-flash'); setTimeout(function () { t.classList.remove('sdl-flash'); }, 2200);
    }, 120);
    if (push && history.replaceState) history.replaceState(null, '', '#' + id);
  }
  window.sdlGoTo = goTo;
  function start() {
    document.querySelectorAll('.sdl-ver[data-sdl-ver]').forEach(init);
    var h = location.hash.slice(1);
    if (h && /^[A-Za-z][A-Za-z0-9_-]*$/.test(h)) setTimeout(function () { var t = document.getElementById(h); if (t && t.closest('.sdl-demo-hide')) goTo(h); }, 600);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
