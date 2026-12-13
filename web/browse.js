// The home page's tabbed cam browser. The page works without this: tabs and pills are links,
// and the forms reload the page. With it, picks and searches filter the cams in place, the
// counts follow them, and the signup and recent sightings are refreshed from the server.
(function () {
  var root = document.querySelector('[data-browse]');
  var dataEl = document.getElementById('cam-data');
  if (!root || !dataEl || !window.history || !window.fetch || !window.DOMParser) return;
  var data = JSON.parse(dataEl.textContent);
  var form = root.querySelector('[data-filters]');
  var searchBox = root.querySelector('[data-search]');
  var hideBox = root.querySelector('[data-hide]');
  var tab = root.getAttribute('data-tab') || 'cams';
  var x = '<svg aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg>';
  var lens = '<svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/></svg>';

  function all(sel, el) { return Array.prototype.slice.call((el || root).querySelectorAll(sel)); }
  all('[data-nojs]').forEach(function (el) { el.hidden = true; });
  all('[data-jsonly]').forEach(function (el) { el.hidden = false; });

  // Same rules as normalize_search() in lib.php.
  function normalize(s) {
    s = s.toLowerCase().replace(/[^\p{L}\p{N}' -]+/gu, ' ').replace(/\s+/g, ' ').trim();
    return Array.from(s).slice(0, 40).join('').trim();
  }
  function picks(kind) {
    return all('input[name="' + kind + '[]"]:checked').map(function (i) { return i.value; });
  }
  function state() {
    return { site: picks('site'), animal: picks('animal'), q: normalize(searchBox ? searchBox.value : ''), hide: !!(hideBox && hideBox.checked) };
  }
  // A cam matches when it fits every kind of pick (any one site, any one animal) and the search.
  function matches(cam, s, skip) {
    if (skip !== 'site' && s.site.length && s.site.indexOf(cam.site) < 0) return false;
    if (skip !== 'animal' && s.animal.length && !cam.animals.some(function (a) { return s.animal.indexOf(a) >= 0; })) return false;
    if (s.q && cam.text.indexOf(s.q) < 0) return false;
    return true;
  }
  function query(s, withTab) {
    var q = [];
    if (s.site.length) q.push('site=' + s.site.map(encodeURIComponent).join(','));
    if (s.animal.length) q.push('animal=' + s.animal.map(encodeURIComponent).join(','));
    if (s.q) q.push('q=' + encodeURIComponent(s.q));
    if (s.hide) q.push('hide=1');
    if (withTab && tab !== 'cams') q.push('tab=' + tab);
    return q.length ? '?' + q.join('&') : '';
  }

  function pill(kind, value, s) {
    var a = document.createElement('a');
    var rest = { site: s.site.slice(), animal: s.animal.slice(), q: s.q, hide: s.hide };
    if (kind === 'search') {
      rest.q = '';
      a.className = 'pill search';
      a.setAttribute('aria-label', 'Remove search ' + value);
      a.innerHTML = lens + '<span></span>' + x;
      a.querySelector('span').textContent = '“' + value + '”';
    } else {
      rest[kind] = rest[kind].filter(function (v) { return v !== value; });
      var name = (data.names[kind] || {})[value] || value;
      a.className = 'pill';
      a.setAttribute('data-value', value);
      a.setAttribute('aria-label', 'Remove ' + name);
      a.innerHTML = '<span></span>' + x;
      a.querySelector('span').textContent = name;
    }
    a.setAttribute('data-kind', kind);
    a.href = './' + query(rest, true);
    return a;
  }

  var refreshTimer = null;
  var refreshing = null;
  function apply() {
    var s = state();
    var total = 0, feeds = 0, alerts = 0;
    var siteCounts = {}, animalCounts = {};
    Object.keys(data.cams).forEach(function (slug) {
      var cam = data.cams[slug];
      var match = matches(cam, s);
      if (match) { if (cam.feed) feeds++; else alerts++; }
      // Hiding cams without alerts leaves them out of the cards and the counts.
      var shown = !(s.hide && cam.feed);
      var on = match && shown;
      if (on) total++;
      var card = root.querySelector('[data-cam="' + slug + '"]');
      if (card) card.hidden = !on;
      if (!shown) return;
      if (matches(cam, s, 'site')) siteCounts[cam.site] = (siteCounts[cam.site] || 0) + 1;
      if (matches(cam, s, 'animal')) cam.animals.forEach(function (a) { animalCounts[a] = (animalCounts[a] || 0) + 1; });
    });
    all('[data-total]').forEach(function (el) { el.textContent = total; });
    all('[data-total-text]').forEach(function (el) { el.textContent = total + (total === 1 ? ' cam' : ' cams'); });
    root.querySelector('[data-empty]').hidden = total > 0;
    all('[data-feed-count]').forEach(function (el) { el.textContent = feeds; });
    var note = root.querySelector('[data-cam-note]');
    if (note) {
      note.textContent = s.hide && feeds
        ? (feeds === 1 ? '1 more cam matches but can’t send alerts.' : feeds + ' more cams match but can’t send alerts.') +
          ' Untick “Hide cams without alerts” to see ' + (feeds === 1 ? 'it' : 'them') + '.'
        : !s.hide && feeds
          ? 'Searches cam, site and animal names. Cams marked “No alerts” can be watched, but Spotted can’t check them, so they’re left out of alerts.'
          : 'Searches cam, site and animal names. A search is kept with your picks, so your alerts can follow it too.';
    }

    [['site', siteCounts], ['animal', animalCounts]].forEach(function (k) {
      all('input[name="' + k[0] + '[]"]').forEach(function (input) {
        var n = k[1][input.value] || 0;
        var label = input.closest('label');
        label.querySelector('[data-count]').textContent = n;
        label.classList.toggle('zero', !n && !input.checked);
        label.classList.toggle('gone', s.hide && label.hasAttribute('data-feed-only') && !input.checked);
      });
      var tabCount = root.querySelector('[data-tab="' + k[0] + 's"] [data-listcount]');
      if (tabCount) tabCount.textContent = all('input[name="' + k[0] + '[]"]').filter(function (i) { return !i.closest('label').classList.contains('gone'); }).length;
      var hint = root.querySelector('[data-hint="' + k[0] + '"]');
      if (hint) {
        var others = (k[0] === 'site' ? s.animal.length : s.site.length) || s.q;
        var noun = k[0] === 'site' ? 'Sites' : 'Animals';
        hint.textContent = (others
          ? 'Numbers count cams that match your other picks. ' + noun + ' without any are faded at the end.'
          : 'Numbers count each ' + k[0] + '’s cams.') +
          (!hideBox ? '' : s.hide ? ' ' + noun + ' with only cams Spotted can’t check are hidden.' : ' “No alerts” marks ones whose cams Spotted can’t check.');
      }
    });

    var pills = root.querySelector('[data-pills]');
    pills.textContent = '';
    if (s.q) pills.appendChild(pill('search', s.q, s));
    s.site.forEach(function (v) { pills.appendChild(pill('site', v, s)); });
    s.animal.forEach(function (v) { pills.appendChild(pill('animal', v, s)); });
    var any = s.site.length || s.animal.length || s.q;
    root.querySelector('[data-none]').hidden = !!any;
    root.querySelector('[data-actions]').hidden = !any;
    var sub = root.querySelector('[data-subscribe]');
    if (sub) sub.hidden = !alerts;

    history.replaceState(null, '', './' + query(s, true) + location.hash);
    // The signup form and recent sightings come from the server, once the picks settle.
    clearTimeout(refreshTimer);
    refreshTimer = setTimeout(function () { refresh('./' + query(s, false)); }, 400);
  }

  function refresh(url) {
    if (refreshing) refreshing.abort();
    refreshing = typeof AbortController === 'function' ? new AbortController() : null;
    fetch(url, { signal: refreshing ? refreshing.signal : undefined, credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.text() : Promise.reject(r.status); })
      .then(function (html) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        ['signup', 'recent'].forEach(function (id) {
          var fresh = doc.getElementById(id), old = document.getElementById(id);
          if (!fresh || !old) return;
          // Keep an email address the visitor has started typing.
          var typed = old.querySelector('input[type=email]');
          var target = fresh.querySelector('input[type=email]');
          if (typed && target && typed.value) target.value = typed.value;
          old.replaceWith(document.importNode(fresh, true));
        });
      })
      .catch(function () {});
  }

  // Items with something to show come first, then by name. Done when a tab opens rather than on
  // every tick, so a list doesn't jump about while the visitor is choosing from it.
  function sortList(panel) {
    var list = panel.querySelector('.checklist');
    if (!list) return;
    var labels = all('label', list);
    labels.sort(function (a, b) {
      var la = a.classList.contains('zero') ? 1 : 0, lb = b.classList.contains('zero') ? 1 : 0;
      return la - lb || a.getAttribute('data-name').localeCompare(b.getAttribute('data-name'));
    });
    labels.forEach(function (l) { list.appendChild(l); });
  }

  function showTab(name) {
    tab = name;
    all('[role=tab]').forEach(function (t) { t.setAttribute('aria-selected', t.getAttribute('data-tab') === name ? 'true' : 'false'); });
    all('[data-panel]').forEach(function (p) {
      p.hidden = p.getAttribute('data-panel') !== name;
      if (!p.hidden) sortList(p);
    });
    root.querySelector('[data-tab-input]').value = name;
    history.replaceState(null, '', './' + query(state(), true) + location.hash);
  }

  all('[role=tab]').forEach(function (t) {
    t.addEventListener('click', function (e) {
      if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
      e.preventDefault();
      showTab(t.getAttribute('data-tab'));
    });
    // Arrow keys move between tabs, as in other tab lists.
    t.addEventListener('keydown', function (e) {
      if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
      var tabs = all('[role=tab]');
      var i = tabs.indexOf(t) + (e.key === 'ArrowRight' ? 1 : -1);
      var next = tabs[(i + tabs.length) % tabs.length];
      e.preventDefault();
      showTab(next.getAttribute('data-tab'));
      next.focus();
    });
  });

  form.addEventListener('change', function (e) {
    if (e.target.type === 'checkbox') apply();
  });
  form.addEventListener('submit', function (e) { e.preventDefault(); apply(); });
  if (searchBox) {
    var typing = null;
    searchBox.addEventListener('input', function () {
      clearTimeout(typing);
      typing = setTimeout(apply, 200);
    });
  }

  // "Find a site" and "Find an animal" only narrow their own list; they aren't picks.
  all('[data-find]').forEach(function (box) {
    var panel = box.closest('[data-panel]');
    box.addEventListener('input', function () {
      var q = box.value.trim().toLowerCase();
      var shown = 0;
      all('.checklist label', panel).forEach(function (l) {
        l.hidden = q !== '' && l.getAttribute('data-name').indexOf(q) < 0;
        if (!l.hidden) shown++;
      });
      panel.querySelector('[data-nomatch]').hidden = shown > 0;
    });
  });

  root.addEventListener('click', function (e) {
    var a = e.target.closest('.pill, [data-clear]');
    if (!a || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    e.preventDefault();
    var kind = a.getAttribute('data-kind');
    if (a.hasAttribute('data-clear') || kind === 'search') {
      if (searchBox) searchBox.value = '';
    }
    all('input[name="site[]"], input[name="animal[]"]').forEach(function (i) {
      if (a.hasAttribute('data-clear') || (i.name === kind + '[]' && i.value === a.getAttribute('data-value'))) i.checked = false;
    });
    apply();
  });
})();

// "Play here" on a YouTube cam swaps the tile for YouTube's player. Nothing is loaded from YouTube
// until then. Without JavaScript the button is a plain link to the cam's page.
(function () {
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a[data-embed]');
    if (!a || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    e.preventDefault();
    var tile = a.closest('[data-player]');
    var frame = document.createElement('iframe');
    frame.src = a.getAttribute('data-embed');
    frame.title = a.getAttribute('data-title') || 'Live cam';
    frame.allow = 'autoplay; encrypted-media; picture-in-picture; fullscreen';
    frame.allowFullscreen = true;
    frame.referrerPolicy = 'strict-origin-when-cross-origin';
    tile.textContent = '';
    tile.classList.add('playing');
    tile.appendChild(frame);
    frame.focus();
  });
})();

// The How it works panel's close button. Closing it is remembered in this browser only
// (localStorage, never sent anywhere); a script in index.php hides the panel on later visits.
(function () {
  var intro = document.querySelector('[data-intro]');
  var close = intro && intro.querySelector('[data-intro-close]');
  var open = document.querySelector('[data-intro-open]');
  if (!close || !open) return;
  close.hidden = false;
  close.addEventListener('click', function () {
    document.documentElement.classList.add('intro-closed');
    try { localStorage.setItem('spotted-intro-closed', '1'); } catch (e) {}
    open.focus();
  });
  // The "How it works" link that replaces it brings it back, rather than going to the About page.
  open.addEventListener('click', function (e) {
    e.preventDefault();
    document.documentElement.classList.remove('intro-closed');
    try { localStorage.removeItem('spotted-intro-closed'); } catch (e2) {}
    close.focus();
  });
})();
