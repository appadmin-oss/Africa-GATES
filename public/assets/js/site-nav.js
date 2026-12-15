/* ══════════════════════════════════════════════════════════════════════════════
   site-nav.js — the public site moves between pages without reloading
   (owner, 2 Nov 2026: "prevent full reload, add SPA where necessary")
   ══════════════════════════════════════════════════════════════════════════════

   Every page is still a complete server-rendered page, and every link and form still works
   with this file absent. What it adds is console-nav.js's idea, on the public shell:

     · a link (or a GET form — a search, a filter, a tab) fetches the next page and swaps in
       only what changes: the inside of <main>, the header, the app bar, the bottom bars, the
       page's own sheets, the title and the description. The shell, the fonts, the open
       menu, Gee, the consent layer and every script already loaded stay where they are —
       no white flash, no re-parse of 60K of shared script on every tap. It works the same
       in every browser, which prefetch-and-cross-fade (Chrome only) did not;
     · a link is fetched AHEAD when a pointer rests on it or a finger lands on it, kept a few
       seconds, marked `X-Site-Prefetch` so it writes nothing (Support\Speculative) and is
       not counted as a visit until it is shown (`X-Site-Nav`, VisitTracker);
     · Back and Forward return to the same scroll position; focus moves to the new page and
       its title is announced, as a full load would; the change cross-fades where the
       browser can (`startViewTransition`), and never under reduced motion.

   WHAT IT WILL NOT SWAP, and loads the ordinary way instead:

     · another origin, a file, the consoles and sign-in, anything instant-nav.twig already
       refuses to prefetch (a GET there DOES something);
     · (a POST is swapped too since Dec 2026 — "NO reloads. FULL SPA, everywhere" — but
       never by FOLLOWING its redirect: SiteNavPostMiddleware hands the destination back,
       a page here is fetched and swapped, anywhere else (a payment gateway) is an ordinary
       navigation. Nothing is ever submitted twice; see `post()` below.)
     · a page in another LAYOUT, another language, or whose shared overlays differ (Pulse
       has no Gee): the shells would not match;
     · a page with a script of its own that has not been checked to be safe to run again.
       A page script that binds to the window or the document would keep running after its
       page had gone. So a page script takes part only when it says `data-nav="rerun"`,
       which SiteNavTest only lets it say while it binds nothing outside its own elements
       except through `agPage` (layout/shell.twig), which undoes it all when the page
       leaves. Shell scripts say `data-nav="shell"`. Anything unmarked: a full load, into
       that page and out of it. Slower, never wrong.

   Scripts hear `ag:unload` before a swap and `ag:load` after it, on `document`.
   `data-nav="off"` on a link, a form or an ancestor opts it out.
   ══════════════════════════════════════════════════════════════════════════════ */
(function () {
  'use strict';

  var shell = document.querySelector('.ag-shell');
  var main = document.getElementById('main');
  var body = document.body;
  if (!shell || !main || body.getAttribute('data-nav') === 'off') return;
  if (!window.fetch || !window.DOMParser || !window.URL || !history.pushState || !main.replaceChildren) return;

  var NONCE = (function () {
    var s = document.querySelector('script[nonce]');
    return s ? (s.nonce || s.getAttribute('nonce') || '') : '';
  })();

  // This file prefetches for itself; the browser's own prefetch would fetch every hovered
  // link a second time into a cache a fetch() cannot read.
  [].forEach.call(document.querySelectorAll('script[type="speculationrules"]'), function (s) { s.remove(); });

  var TTL = 15000, CACHE_MAX = 10;
  // A tab's page is kept for a minute (owner, 3 Nov 2026: "switching tabs in a page should
  // not need to reload"): long enough to read one tab and go back to the last without a
  // request, short enough that nothing on it is older than a minute. Any POST — the only
  // way anything here changes — empties this cache (post()).
  var TAB_TTL = 60000, WARM_MAX = 8;
  // The same refusals as instant-nav.twig's prefetch list: a GET here does something.
  var SKIP = /^\/(admin|judge|volunteer|lead|__|hooks|api|ads\/go|email|claim|form|account\/(login|logout|verify|reset|confirm|switch|register|forgot)|n\/confirm|nominee\/start|vote\/verify|shop\/back-in-stock\/stop|events\/[^/]+\/door)(\/|$)/;
  var FILE = /(\/export|\/download|\/redirect|\.(csv|zip|json|png|jpe?g|webp|gif|pdf|svg|txt|xml|ics|xlsx?))(\/|$|\?)/i;
  var refused = {};        // paths that turned out not to be swappable: straight to a full load
  // The organisation console may be SWAPPED but not fetched ahead from outside it: a GET of
  // /org opens the organisation's session from the account (Account\Roles::derive), and
  // may answer with the emailed-code check. A click is somebody asking for that; a link
  // hovered on another page is not. From inside /org the session is already open, so its
  // own tabs are fetched ahead like any others.
  var GATED = /^\/org(\/|$)/;

  function eligible(u) {
    if (u.origin !== location.origin) return false;
    if (SKIP.test(u.pathname) || FILE.test(u.pathname) || /(^|&)lang=/.test(u.search.slice(1))) return false;
    if (/logout/.test(u.pathname)) return false;
    return !refused[u.pathname];
  }
  function here() { return location.pathname + location.search; }
  function key(u) { return u.pathname + u.search; }

  // ── which scripts belong to the page ─────────────────────────────────────────
  function runnable(s) {
    var t = (s.getAttribute('type') || '').trim().toLowerCase();
    return t === '' || t === 'module' || /^(text|application)\/(x-)?(java|ecma)script$/.test(t);
  }
  function pageScripts(doc) {
    return [].filter.call(doc.querySelectorAll('body script'), function (s) {
      return runnable(s) && s.getAttribute('data-nav') !== 'shell';
    });
  }
  // `rerun`: checked safe to run on every visit. `once`: a third party's loader (Turnstile)
  // that must run at most once in a document — inserted if absent, never run again.
  function unsafe(doc) {
    return pageScripts(doc).some(function (s) { var n = s.getAttribute('data-nav'); return n !== 'rerun' && n !== 'once'; });
  }
  /** Two pages can share a shell only if the shell is the same: layout, language, overlays. */
  function signature(doc) {
    var h = doc.documentElement;
    return [h.getAttribute('lang'), h.getAttribute('dir'), doc.body.getAttribute('data-ag-layout') || '',
            [].map.call(doc.querySelectorAll('[data-nav-keep]'), function (e) { return e.getAttribute('data-nav-keep'); }).join(',')].join('|');
  }
  var stuck = unsafe(document);
  var sig = signature(document);

  // ── the bar, and the announcement ────────────────────────────────────────────
  var bar = document.createElement('div');
  bar.className = 'ag-navbar'; bar.setAttribute('aria-hidden', 'true');
  body.appendChild(bar);
  var live = document.createElement('p');
  live.className = 'ag-sr'; live.setAttribute('role', 'status'); live.setAttribute('aria-live', 'polite');
  body.appendChild(live);
  var barTimer = 0, navigating = false;
  function busy(on) {
    clearTimeout(barTimer);
    if (!on) navigating = false;
    if (on) {
      main.setAttribute('aria-busy', 'true');
      barTimer = setTimeout(function () { bar.setAttribute('data-on', ''); }, 120);
    } else {
      main.removeAttribute('aria-busy');
      if (bar.hasAttribute('data-on')) {
        bar.setAttribute('data-done', '');
        barTimer = setTimeout(function () { bar.removeAttribute('data-on'); bar.removeAttribute('data-done'); }, 240);
      }
    }
  }

  // ── fetching ─────────────────────────────────────────────────────────────────
  var cache = new Map();
  function request(url, o) {
    o = o || {};
    var headers = { 'Accept': 'text/html,application/xhtml+xml', 'X-Site-Nav': '1' };
    if (o.prefetch) headers['X-Site-Prefetch'] = 'prefetch';
    return fetch(url, { headers: headers, credentials: 'same-origin', redirect: 'follow', signal: o.signal })
      .then(function (res) {
        var type = (res.headers.get('Content-Type') || '').toLowerCase();
        var page = { url: res.url || url, status: res.status, redirected: res.redirected };
        if (type.indexOf('text/html') === -1) { if (res.body && res.body.cancel) res.body.cancel(); return page; }
        return res.text().then(function (html) { page.html = html; return page; });
      });
  }
  function fresh(c) { return !!c && Date.now() - c.at <= (c.ttl || TTL); }
  function cached(k) {
    var c = cache.get(k);
    if (!c) return null;
    // A hovered link's page is used once. A tab's stays, so going back to it is free.
    if (!c.tab || !fresh(c)) cache.delete(k);
    return fresh(c) ? c : null;
  }
  var inflight = 0;
  function frugal() {
    var conn = navigator.connection;
    return !!(conn && (conn.saveData || /(^|-)2g$/.test(conn.effectiveType || '')));
  }
  /** False only when it is worth asking again later (two requests already in flight). */
  function prefetch(u, tab) {
    var k = key(u);
    if (stuck || navigating || k === here() || frugal()) return true;
    if (GATED.test(u.pathname) && !GATED.test(location.pathname)) return true;
    var had = cache.get(k);
    if (had && fresh(had)) return true;
    if (inflight >= 2) return false;
    inflight++;
    var p = request(u.href, { prefetch: true });
    var entry = { at: Date.now(), p: p, prefetched: true, tab: !!tab, ttl: tab ? TAB_TTL : TTL };
    cache.set(k, entry);
    p.catch(function () { if (cache.get(k) === entry) cache.delete(k); }).then(function () { inflight--; pump(); });
    while (cache.size > CACHE_MAX + WARM_MAX) cache.delete(cache.keys().next().value);
    return true;
  }

  // ── tabs: fetched ahead while the reader is reading ──────────────────────────
  // A tab bar is `[data-tabs]` on the element holding the links. Its links are fetched once
  // the page is idle, two at a time, so pressing one swaps from memory: measured on a
  // 150ms link, ~950ms per tab before and the time to draw after. The ones not shown (the
  // other breakpoint's copy of a bar) are not fetched; Save-Data and 2G fetch nothing ahead.
  var queue = [];
  function pump() {
    while (queue.length && !navigating) {
      if (!prefetch(queue[0], true)) return;
      queue.shift();
    }
  }
  function warm() {
    queue = [];
    if (frugal() || stuck) return;
    var seen = {};
    [].forEach.call(document.querySelectorAll('[data-tabs]'), function (bar) {
      if (!bar.getClientRects().length) return;
      tabLinks(bar).slice(0, WARM_MAX).forEach(function (u) {
        if (!seen[key(u)]) { seen[key(u)] = 1; queue.push(u); }
      });
    });
    pump();
  }
  function warmSoon() {
    if (window.requestIdleCallback) requestIdleCallback(warm, { timeout: 1500 });
    else setTimeout(warm, 300);
  }
  function tabLinks(bar) {
    return [].map.call(bar.querySelectorAll('a[href]'), linkUrl).filter(function (u) { return u && key(u) !== here(); });
  }
  /** Where the bar was on screen and which tab was pressed, so the swap can keep both. */
  function tabState(bar, a) {
    if (!main.contains(bar)) return null;
    var t = { name: bar.getAttribute('data-tabs') || '', top: bar.getBoundingClientRect().top - main.getBoundingClientRect().top,
              href: a.getAttribute('href'), focused: a === document.activeElement, toTop: bar.hasAttribute('data-tabs-top') };
    // Shown as chosen at once — the press is answered before the page is.
    var cur = bar.querySelector('[aria-current]');
    if (cur) {
      var v = cur.getAttribute('aria-current');
      [].forEach.call(bar.querySelectorAll('[aria-current]'), function (x) { x.removeAttribute('aria-current'); });
      a.setAttribute('aria-current', v);
    }
    return t;
  }
  /** After a tab swap: the bar where it was (or at the top, if it had scrolled away), focus on the tab. */
  function keepTabs(t) {
    var nb = null;
    [].some.call(main.querySelectorAll('[data-tabs]'), function (b) { if ((b.getAttribute('data-tabs') || '') === t.name && b.getClientRects().length) { nb = b; return true; } return false; });
    if (!nb) return false;
    if (t.toTop) main.scrollTop = 0;
    else main.scrollTop += (nb.getBoundingClientRect().top - main.getBoundingClientRect().top) - Math.max(0, t.top);
    if (t.focused) {
      var same = [].filter.call(nb.querySelectorAll('a[href]'), function (x) { return x.getAttribute('href') === t.href; })[0];
      if (same) same.focus({ preventScroll: true });
    }
    return true;
  }

  // ── going somewhere ──────────────────────────────────────────────────────────
  var seq = 0, ctrl = null, shown = here();
  function hard(url, o) { if (o && o.pop) location.reload(); else location.assign(url); }
  function saveScroll() {
    try { history.replaceState(Object.assign({}, history.state || {}, { ag: 1, y: main.scrollTop }), ''); } catch (_) {}
  }

  function go(href, o) {
    o = o || {};
    var u = new URL(href, location.href);
    if (!eligible(u) || stuck) { hard(u.href, o); return; }
    if (o.tabBar) o.tab = tabState(o.tabBar, o.tabLink);
    var mine = ++seq;
    navigating = true;
    if (ctrl) ctrl.abort();
    ctrl = window.AbortController ? new AbortController() : null;
    busy(true);
    // A reload asks the server again: a page from the cache is the page before the action.
    var used = o.fresh ? null : cached(key(u));
    var p = used ? used.p : request(u.href, { signal: ctrl ? ctrl.signal : undefined });
    p.then(function (page) {
      if (mine !== seq) return;
      return apply(page, u, o).then(function (swapped) {
        // A page answered from a prefetch was never counted as a visit. Now it is one.
        if (swapped && used && used.prefetched) fetch(page.url, { method: 'HEAD', credentials: 'same-origin', headers: { 'X-Site-Nav': '1' } }).catch(function () {});
        // A tab just shown is kept for going back to (counted again when it is).
        if (swapped && (o.tab || (used && used.tab))) {
          cache.set(key(u), { at: used ? used.at : Date.now(), p: Promise.resolve(page), prefetched: true, tab: true, ttl: TAB_TTL });
        }
        if (swapped) warmSoon();
      });
    }).catch(function (err) {
      if (mine !== seq || (err && err.name === 'AbortError')) return;
      busy(false);
      hard(u.href, o);
    });
  }

  function apply(page, u, o) {
    if (page.html == null) { busy(false); hard(page.url, o); return Promise.resolve(false); }
    // Re-signed BEFORE it is parsed (console-nav.js says why): a nonce this document has
    // never seen is refused, and reported, even inside an inert parsed document.
    var doc = new DOMParser().parseFromString(page.html.replace(/\snonce="[^"]*"/g, ' nonce="' + NONCE + '"'), 'text/html');
    var final = new URL(page.url, location.href);
    if (!doc.querySelector('.ag-shell') || !doc.getElementById('main') || !eligible(final) || signature(doc) !== sig || unsafe(doc)) {
      refused[final.pathname] = true;
      hard(final.href, o);
      return Promise.resolve(false);
    }
    var samePath = final.pathname === location.pathname;
    return styles(doc).then(function (drop) {
      if (!o.pop && !o.replace) saveScroll();
      var run = function () { return swap(doc).then(drop); };
      var done = function () {
        var hash = final.hash || u.hash;
        if (o.replace) { try { history.replaceState({ ag: 1, y: main.scrollTop }, '', final.pathname + final.search + hash); } catch (_) {} }
        else if (!o.pop) history.pushState({ ag: 1, y: 0 }, '', final.pathname + final.search + hash);
        shown = here();
        var target = hash && document.getElementById(decodeURIComponent(hash.slice(1)));
        if (target) target.scrollIntoView();
        else if (o.tab && keepTabs(o.tab)) { /* the bar stays where it was */ }
        // A tab or a filter on the same page keeps the reader where they were reading.
        else main.scrollTop = o.pop ? (o.y || 0) : (samePath && o.keep ? main.scrollTop : 0);
        // Focus the new page's heading — on a phone a root page's <h1> is in the app bar,
        // before <main>, and focusing <main> started a screen reader below the title.
        if (!o.pop && !main.contains(document.activeElement)) {
          var h = window.AGShell && window.AGShell.pageHeading ? window.AGShell.pageHeading() : main;
          (h || main).focus({ preventScroll: true });
        }
        live.textContent = document.title;
        busy(false);
        return true;
      };
      var still = document.documentElement.classList.contains('ag-rm')
        || (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
      // A tab answers at once: a cross-fade is 250ms of the old tab nobody asked to see.
      if (document.startViewTransition && !still && !o.tab) {
        var vt = document.startViewTransition(function () { return run(); });
        return vt.updateCallbackDone.then(done, function () { return run().then(done); });
      }
      return run().then(done);
    });
  }

  // ── the swap ─────────────────────────────────────────────────────────────────
  function styles(doc) {
    var want = new Set(), loads = [];
    [].forEach.call(doc.querySelectorAll('head link[rel="stylesheet"]'), function (l) {
      var href = l.getAttribute('href');
      want.add(new URL(href, location.href).href);
      if (document.querySelector('head link[rel="stylesheet"][href="' + href.replace(/"/g, '\\"') + '"]')) return;
      loads.push(new Promise(function (done) {
        var n = document.createElement('link');
        n.rel = 'stylesheet'; n.href = href;
        if (l.media && l.media !== 'all') n.media = l.media;
        n.onload = n.onerror = done; setTimeout(done, 3000);
        document.head.appendChild(n);
      }));
    });
    return Promise.all(loads).then(function () {
      return function drop() {
        [].forEach.call(document.querySelectorAll('head link[rel="stylesheet"]'), function (l) {
          if (!want.has(l.href) && !l.hasAttribute('data-ag-fonts')) l.remove();
        });
      };
    });
  }

  function adopt(n) { return document.importNode(n, true); }

  /** A fresh <script> for an inert one, so it runs, under this document's nonce. */
  function revive(old) {
    var s = document.createElement('script');
    [].forEach.call(old.attributes, function (a) { if (a.name !== 'nonce') s.setAttribute(a.name, a.value); });
    s.nonce = NONCE;
    var wait = null;
    if (old.src) { s.async = false; wait = new Promise(function (done) { s.onload = s.onerror = done; setTimeout(done, 5000); }); }
    else s.textContent = old.textContent;
    old.replaceWith(s);
    return wait;
  }

  function meta(doc, sel, attr) {
    var n = doc.querySelector(sel), c = document.querySelector(sel);
    if (n && c) c.setAttribute(attr, n.getAttribute(attr) || '');
    else if (n && !c) document.head.appendChild(adopt(n));
    else if (!n && c) c.remove();
  }

  /**
   * Everything in `cur` that is not kept, not <main>, not the shell and not a script is
   * replaced by the new page's, in the new page's order. `same(el)` maps an element of the
   * new page onto the live one it stands for (or null when it is the page's own, to adopt).
   */
  function replaceAround(cur, next, same) {
    [].slice.call(cur.children).forEach(function (el) {
      if (el === main || el === shell || el.hasAttribute('data-nav-keep') || el.tagName === 'SCRIPT' || el === bar || el === live) return;
      el.remove();
    });
    var anchor = null;
    [].slice.call(next.children).forEach(function (el) {
      if (el.tagName === 'SCRIPT') return;
      var live = same(el);
      if (live) { anchor = live; return; }
      var n = adopt(el);
      if (anchor && anchor.parentNode === cur) anchor.after(n); else cur.prepend(n);
      anchor = n;
    });
  }
  function kept(el) {
    var k = el.getAttribute('data-nav-keep');
    return k ? document.querySelector('[data-nav-keep="' + k.replace(/"/g, '\\"') + '"]') : null;
  }

  /** A kept overlay stays, but its links that point at "this page" (a language switch) follow. */
  function syncKept(doc) {
    [].forEach.call(document.querySelectorAll('[data-nav-keep]'), function (el) {
      var n = doc.querySelector('[data-nav-keep="' + el.getAttribute('data-nav-keep') + '"]');
      if (!n) return;
      // And the attributes it names as the PAGE's rather than its own (Gee's default mode:
      // the help desk on help pages, the guide everywhere else).
      (el.getAttribute('data-nav-sync') || '').split(/\s+/).filter(Boolean).forEach(function (name) {
        if (n.hasAttribute(name)) el.setAttribute(name, n.getAttribute(name)); else el.removeAttribute(name);
      });
      var a = el.querySelectorAll('a[hreflang]'), b = n.querySelectorAll('a[hreflang]');
      if (a.length === b.length) for (var i = 0; i < a.length; i++) a[i].setAttribute('href', b[i].getAttribute('href'));
    });
  }

  function swap(doc) {
    document.dispatchEvent(new CustomEvent('ag:unload'));
    if (window.agPage && window.agPage._reset) window.agPage._reset();

    document.title = doc.title;
    meta(doc, 'meta[name="description"]', 'content');
    meta(doc, 'meta[name="robots"]', 'content');
    meta(doc, 'link[rel="canonical"]', 'href');
    meta(doc, 'meta[name="ag-csrf"]', 'content');
    // What a refused form had in it (FormReplay): csrf-fresh.js puts it back on ag:load, so
    // a form sent back — a stale token, a spam check — keeps its words without a reload.
    meta(doc, 'meta[name="ag-form-replay"]', 'content');
    body.setAttribute('data-page', doc.body.getAttribute('data-page') || '');

    var nextShell = doc.querySelector('.ag-shell');
    [].forEach.call(nextShell.attributes, function (a) { if (a.name !== 'data-scrolled') shell.setAttribute(a.name, a.value); });
    replaceAround(shell, nextShell, function (el) { return el.id === 'main' ? main : kept(el); });
    replaceAround(body, doc.body, function (el) { return el.classList.contains('ag-shell') ? shell : kept(el); });
    syncKept(doc);

    var next = doc.getElementById('main');
    [].forEach.call(next.attributes, function (a) { if (a.name !== 'aria-busy') main.setAttribute(a.name, a.value); });
    main.replaceChildren.apply(main, [].map.call(next.childNodes, adopt));

    var waits = [];
    [].forEach.call(main.querySelectorAll('script'), function (s) { if (runnable(s)) waits.push(revive(s)); });
    [].forEach.call(document.querySelectorAll('body script[data-nav="rerun"]'), function (s) { if (!main.contains(s)) s.remove(); });
    [].forEach.call(doc.querySelectorAll('body script'), function (s) {
      if (!runnable(s) || s.getAttribute('data-nav') === 'shell' || next.contains(s)) return;
      if (s.getAttribute('data-nav') === 'once' && s.src
          && [].some.call(document.querySelectorAll('script[src]'), function (x) { return x.src === s.src; })) return;
      var n = document.importNode(s, true);
      body.appendChild(n);
      waits.push(revive(n));
    });
    // A shell script stays loaded, but what the server wrote onto it for THIS page (ga.js's
    // redacted path) is the new page's: copied across before anybody hears ag:load.
    [].forEach.call(document.querySelectorAll('body script[data-nav="shell"][src]'), function (s) {
      var base = s.getAttribute('src').split('?')[0].replace(/\.[0-9a-f]{10}\.js$/, '.js');
      var n = [].filter.call(doc.querySelectorAll('body script[data-nav="shell"][src]'), function (x) {
        return x.getAttribute('src').split('?')[0].replace(/\.[0-9a-f]{10}\.js$/, '.js') === base;
      })[0];
      if (n) [].forEach.call(n.attributes, function (a) { if (/^data-(?!nav$)/.test(a.name)) s.setAttribute(a.name, a.value); });
    });
    // The page is SHOWN now; its scripts finish behind it. Waiting for them first held every
    // navigation for as long as the slowest script took to arrive (measured: a page with two
    // scripts of its own appeared ~400ms later than one with none, on a 400ms link).
    Promise.all(waits.filter(Boolean)).then(function () {
      stuck = unsafe(document);
      document.dispatchEvent(new CustomEvent('ag:load', { detail: { root: main } }));
    });
    return Promise.resolve();
  }

  // ── listening ────────────────────────────────────────────────────────────────
  function optedOut(el) { return !!(el && el.closest && el.closest('[data-nav="off"]')); }
  function linkOf(e) {
    var a = e.target.closest && e.target.closest('a[href]');
    return a ? linkUrl(a) : null;
  }
  function linkUrl(a) {
    if (!a || optedOut(a) || a.hasAttribute('download')) return null;
    var t = a.getAttribute('target');
    if (t && t !== '_self') return null;
    var raw = a.getAttribute('href');
    if (!raw || raw.charAt(0) === '#' || /^(mailto|tel|sms|javascript|whatsapp):/i.test(raw)) return null;
    if (/(^|\s)(nofollow|external)(\s|$)/.test(a.getAttribute('rel') || '')) return null;
    var u = new URL(a.href, location.href);
    if (!eligible(u)) return null;
    if (key(u) === here() && u.hash) return null;
    return u;
  }

  // On WINDOW, not the document: every page script's own click handler on the document has
  // run first, whenever it was added, and may have prevented the default (console-nav.js).
  window.addEventListener('click', function (e) {
    if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    var u = linkOf(e);
    if (!u) return;
    e.preventDefault();
    var a = e.target.closest('a[href]'), bar = a.closest('[data-tabs]');
    go(u.href, { keep: u.pathname === location.pathname, tabBar: bar, tabLink: a });
  });

  /* A POST, without a reload. The redirect is never FOLLOWED by fetch: a cross-origin one
     (a payment gateway) would be refused after the POST had already happened, and the only
     way left to get there would be to submit again — twice the payment. So the server
     answers with the destination (SiteNavPostMiddleware) and this decides: here → fetch
     and swap; elsewhere → an ordinary navigation. Whatever goes wrong AFTER the request was
     sent, the form is never sent again: the page is fetched fresh instead, and says what
     happened. The one exception is a refusal the server made without doing anything (403
     with no page — the token check), where submitting natively is safe and recovers. */
  function postOk(u) { return u.origin === location.origin && !FILE.test(u.pathname) && !/logout/.test(u.pathname); }
  function post(f, b, action) {
    if (f.getAttribute('data-nav-busy')) return;
    f.setAttribute('data-nav-busy', '1');
    var fd;
    try { fd = new FormData(f, b); } catch (_) { fd = new FormData(f); if (b && b.name) fd.append(b.name, b.value); }
    var enc = ((b && b.getAttribute('formenctype')) || f.getAttribute('enctype') || '').toLowerCase();
    var body = enc === 'multipart/form-data' ? fd : new URLSearchParams(fd);
    var done = function () { f.removeAttribute('data-nav-busy'); };
    busy(true);
    cache.clear();   // anything prefetched before this POST may be the page before it
    fetch(action.href, { method: 'POST', body: body, credentials: 'same-origin', redirect: 'manual',
                         headers: { 'Accept': 'text/html,application/xhtml+xml', 'X-Site-Nav': '1', 'X-Site-Nav-Post': '1' } })
      .then(function (res) {
        var to = res.headers.get('X-Site-Nav-Location');
        if (to) {
          done();
          var u = new URL(to, action.href);
          if (u.origin === location.origin && eligible(u) && !stuck) { busy(false); go(u.href, { fresh: true }); }
          else location.assign(u.href);
          return;
        }
        var type = (res.headers.get('Content-Type') || '').toLowerCase();
        var disp = res.headers.get('Content-Disposition') || '';
        if (/attachment/i.test(disp)) {
          return res.blob().then(function (blob) {
            var m = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(disp);
            var a = document.createElement('a');
            a.href = URL.createObjectURL(blob); a.download = m ? decodeURIComponent(m[1]) : '';
            document.body.appendChild(a); a.click(); a.remove();
            setTimeout(function () { URL.revokeObjectURL(a.href); }, 4000);
            busy(false); done();
          });
        }
        if (type.indexOf('text/html') !== -1) {
          return res.text().then(function (html) {
            done();
            // The answer IS a page (a form shown again with what was wrong). It stays at
            // this address: pushing the form's action would make a refresh a GET of a POST.
            return apply({ url: location.href, html: html, status: res.status }, new URL(location.href), { replace: true, keep: true });
          });
        }
        done(); busy(false);
        if (res.status === 403) { nativeSubmit(f, b); return; }
        go(location.href, { fresh: true, replace: true, keep: true });
      })
      .catch(function () { done(); busy(false); go(location.href, { fresh: true, replace: true, keep: true }); });
  }
  function nativeSubmit(f, b) {
    f.setAttribute('data-nav', 'off');
    if (b && b.name) { var h = document.createElement('input'); h.type = 'hidden'; h.name = b.name; h.value = b.value; f.appendChild(h); }
    HTMLFormElement.prototype.submit.call(f);
  }

  // A search, a filter: GET, swapped. A POST: post() above.
  window.addEventListener('submit', function (e) {
    if (e.defaultPrevented) return;
    var f = e.target, b = e.submitter || null;
    if (optedOut(f) || optedOut(b)) return;
    var method = ((b && b.getAttribute('formmethod')) || f.getAttribute('method') || 'get').toLowerCase();
    if (method === 'post') {
      var pt = (b && b.getAttribute('formtarget')) || f.getAttribute('target');
      if ((pt && pt !== '_self') || stuck || !window.fetch || !window.FormData) return;
      var pa = new URL((b && b.getAttribute('formaction')) || f.getAttribute('action') || location.href, location.href);
      if (!postOk(pa)) return;
      e.preventDefault();
      post(f, b, pa);
      return;
    }
    if (method !== 'get') return;
    var target = (b && b.getAttribute('formtarget')) || f.getAttribute('target');
    if (target && target !== '_self') return;
    var action = new URL((b && b.getAttribute('formaction')) || f.getAttribute('action') || location.href, location.href);
    if (!eligible(action) || stuck) return;
    var fd;
    try { fd = new FormData(f, b); } catch (_) { fd = new FormData(f); if (b && b.name) fd.append(b.name, b.value); }
    var q = new URLSearchParams();
    fd.forEach(function (v, k) { if (typeof v === 'string') q.append(k, v); });
    action.search = q.toString();
    e.preventDefault();
    go(action.href, { keep: action.pathname === location.pathname });
  });

  var hoverTimer = 0;
  document.addEventListener('pointerover', function (e) {
    if (e.pointerType === 'touch') return;
    var u = linkOf(e);
    clearTimeout(hoverTimer);
    if (u) hoverTimer = setTimeout(function () { prefetch(u); }, 70);
  });
  document.addEventListener('pointerout', function () { clearTimeout(hoverTimer); });
  document.addEventListener('touchstart', function (e) { var u = linkOf(e); if (u) prefetch(u); }, { passive: true });

  if ('scrollRestoration' in history) history.scrollRestoration = 'manual';
  try { history.replaceState(Object.assign({}, history.state || {}, { ag: 1, y: main.scrollTop }), ''); } catch (_) {}
  window.addEventListener('popstate', function (e) {
    if (here() === shown) return;
    // An entry of ours, or ANY entry for another path: a page script's own history (Discover's
    // tabs) is that page's to handle only while that page is on screen. Back from somewhere
    // else into one of its entries is a navigation, or the address and the page would differ.
    var shownPath = shown.split('?')[0];
    if (!(e.state && e.state.ag) && location.pathname === shownPath) return;
    go(location.href, { pop: true, y: (e.state && e.state.y) || 0 });
  });

  warmSoon();

  /* `reload(hash)`: this page again, fresh from the server, swapped in place — for a script
     whose action changed what the page shows (a vote confirmed, a ticket claimed). It used
     to be location.reload(): a white page and every shared script parsed again, after the
     one moment somebody had just done something. The history entry is replaced, not added,
     and the reader stays where they were unless a hash says where to go. */
  window.agNav = { go: function (href) { go(href); }, prefetch: function (href) { prefetch(new URL(href, location.href)); },
                   reload: function (hash) { go(location.pathname + location.search + (hash || ''), { replace: true, fresh: true, keep: true }); } };
})();
