/* ══════════════════════════════════════════════════════════════════════════════
   THE ANNOUNCEMENT POP-UP — partials/popup-card.twig · Services\PopupCard (27 Nov 2026)
   ══════════════════════════════════════════════════════════════════════════════

   data-nav="rerun": site-nav runs this again on every page it swaps in, so the timer and
   every page-wide listener go through agPage and die with the page (SiteNavTest).

   · OPENS after the card's delay (2.5s; 7s on the first page of a visit) — not while the
     person is typing, not over another dialog or sheet, not in a background tab. If any of
     those holds it waits and looks again, and gives up with the page.
   · showModal(): the page goes inert, focus goes to the headline (APG: a static element
     with tabindex -1 when the content should be read first), Esc closes.
   · SEEN MEANS SHOWN: the hidden form posts the moment the card is on screen, FormData from
     the form (its _token), asking for JSON. A failure is ignored: the card is decoration.
   · CLOSING animates (Spec: card 180ms, veil 200ms) and puts focus back where it was. The
     X, "Not now" and "Thank you" are method="dialog" buttons — they close with no script;
     here they are intercepted only to animate. Esc arrives as `cancel`, a tap on the veil
     as `closedby="any"` where the browser has it and as a click outside the card where not.
   · THE COUNT on "target reached" runs 0 → the target in 900ms (none with reduced motion).
   ══════════════════════════════════════════════════════════════════════════════ */
(function () {
  'use strict';
  var pg = window.agPage || { on: function (t, y, f, o) { t.addEventListener(y, f, o); }, every: function (f, ms) { return setInterval(f, ms); }, leave: function () {} };
  var dlg = document.querySelector('[data-ag-popup]');
  if (!dlg || typeof dlg.showModal !== 'function' || dlg.open) return;

  var reduced = document.documentElement.classList.contains('ag-rm')
    || (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  var delay = parseInt(dlg.getAttribute('data-delay'), 10) || 2500;
  var timer = 0, back = null, closing = false;
  var light = 'closedBy' in HTMLDialogElement.prototype;

  pg.leave(function () {
    clearTimeout(timer);
    if (dlg.open) { try { dlg.close(); } catch (e) {} }
  });

  function busy() {
    if (document.hidden) return true;
    // Another dialog or sheet on screen. The site's sheets keep aria-modal while closed and
    // hide by style, so "on screen" is asked of the layout, not of the attribute.
    var others = document.querySelectorAll('dialog[open]:not([data-ag-popup]), [aria-modal="true"]:not(dialog)');
    for (var i = 0; i < others.length; i++) if (shown(others[i])) return true;
    var a = document.activeElement;
    return !!(a && a !== document.body && (a.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(a.tagName)));
  }

  function shown(el) {
    if (el.hidden || !el.getClientRects().length) return false;
    var cs = getComputedStyle(el);
    if (cs.visibility === 'hidden' || cs.display === 'none' || parseFloat(cs.opacity) === 0) return false;
    var r = el.getBoundingClientRect();
    return r.bottom > 0 && r.right > 0 && r.top < innerHeight && r.left < innerWidth;
  }

  function later(ms) { clearTimeout(timer); timer = setTimeout(open, ms); }

  function open() {
    if (!dlg.isConnected || dlg.open) return;
    if (busy()) { later(4000); return; }
    back = document.activeElement;
    try { dlg.showModal(); } catch (e) { return; }
    var h = dlg.querySelector('#ag-popup-h');
    if (h) h.focus({ preventScroll: true });
    seen();
    count();
  }

  function seen() {
    var f = dlg.querySelector('[data-ag-popup-seen]');
    if (!f || !window.fetch || !window.FormData) return;
    fetch(f.action, { method: 'POST', body: new FormData(f), credentials: 'same-origin',
                      headers: { 'Accept': 'application/json' } }).catch(function () {});
  }

  function count() {
    var m = dlg.querySelector('[data-ag-popup-meter]');
    var n = m && m.querySelector('[data-ag-popup-n]');
    if (!n) return;
    var to = parseInt(m.getAttribute('data-to'), 10) || 0;
    var fmt = function (v) { return v.toLocaleString('en-NG'); };
    if (reduced || !window.requestAnimationFrame) { n.textContent = fmt(to); return; }
    var t0 = 0, dur = 900, wait = 600;
    n.textContent = fmt(0);
    function step(t) {
      if (!dlg.open) return;
      if (!t0) t0 = t + wait;
      var k = Math.max(0, Math.min(1, (t - t0) / dur));
      var e = 1 - Math.pow(1 - k, 3);
      n.textContent = fmt(Math.round(to * e));
      if (k < 1) requestAnimationFrame(step);
    }
    requestAnimationFrame(step);
  }

  function shut(value) {
    if (!dlg.open || closing) return;
    closing = true;
    var done = function () {
      dlg.classList.remove('is-closing');
      closing = false;
      if (dlg.open) dlg.close(value || '');
    };
    if (reduced) { dlg.classList.add('is-closing'); setTimeout(done, 200); return; }
    dlg.classList.add('is-closing');
    setTimeout(done, 360);
  }

  // The method="dialog" buttons: animate, then close with their value.
  Array.prototype.forEach.call(dlg.querySelectorAll('form[method="dialog"] button'), function (b) {
    b.addEventListener('click', function (e) { e.preventDefault(); shut(b.value); });
  });

  // Esc (and light dismiss where the browser has closedby): animate instead of vanishing.
  dlg.addEventListener('cancel', function (e) { e.preventDefault(); shut('cancel'); });

  // Light dismiss where closedby is not supported: a click that lands on the veil.
  if (!light) {
    dlg.addEventListener('click', function (e) {
      if (e.target !== dlg) return;
      var card = dlg.querySelector('.ag-popup__card');
      var r = card ? card.getBoundingClientRect() : dlg.getBoundingClientRect();
      var inside = e.clientX >= r.left && e.clientX <= r.right && e.clientY >= r.top && e.clientY <= r.bottom;
      if (!inside) shut('veil');
    });
  }

  dlg.addEventListener('close', function () {
    if (back && back.isConnected && typeof back.focus === 'function') { try { back.focus({ preventScroll: true }); } catch (e) {} }
    back = null;
  });

  // A background tab does not count down: the card waits for the person to come back.
  pg.on(document, 'visibilitychange', function () { if (!document.hidden && !dlg.open && !timer) later(1200); });

  later(delay);
})();
