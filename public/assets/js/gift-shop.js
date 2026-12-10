/* ══════════════════════════════════════════════════════════════════════════════
   GIFT SHOP — the steppers and the running basket (pages/giving/shop.twig)
   ══════════════════════════════════════════════════════════════════════════════
   The form works without this: quantities are number inputs, sizes and cash are radios,
   and the server prices the basket (GiftShop::quote) and ignores any total from here.
   This keeps what the donor SEES true while they choose, in GiftShop's own order:
   goods, then buying-and-delivery as a share of goods rounded UP, then cash; the platform
   gift is a share of the whole rounded DOWN, and the processing cover is the fee on the
   whole charge (GatewayFee::cover). A basket that rounds differently disagrees with the
   bank statement by a naira. Says what is missing before a round trip, never instead of
   the server. Binds only to its own form: no document or window listener (SiteNavTest). */
(function () {
  'use strict';
  var f = document.querySelector('[data-gs]');
  if (!f) return;

  var pct = +f.getAttribute('data-pct') || 0;
  var min = +f.getAttribute('data-min') || 0, max = +f.getAttribute('data-max') || Infinity;
  var fs = { pct: parseFloat(f.getAttribute('data-fee-pct')) || 0, flat: +f.getAttribute('data-fee-flat') || 0,
             from: +f.getAttribute('data-fee-from') || 0, cap: +f.getAttribute('data-fee-cap') || 0 };
  var ngn = function (n) { return '₦' + Math.round(n).toLocaleString('en-NG'); };
  var all = function (sel, fn) { Array.prototype.forEach.call(document.querySelectorAll(sel), fn); };
  var err = f.querySelector('[data-gs-err]');

  function gwFee(c) {
    if (c <= 0) return 0;
    var x = Math.ceil(c * fs.pct / 100 + (c >= fs.from ? fs.flat : 0));
    return fs.cap > 0 ? Math.min(fs.cap, x) : x;
  }
  function coverFor(a, also) {
    if (a <= 0) return 0;
    var c = 0;
    for (var i = 0; i < 12; i++) { var need = gwFee(a + also + c); if (need <= c) return c; c = need; }
    return c;
  }
  function qty(input) {
    var v = parseInt(String(input.value).replace(/[^0-9]/g, ''), 10);
    return isNaN(v) ? 0 : Math.max(0, Math.min(+input.max || 50, v));
  }

  // Steppers: the buttons change the input, and the input is what posts.
  f.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-gs-inc],[data-gs-dec]');
    if (!b) return;
    var input = b.parentNode.querySelector('[data-gs-qty]');
    input.value = Math.max(0, Math.min(+input.max || 50, qty(input) + (b.hasAttribute('data-gs-inc') ? 1 : -1)));
    paint();
  });

  function lines() {
    var out = [], goods = 0, cash = 0;
    Array.prototype.forEach.call(f.querySelectorAll('[data-gs-line]'), function (row) {
      var n = qty(row.querySelector('[data-gs-qty]'));
      row.classList.toggle('is-in', n > 0);
      var dec = row.querySelector('[data-gs-dec]'); if (dec) dec.hidden = n === 0;
      if (!n) return;
      if (row.getAttribute('data-kind') === 'package') {
        var each = +row.getAttribute('data-goods');
        out.push({ name: row.getAttribute('data-name'), detail: row.getAttribute('data-detail'), n: n, amount: each * n });
        goods += each * n;
      } else {
        var size = row.querySelector('[data-gs-size]:checked') || row.querySelector('input[type=hidden][data-gs-size]');
        var units = (+size.value || 1) * n, price = +row.getAttribute('data-price');
        out.push({ name: row.getAttribute('data-name'), detail: (n > 1 ? n + ' × ' : '') + size.getAttribute('data-label'), n: 1, amount: price * units });
        goods += price * units;
      }
    });
    var pick = f.querySelector('[data-gs-cash]:checked');
    if (pick && pick.value) { cash += +pick.value; out.push({ name: pick.getAttribute('data-name') || 'Cash gift', detail: 'Cash gift', n: 1, amount: +pick.value }); }
    var other = f.querySelector('[data-gs-other]');
    var typed = other ? parseInt(other.value.replace(/[^0-9]/g, ''), 10) || 0 : 0;
    if (typed > 0) { cash += typed; out.push({ name: 'Cash gift', detail: 'An amount you chose', n: 1, amount: typed }); }
    return { list: out, goods: goods, cash: cash };
  }

  function paint() {
    var b = lines();
    var handling = b.goods > 0 ? Math.ceil(b.goods * pct / 100) : 0;
    var gift = b.goods + handling + b.cash;
    var tp = f.querySelector('[data-gs-tipp]:checked');
    var tip = tp && +tp.value > 0 ? Math.floor(gift * +tp.value / 100) : 0;
    var offer = coverFor(gift, tip);
    var cover = f.querySelector('[data-gs-cover]');
    var fee = cover && cover.checked ? offer : 0;
    var total = gift + tip + fee;

    var ul = f.querySelector('[data-gs-lines]');
    Array.prototype.forEach.call(ul.querySelectorAll('[data-gs-row]'), function (li) { li.remove(); });
    ul.querySelector('[data-gs-none]').hidden = b.list.length > 0;
    b.list.forEach(function (l) {
      var li = document.createElement('li'); li.setAttribute('data-gs-row', '');
      var t = document.createElement('span'); t.textContent = (l.n > 1 ? l.n + ' × ' : '') + l.name;
      var s = document.createElement('small'); s.textContent = l.detail; t.appendChild(s);
      var a = document.createElement('b'); a.textContent = ngn(l.amount);
      li.appendChild(t); li.appendChild(a); ul.appendChild(li);
    });

    var set = function (sel, v) { all(sel, function (el) { el.textContent = v; }); };
    var show = function (sel, on) { var el = f.querySelector(sel); if (el) el.hidden = !on; };
    show('[data-gs-sum]', b.list.length > 0);
    set('[data-gs-goods]', ngn(b.goods)); show('[data-gs-h-row]', handling > 0);
    set('[data-gs-handling]', ngn(handling));
    set('[data-gs-cashv]', ngn(b.cash)); show('[data-gs-c-row]', b.cash > 0);
    set('[data-gs-fee]', ngn(fee)); show('[data-gs-f-row]', fee > 0);
    set('[data-gs-cover-amt]', ngn(offer));
    set('[data-gs-tip]', ngn(tip)); show('[data-gs-t-row]', tip > 0);
    set('[data-gs-total]', ngn(total));
    var count = b.list.length;
    set('[data-gs-count]', f.getAttribute(count === 0 ? 'data-w-empty' : (count === 1 ? 'data-w-one' : 'data-w-many')).replace('%n%', count));
    all('[data-gs-go]', function (btn) { btn.textContent = f.getAttribute('data-w-give').replace('%a%', ngn(total)); });
    return { total: gift, count: count };
  }

  function say(t) { if (!err) return; err.textContent = t; err.hidden = !t; }

  f.addEventListener('change', function () { say(''); paint(); });
  f.addEventListener('input', function (e) {
    if (e.target.hasAttribute('data-gs-other')) {
      var d = e.target.value.replace(/[^0-9]/g, ''); if (d !== e.target.value) e.target.value = d;
      var none = f.querySelector('[data-gs-cash][value=""]'); if (d && none) none.checked = true;
    }
    paint();
  });

  f.addEventListener('submit', function (e) {
    var b = paint();
    var place = f.querySelector('[data-gs-place]');
    var bad = '', focus = null;
    if (place && !f.querySelector('[data-gs-place]:checked')) { bad = f.getAttribute('data-e-place'); focus = place; }
    else if (b.count === 0) { bad = f.getAttribute('data-e-empty'); focus = f.querySelector('#gs-packages [data-gs-inc]'); }
    else if (b.total < min) { bad = f.getAttribute('data-e-min'); }
    else if (b.total > max) { bad = f.getAttribute('data-e-max'); }
    // The address is the site validator's (form-validate.js, `data-ag-validate`): one
    // message, drawn where every other form on the site draws it.
    if (bad) {
      e.preventDefault();
      say(bad);
      if (focus) focus.focus();
      return;
    }
    // Only once every handler has had its say: the validator may still refuse the address,
    // and a button left reading "Opening the secure checkout…" on a form that did not
    // post is a dead page.
    setTimeout(function () {
      if (e.defaultPrevented) return;
      all('[data-gs-go]', function (btn) { btn.disabled = true; btn.textContent = f.getAttribute('data-w-busy'); });
    }, 0);
  });

  // Back from the gateway restores this page from the back-forward cache with the button
  // still disabled and reading "Opening the secure checkout…". Through agPage, so the
  // listener goes when site-nav swaps the page away.
  var pg = window.agPage || { on: function (t, y, fn) { t.addEventListener(y, fn); } };
  pg.on(window, 'pageshow', function () { all('[data-gs-go]', function (btn) { btn.disabled = false; }); paint(); });

  paint();
})();
