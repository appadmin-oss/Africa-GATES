/* /my-work/{token}: the questionnaire as one question at a time, dictation into the field it
 * was started from, and the optional spoken introduction (templates/pages/my-work.twig).
 *
 * Progressive: without this file the page is the whole form and it works. With it, each
 * fieldset is a step. Steps are HIDDEN, never removed, so every answer is still in the form
 * when it is posted. Next is the primary control; the map jumps to any step.
 */
(function () {
  'use strict';
  var form = document.querySelector('[data-mw-form]');
  var token = form ? form.getAttribute('data-token') : '';
  var csrf = function () { var i = document.querySelector('input[name="_token"]'); return i ? i.value : ''; };

  // ── steps ──────────────────────────────────────────────────────────────────
  if (form) {
    var steps = Array.prototype.slice.call(form.querySelectorAll('[data-mw-step]'));
    var map = form.querySelector('[data-mw-map]');
    var dots = map ? map.querySelectorAll('[data-mw-goto]') : [];
    var at = 0;
    // A missing-answer link (#q-slug) opens on that question rather than the first.
    var hash = location.hash.replace('#', '');
    steps.forEach(function (s, i) { if (s.id && s.id === hash) at = i; });
    // Which step a save or an upload should bring the person back to (MyWorkController).
    var atField = form.querySelector('[data-mw-at]');
    // The map's one line: "Question n of N", or "Questions" on the works and send steps, whose
    // own buttons beside it already say where the person is.
    var jump = form.querySelector('[data-mw-jump]');
    var where = form.querySelector('[data-mw-where]');
    var nq = steps.length - 2;
    // The send step's review, recomputed from the boxes as they are now — the server's copy is
    // from the last save. Same rule as QuestionnaireChat::readiness(): required and empty.
    var ready = form.querySelector('[data-mw-ready]');
    var review = function () {
      if (!ready) return;
      var left = 0;
      ready.querySelectorAll('[data-mw-needs]').forEach(function (li) {
        var f = document.getElementById(li.getAttribute('data-mw-needs'));
        li.hidden = !!(f && f.value.trim());
        if (!li.hidden) left++;
      });
      var h = ready.querySelector('[data-mw-ready-h]');
      if (h) h.textContent = left === 0 ? ready.getAttribute('data-mw-none')
        : left === 1 ? ready.getAttribute('data-mw-one')
        : ready.getAttribute('data-mw-many').replace('%n%', String(left));
      var ul = ready.querySelector('[data-mw-todo]');
      if (ul) ul.hidden = left === 0;
    };
    var show = function (n, focus) {
      at = Math.max(0, Math.min(steps.length - 1, n));
      steps.forEach(function (s, i) { s.hidden = i !== at; });
      if (atField) atField.value = steps[at].id || '';
      if (where) {
        var wl = where.querySelector('[data-mw-where-l]'), ws = where.querySelector('[data-mw-where-s]');
        var all = where.getAttribute('data-mw-all');   // Works and Send are the buttons beside it
        if (wl) wl.textContent = at < nq ? where.getAttribute('data-mw-of').replace('%n%', String(at + 1)) : all;
        if (ws) ws.textContent = at < nq ? where.getAttribute('data-mw-of-short').replace('%n%', String(at + 1)) : all;
      }
      if (jump) jump.open = false;
      if (at === steps.length - 1) review();
      for (var d = 0; d < dots.length; d++) {
        var f = steps[d] && steps[d].querySelector('textarea, input:not([type=hidden]), select');
        dots[d].classList.toggle('is-done', !!(f && f.value.trim()));
        if (d === at) dots[d].setAttribute('aria-current', 'step'); else dots[d].removeAttribute('aria-current');
      }
      if (focus) {
        // Land the same way every time: when the person has scrolled past the step row (Next at
        // the foot of a long answer), bring the row to the top of the screen. Focusing the
        // heading alone scrolled only as far as the heading, and left half a line of the intro
        // hanging under the app bar (9 Dec 2026). Already in view: nothing moves.
        var top = map && !map.hidden ? map : steps[at];
        var sc = form.closest('.ag-main');
        var edge = sc ? sc.getBoundingClientRect().top : 0;
        // By distance, not scrollIntoView: that honours the shell's 64px scroll-padding, which is
        // room for a sticky toolbar this page does not have, and parks the row under the intro.
        var off = top.getBoundingClientRect().top - edge;
        if (off < 0) { if (sc) sc.scrollTop += off - 12; else window.scrollBy(0, off - 12); }
        var l = steps[at].querySelector('legend');
        if (l) { l.tabIndex = -1; l.focus({ preventScroll: true }); }
      }
    };
    form.querySelectorAll('[data-mw-nav]').forEach(function (n) { n.hidden = false; });
    if (map) map.hidden = false;
    // ── how close a long answer is to its limit ──
    var near = form.getAttribute('data-mw-near') || '', full = form.getAttribute('data-mw-full') || '';
    var counted = function (c) {
      var f = document.getElementById(c.id.replace(/^c-/, 'a-'));
      if (!f) return;
      var max = parseInt(c.getAttribute('data-mw-count'), 10) || 0, n = f.value.length;
      var fmt = function (x) { return x.toLocaleString(); };
      c.hidden = !max || n < max * 0.8;
      c.classList.toggle('is-full', n >= max);
      c.textContent = (n >= max ? full : near).replace('%n%', fmt(n)).replace('%m%', fmt(max));
    };
    var counts = form.querySelectorAll('[data-mw-count]');
    counts.forEach(counted);
    form.addEventListener('input', function (e) {
      var c = e.target.id ? document.getElementById(e.target.id.replace(/^a-/, 'c-')) : null;
      if (c && c.hasAttribute('data-mw-count')) counted(c);
    });

    // ── saving in the background ──
    // Nothing was kept until "Save and finish later" was pressed, so a phone that discarded the
    // tab — a call, a camera, ten minutes in another app — discarded the answers with it
    // (9 Dec 2026). The whole form is posted as a draft on every step change and whenever the
    // page is put away, which is the last moment a phone promises to let a page do anything.
    // FormData is built at send time, so the CSRF token is the current one (csrf-fresh.js).
    var savedLine = form.querySelector('[data-mw-saved]');
    var dirty = false, saving = false;
    form.addEventListener('input', function () { dirty = true; });
    form.addEventListener('change', function () { dirty = true; });
    // A real submit carries the same fields; a beacon behind it would only race it.
    form.addEventListener('submit', function () { dirty = false; });
    var payload = function () {
      var fd = new FormData(form);
      fd.delete('file'); fd.delete('uid');   // the upload's own fields: a file goes by Upload
      fd.set('action', 'autosave');
      return fd;
    };
    var said = function (ok) {
      if (!savedLine) return;
      savedLine.hidden = false;
      savedLine.classList.toggle('is-fail', !ok);
      savedLine.textContent = savedLine.getAttribute(ok ? 'data-mw-ok' : 'data-mw-fail');
    };
    var autosave = function (leaving) {
      if (!dirty || !token) return;
      var url = '/my-work/' + token;
      // Leaving: a beacon is the one request a browser keeps sending after the page has gone.
      if (leaving && navigator.sendBeacon) {
        if (navigator.sendBeacon(url, payload())) dirty = false;
        return;
      }
      if (saving) return;
      saving = true; dirty = false;
      fetch(url, { method: 'POST', body: payload(), credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.ok ? r.json() : { ok: false }; })
        .then(function (j) { if (!(j && j.ok)) dirty = true; said(!!(j && j.ok)); },
              function () { dirty = true; said(false); })
        .then(function () { saving = false; });
    };
    var ag = window.agPage;
    if (ag) {
      ag.on(document, 'visibilitychange', function () { if (document.visibilityState === 'hidden') autosave(true); });
      ag.on(window, 'pagehide', function () { autosave(true); });
      ag.leave(function () { autosave(true); });   // a link followed inside the site (site-nav)
    }

    form.addEventListener('click', function (e) {
      var b = e.target.closest('[data-mw-next],[data-mw-back],[data-mw-goto]');
      if (b) autosave(false);
      if (!b) return;
      if (b.hasAttribute('data-mw-next')) show(at + 1, true);
      else if (b.hasAttribute('data-mw-back')) show(at - 1, true);
      else show(parseInt(b.getAttribute('data-mw-goto'), 10) || 0, true);
    });
    show(at, false);

    // Return in a one-line answer saved the whole form and reloaded the page, under a key iOS
    // labels "Go" (9 Dec 2026). On a question it means Next, and the keyboard says so
    // (enterkeyhint). Elsewhere it still saves — the hidden first Save — which loses nothing.
    form.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter' || e.isComposing || e.target.tagName !== 'INPUT') return;
      var step = e.target.closest('[data-mw-step]');
      var next = step && step.id.indexOf('q-') === 0 ? step.querySelector('[data-mw-next]') : null;
      if (!next) return;
      e.preventDefault();
      next.click();
    });

    // "Add another work": only one blank item is drawn, so copy it, renumbered, up to the cap.
    var more = form.querySelector('[data-mw-more]');
    if (more) {
      var max = parseInt(more.getAttribute('data-mw-max'), 10) || 0;
      var works = function () { return form.querySelectorAll('[data-mw-work]'); };
      var sync = function () { more.hidden = works().length >= max; };
      more.addEventListener('click', function () {
        var all = works(), last = all[all.length - 1];
        if (!last || all.length >= max) return;
        var n = all.length, copy = last.cloneNode(true);
        copy.querySelectorAll('[name]').forEach(function (f) {
          f.name = f.name.replace(/^w\[\d+\]/, 'w[' + n + ']');
          if (/\[uid\]$/.test(f.name)) f.value = 'w' + (n + 1) + '-' + Date.now().toString(36);
          else if (f.tagName === 'SELECT') f.selectedIndex = 0;
          else f.value = '';
        });
        copy.querySelectorAll('.mw__file').forEach(function (x) { x.remove(); });
        last.parentNode.insertBefore(copy, last.nextSibling);
        sync();
        var first = copy.querySelector('input:not([type=hidden])');
        if (first) first.focus();
      });
      sync();
    }
    // A link to a question ON this page — "these still need an answer" after a refused send —
    // only changes the hash, and the step it names is hidden, so the link did nothing (9 Dec
    // 2026). The click opens the step and focuses its question; the browser's own jump is held
    // back, because it would move focus to the top of the page after ours. Bound on the page's own wrapper, not the document (site-nav swaps this page).
    var wrap = form.closest('.mw') || form;
    wrap.addEventListener('click', function (e) {
      var a = e.target.closest && e.target.closest('a[href^="#"]');
      if (!a) return;
      // A question (#q-…) or a field inside one (#a-…, which the validator's summary links to).
      var el = document.getElementById(decodeURIComponent(a.getAttribute('href').slice(1)));
      var step = el && el.closest('[data-mw-step]');
      var i = step ? steps.indexOf(step) : -1;
      if (i < 0) return;
      e.preventDefault();
      show(i, true);
      if (history.replaceState) history.replaceState(history.state, '', '#' + steps[i].id);
    });

    // ── a file too big to keep is refused HERE, before it costs anything ───────
    // A post over the server's limit is DISCARDED by PHP — the answers travelling with the file
    // included — and the person lands on "Nothing from this submission was saved"; a file over
    // the per-file limit is refused after the trip. A phone video does either easily, on a slow
    // connection, after minutes of uploading (9 Dec 2026). So the size is checked before posting.
    var upBtn = form.querySelector('[data-mw-upload]');
    var picker = form.querySelector('input[type=file][data-max-bytes]');
    var upMsg = form.querySelector('[data-mw-upload-msg]');
    if (upBtn && picker) {
      upBtn.addEventListener('click', function (e) {
        var f = picker.files && picker.files[0];
        var max = parseInt(picker.getAttribute('data-max-bytes'), 10) || 0;
        if (f && max && f.size > max) {
          e.preventDefault();
          if (upMsg) {
            upMsg.textContent = '\u201c' + f.name + '\u201d is ' + (f.size / 1048576).toFixed(1) + ' MB, and the limit is '
              + Math.round(max / 1048576) + ' MB. Put it online and paste the link in a work\u2019s Link box, or choose a smaller file. Nothing you typed was lost.';
            upMsg.hidden = false;
          }
          picker.focus();
        } else if (upMsg) { upMsg.hidden = true; }
      });
      picker.addEventListener('change', function () { if (upMsg) upMsg.hidden = true; });
    }

    // ── a box grows with its words; a links box lists what it found ────────────
    // Where field-sizing is missing, the height follows the content here instead, so the first
    // lines are never hidden behind the box's own scrollbar (8 Dec 2026, reported from a phone).
    var sizes = window.CSS && CSS.supports && CSS.supports('field-sizing', 'content');
    var grow = function (t) {
      if (sizes) return;
      t.style.height = 'auto';
      t.style.height = Math.max(160, t.scrollHeight + 2) + 'px';
    };
    var looksLikeLink = /^(https?:\/\/)?([a-z0-9-]+\.)+[a-z]{2,}(\/\S*)?$/i;
    var listLinks = function (t) {
      var out = t.parentNode.querySelector('[data-mw-links-list]');
      if (!out) return;
      var bits = t.value.split(/\s+/).filter(function (b) { return b !== ''; });
      out.textContent = '';
      if (!bits.length) { out.hidden = true; return; }
      var links = bits.filter(function (b) { return looksLikeLink.test(b); }).length;
      var head = document.createElement('p');
      head.textContent = links === 1 ? 'We found 1 link:' : 'We found ' + links + ' links:';
      var ol = document.createElement('ol');
      bits.forEach(function (b) {
        var li = document.createElement('li');
        if (looksLikeLink.test(b)) {
          li.textContent = b.replace(/^https?:\/\/(www\.)?/i, '');
        } else {
          // Usually half of a link split by a stray Enter or space ("si=…" from a YouTube
          // share link): say so while it can still be joined back up.
          li.className = 'mw__notlink';
          li.textContent = '“' + b + '” is not a whole link. If it belongs to the link above, remove the space or line break before it.';
        }
        ol.appendChild(li);
      });
      out.appendChild(head);
      out.appendChild(ol);
      out.hidden = false;
    };
    // An answered optional question says "Next question", not "Next — or skip".
    var label = function (t) {
      var step = t.closest('[data-mw-step]');
      var btn = step && step.querySelector('[data-mw-next][data-mw-filled]');
      if (btn) btn.textContent = t.value.trim() ? btn.getAttribute('data-mw-filled') : btn.getAttribute('data-mw-empty');
    };
    form.querySelectorAll('textarea.mw__in').forEach(function (t) {
      grow(t);
      if (t.hasAttribute('data-mw-links')) listLinks(t);
    });
    form.addEventListener('input', function (e) {
      var t = e.target;
      if (!t.classList || !t.classList.contains('mw__in')) return;
      if (t.tagName === 'TEXTAREA') grow(t);
      if (t.hasAttribute('data-mw-links')) listLinks(t);
      label(t);
    });
    // A step shown after load had no height to measure while hidden.
    form.addEventListener('click', function (e) {
      if (!e.target.closest('[data-mw-next],[data-mw-back],[data-mw-goto]')) return;
      var t = steps[at] && steps[at].querySelector('textarea.mw__in');
      if (t) grow(t);
    });
  }

  // ── recording (dictation and the introduction share it) ────────────────────
  var canRecord = !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia && window.MediaRecorder);
  function record(btn, onDone, maxSeconds) {
    if (btn._rec) { btn._rec.stop(); return; }
    navigator.mediaDevices.getUserMedia({ audio: true }).then(function (stream) {
      var chunks = [], rec = new MediaRecorder(stream);
      btn._rec = rec; btn.setAttribute('aria-pressed', 'true'); btn._label = btn.textContent; btn.textContent = 'Stop';
      rec.ondataavailable = function (e) { if (e.data.size) chunks.push(e.data); };
      rec.onstop = function () {
        stream.getTracks().forEach(function (t) { t.stop(); });
        btn._rec = null; btn.setAttribute('aria-pressed', 'false'); btn.textContent = btn._label;
        onDone(new Blob(chunks, { type: rec.mimeType || 'audio/webm' }));
      };
      rec.start();
      if (maxSeconds) setTimeout(function () { if (btn._rec === rec) rec.stop(); }, maxSeconds * 1000);
    }).catch(function () {
      btn.textContent = 'Your phone may be asking for permission — allow it, then try again';
    });
  }
  function post(path, fields, blob) {
    var fd = new FormData();
    fd.append('_token', csrf());
    Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
    if (blob) fd.append('audio', blob, 'answer.webm');
    return fetch('/my-work/' + token + path, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); });
  }

  if (form && canRecord) {
    form.addEventListener('click', function (e) {
      var b = e.target.closest('[data-mw-dictate]');
      if (!b) return;
      var field = document.getElementById(b.getAttribute('data-mw-dictate'));
      record(b, function (blob) {
        b.disabled = true;
        post('/listen', {}, blob).then(function (r) {
          b.disabled = false;
          if (r && r.ok && r.text && field) field.value = (field.value ? field.value.replace(/\s*$/, ' ') : '') + r.text;
          else if (r && r.message) b.textContent = r.message;
        }).catch(function () { b.disabled = false; });
      }, 120);
    });
  } else if (form) {
    form.querySelectorAll('[data-mw-dictate]').forEach(function (b) { b.hidden = true; });
  }

  var intro = document.querySelector('[data-mw-intro]');
  if (intro) {
    var state = intro.querySelector('[data-mw-intro-state]');
    var max = parseInt(intro.getAttribute('data-max'), 10) || 60;
    var done = function (r) { if (r && r.message && state) state.textContent = r.message; if (r && r.ok) setTimeout(function () { if (window.agNav && window.agNav.reload) window.agNav.reload(); else location.reload(); }, 900); };
    var rec = intro.querySelector('[data-mw-intro-rec]');
    if (rec && canRecord) rec.addEventListener('click', function () { record(rec, function (blob) { post('/intro', { action: 'record' }, blob).then(done); }, max); });
    else if (rec) rec.hidden = true;
    intro.querySelectorAll('[data-mw-intro-act]').forEach(function (b) {
      b.addEventListener('click', function () { post('/intro', { action: b.getAttribute('data-mw-intro-act') }).then(done); });
    });
  }
})();
