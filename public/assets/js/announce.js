/* ══════════════════════════════════════════════════════════════════════════════
   THE POP-UP, AS A DIALOG · partials/site-notice.twig, Services\Announcements\Picker
   ══════════════════════════════════════════════════════════════════════════════

   The server decides WHETHER there is a card and WHICH (one a visit, never on a flow page).
   This decides WHEN, and makes it a proper dialog:

   1. A FEW SECONDS AFTER THE PAGE SETTLES — `data-annc-delay`, longer on a first visit —
      and never while somebody is filling in a form on the page: it waits, and gives up
      rather than interrupt.
   2. A REAL MODAL. Focus moves in, Tab is kept inside, Escape closes, and focus goes back
      where it was. The close button, "Not now" and the action are each 44px or more.
   3. CLOSED IS REMEMBERED. The close still posts to /notice/hide (the server's memory: the
      session, and a member's account); here it also goes into `ag-annc-closed` — in this
      browser if Preferences are allowed, else only for this tab, and nowhere at all if the
      browser refuses storage, which costs nothing but the second memory.
   4. COUNTED, NOT TRACKED. "shown", "pressed" and "closed" go to /notice/event as counts;
      the server counts only cards it drew to this session, and only where measurement is
      allowed (CookiePrefs).
   5. A SHELL SCRIPT. It runs once; every page swap (site-nav) re-scans on `ag:load` and
      `ag:unload` clears the timer, so nothing stacks and a card never outlives its page.
   ══════════════════════════════════════════════════════════════════════════════ */
(function () {
  'use strict';

  var KEY = 'ag-annc-closed';
  var timer = 0, tries = 0, dirty = false, lastFocus = null, open = null;

  function store() {
    try {
      return document.documentElement.getAttribute('data-ag-keep') === '1' ? window.localStorage : window.sessionStorage;
    } catch (e) { return null; }
  }
  function closedList() {
    try { var s = store(), v = s && s.getItem(KEY); var l = v ? JSON.parse(v) : []; return Array.isArray(l) ? l : []; }
    catch (e) { return []; }
  }
  function remember(id) {
    try {
      var s = store(); if (!s) return;
      var l = closedList(); if (l.indexOf(id) < 0) l.push(id);
      s.setItem(KEY, JSON.stringify(l.slice(-40)));
    } catch (e) { /* storage refused: the server still remembers */ }
  }

  /* The token is read when sending, never copied at load (csrf-fresh keeps it current). */
  function send(layer, url, data) {
    try {
      var t = layer.querySelector('input[name="_token"]');
      var body = new URLSearchParams(data);
      body.set('_token', t ? t.value : '');
      fetch(url, { method: 'POST', body: body, credentials: 'same-origin', keepalive: true,
                   headers: { 'X-Requested-With': 'fetch' } }).catch(function () {});
    } catch (e) { /* a count that cannot be sent is a count not made */ }
  }

  function busy() {
    var a = document.activeElement;
    if (a && /^(INPUT|TEXTAREA|SELECT)$/.test(a.tagName) && !(a.closest && a.closest('[data-annc]'))) return true;
    return dirty;
  }

  function focusables(layer) {
    return Array.prototype.filter.call(
      layer.querySelectorAll('a[href], button:not([disabled]), [tabindex]:not([tabindex="-1"])'),
      function (el) { return el.offsetParent !== null; });
  }

  function idOf(layer) { return layer.getAttribute('data-annc-id') || ''; }

  function show(layer) {
    lastFocus = document.activeElement;
    layer.hidden = false;
    document.documentElement.classList.add('ag-annc-open');
    open = layer;
    var f = focusables(layer);
    (f[0] || layer).focus();
    send(layer, '/notice/event', { id: idOf(layer), event: 'shown' });
  }

  function close(layer, later) {
    if (layer.hidden) return;
    layer.hidden = true;
    document.documentElement.classList.remove('ag-annc-open');
    open = null;
    if (!later) {
      remember(idOf(layer));
      send(layer, '/notice/event', { id: idOf(layer), event: 'closed' });
      send(layer, '/notice/hide', { id: idOf(layer), back: location.pathname });
    }
    if (lastFocus && lastFocus.focus && document.contains(lastFocus)) lastFocus.focus();
    lastFocus = null;
  }

  function bind(layer) {
    layer.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { e.preventDefault(); close(layer, false); return; }
      if (e.key !== 'Tab') return;
      var f = focusables(layer); if (!f.length) return;
      var first = f[0], last = f[f.length - 1];
      if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    });
    layer.addEventListener('click', function (e) {
      var t = e.target && e.target.closest ? e.target : null; if (!t) return;
      if (t.closest('[data-annc-close]')) { e.preventDefault(); close(layer, false); }
      else if (t.closest('[data-annc-later]')) { e.preventDefault(); close(layer, true); }
      else if (t.closest('[data-annc-go]')) { send(layer, '/notice/event', { id: idOf(layer), event: 'pressed' }); close(layer, true); }
    });
  }

  function schedule(layer, ms) {
    clearTimeout(timer);
    timer = setTimeout(function () {
      if (!document.contains(layer)) return;
      if (busy()) { if (tries++ < 5) schedule(layer, 4000); return; }
      show(layer);
    }, ms);
  }

  function init(root) {
    clearTimeout(timer); tries = 0; dirty = false;
    var layer = (root || document).querySelector('[data-annc]');
    if (!layer || layer.getAttribute('data-annc-bound')) return;
    layer.setAttribute('data-annc-bound', '1');
    if (closedList().indexOf(idOf(layer)) >= 0) { layer.parentNode.removeChild(layer); return; }
    bind(layer);
    schedule(layer, parseInt(layer.getAttribute('data-annc-delay'), 10) || 2500);
  }

  /* A form somebody has typed into is a form they are filling in. */
  document.addEventListener('input', function (e) {
    var t = e.target;
    if (t && t.form && !(t.closest && t.closest('[data-annc]'))) dirty = true;
  });
  document.addEventListener('ag:unload', function () {
    clearTimeout(timer);
    if (open) { document.documentElement.classList.remove('ag-annc-open'); open = null; }
  });
  document.addEventListener('ag:load', function (e) { init(e.detail && e.detail.root); });
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { init(document); });
  else init(document);
})();
