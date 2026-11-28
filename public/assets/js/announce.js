/* ══════════════════════════════════════════════════════════════════════════════
   THE POP-UP, AS A DIALOG · partials/announce-card.twig, Services\Announcements\Picker
   ══════════════════════════════════════════════════════════════════════════════

   The server decides WHETHER there is a card and WHICH (one a visit, never on a flow page),
   and CardLook how it looks. This decides WHEN, and makes it a proper dialog:

   1. A FEW SECONDS AFTER THE PAGE SETTLES — `data-annc-delay`, longer on a first visit —
      and never while somebody is filling in a form, over another open dialog or sheet, or in
      a background tab: it waits, and gives up rather than interrupt.
   2. A REAL MODAL: <dialog>.showModal(), so the page behind is inert, not merely dimmed.
      Focus lands on the HEADLINE (APG: a static element with tabindex -1 when the content
      should be read before acting), Esc closes, a tap on the veil closes (closedby="any",
      and a click outside the card where the browser has no closedby), and focus goes back
      where it was. Closing animates (the card 180ms, the veil 200ms), never under reduced
      motion longer than a fade.
   3. CLOSED IS REMEMBERED. The close still posts to /notice/hide (the server's memory: the
      session, and a member's account); here it also goes into `ag-annc-closed` — in this
      browser if Preferences are allowed, else only for this tab, and nowhere at all if the
      browser refuses storage, which costs nothing but the second memory. "Not now" closes
      for now and remembers nothing.
   4. COUNTED, NOT TRACKED. "shown", "pressed" and "closed" go to /notice/event as counts;
      the server counts only cards it drew to this session, and only where measurement is
      allowed (CookiePrefs).
   5. A SHELL SCRIPT. It runs once; every page swap (site-nav) re-scans on `ag:load` and
      `ag:unload` clears the timer and closes an open card, so nothing stacks and a card
      never outlives its page.
   ══════════════════════════════════════════════════════════════════════════════ */
(function () {
  'use strict';

  var KEY = 'ag-annc-closed';
  var timer = 0, tries = 0, dirty = false, lastFocus = null, open = null, shutting = false;

  function reduced() {
    return document.documentElement.classList.contains('ag-rm')
      || !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  }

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
  function send(dlg, url, data) {
    try {
      var t = dlg.querySelector('input[name="_token"]');
      var body = new URLSearchParams(data);
      body.set('_token', t ? t.value : '');
      fetch(url, { method: 'POST', body: body, credentials: 'same-origin', keepalive: true,
                   headers: { 'X-Requested-With': 'fetch' } }).catch(function () {});
    } catch (e) { /* a count that cannot be sent is a count not made */ }
  }

  /* Another dialog or sheet on screen. The site's sheets keep aria-modal while closed and hide
     by style, so "on screen" is asked of the layout, not of the attribute. */
  function onScreen(el) {
    if (el.hidden || !el.getClientRects().length) return false;
    var cs = getComputedStyle(el);
    if (cs.visibility === 'hidden' || cs.display === 'none' || parseFloat(cs.opacity) === 0) return false;
    var r = el.getBoundingClientRect();
    return r.bottom > 0 && r.right > 0 && r.top < innerHeight && r.left < innerWidth;
  }

  function busy() {
    if (document.hidden || dirty) return true;
    var a = document.activeElement;
    if (a && /^(INPUT|TEXTAREA|SELECT)$/.test(a.tagName) && !(a.closest && a.closest('[data-annc]'))) return true;
    var others = document.querySelectorAll('dialog[open]:not([data-annc]), [aria-modal="true"]:not(dialog)');
    for (var i = 0; i < others.length; i++) if (onScreen(others[i])) return true;
    return false;
  }

  function idOf(dlg) { return dlg.getAttribute('data-annc-id') || ''; }

  function show(dlg) {
    lastFocus = document.activeElement;
    try { dlg.showModal(); } catch (e) { return; }
    open = dlg;
    var h = dlg.querySelector('#ag-popup-h');
    if (h) h.focus({ preventScroll: true });
    send(dlg, '/notice/event', { id: idOf(dlg), event: 'shown' });
    count(dlg);
  }

  /* "Target reached": the count runs 0 → the target while the bar fills (none when reduced). */
  function count(dlg) {
    var m = dlg.querySelector('[data-annc-meter]'), n = m && m.querySelector('[data-annc-n]');
    if (!n) return;
    var to = parseInt(m.getAttribute('data-to'), 10) || 0;
    var fmt = function (v) { return v.toLocaleString('en-NG'); };
    if (reduced() || !window.requestAnimationFrame) { n.textContent = fmt(to); return; }
    var t0 = 0;
    n.textContent = fmt(0);
    (function step(t) {
      if (!dlg.open) return;
      if (!t0) t0 = t + 600;
      var k = Math.max(0, Math.min(1, (t - t0) / 900));
      n.textContent = fmt(Math.round(to * (1 - Math.pow(1 - k, 3))));
      if (k < 1) requestAnimationFrame(step);
    })(performance.now());
  }

  function close(dlg, later) {
    if (!dlg.open || shutting) return;
    shutting = true;
    if (!later) {
      remember(idOf(dlg));
      send(dlg, '/notice/event', { id: idOf(dlg), event: 'closed' });
      send(dlg, '/notice/hide', { id: idOf(dlg), back: location.pathname });
    }
    dlg.classList.add('is-closing');
    setTimeout(function () {
      dlg.classList.remove('is-closing');
      shutting = false;
      if (dlg.open) dlg.close();
    }, reduced() ? 200 : 360);
  }

  function bind(dlg) {
    // Esc, and the veil where closedby is supported, arrive as `cancel`: animate instead of vanishing.
    dlg.addEventListener('cancel', function (e) { e.preventDefault(); close(dlg, false); });
    dlg.addEventListener('close', function () {
      open = null;
      if (lastFocus && lastFocus.focus && document.contains(lastFocus)) { try { lastFocus.focus({ preventScroll: true }); } catch (e) {} }
      lastFocus = null;
    });
    dlg.addEventListener('click', function (e) {
      var t = e.target && e.target.closest ? e.target : null; if (!t) return;
      if (t.closest('[data-annc-close]')) { e.preventDefault(); close(dlg, false); return; }
      if (t.closest('[data-annc-later]')) { e.preventDefault(); close(dlg, true); return; }
      if (t.closest('[data-annc-go]')) { send(dlg, '/notice/event', { id: idOf(dlg), event: 'pressed' }); return; }
      // A tap on the veil, where the browser has no closedby: anything outside the card.
      if (t === dlg && !('closedBy' in HTMLDialogElement.prototype)) {
        var card = dlg.querySelector('.ag-popup__card'), r = card ? card.getBoundingClientRect() : null;
        if (r && !(e.clientX >= r.left && e.clientX <= r.right && e.clientY >= r.top && e.clientY <= r.bottom)) close(dlg, false);
      }
    });
  }

  function schedule(dlg, ms) {
    clearTimeout(timer);
    timer = setTimeout(function () {
      if (!document.contains(dlg) || dlg.open) return;
      if (busy()) { if (tries++ < 8) schedule(dlg, 4000); return; }
      show(dlg);
    }, ms);
  }

  function init(root) {
    clearTimeout(timer); tries = 0; dirty = false;
    var dlg = (root || document).querySelector('dialog[data-annc]');
    if (!dlg || typeof dlg.showModal !== 'function' || dlg.getAttribute('data-annc-bound')) return;
    dlg.setAttribute('data-annc-bound', '1');
    if (closedList().indexOf(idOf(dlg)) >= 0) { dlg.parentNode.removeChild(dlg); return; }
    bind(dlg);
    schedule(dlg, parseInt(dlg.getAttribute('data-annc-delay'), 10) || 2500);
  }

  /* A form somebody has typed into is a form they are filling in. */
  document.addEventListener('input', function (e) {
    var t = e.target;
    if (t && t.form && !(t.closest && t.closest('[data-annc]'))) dirty = true;
  });
  document.addEventListener('ag:unload', function () {
    clearTimeout(timer);
    if (open) { try { open.close(); } catch (e) {} open = null; }
  });
  document.addEventListener('ag:load', function (e) { init(e.detail && e.detail.root); });
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { init(document); });
  else init(document);
})();
