/*
 * /love-exchange/ask — the place fields lead to a station.
 *
 * As Country, State and Local Government change, the page asks /love-exchange/ask/match — the
 * same LoveExchange\Places matcher the server uses when the form arrives, so the two can never
 * name different stations — then says the match in words and selects the station. A station the
 * person chose themselves is never overwritten: they know their street, we do not.
 *
 * site-nav runs this on every visit (data-nav="rerun"), so it binds only to the form's own
 * elements and keeps nothing at the top level. Without it the form still works: the server
 * chooses the station from the place.
 */
(function () {
  var form = document.querySelector('[data-lx-ask]');
  if (!form) return;
  var country = form.querySelector('#lxfCountry');
  var state = form.querySelector('#lxfState');
  var lga = form.querySelector('#lxfLga');
  var station = form.querySelector('#lxfStation');
  var msg = form.querySelector('#lxfMatch');
  var list = document.getElementById('lxfLgaList');
  if (!country || !state || !lga || !station || !msg) return;

  // After a refused submit, start at the summary of what to fix (GOV.UK's error summary pattern).
  var summary = document.querySelector('.lxp-errors');
  if (summary) summary.focus();

  var chosenByPerson = false;
  var seq = 0;
  var timer = null;

  station.addEventListener('change', function () { chosenByPerson = station.value !== ''; });

  function fillSuggestions(names) {
    if (!list || list.getAttribute('data-for') === state.value) return;
    list.setAttribute('data-for', state.value);
    list.textContent = '';
    names.forEach(function (n) { var o = document.createElement('option'); o.value = n; list.appendChild(o); });
  }

  function match() {
    var mine = ++seq;
    var q = 'country=' + encodeURIComponent(country.value) + '&state=' + encodeURIComponent(state.value)
          + '&lga=' + encodeURIComponent(lga.value.trim());
    fetch('/love-exchange/ask/match?' + q, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (m) {
        if (!m || mine !== seq) return;            // an older answer arriving late is ignored
        fillSuggestions(m.lgas || []);
        msg.textContent = m.why || '';
        msg.hidden = !m.why;
        msg.setAttribute('data-state', m.state);
        if (!chosenByPerson) station.value = m.chosen ? String(m.chosen) : '';
      })
      .catch(function () { /* the server matches on submit anyway */ });
  }

  function soon() { clearTimeout(timer); timer = setTimeout(match, 250); }

  country.addEventListener('change', match);
  state.addEventListener('change', match);
  lga.addEventListener('input', soon);
  lga.addEventListener('change', match);
})();
