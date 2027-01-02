(function () {
  'use strict';

  // Alle kald til api.php: er enheden ikke tilmeldt, svarer adgangssystemet med en redirect
  // eller en HTML-side i stedet for JSON – så sendes brugeren til tilmeldingen.
  // Delt visning: delingsnøglen sendes med på alle kald, så det virker uden cookies.
  var delNoegle = document.body.getAttribute('data-del');
  var delHus = document.body.getAttribute('data-hus'); // valgt anden husstand i delt visning
  function medDel(url) {
    if (!delNoegle) return url;
    if (delHus && !/[?&]hus=/.test(url)) url += (url.indexOf('?') === -1 ? '?' : '&') + 'hus=' + encodeURIComponent(delHus);
    return url + (url.indexOf('?') === -1 ? '?' : '&') + 'del=' + encodeURIComponent(delNoegle);
  }
  var nativeFetch = window.fetch.bind(window);
  function fetch(url, opts) {
    url = medDel(url);
    opts = opts || {};
    opts.credentials = 'same-origin';
    return nativeFetch(url, opts).then(function (r) {
      var ct = r.headers.get('content-type') || '';
      if (r.redirected || ct.indexOf('application/json') === -1) {
        location.href = '/Web/admin/tilmeld.php';
        return new Promise(function () {}); // stop videre behandling
      }
      return r;
    });
  }

  // --- Filter på "Alle parametre" ---
  var filter = document.getElementById('filter');
  if (filter) {
    var onlySel = document.getElementById('only-selected');
    var countEl = document.getElementById('filter-count');
    var rows = Array.prototype.slice.call(document.querySelectorAll('#params tbody tr'));
    var applyFilter = function () {
      // Flere ord = alle skal findes (fx "temp bt2"); store/små bogstaver er ligegyldige
      var words = filter.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
      var only = onlySel && onlySel.checked;
      var shown = 0;
      var kf = kolFiltre();
      rows.forEach(function (tr) {
        var text = tr.dataset.search || (tr.dataset.search = Array.prototype.slice.call(tr.children, 1)
          .map(function (td) { return td.textContent; }).join(' ').toLowerCase());
        var ok = words.every(function (w) { return text.indexOf(w) !== -1; }) && (!only || tr.classList.contains('selected'))
          && kf.every(function (f) { return f(tr); });
        tr.style.display = ok ? '' : 'none';
        if (ok) shown++;
      });
      if (countEl) countEl.textContent = (words.length || only || kf.length) ? shown + ' af ' + rows.length + ' parametre' : rows.length + ' parametre';
      // Ved søgning: hop ned til listen, så resultaterne kan ses
      if (words.length && document.activeElement === filter) {
        var tbl = document.getElementById('params');
        var top = tbl.getBoundingClientRect().top;
        if (top > window.innerHeight * 0.6 || top < 0) tbl.scrollIntoView({ block: 'start', behavior: 'smooth' });
      }
    };
    // Filter pr. kolonne (thead, anden række). Værdi: tekst eller sammenligning som >20, <0, =5, >=1
    function kolFiltre() {
      var ud = [];
      document.querySelectorAll('#params [data-kolf]').forEach(function (el) {
        var k = +el.dataset.kolf, v = el.value.trim().toLowerCase();
        if (!v) return;
        if (k === 0) { ud.push(function (tr) { return tr.classList.contains('selected') === (v === 'ja'); }); return; }
        var m = k === 4 && v.match(/^(>=|<=|>|<|=)\s*(-?[\d.,]+)$/);
        if (m) {
          var tal = parseFloat(m[2].replace(',', '.'));
          ud.push(function (tr) {
            var t = tr.children[4].dataset.tal;
            if (t === undefined) return false;
            t = +t;
            return m[1] === '>' ? t > tal : m[1] === '<' ? t < tal : m[1] === '>=' ? t >= tal : m[1] === '<=' ? t <= tal : t === tal;
          });
          return;
        }
        var ord = v.split(/\s+/);
        ud.push(function (tr) {
          var t = tr.children[k].textContent.toLowerCase();
          return ord.every(function (w) { return t.indexOf(w) !== -1; });
        });
      });
      return ud;
    }
    document.querySelectorAll('#params [data-kolf]').forEach(function (el) {
      el.addEventListener(el.tagName === 'SELECT' ? 'change' : 'input', applyFilter);
    });

    // Sortering: klik på en kolonneoverskrift (igen for omvendt rækkefølge)
    var tbody = document.querySelector('#params tbody');
    var sortKol = null, sortRet = 1;
    function sortNoegle(tr, k) {
      var td = tr.children[k];
      if (k === 0) return tr.classList.contains('selected') ? 0 : 1;
      if (k === 1) return +td.textContent;
      if (k === 4) return td.dataset.tal !== undefined ? +td.dataset.tal : null;
      return td.textContent.trim().toLowerCase();
    }
    document.querySelectorAll('#params [data-kol]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var k = +btn.dataset.kol;
        sortRet = sortKol === k ? -sortRet : 1;
        sortKol = k;
        rows.sort(function (a, b) {
          var x = sortNoegle(a, k), y = sortNoegle(b, k);
          if (x === null && y === null) return 0;
          if (x === null) return 1;             // tomme værdier altid nederst
          if (y === null) return -1;
          var r = typeof x === 'number' && typeof y === 'number' ? x - y : String(x).localeCompare(String(y), 'da', { numeric: true });
          return r * sortRet || (+a.children[1].textContent - +b.children[1].textContent);
        });
        rows.forEach(function (tr) { tbody.appendChild(tr); });
        document.querySelectorAll('#params [data-kol]').forEach(function (b) {
          var on = b === btn;
          b.parentNode.setAttribute('aria-sort', on ? (sortRet > 0 ? 'ascending' : 'descending') : 'none');
          b.querySelector('.pil').textContent = on ? (sortRet > 0 ? '▲' : '▼') : '↕';
        });
      });
    });

    filter.addEventListener('keydown', function (e) { if (e.key === 'Escape') { filter.value = ''; applyFilter(); } });
    filter.addEventListener('input', applyFilter);
    if (onlySel) onlySel.addEventListener('change', applyFilter);
    initKeyfigEditor(applyFilter);
    return;
  }

  // --- Valg og rækkefølge af nøgletal (siden "Alle parametre") – gemmes med det samme ---
  function initKeyfigEditor(onChange) {
    var dataEl = document.getElementById('kf-data');
    if (!dataEl) return;
    var data = JSON.parse(dataEl.textContent);
    var sel = data.selection.slice();
    var list = document.getElementById('kf-list');
    var status = document.getElementById('kf-status');
    var saveTimer = null, pending = false;

    function setStatus(t, warn) { status.textContent = t; status.classList.toggle('warn', !!warn); }

    function save() {
      clearTimeout(saveTimer);
      pending = true;
      setStatus('Gemmer …');
      saveTimer = setTimeout(function () {
        var sending = sel.slice();
        fetch('api.php?mode=settings', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ noegletal: sending }),
        })
          .then(function (r) { return r.json().then(function (j) { if (!r.ok) throw new Error(j.error || r.status); return j; }); })
          .then(function () { pending = false; setStatus('Gemt ✓'); })
          .catch(function (e) { pending = false; setStatus('Kunne ikke gemme: ' + e.message + ' – prøv igen.', true); });
      }, 400);
    }

    function changed() { render(); save(); }

    function toggle(key) {
      var i = sel.indexOf(key);
      if (i === -1) sel.push(key); else sel.splice(i, 1);
      changed();
    }

    function render() {
      list.innerHTML = '';
      sel.forEach(function (key, i) {
        var li = document.createElement('li');
        li.dataset.key = key;
        var greb = document.createElement('span');
        greb.className = 'kf-greb';
        greb.textContent = '⠿';
        greb.title = 'Træk for at flytte';
        greb.setAttribute('aria-hidden', 'true');
        li.appendChild(greb);
        var name = document.createElement('span');
        name.className = 'name';
        name.textContent = data.labels[key] || key;
        var kind = document.createElement('span');
        kind.className = 'kind';
        kind.textContent = key.charAt(0) === 'k' ? 'beregnet' : 'id ' + key.slice(2);
        li.appendChild(name);
        li.appendChild(kind);
        [['▲', 'Flyt op', -1], ['▼', 'Flyt ned', 1], ['✕', 'Fjern', 0]].forEach(function (b) {
          var btn = document.createElement('button');
          btn.type = 'button';
          btn.textContent = b[0];
          btn.title = b[1];
          btn.setAttribute('aria-label', b[1] + ': ' + name.textContent);
          if ((b[2] === -1 && i === 0) || (b[2] === 1 && i === sel.length - 1)) btn.disabled = true;
          btn.addEventListener('click', function () {
            if (b[2] === 0) { sel.splice(i, 1); }
            else { var j = i + b[2]; var t = sel[i]; sel[i] = sel[j]; sel[j] = t; }
            changed();
          });
          li.appendChild(btn);
        });
        list.appendChild(li);
      });
      if (!sel.length) {
        var li = document.createElement('li');
        li.textContent = 'Ingen nøgletal valgt – kortet skjules på oversigten.';
        list.appendChild(li);
      }
      // Knapper i listen: "+ Vis" eller "✓ Nr. 3"
      document.querySelectorAll('.kf-toggle').forEach(function (btn) {
        var pos = sel.indexOf(btn.dataset.key);
        var on = pos !== -1;
        btn.classList.toggle('on', on);
        btn.textContent = on ? '✓ Nr. ' + (pos + 1) : '+ Vis';
        btn.title = on ? 'Vises som nr. ' + (pos + 1) + ' i nøgletal – klik for at fjerne' : 'Klik for at vise i nøgletal';
        btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        var tr = btn.closest('tr');
        if (tr) tr.classList.toggle('selected', on);
      });
      if (onChange) onChange();
    }

    // Træk-og-slip af rækkefølgen (mus, pen og finger via pointer-hændelser)
    var traek = null;
    list.addEventListener('pointerdown', function (e) {
      var li = e.target.closest('li[data-key]');
      if (!li || e.target.closest('button') || (e.pointerType === 'mouse' && e.button !== 0)) return;
      // På touch skal man tage fat i grebet, så siden stadig kan rulles på resten af rækken
      if (e.pointerType !== 'mouse' && !e.target.closest('.kf-greb')) return;
      e.preventDefault();
      traek = { li: li, id: e.pointerId, flyttet: false };
      li.classList.add('traekkes');
      list.classList.add('traek-aktiv');
      try { li.setPointerCapture(e.pointerId); } catch (err) {}
    });
    list.addEventListener('pointermove', function (e) {
      if (!traek || e.pointerId !== traek.id) return;
      e.preventDefault();
      var under = null;
      Array.prototype.some.call(list.querySelectorAll('li[data-key]'), function (l) {
        if (l === traek.li) return false;
        var r = l.getBoundingClientRect();
        if (e.clientY < r.top + r.height / 2) { under = l; return true; }
        return false;
      });
      var foer = traek.li.nextSibling;
      if (under) { if (under !== traek.li.nextSibling) list.insertBefore(traek.li, under); }
      else if (list.lastChild !== traek.li) list.appendChild(traek.li);
      if (traek.li.nextSibling !== foer) traek.flyttet = true;
      // Rul siden, når fingeren nærmer sig kanten
      if (e.clientY < 60) window.scrollBy(0, -12);
      else if (e.clientY > window.innerHeight - 60) window.scrollBy(0, 12);
    });
    function slip(e) {
      if (!traek || e.pointerId !== traek.id) return;
      traek.li.classList.remove('traekkes');
      list.classList.remove('traek-aktiv');
      var flyttet = traek.flyttet;
      traek = null;
      if (flyttet) {
        sel = Array.prototype.map.call(list.querySelectorAll('li[data-key]'), function (l) { return l.dataset.key; });
        changed();
      }
    }
    list.addEventListener('pointerup', slip);
    list.addEventListener('pointercancel', slip);

    document.querySelectorAll('.kf-toggle').forEach(function (btn) {
      btn.addEventListener('click', function () { toggle(btn.dataset.key); });
    });
    document.getElementById('kf-default').addEventListener('click', function () {
      sel = data.default.slice();
      changed();
    });
    window.addEventListener('beforeunload', function (e) { if (pending) { e.preventDefault(); e.returnValue = ''; } });
    render();
  }

  // --- Flyt nøgletalsfliserne på Nøgletal-siden (mus: hele flisen; touch/pen: grebet ⠿) ---
  (function initTileSort() {
    var grid = document.querySelector('.tiles.kf-sorter');
    if (!grid) return;
    var fuld = [];
    try { fuld = JSON.parse(grid.dataset.kfsel || '[]'); } catch (e) {}
    var traek = null, undertryk = false;
    function fliser() { return Array.prototype.slice.call(grid.querySelectorAll('.tile[data-sort]')); }

    grid.addEventListener('pointerdown', function (e) {
      var t = e.target.closest('.tile[data-sort]');
      if (!t || (e.pointerType === 'mouse' && e.button !== 0)) return;
      var greb = !!e.target.closest('.tile-greb');
      if (e.pointerType !== 'mouse' && !greb) return;   // touch uden for grebet: rul/klik som normalt
      if (greb) e.preventDefault();
      traek = { t: t, id: e.pointerId, x: e.clientX, y: e.clientY, aktiv: false,
        foer: fliser().map(function (f) { return f.dataset.sort; }).join() };
      if (greb) start();
    });
    function start() {
      traek.aktiv = true;
      traek.t.classList.add('traekkes');
      grid.classList.add('traek-aktiv');
      try { traek.t.setPointerCapture(traek.id); } catch (err) {}
    }
    grid.addEventListener('pointermove', function (e) {
      if (!traek || e.pointerId !== traek.id) return;
      if (!traek.aktiv) {
        if (Math.abs(e.clientX - traek.x) + Math.abs(e.clientY - traek.y) < 8) return;   // et klik er ikke et træk
        start();
      }
      e.preventDefault();
      var maal = null, efter = false;
      fliser().some(function (f) {
        if (f === traek.t) return false;
        var r = f.getBoundingClientRect();
        if (e.clientX >= r.left && e.clientX <= r.right && e.clientY >= r.top && e.clientY <= r.bottom) {
          maal = f; efter = e.clientX > r.left + r.width / 2; return true;
        }
        return false;
      });
      if (maal) grid.insertBefore(traek.t, efter ? maal.nextSibling : maal);
      if (e.clientY < 60) window.scrollBy(0, -12);
      else if (e.clientY > window.innerHeight - 60) window.scrollBy(0, 12);
    });
    function slip(e) {
      if (!traek || e.pointerId !== traek.id) return;
      var t = traek;
      traek = null;
      if (!t.aktiv) return;
      t.t.classList.remove('traekkes');
      grid.classList.remove('traek-aktiv');
      undertryk = true;
      setTimeout(function () { undertryk = false; }, 50);
      var ny = fliser().map(function (f) { return f.dataset.sort; });
      if (ny.join() === t.foer) return;
      // Fliser uden data vises ikke, men beholder deres plads i det gemte valg
      var synlig = {}, i = 0;
      ny.forEach(function (k) { synlig[k] = true; });
      var gem = fuld.map(function (k) { return synlig[k] ? ny[i++] : k; });
      while (i < ny.length) gem.push(ny[i++]);
      fuld = gem;
      fetch('api.php?mode=settings', {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ noegletal: gem }),
      }).then(function (r) { if (!r.ok) throw new Error(r.status); })
        .catch(function () { alert('Rækkefølgen kunne ikke gemmes – prøv igen.'); });
    }
    grid.addEventListener('pointerup', slip);
    grid.addEventListener('pointercancel', slip);
    // Et træk med musen må ikke også åbne grafen
    grid.addEventListener('click', function (e) { if (undertryk) { e.stopPropagation(); e.preventDefault(); } }, true);
  })();

  if (typeof Chart === 'undefined') return;

  var palette = ['#2a78d6', '#e8743b', '#1ea672', '#a05fd1', '#d64545', '#c9a227', '#3fb6c6', '#7a7f87'];
  var charts = [];
  var css = getComputedStyle(document.documentElement);
  Chart.defaults.color = css.getPropertyValue('--muted').trim() || '#666';
  Chart.defaults.borderColor = css.getPropertyValue('--grid').trim() || '#e5e5e5';
  Chart.defaults.font.family = 'system-ui, -apple-system, "Segoe UI", sans-serif';

  // Kurver kan slås til/fra ved klik i forklaringen; valget huskes i browseren
  var defaultLegendClick = Chart.defaults.plugins.legend.onClick;
  function storeKey(chartKey, label) { return 'vp-skjul:' + chartKey + ':' + label; }
  function makeChart(canvas, chartKey, cfg) {
    // Gemt valg i browseren går forud; ellers datasættets eget udgangspunkt (hidden: true = skjult fra start)
    cfg.data.datasets.forEach(function (ds) {
      try {
        var v = localStorage.getItem(storeKey(chartKey, ds.label));
        ds.hidden = v === null ? !!ds.hidden : v === '1';
      } catch (e) {}
    });
    var legend = cfg.options.plugins.legend = cfg.options.plugins.legend || {};
    legend.onClick = function (e, item, leg) {
      defaultLegendClick.call(this, e, item, leg);
      var ds = leg.chart.data.datasets[item.datasetIndex];
      var hidden = !leg.chart.isDatasetVisible(item.datasetIndex);
      try {
        localStorage.setItem(storeKey(chartKey, ds.label), hidden ? '1' : '0');
      } catch (err) {}
    };
    legend.onHover = function (e) { e.native.target.style.cursor = 'pointer'; };
    legend.onLeave = function (e) { e.native.target.style.cursor = ''; };
    return new Chart(canvas, cfg);
  }

  function enumMap(list) {
    var m = {};
    list.forEach(function (e) { m[e[0]] = e[1]; });
    return m;
  }

  function fmt(v, unit) {
    return v.toLocaleString('da-DK', { maximumFractionDigits: 1 }) + (unit ? ' ' + unit : '');
  }

  // --- Elpris-siden ---
  if (document.getElementById('gas-chart')) {
    initGas();
    return;
  }
  var costCanvas = document.getElementById('cost-chart');
  if (costCanvas) {
    initCost(costCanvas);
    return;
  }

  function load(canvas, range, idsOverride, minEtiket) {
    var ids = idsOverride || canvas.dataset.ids;
    var daily = canvas.dataset.mode === 'daily';
    if (daily && range === '24h') range = '7d';
    var url = 'api.php?ids=' + encodeURIComponent(ids) + '&range=' + range + (daily ? '&mode=daily' : '');
    var hent = function (u) { return fetch(u, { credentials: 'same-origin' }).then(function (r) { return r.json(); }); };

    // Med minEtiket: hent også brugerens egne værdier for samme parameter og vis dem stiplet
    return Promise.all([hent(url), minEtiket ? hent(url + '&egen=1').catch(function () { return null; }) : null])
      .then(function (res) {
        var json = res[0];
        if (res[1] && res[1].series) {
          json.series = (json.series || []).concat(res[1].series.map(function (s) {
            return Object.assign({}, s, { name: minEtiket + ': ' + s.name, egen: true });
          }));
        }
        return json;
      })
      .then(function (json) {
        var units = [], enums = [];
        var datasets = (json.series || []).map(function (s, i) {
          var axis;
          if (s.enum) {
            enums.push(s);
            axis = 'e' + s.id;
          } else {
            if (units.indexOf(s.unit) === -1) units.push(s.unit);
            axis = units.indexOf(s.unit) === 0 ? 'y' : 'y' + units.indexOf(s.unit);
          }
          // Egne værdier: samme farve som husstandens kurve, men stiplet
          var nAndre = json.series.filter(function (x) { return !x.egen; }).length;
          var color = s.egen && nAndre === 1 ? '#e8743b' : palette[(s.egen ? i - nAndre : i) % palette.length];
          return {
            label: s.name + (s.unit && !s.enum ? ' (' + s.unit + ')' : ''),
            pid: String(s.id),
            unit: s.unit,
            enumText: s.enum ? enumMap(s.enum) : null,
            data: s.data.map(function (p) { return { x: p[0], y: p[1] }; }),
            borderColor: color,
            backgroundColor: daily ? color : color + '22',
            borderWidth: 2,
            borderDash: s.egen ? [5, 4] : undefined,
            pointRadius: 0,
            tension: s.stepped ? 0 : 0.25,
            stepped: s.stepped ? true : false,
            yAxisID: axis,
          };
        });

        var scales = {
          x: {
            type: 'time',
            time: { unit: daily ? 'day' : (range === '24h' ? 'hour' : (range === '1y' ? 'month' : 'day')),
                    displayFormats: { hour: 'HH:mm', day: 'd/M', month: 'MMM yy' } },
            grid: { display: false },
          },
        };
        // Tekstværdier: tilstandene står på y-aksen
        enums.forEach(function (s, i) {
          var vals = s.enum.map(function (e) { return e[0]; });
          var map = enumMap(s.enum);
          scales['e' + s.id] = {
            type: 'linear', axis: 'y',
            position: units.length === 0 && i === 0 ? 'left' : 'right',
            display: units.length + i < 2,
            min: Math.min.apply(null, vals) - 0.3,
            max: Math.max.apply(null, vals) + 0.3,
            grid: { display: units.length === 0 && i === 0 },
            afterBuildTicks: function (axis) { axis.ticks = vals.map(function (v) { return { value: v }; }); },
            ticks: { autoSkip: false, callback: function (v) { return map[v] !== undefined ? map[v] : ''; } },
          };
        });
        units.forEach(function (u, i) {
          scales[i === 0 ? 'y' : 'y' + i] = {
            position: i === 0 ? 'left' : 'right',
            display: i < 2,
            title: { display: !!u, text: u },
            grid: { display: i === 0 },
            beginAtZero: daily,
          };
        });

        var cfg = {
          type: daily ? 'bar' : 'line',
          data: { datasets: datasets },
          options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: false,
            interaction: { mode: 'index', intersect: false },
            scales: scales,
            plugins: {
              legend: { position: 'bottom', labels: { boxWidth: 12, usePointStyle: true } },
              tooltip: {
                callbacks: {
                  label: function (ctx) {
                    var name = ctx.dataset.label.replace(/ \(.*\)$/, '');
                    if (ctx.dataset.enumText) {
                      var t = ctx.dataset.enumText[ctx.parsed.y];
                      return name + ': ' + (t !== undefined ? t : fmt(ctx.parsed.y, ''));
                    }
                    return name + ': ' + fmt(ctx.parsed.y, ctx.dataset.unit);
                  },
                },
              },
            },
          },
        };

        if (canvas._chart) canvas._chart.destroy();
        canvas.parentNode.removeAttribute('data-error');
        var tg = canvas.closest('[data-toggle]');
        if (tg && !canvas.parentNode.hasAttribute('data-enum-pid')) {
          // Kurverne styres af fliserne: ingen forklaring under grafen, akser kun for synlige kurver
          var vis = toggleState(tg);
          datasets.forEach(function (ds) { ds.hidden = vis.indexOf(ds.pid) === -1; });
          cfg.options.plugins.legend.display = false;
          Object.keys(scales).forEach(function (k) { if (k !== 'x' && scales[k].display) scales[k].display = 'auto'; });
          canvas._chart = new Chart(canvas, cfg);
          applyToggle(tg);
        } else {
          canvas._chart = makeChart(canvas, 'graf:' + ids + (daily ? ':dag' : ''), cfg);
          if (tg) applyToggle(tg);
        }
      })
      .catch(function () {
        canvas.parentNode.setAttribute('data-error', 'Kunne ikke hente grafdata');
      });
  }

  // --- Fliser der slår kurver til og fra (Temperaturer, Ventilation) – valget huskes pr. side ---
  function toggleState(sec) {
    var saved = null;
    try { saved = JSON.parse(localStorage.getItem('vp-vis:' + sec.dataset.toggle) || 'null'); } catch (e) {}
    if (Array.isArray(saved)) return saved;
    return (sec.dataset.default || '').split(',').filter(Boolean);
  }
  function applyToggle(sec) {
    var vis = toggleState(sec);
    // Flisens kant får kurvens farve, så man kan se hvilken kurve der er hvilken
    sec.querySelectorAll('.chart canvas').forEach(function (c) {
      if (!c._chart) return;
      c._chart.data.datasets.forEach(function (ds) {
        var t = sec.querySelector('.tile.toggle[data-pid="' + ds.pid + '"]');
        if (t) t.style.setProperty('--c', ds.borderColor);
      });
    });
    sec.querySelectorAll('.tile.toggle').forEach(function (t) {
      var on = vis.indexOf(t.dataset.pid) !== -1;
      t.classList.toggle('on', on);
      t.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    sec.querySelectorAll('[data-enum-pid]').forEach(function (d) {
      d.hidden = vis.indexOf(d.dataset.enumPid) === -1;
      if (!d.hidden) { var c = d.querySelector('canvas'); if (c._chart) c._chart.resize(); }
    });
    sec.querySelectorAll('.chart:not([data-enum-pid]) canvas').forEach(function (c) {
      var ch = c._chart;
      if (!ch) return;
      ch.data.datasets.forEach(function (ds, i) { ch.setDatasetVisibility(i, vis.indexOf(ds.pid) !== -1); });
      ch.update();
      c.parentNode.hidden = !ch.data.datasets.some(function (ds) { return vis.indexOf(ds.pid) !== -1; });
    });
  }
  document.querySelectorAll('[data-toggle]').forEach(function (sec) {
    var flip = function (t) {
      var vis = toggleState(sec), i = vis.indexOf(t.dataset.pid);
      if (i === -1) vis.push(t.dataset.pid); else vis.splice(i, 1);
      try { localStorage.setItem('vp-vis:' + sec.dataset.toggle, JSON.stringify(vis)); } catch (e) {}
      applyToggle(sec);
    };
    sec.querySelectorAll('.tile.toggle').forEach(function (t) {
      t.addEventListener('click', function () { flip(t); });
      t.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); flip(t); } });
    });
    applyToggle(sec);
  });

  var current = '24h';
  function loadAll() {
    document.querySelectorAll('canvas[data-ids]').forEach(function (c) { load(c, current); });
  }

  document.querySelectorAll('.ranges button[data-range]').forEach(function (b) {
    b.addEventListener('click', function () {
      current = b.dataset.range;
      document.querySelectorAll('.ranges button[data-range]').forEach(function (x) { x.classList.toggle('on', x === b); });
      loadAll();
    });
  });

  loadAll();
  initKeyfigChart();
  initVarmekreds();
  var energyCanvas = document.getElementById('energy-chart');
  if (energyCanvas) initEnergy(energyCanvas);
  initHistorik();
  initTidsrejse();
  initEffektivitet();
  initGulvvarme();
  // Genindlæs siden hvert 5. minut, så kort og alarmer også opdateres
  setTimeout(function () { location.reload(); }, 5 * 60 * 1000);

  // --- Benchmark gas: dagspris for gas og varmepumpens elpris mod samme varme med gasfyr ---
  function initGas() {
    var nf = function (v, d) { return v === null || v === undefined ? '–' : v.toLocaleString('da-DK', { minimumFractionDigits: d, maximumFractionDigits: d }); };
    var cEl = '#2a78d6', cGas = '#e8743b', cSpar = '#1ea672';
    var prisChart = null, chart = null;
    var gran = 'day', offset = 0, del = 'alle';
    try { del = localStorage.getItem('vp-gas-del') || 'alle'; } catch (e) {}
    function hent(u) { return fetch(u, { credentials: 'same-origin' }).then(function (r) { return r.json(); }); }
    function txt(id, t) { var el = document.getElementById(id); if (el) el.textContent = t; }

    function loadPris(range) {
      var cv = document.getElementById('gaspris-chart');
      hent('api.php?mode=gaspris&range=' + range).then(function (j) {
        cv.parentNode.removeAttribute('data-error');
        if (!j.data || !j.data.length) cv.parentNode.setAttribute('data-error', 'Ingen gaspriser hentet endnu');
        var cfg = {
          type: 'line',
          data: { datasets: [
            { label: 'Forbrugerpris inkl. alt (kr/kWh)', data: j.data.map(function (r) { return { x: r[0], y: r[2] }; }), borderColor: cGas, backgroundColor: cGas + '22', borderWidth: 2, pointRadius: 0, stepped: true, fill: false },
            { label: 'Neutral gaspris, engros (kr/kWh)', data: j.data.map(function (r) { return { x: r[0], y: r[1] }; }), borderColor: '#7a7f87', borderDash: [4, 3], borderWidth: 1.5, pointRadius: 0, stepped: true },
          ] },
          options: {
            responsive: true, maintainAspectRatio: false, animation: false,
            interaction: { mode: 'index', intersect: false },
            scales: {
              x: { type: 'time', time: { unit: range === '90d' ? 'week' : 'month', displayFormats: { week: 'd/M', month: 'MMM yy' } }, grid: { display: false } },
              y: { beginAtZero: true, title: { display: true, text: 'kr/kWh' } },
            },
            plugins: {
              legend: { position: 'bottom', labels: { boxWidth: 12, usePointStyle: true } },
              tooltip: { callbacks: { label: function (c) {
                return c.dataset.label.replace(/ \(.*\)$/, '') + ': ' + nf(c.parsed.y, 3) + ' kr/kWh (' + nf(c.parsed.y * j.kwh_m3, 2) + ' kr/m³)';
              } } },
            },
          },
        };
        if (prisChart) prisChart.destroy();
        prisChart = makeChart(cv, 'gaspris', cfg);
      }).catch(function () { cv.parentNode.setAttribute('data-error', 'Kunne ikke hente gaspriser'); });
    }

    function load() {
      var cv = document.getElementById('gas-chart');
      hent('api.php?mode=gas&gran=' + gran + '&offset=' + offset + '&andel=' + del).then(function (j) {
        if (j.error) throw new Error(j.error);
        txt('gas-label', j.label);
        document.getElementById('gas-next').disabled = offset >= 0;
        var s = j.sum;
        txt('gas-prod', nf(s.prod, 0) + ' kWh');
        txt('gas-el', 'el brugt: ' + nf(s.el, 0) + ' kWh' + (s.el > 0 ? ' · COP ' + nf(s.prod / s.el, 2) : ''));
        txt('gas-elkr', nf(s.elkr, 2) + ' kr');
        txt('gas-elkrv', s.el_kr_varme === null ? '–' : nf(s.el_kr_varme, 3) + ' kr pr. kWh varme');
        txt('gas-gaskr', nf(s.gaskr, 2) + ' kr');
        txt('gas-gas', nf(s.gas_m3, 1) + ' m³ gas' + (s.gas_kr_varme === null ? '' : ' · ' + nf(s.gas_kr_varme, 3) + ' kr pr. kWh varme'));
        txt('gas-spar', nf(s.spar, 2) + ' kr');
        txt('gas-sparpct', s.gaskr > 0 ? nf(s.spar / s.gaskr * 100, 0) + ' % billigere end gas' : '–');
        var el = document.getElementById('gas-spar');
        if (el) el.className = 'value ' + (s.spar >= 0 ? 'ned' : 'op');

        cv.parentNode.removeAttribute('data-error');
        if (!j.rows.length) cv.parentNode.setAttribute('data-error', 'Ingen timer med både varme, el, elpris og gaspris i perioden');
        var cfg = {
          type: 'bar',
          data: {
            labels: j.rows.map(function (r) { return r.label; }),
            datasets: [
              { type: 'bar', label: 'El til varmepumpen (kr)', data: j.rows.map(function (r) { return r.elkr; }), backgroundColor: cEl, yAxisID: 'kr', order: 2 },
              { type: 'bar', label: 'Samme varme med gas (kr)', data: j.rows.map(function (r) { return r.gaskr; }), backgroundColor: cGas, yAxisID: 'kr', order: 3 },
              { type: 'line', label: 'Sparet (kr)', data: j.rows.map(function (r) { return r.spar; }), borderColor: cSpar, backgroundColor: cSpar, borderWidth: 2, pointRadius: 2, yAxisID: 'kr', order: 1, hidden: true },
            ],
          },
          options: {
            responsive: true, maintainAspectRatio: false, animation: false,
            interaction: { mode: 'index', intersect: false },
            scales: { x: { grid: { display: false } }, kr: { type: 'linear', axis: 'y', position: 'left', beginAtZero: true, title: { display: true, text: 'kr' } } },
            plugins: {
              legend: { position: 'bottom', labels: { boxWidth: 12, usePointStyle: true } },
              tooltip: { callbacks: { label: function (c) { return c.dataset.label.replace(/ \(kr\)$/, '') + ': ' + nf(c.parsed.y, 2) + ' kr'; } } },
            },
          },
        };
        if (chart) chart.destroy();
        chart = makeChart(cv, 'gas:' + gran, cfg);

        var tb = document.querySelector('#gas-table tbody');
        tb.innerHTML = '';
        j.rows.slice().reverse().forEach(function (r) {
          var tr = document.createElement('tr');
          [r.label, nf(r.prod, 1), nf(r.el, 1), nf(r.elkr, 2), nf(r.gas_m3, 2), nf(r.gaskr, 2), nf(r.spar, 2), nf(r.el_kr_varme, 3), nf(r.gas_kr_varme, 3)].forEach(function (v, k) {
            var td = document.createElement('td');
            td.textContent = v;
            if (k) td.className = 'num';
            tr.appendChild(td);
          });
          tb.appendChild(tr);
        });
      }).catch(function () { cv.parentNode.setAttribute('data-error', 'Kunne ikke hente data'); });
    }

    function knapper(attr, val) {
      document.querySelectorAll('[' + attr + ']').forEach(function (x) { x.classList.toggle('on', x.getAttribute(attr) === val); });
    }
    document.querySelectorAll('[data-gasrange]').forEach(function (b) {
      b.addEventListener('click', function () { knapper('data-gasrange', b.dataset.gasrange); loadPris(b.dataset.gasrange); });
    });
    document.querySelectorAll('[data-ggran]').forEach(function (b) {
      b.addEventListener('click', function () { gran = b.dataset.ggran; offset = 0; knapper('data-ggran', gran); load(); });
    });
    document.querySelectorAll('[data-gdel]').forEach(function (b) {
      b.addEventListener('click', function () {
        del = b.dataset.gdel; knapper('data-gdel', del);
        try { localStorage.setItem('vp-gas-del', del); } catch (e) {}
        load();
      });
    });
    document.getElementById('gas-prev').addEventListener('click', function () { offset--; load(); });
    document.getElementById('gas-next').addEventListener('click', function () { if (offset < 0) { offset++; load(); } });
    knapper('data-gdel', del);
    loadPris('1y');
    load();
  }

  function initCost(canvas) {
    var gran = 'hour', offset = 0, chart = null;
    var nf2 = { minimumFractionDigits: 2, maximumFractionDigits: 2 };
    var nf3 = { minimumFractionDigits: 3, maximumFractionDigits: 3 };
    function n(v, o) { return v === null || v === undefined ? '–' : v.toLocaleString('da-DK', o || nf2); }
    var css = getComputedStyle(document.documentElement);
    var cKwh = '#2a78d6', cKr = '#e8743b', cPris = css.getPropertyValue('--muted').trim() || '#888';

    function label(r) { return r.label; }

    function load() {
      fetch('api.php?mode=cost&gran=' + gran + '&offset=' + offset, { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(render)
        .catch(function () { canvas.parentNode.setAttribute('data-error', 'Kunne ikke hente data'); });
    }

    function render(j) {
      canvas.parentNode.removeAttribute('data-error');
      document.getElementById('period-label').textContent = j.label;
      document.getElementById('next').disabled = offset >= (gran === 'hour' ? 1 : 0);
      document.getElementById('period-sum').textContent =
        'I alt: ' + n(j.sum.kwh) + ' kWh · ' + n(j.sum.kr) + ' kr' + (j.sum.kr_kwh ? ' · ' + n(j.sum.kr_kwh, nf3) + ' kr/kWh' : '');

      visDag(j);
      var labels = j.rows.map(label);
      var cfg = {
        type: 'bar',
        data: {
          labels: labels,
          datasets: [
            { type: 'bar', label: 'Pris (kr)', data: j.rows.map(function (r) { return r.kr; }), backgroundColor: cKr, yAxisID: 'kwh', order: 2 },
            { type: 'bar', label: 'Forbrug (kWh)', data: j.rows.map(function (r) { return r.kwh; }), backgroundColor: cKwh, yAxisID: 'kwh', order: 3 },
            { type: 'line', label: 'Elpris (kr/kWh)', data: j.rows.map(function (r) { return r.snitpris; }), borderColor: cPris,
              borderDash: [4, 3], borderWidth: 2, pointRadius: 0, stepped: gran === 'hour' ? 'middle' : false, yAxisID: 'pris', order: 1 },
          ],
        },
        options: {
          responsive: true, maintainAspectRatio: false, animation: false,
          interaction: { mode: 'index', intersect: false },
          scales: {
            x: { grid: { display: false } },
            kwh: { type: 'linear', axis: 'y', position: 'left', beginAtZero: true, title: { display: true, text: 'kWh / kr' } },
            pris: { type: 'linear', axis: 'y', position: 'right', beginAtZero: true, title: { display: true, text: 'kr/kWh' }, grid: { display: false } },
          },
          plugins: {
            legend: { position: 'bottom', labels: { boxWidth: 12, usePointStyle: true } },
            tooltip: { callbacks: { label: function (c) {
              return c.dataset.label + ': ' + n(c.parsed.y, c.dataset.yAxisID === 'pris' ? nf3 : nf2);
            } } },
          },
        },
      };
      if (chart) chart.destroy();
      chart = makeChart(canvas, 'elpris', cfg);

      var tb = document.querySelector('#cost-table tbody');
      tb.innerHTML = '';
      j.rows.slice().reverse().forEach(function (r, i) {
        var tr = document.createElement('tr');
        [labels[j.rows.length - 1 - i], n(r.kwh), n(r.kr), n(r.kr_kwh, nf3), n(r.snitpris, nf3)].forEach(function (v, k) {
          var td = document.createElement('td');
          td.textContent = v;
          if (k) td.className = 'num';
          tr.appendChild(td);
        });
        tb.appendChild(tr);
      });
    }

    // Kortet øverst følger grafens dag: i dag = som før (pris nu osv.); en anden dag = samme fliser med den dags tal
    var prisTitel = document.getElementById('pris-titel'), idagTal = {}, vistDag = 'idag';
    function txt(id, t) { var el = document.getElementById(id); if (el) el.textContent = t; }
    var orig = {};
    ['pris-nu', 'pris-nu-label', 'billigst', 'billigst-label', 'sum-today-kwh-label', 'sum-today-kr-label', 'sum-month-kr-label'].forEach(function (id) {
      var el = document.getElementById(id); if (el) orig[id] = el.textContent;
    });
    function maanedOffset(ts) {
      var d = new Date(ts * 1000), n0 = new Date();
      return (d.getFullYear() * 12 + d.getMonth()) - (n0.getFullYear() * 12 + n0.getMonth());
    }
    function visDag(j) {
      if (!prisTitel) return;
      var dag = gran === 'hour' && offset !== 0;
      var noegle = dag ? 'd' + offset : 'idag';
      if (noegle === vistDag) return;
      vistDag = noegle;
      var forkl = document.getElementById('pris-nu-forkl');
      if (forkl) forkl.hidden = dag;
      if (!dag) {
        prisTitel.textContent = 'Elpris lige nu';
        Object.keys(orig).forEach(function (id) { txt(id, orig[id]); });
        Object.keys(idagTal).forEach(function (id) { txt(id, idagTal[id]); });
        return;
      }
      prisTitel.textContent = 'Elpris ' + j.label;
      var med = j.rows.filter(function (r) { return r.snitpris !== null && r.snitpris !== undefined; });
      var snit = med.length ? med.reduce(function (s, r) { return s + r.snitpris; }, 0) / med.length : null;
      var lav = null;
      med.forEach(function (r) { if (!lav || r.snitpris < lav.snitpris) lav = r; });
      var time = function (r) { var h = parseInt(r.label, 10); return isNaN(h) ? r.label : ('0' + h).slice(-2) + '–' + ('0' + ((h + 1) % 24)).slice(-2); };
      txt('pris-nu-label', 'Gns. pris ' + j.label + ' (inkl. moms, afgifter og tariffer)');
      txt('pris-nu', snit === null ? '–' : n(snit) + ' kr/kWh');
      txt('billigst-label', 'Billigste time ' + j.label);
      txt('billigst', lav ? time(lav) + ' · ' + n(lav.snitpris) + ' kr' : '–');
      txt('sum-today-kwh-label', 'Forbrug ' + j.label);
      txt('sum-today-kr-label', 'Pris ' + j.label);
      tile('sum-today-kwh', n(j.sum.kwh) + ' kWh');
      tile('sum-today-kr', n(j.sum.kr) + ' kr');
      var mo = maanedOffset(j.from), mit = noegle;
      fetch('api.php?mode=cost&gran=day&offset=' + mo, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (m) {
        if (vistDag !== mit) return;
        txt('sum-month-kr-label', 'Pris ' + m.label);
        tile('sum-month-kr', n(m.sum.kr) + ' kr');
      });
      if (document.getElementById('sum-today-kwh-min')) {
        fetch('api.php?mode=cost&gran=hour&offset=' + offset + '&egen=1', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (m) {
          if (vistDag !== mit) return;
          mine('sum-today-kwh', n(m.sum.kwh) + ' kWh');
          mine('sum-today-kr', n(m.sum.kr) + ' kr');
        });
        fetch('api.php?mode=cost&gran=day&offset=' + mo + '&egen=1', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (m) {
          if (vistDag !== mit) return;
          mine('sum-month-kr', n(m.sum.kr) + ' kr');
        });
      }
    }

    document.querySelectorAll('[data-gran]').forEach(function (b) {
      b.addEventListener('click', function () {
        gran = b.dataset.gran; offset = 0;
        document.querySelectorAll('[data-gran]').forEach(function (x) { x.classList.toggle('on', x === b); });
        load();
      });
    });
    document.getElementById('prev').addEventListener('click', function () { offset--; load(); });
    document.getElementById('next').addEventListener('click', function () { offset++; load(); });

    // Nøgletal i toppen: i dag og denne måned
    function tile(id, text) { var el = document.getElementById(id); if (el) el.textContent = text; }
    function idag(id, text) { idagTal[id] = text; if (vistDag === 'idag') tile(id, text); }
    function idagMin(id, text) { var el = document.getElementById(id + '-min'); if (!el) return; idagTal[id + '-min'] = el.dataset.etiket + ': ' + text; if (vistDag === 'idag') el.textContent = idagTal[id + '-min']; }
    fetch('api.php?mode=cost&gran=hour&offset=0').then(function (r) { return r.json(); }).then(function (j) {
      idag('sum-today-kwh', n(j.sum.kwh) + ' kWh');
      idag('sum-today-kr', n(j.sum.kr) + ' kr');
    });
    fetch('api.php?mode=cost&gran=day&offset=0').then(function (r) { return r.json(); }).then(function (j) {
      idag('sum-month-kr', n(j.sum.kr) + ' kr');
    });
    // Egne tal til sammenligning, når en anden husstand vises
    function mine(id, text) { var el = document.getElementById(id + '-min'); if (el) el.textContent = el.dataset.etiket + ': ' + text; }
    if (document.getElementById('sum-today-kwh-min')) {
      fetch('api.php?mode=cost&gran=hour&offset=0&egen=1').then(function (r) { return r.json(); }).then(function (j) {
        idagMin('sum-today-kwh', n(j.sum.kwh) + ' kWh');
        idagMin('sum-today-kr', n(j.sum.kr) + ' kr');
      });
      fetch('api.php?mode=cost&gran=day&offset=0&egen=1').then(function (r) { return r.json(); }).then(function (j) {
        idagMin('sum-month-kr', n(j.sum.kr) + ' kr');
      });
    }

    load();
    setTimeout(function () { location.reload(); }, 15 * 60 * 1000);
  }

  function barChart(canvas, key, range) {
    function n(v, d) { return v === null || v === undefined ? '–' : v.toLocaleString('da-DK', { minimumFractionDigits: d, maximumFractionDigits: d }); }
    return fetch('api.php?mode=keyfig&key=' + encodeURIComponent(key) + '&range=' + range, { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (j.error) throw new Error(j.error);
        var dec = j.unit === 'stk' ? 0 : (j.unit === '' || j.unit === 'kr' ? 2 : 1);
        var colors = { Forbrug: '#2a78d6', Produktion: '#e8743b', COP: '#1ea672', Pris: '#8e44ad', Eltilskud: '#d64545', Afrimninger: '#3fb6c6' };
        var cfg = {
          type: 'bar',
          data: {
            labels: j.labels,
            datasets: j.series.map(function (s, i) {
              var base = s.egen ? s.name.replace(/^.*?: /, '') : s.name;
              var c = colors[base] || palette[i % palette.length];
              // Egne tal (når en anden husstand vises): samme farve, lysere og med kant
              return { label: s.name + (j.unit ? ' (' + j.unit + ')' : ''), data: s.data,
                backgroundColor: s.egen ? c + '55' : c, borderColor: c, borderWidth: s.egen ? 1.5 : 0 };
            }),
          },
          options: {
            responsive: true, maintainAspectRatio: false, animation: false,
            interaction: { mode: 'index', intersect: false },
            scales: {
              x: { grid: { display: false } },
              y: { beginAtZero: true, ticks: j.unit === 'stk' ? { precision: 0 } : {}, title: { display: !!j.unit, text: j.unit || 'COP' } },
            },
            plugins: {
              legend: { display: j.series.length > 1, position: 'bottom', labels: { boxWidth: 12, usePointStyle: true } },
              tooltip: { callbacks: { label: function (c) { return c.dataset.label + ': ' + n(c.parsed.y, dec); } } },
            },
          },
        };
        canvas.parentNode.removeAttribute('data-error');
        if (!j.labels.length) canvas.parentNode.setAttribute('data-error', 'Ingen data i perioden endnu');
        if (canvas._chart) canvas._chart.destroy();
        canvas._chart = makeChart(canvas, 'nøgletal:' + key, cfg);
      })
      .catch(function () { canvas.parentNode.setAttribute('data-error', 'Kunne ikke hente grafdata'); });
  }

  // Faste søjlegrafer (fx afrimninger pr. døgn under Drift)
  document.querySelectorAll('canvas.kf-bars').forEach(function (c) { barChart(c, c.dataset.key, c.dataset.range); });

  // --- Varmekreds: pumpe, flow, fremløb/retur, gradminutter og udvikling dag for dag ---
  function initVarmekreds() {
    var box = document.getElementById('varmekreds');
    if (!box) return;
    var ids = {};
    ['gp1', 'bt2', 'bt12', 'bt3', 'beregnet', 'flow', 'hz', 'dm', 'prio', 'modtryk'].forEach(function (k) { ids[k] = +box.dataset[k] || 0; });
    var flowFaktor = +box.dataset.flowFaktor || 1;
    var range = '24h', view = 'diff', data = null;
    try { view = sessionStorage.getItem('vp-vk-view') || 'diff'; range = sessionStorage.getItem('vp-vk-range') || '24h'; } catch (e) {}

    function timeScale() {
      return { type: 'time', grid: { display: false },
        time: { unit: range === '24h' ? 'hour' : (range === '1y' ? 'month' : 'day'), displayFormats: { hour: 'HH:mm', day: 'd/M', month: 'MMM yy' } } };
    }
    function opts(yTitle, y2Title, yMin, yMax) {
      var o = {
        responsive: true, maintainAspectRatio: false, animation: false,
        interaction: { mode: 'index', intersect: false },
        scales: { x: timeScale(), y: { title: { display: true, text: yTitle }, suggestedMin: yMin, suggestedMax: yMax } },
        plugins: {
          varmtvand: varmtvandZoner(),
          legend: { position: 'bottom', labels: { boxWidth: 12, usePointStyle: true } },
          tooltip: { callbacks: { label: function (c) { return c.dataset.label + ': ' + fmt(c.parsed.y, c.dataset.unit); } } },
        },
      };
      if (y2Title) o.scales.y2 = { type: 'linear', axis: 'y', position: 'right', title: { display: true, text: y2Title }, grid: { display: false } };
      return o;
    }
    function find(id) { return (data.series || []).filter(function (x) { return x.id === id; })[0]; }
    function series(id) { var s = find(id); return s ? s.data : []; }
    function stepped(id) { var s = find(id); return !!(s && s.stepped); }
    function line(label, pts, color, unit, step, axis) {
      return { label: label, unit: unit, yAxisID: axis || 'y', data: pts.map(function (p) { return { x: p[0], y: p[1] }; }),
        borderColor: color, backgroundColor: color + '22', borderWidth: 2, pointRadius: 0,
        tension: step ? 0 : 0.2, stepped: !!step };
    }

    // Perioder med varmtvandsproduktion (driftsprioritering) – skraveres i graferne
    function varmtvandZoner() {
      var s = ids.prio && find(ids.prio);
      if (!s || range === '1y' || range === '30d') return null;
      var kode = null;
      (s.enum || []).forEach(function (e) { if (/varmt ?vand|hot ?water/i.test(e[1])) kode = e[0]; });
      if (kode === null) return null;
      var z = [], start = null;
      s.data.forEach(function (p) {
        if (p[1] === kode && start === null) start = p[0];
        if (p[1] !== kode && start !== null) { z.push([start, p[0]]); start = null; }
      });
      if (start !== null) z.push([start, Date.now()]);
      return { zoner: z };
    }
    // Kun ren varmedrift: punkter uden for varmedrift (varmtvand, fra, …) samt 3 min før og 10 min efter
    // (prioriteten registreres kun ved opsamling, og returen er længe om at falde til ro) blankes ud.
    var FOER = 3 * 60 * 1000, EFTERLOEB = 10 * 60 * 1000;
    function ikkeVarme() {
      var s = ids.prio && find(ids.prio), kode = box.dataset.prioVarme;
      if (!s || kode === '' || kode === undefined) return null;
      kode = +kode;
      var z = [], start = null;
      s.data.forEach(function (p) {
        if (p[1] !== null && p[1] !== kode && start === null) start = p[0] - FOER;
        if (p[1] === kode && start !== null) { z.push([start, p[0] + EFTERLOEB]); start = null; }
      });
      if (start !== null) z.push([start, Infinity]);
      // overlappende perioder slås sammen (gennemgangen forudsætter sorterede, adskilte perioder)
      var ud = [];
      z.forEach(function (p) {
        var s = ud[ud.length - 1];
        if (s && p[0] <= s[1]) s[1] = Math.max(s[1], p[1]); else ud.push(p);
      });
      return ud;
    }
    function kunVarme(pts) {
      var z = ikkeVarme();
      if (!z || !z.length) return pts;
      // 30 dage / 1 år: punkterne er timegennemsnit (tidsstempel = timens start) – hele timen skal være ren varme
      var laengde = range === '30d' || range === '1y' ? 3600 * 1000 : 0;
      var i = 0;   // punkter og perioder er sorteret efter tid: gå igennem dem samtidig
      return pts.map(function (p) {
        while (i < z.length && z[i][1] <= p[0]) i++;
        return i < z.length && p[0] + laengde > z[i][0] ? [p[0], null] : p;
      });
    }
    function serieV(id) { return kunVarme(series(id)); }

    var varmtvandPlugin = {
      id: 'varmtvand',
      beforeDatasetsDraw: function (chart, args, o) {
        if (!o || !o.zoner || !o.zoner.length) return;
        var x = chart.scales.x, a = chart.chartArea, ctx = chart.ctx;
        ctx.save();
        ctx.fillStyle = 'rgba(232,116,59,0.10)';
        o.zoner.forEach(function (z) {
          var x0 = Math.max(a.left, x.getPixelForValue(z[0])), x1 = Math.min(a.right, x.getPixelForValue(z[1]));
          if (x1 > x0) ctx.fillRect(x0, a.top, x1 - x0, a.bottom - a.top);
        });
        ctx.restore();
      },
    };

    function drawGp1() {
      var c = document.getElementById('vk-gp1');
      if (c._chart) c._chart.destroy();
      var flow = serieV(ids.flow).map(function (p) { return [p[0], p[1] === null ? null : Math.round(p[1] * flowFaktor * 10) / 10]; });
      c._chart = makeChart(c, 'varmekreds:gp1', { type: 'line', plugins: [varmtvandPlugin],
        data: { datasets: [line('GP1 hastighed', serieV(ids.gp1), '#2a78d6', '%', stepped(ids.gp1)),
          line('Flow (BF1)', flow, '#1ea672', 'l/min', false, 'y2')]
          .concat(ids.modtryk ? [Object.assign(line('Modtryk GP1', serieV(ids.modtryk), '#c9a227', box.dataset.modtrykEnhed || '', false, 'y3'), { borderDash: [5, 3] })] : []) },
        options: (function () {
          var o = opts('%', 'l/min', 0, 100);
          if (ids.modtryk) o.scales.y3 = { type: 'linear', position: 'right', display: 'auto', title: { display: true, text: 'Modtryk ' + (box.dataset.modtrykEnhed || '') }, grid: { display: false } };
          return o;
        })() });
    }

    function drawTemp() {
      var c = document.getElementById('vk-temp');
      if (c._chart) c._chart.destroy();
      var cfg;
      if (view === 'diff') {
        // forskel mellem to serier med samme tidsstempler
        var forskel = function (a, b) {
          var m = {};
          serieV(b).forEach(function (p) { m[p[0]] = p[1]; });
          return serieV(a).filter(function (p) { return m[p[0]] !== undefined && p[1] !== null && m[p[0]] !== null; })
            .map(function (p) { return [p[0], Math.round((p[1] - m[p[0]]) * 10) / 10]; });
        };
        var ds = [];
        if (ids.bt2 && ids.bt3) ds.push(line('BT2 − BT3', forskel(ids.bt2, ids.bt3), '#a05fd1', '°C'));
        if (ids.bt12 && ids.bt2) ds.push(Object.assign(line('BT2 − BT12', forskel(ids.bt2, ids.bt12), '#c9a227', '°C'), { borderDash: [5, 3] }));
        if (!ds.length) ds.push(line('BT12 − BT3', forskel(ids.bt12, ids.bt3), '#a05fd1', '°C'));
        cfg = { type: 'line', plugins: [varmtvandPlugin],
          data: { datasets: ds },
          options: opts('°C', null) };
      } else {
        cfg = { type: 'line', plugins: [varmtvandPlugin],
          data: { datasets: (ids.bt2 ? [line('BT2 fremløb', serieV(ids.bt2), '#d64545', '°C')] : [])
            .concat([line('BT12 kondensator', serieV(ids.bt12), '#e8743b', '°C'), line('BT3 retur', serieV(ids.bt3), '#2a78d6', '°C')])
            .concat(ids.beregnet ? [Object.assign(line('Beregnet fremløb', series(ids.beregnet), '#1ea672', '°C'), { borderDash: [6, 4] })] : []) },
          options: opts('°C', null) };
      }
      c._chart = makeChart(c, 'varmekreds:' + view, cfg);
    }

    function drawDm() {
      var c = document.getElementById('vk-dm');
      if (c._chart) c._chart.destroy();
      var o = opts('DM', 'Hz');
      o.scales.y2.beginAtZero = true;
      c._chart = makeChart(c, 'varmekreds:dm', { type: 'line', plugins: [varmtvandPlugin],
        data: { datasets: [line('Gradminutter', series(ids.dm), '#d64545', 'DM', stepped(ids.dm)),
          line('Kompressor', series(ids.hz), '#7a7f87', 'Hz', false, 'y2')] },
        options: o });
    }

    // Faktisk varmekurve: beregnet fremløb mod udetemperatur (punkter + median pr. grad)
    var kEl = document.getElementById('vk-data'), kCanvas = document.getElementById('vk-kurve');
    if (kEl && kCanvas) {
      var kj = JSON.parse(kEl.textContent);
      var nu = Date.now() / 1000;
      var sets = [];
      function kurveSet(k, navn, farve) {
        sets.push({ type: 'scatter', label: navn + ' (timer)', data: k.punkter.map(function (p) { return { x: p[0], y: p[1], t: p[2] }; }),
          backgroundColor: k.punkter.map(function (p) { return nu - p[2] < 86400 ? farve : farve + '40'; }),
          pointRadius: 2.5, pointHoverRadius: 5, order: 2 });
        sets.push({ type: 'line', label: navn + ' (median)', data: k.kurve.map(function (p) { return { x: p[0], y: p[1], n: p[2] }; }),
          borderColor: farve, backgroundColor: farve, borderWidth: 2.5, pointRadius: 0, tension: 0.2, order: 1 });
      }
      kurveSet(kj.kurve, kj.navn, '#1ea672');
      if (kj.kurve_min && kj.kurve_min.punkter && kj.kurve_min.punkter.length) kurveSet(kj.kurve_min, kj.navn_min, '#e8743b');
      makeChart(kCanvas, 'varmekreds:kurve', {
        data: { datasets: sets },
        options: {
          responsive: true, maintainAspectRatio: false, animation: false,
          scales: {
            x: { type: 'linear', reverse: true, title: { display: true, text: 'Udetemperatur BT1 (°C) – koldere mod højre' } },
            y: { title: { display: true, text: 'Beregnet fremløb (°C)' } },
          },
          plugins: {
            legend: { position: 'bottom', labels: { boxWidth: 12, usePointStyle: true } },
            tooltip: { callbacks: { label: function (c) {
              var r = c.raw;
              if (r.t) {
                var d = new Date(r.t * 1000);
                return c.dataset.label.replace(' (timer)', '') + ': ' + fmt(r.y, '°C') + ' ved ' + fmt(r.x, '°C') + ' ude · '
                  + d.toLocaleString('da-DK', { day: 'numeric', month: 'numeric', hour: '2-digit', minute: '2-digit' });
              }
              return c.dataset.label + ': ' + fmt(r.y, '°C') + ' ved ' + r.x + ' °C ude (' + r.n + ' timer)';
            } } },
          },
        },
      });
    }

    // Dag for dag (beregnet på serveren)
    var dEl = document.getElementById('vk-data'), dCanvas = document.getElementById('vk-dage');
    if (dEl && dCanvas) {
      var dj = JSON.parse(dEl.textContent);
      var lab = dj.dage.map(function (d) { var p = d.dato.split('-'); return +p[2] + '/' + +p[1]; });
      new Chart(dCanvas, {
        data: { labels: lab, datasets: [
          { type: 'bar', label: 'Flow pr. 10 % GP1', unit: 'l/min', data: dj.dage.map(function (d) { return d.n >= 6 ? d.flow_pr_gp1 : null; }),
            backgroundColor: '#1ea67299', borderColor: '#1ea672', borderWidth: 1, yAxisID: 'y', order: 2 },
          { type: 'line', label: 'GP1 hastighed', unit: '%', data: dj.dage.map(function (d) { return d.n >= 6 ? d.gp1 : null; }),
            borderColor: '#2a78d6', backgroundColor: '#2a78d6', pointRadius: 2, borderWidth: 2, yAxisID: 'y2', order: 1 },
          { type: 'line', label: 'BT12 − BT3', unit: '°C', data: dj.dage.map(function (d) { return d.n >= 6 ? d.dt : null; }),
            borderColor: '#a05fd1', backgroundColor: '#a05fd1', pointRadius: 2, borderWidth: 2, yAxisID: 'y3', order: 1, hidden: true },
        ] },
        options: {
          responsive: true, maintainAspectRatio: false, animation: false,
          interaction: { mode: 'index', intersect: false },
          scales: {
            x: { grid: { display: false } },
            y: { beginAtZero: true, title: { display: true, text: 'l/min pr. 10 %' } },
            y2: { position: 'right', min: 0, max: 100, title: { display: true, text: 'GP1 %' }, grid: { display: false } },
            y3: { position: 'right', display: 'auto', beginAtZero: true, title: { display: true, text: '°C' }, grid: { display: false } },
          },
          plugins: {
            legend: { position: 'bottom', labels: { boxWidth: 12, usePointStyle: true } },
            tooltip: { callbacks: { label: function (c) { return c.parsed.y === null ? null : c.dataset.label + ': ' + fmt(c.parsed.y, c.dataset.unit); } } },
          },
        },
      });
    }

    function load() {
      var all = [ids.gp1, ids.modtryk, ids.flow, ids.bt2, ids.bt12, ids.bt3, ids.beregnet, ids.dm, ids.hz, ids.prio].filter(Boolean).join(',');
      fetch('api.php?ids=' + all + '&range=' + range, { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) { data = j; drawGp1(); drawTemp(); drawDm(); })
        .catch(function () { document.getElementById('vk-gp1').parentNode.setAttribute('data-error', 'Kunne ikke hente grafdata'); });
    }
    function remember() { try { sessionStorage.setItem('vp-vk-view', view); sessionStorage.setItem('vp-vk-range', range); } catch (e) {} }

    document.querySelectorAll('[data-vrange]').forEach(function (b) {
      b.classList.toggle('on', b.dataset.vrange === range);
      b.addEventListener('click', function () {
        range = b.dataset.vrange; remember();
        document.querySelectorAll('[data-vrange]').forEach(function (x) { x.classList.toggle('on', x === b); });
        load();
      });
    });
    document.querySelectorAll('[data-vview]').forEach(function (b) {
      b.classList.toggle('on', b.dataset.vview === view);
      b.addEventListener('click', function () {
        view = b.dataset.vview; remember();
        document.querySelectorAll('[data-vview]').forEach(function (x) { x.classList.toggle('on', x === b); });
        if (data) drawTemp();
      });
    });
    load();
  }

  // --- Klik på et nøgletal: graf med kun den værdi lige under felterne ---
  function initKeyfigChart() {
    var box = document.getElementById('kf-chart');
    if (!box) return;
    var canvas = document.getElementById('kf-canvas');
    var title = document.getElementById('kf-chart-title');
    var tiles = document.querySelectorAll('.keyfig .tile[data-key]');
    var open = null, range = '24h';
    try { range = sessionStorage.getItem('vp-kf-range') || '24h'; } catch (e) {}
    function n(v, d) { return v === null || v === undefined ? '–' : v.toLocaleString('da-DK', { minimumFractionDigits: d, maximumFractionDigits: d }); }

    function remember() {
      try {
        if (open) sessionStorage.setItem('vp-kf-open', open.dataset.key); else sessionStorage.removeItem('vp-kf-open');
        sessionStorage.setItem('vp-kf-range', range);
      } catch (e) {}
    }

    function bars(tile) { return barChart(canvas, tile.dataset.key, range); }

    function show() {
      if (!open) return;
      canvas.parentNode.removeAttribute('data-error');
      if (open.dataset.chart === 'line') load(canvas, range, open.dataset.key.slice(2), box.dataset.minEtiket || null);
      else bars(open);
    }

    function select(tile) {
      if (canvas._chart) { canvas._chart.destroy(); canvas._chart = null; }
      open = tile === open ? null : tile;
      tiles.forEach(function (t) {
        t.classList.toggle('on', t === open);
        t.setAttribute('aria-expanded', t === open ? 'true' : 'false');
      });
      box.hidden = !open;
      remember();
      if (!open) return;
      title.textContent = open.querySelector('.label').textContent.replace(/ seneste .*$/, '');
      show();
    }

    tiles.forEach(function (t) {
      t.addEventListener('click', function () { select(t); });
      t.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); select(t); }
      });
    });
    document.getElementById('kf-chart-close').addEventListener('click', function () { if (open) select(open); });
    box.querySelectorAll('[data-kfrange]').forEach(function (b) {
      b.classList.toggle('on', b.dataset.kfrange === range);
      b.addEventListener('click', function () {
        range = b.dataset.kfrange;
        box.querySelectorAll('[data-kfrange]').forEach(function (x) { x.classList.toggle('on', x === b); });
        remember();
        if (canvas._chart) { canvas._chart.destroy(); canvas._chart = null; }
        show();
      });
    });

    // Behold den åbne graf, når siden genindlæses automatisk
    var saved = null;
    try { saved = sessionStorage.getItem('vp-kf-open'); } catch (e) {}
    tiles.forEach(function (t) { if (t.dataset.key === saved) select(t); });
  }

  function initEnergy(canvas) {
    var gran = 'day', offset = 0, chart = null;
    function n(v, d) { return v === null || v === undefined ? '–' : v.toLocaleString('da-DK', { minimumFractionDigits: d, maximumFractionDigits: d }); }

    function load() {
      fetch('api.php?mode=energy&gran=' + gran + '&offset=' + offset, { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(render)
        .catch(function () { canvas.parentNode.setAttribute('data-error', 'Kunne ikke hente data'); });
    }

    function render(j) {
      canvas.parentNode.removeAttribute('data-error');
      document.getElementById('e-label').textContent = j.label;
      document.getElementById('e-next').disabled = offset >= 0;
      document.getElementById('e-sum').textContent = 'Forbrug ' + n(j.sum.forbrug, 1) + ' kWh · produktion ' +
        n(j.sum.produktion, 1) + ' kWh' + (j.sum.cop ? ' · COP ' + n(j.sum.cop, 2) : '');
      var cfg = {
        type: 'bar',
        data: {
          labels: j.rows.map(function (r) { return r.label; }),
          datasets: [
            { type: 'bar', label: 'Produktion (kWh)', data: j.rows.map(function (r) { return r.produktion; }), backgroundColor: '#e8743b', yAxisID: 'kwh', order: 2 },
            { type: 'bar', label: 'Forbrug (kWh)', data: j.rows.map(function (r) { return r.forbrug; }), backgroundColor: '#2a78d6', yAxisID: 'kwh', order: 3 },
            { type: 'line', label: 'COP', data: j.rows.map(function (r) { return r.cop; }), borderColor: '#1ea672', backgroundColor: '#1ea672',
              borderWidth: 2, pointRadius: 2, tension: 0.25, spanGaps: true, yAxisID: 'cop', order: 1 },
          ],
        },
        options: {
          responsive: true, maintainAspectRatio: false, animation: false,
          interaction: { mode: 'index', intersect: false },
          scales: {
            x: { grid: { display: false } },
            kwh: { type: 'linear', axis: 'y', position: 'left', beginAtZero: true, title: { display: true, text: 'kWh' } },
            cop: { type: 'linear', axis: 'y', position: 'right', beginAtZero: true, suggestedMax: 5, title: { display: true, text: 'COP' }, grid: { display: false } },
          },
          plugins: {
            legend: { position: 'bottom', labels: { boxWidth: 12, usePointStyle: true } },
            tooltip: { callbacks: { label: function (c) {
              return c.dataset.label + ': ' + n(c.parsed.y, c.dataset.yAxisID === 'cop' ? 2 : 1);
            } } },
          },
        },
      };
      if (chart) chart.destroy();
      chart = makeChart(canvas, 'energi', cfg);
    }

    document.querySelectorAll('[data-egran]').forEach(function (b) {
      b.addEventListener('click', function () {
        gran = b.dataset.egran; offset = 0;
        document.querySelectorAll('[data-egran]').forEach(function (x) { x.classList.toggle('on', x === b); });
        load();
      });
    });
    document.getElementById('e-prev').addEventListener('click', function () { offset--; load(); });
    document.getElementById('e-next').addEventListener('click', function () { offset++; load(); });
    load();
  }
  // --- Energieffektivitet: elforbrug (søjler) og COP for timen / løbende for dagen (linjer) ---
  function initEffektivitet() {
    var el = document.getElementById('eff-data'), canvas = document.getElementById('eff-chart');
    if (!el || !canvas) {   // ingen graf: fliserne er almindelige fliser
      document.querySelectorAll('.effektivitet .tile.toggle').forEach(function (t) {
        t.classList.remove('toggle'); t.removeAttribute('role'); t.removeAttribute('tabindex'); t.removeAttribute('aria-pressed'); t.removeAttribute('title');
      });
      return;
    }
    var j = JSON.parse(el.textContent);
    var lab = j.timer.map(function (r) { return r.h + ''; });   // serverens lokale tid
    var sets = [
      { serie: 'el', type: 'bar', label: 'Elforbrug (kWh)', unit: 'kWh', data: j.timer.map(function (r) { return r.el; }),
        backgroundColor: '#2a78d655', borderColor: '#2a78d6', borderWidth: 1, yAxisID: 'kwh', order: 3 },
      { serie: 'varme', type: 'bar', label: 'Afgivet varme (kWh)', unit: 'kWh', data: j.timer.map(function (r) { return r.varme; }),
        backgroundColor: '#e8743b44', borderColor: '#e8743b', borderWidth: 1, yAxisID: 'kwh', order: 4 },
      { serie: 'cop', type: 'line', label: 'COP for timen', unit: '', data: j.timer.map(function (r) { return r.cop; }),
        borderColor: '#a05fd1', backgroundColor: '#a05fd1', borderWidth: 1.5, pointRadius: 3, spanGaps: false, yAxisID: 'cop', order: 2 },
      { serie: 'cop_dag', type: 'line', label: 'COP for dagen (løbende)', unit: '', data: j.timer.map(function (r) { return r.cop_dag; }),
        borderColor: '#1ea672', backgroundColor: '#1ea672', borderWidth: 3, pointRadius: 0, tension: 0.25, spanGaps: true, yAxisID: 'cop', order: 1 },
      { serie: 'ude', type: 'line', label: 'Udetemperatur (°C)', unit: '°C', data: j.timer.map(function (r) { return r.ude; }),
        borderColor: '#7a7f87', backgroundColor: '#7a7f87', borderWidth: 1.5, borderDash: [4, 3], pointRadius: 0, yAxisID: 'ude', order: 5 },
    ];
    // COP for dagen opdelt på varme (gulv) og varmtvand – løbende fra midnat
    [['varme', 'COP varme for dagen', '#d64545'], ['vv', 'COP varmtvand for dagen', '#2a9fb0']].forEach(function (d) {
      if (!j.timer.some(function (r) { return r[d[0] + '_cop_dag'] !== null && r[d[0] + '_cop_dag'] !== undefined; })) return;
      sets.push({ serie: 'cop_' + d[0], type: 'line', label: d[1], unit: '', data: j.timer.map(function (r) { return r[d[0] + '_cop_dag']; }),
        borderColor: d[2], backgroundColor: d[2], borderWidth: 2.5, pointRadius: 0, tension: 0.25, spanGaps: true, yAxisID: 'cop', order: 1 });
      if (j.min) sets.push({ serie: 'cop_' + d[0], type: 'line', label: j.navn_min + ': ' + d[1], unit: '', data: j.min.map(function (r) { return r[d[0] + '_cop_dag']; }),
        borderColor: d[2], backgroundColor: d[2], borderWidth: 1.5, borderDash: [6, 4], pointRadius: 0, tension: 0.25, spanGaps: true, yAxisID: 'cop', order: 1 });
    });
    if (j.min) {
      sets.push({ serie: 'cop_dag', type: 'line', label: j.navn_min + ': COP for dagen', unit: '', data: j.min.map(function (r) { return r.cop_dag; }),
        borderColor: '#e8743b', backgroundColor: '#e8743b', borderWidth: 2, borderDash: [6, 4], pointRadius: 0, tension: 0.25, spanGaps: true, yAxisID: 'cop', order: 1 });
    }
    // Fliserne styrer kurverne; valget huskes i browseren (standard: COP for dagen, COP for timen og elforbrug)
    var std = { cop_dag: true, cop: true, el: true, varme: false, ude: false, cop_varme: true, cop_vv: true };
    var vis = {};
    Object.keys(std).forEach(function (k) {
      var v = null;
      try { v = localStorage.getItem('vp-eff:' + k); } catch (e) {}
      vis[k] = v === null ? std[k] : v === '1';
    });
    sets.forEach(function (ds) { ds.hidden = !vis[ds.serie]; });
    var chart = new Chart(canvas, {
      data: { labels: lab, datasets: sets },
      options: {
        responsive: true, maintainAspectRatio: false, animation: false,
        interaction: { mode: 'index', intersect: false },
        scales: {
          x: { grid: { display: false }, title: { display: true, text: 'Time' } },
          kwh: { position: 'left', display: 'auto', beginAtZero: true, title: { display: true, text: 'kWh' } },
          cop: { position: 'right', display: 'auto', beginAtZero: true, suggestedMax: 5, title: { display: true, text: 'COP' }, grid: { display: false } },
          ude: { position: 'right', display: 'auto', title: { display: true, text: '°C' }, grid: { display: false } },
        },
        plugins: {
          legend: { display: false },
          tooltip: { callbacks: {
            title: function (c) { var h = +c[0].label; return h + '–' + (h + 1); },
            label: function (c) { return c.parsed.y === null ? null : c.dataset.label + ': ' + fmt(c.parsed.y, c.dataset.unit); },
          } },
        },
      },
    });
    document.querySelectorAll('.effektivitet .tile.toggle').forEach(function (t) {
      var k = t.dataset.serie;
      function vist() { t.classList.toggle('on', vis[k]); t.setAttribute('aria-pressed', vis[k] ? 'true' : 'false'); }
      function skift() {
        vis[k] = !vis[k];
        try { localStorage.setItem('vp-eff:' + k, vis[k] ? '1' : '0'); } catch (e) {}
        chart.data.datasets.forEach(function (ds, i) { if (ds.serie === k) chart.setDatasetVisibility(i, vis[k]); });
        chart.update();
        vist();
      }
      t.addEventListener('click', skift);
      t.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); skift(); } });
      vist();
    });
  }

  // --- Forside: spol tegningen tilbage i tid ---
  function initTidsrejse() {
    var box = document.querySelector('.tidsrejse'), s = document.getElementById('tegning-slider');
    var wrap = document.getElementById('tegning-wrap'), lbl = document.getElementById('tegning-tid');
    if (!box || !s || !wrap) return;
    var t0 = +box.dataset.t0, live = box.dataset.live === '1', maks = +s.dataset.maks, timer = null, nr = 0;
    var hh = function (m) { return ('0' + Math.floor(m / 60)).slice(-2) + ':' + ('0' + (m % 60)).slice(-2); };
    function erLive() { return live && +s.value >= maks; }
    function tekst() { lbl.textContent = erLive() ? 'lige nu' : box.dataset.dag + ' kl. ' + hh(+s.value); }
    function hent() {
      var mit = ++nr;
      wrap.classList.add('henter');
      fetch('api.php?mode=tegning&t=' + (erLive() ? 0 : t0 + (+s.value) * 60), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) { if (mit === nr && j.svg) wrap.innerHTML = j.svg; })
        .catch(function () {})
        .then(function () { if (mit === nr) wrap.classList.remove('henter'); });
    }
    s.addEventListener('input', function () {
      if (+s.value > maks) s.value = maks;   // ingen fremtid
      tekst();
      clearTimeout(timer);
      timer = setTimeout(hent, 250);
    });
    var liveKnap = document.getElementById('tegning-live');
    if (liveKnap) liveKnap.addEventListener('click', function () { s.value = maks; tekst(); hent(); });
    if (live) {
      // live: opdatér hvert 5. minut, og lad slideren følge med tiden
      setInterval(function () {
        var var_live = erLive();
        maks = Math.min(1440, Math.floor((Date.now() / 1000 - t0) / 60));
        s.dataset.maks = maks;
        if (var_live) { s.value = maks; hent(); }
      }, 5 * 60 * 1000);
    }
    tekst();
  }

  function initHistorik() {
    var el = document.getElementById('hist-data');
    if (!el) return;
    var j = JSON.parse(el.textContent);
    function n(v, d) { return v === null || v === undefined ? '–' : v.toLocaleString('da-DK', { minimumFractionDigits: d, maximumFractionDigits: d }); }
    function dk(d) { var p = d.split('-'); return +p[2] + '/' + +p[1]; }
    var c1 = document.getElementById('hist-timer');
    if (c1) {
      makeChart(c1, 'hist-timer', {
        type: 'bar',
        data: {
          labels: j.timer.map(function (r) { return (r.t < 10 ? '0' : '') + r.t; }),
          datasets: [
            { type: 'bar', label: 'Valgt dag (kWh)', data: j.timer.map(function (r) { return r.valgt; }), backgroundColor: '#2a78d6', order: 2 },
            { type: 'line', label: 'Gns. sammenlignelige dage (kWh)', data: j.timer.map(function (r) { return r.sammen; }),
              borderColor: '#e8743b', backgroundColor: '#e8743b', borderWidth: 2, pointRadius: 2, tension: 0.25, spanGaps: true, order: 1 },
          ],
        },
        options: {
          responsive: true, maintainAspectRatio: false, animation: false,
          interaction: { mode: 'index', intersect: false },
          scales: { x: { grid: { display: false }, title: { display: true, text: 'Time' } }, y: { beginAtZero: true, title: { display: true, text: 'kWh' } } },
          plugins: {
            legend: { position: 'bottom', labels: { boxWidth: 12, usePointStyle: true } },
            tooltip: { callbacks: { title: function (c) { return 'Kl. ' + c[0].label; }, label: function (c) { return c.dataset.label + ': ' + n(c.parsed.y, 2); } } },
          },
        },
      });
    }
    var c2 = document.getElementById('hist-dage');
    if (c2) {
      makeChart(c2, 'hist-dage', {
        type: 'bar',
        data: {
          labels: j.dage.map(function (r) { return dk(r.dato); }),
          datasets: [
            { type: 'bar', label: 'Forbrug (kWh)', data: j.dage.map(function (r) { return r.forbrug; }), yAxisID: 'kwh', order: 2,
              backgroundColor: j.dage.map(function (r) { return r.valgt ? '#2a78d6' : 'rgba(42,120,214,.35)'; }) },
            { type: 'line', label: 'Udetemperatur (°C)', data: j.dage.map(function (r) { return r.ude; }), yAxisID: 'ude', order: 1,
              borderColor: '#1ea672', backgroundColor: '#1ea672', borderWidth: 2, pointRadius: 3, tension: 0.25, spanGaps: true },
          ],
        },
        options: {
          responsive: true, maintainAspectRatio: false, animation: false,
          interaction: { mode: 'index', intersect: false },
          onClick: function (e, els) {
            if (!els.length) return;
            var r = j.dage[els[0].index];
            if (!r.valgt) location.href = medDel('?side=historik&dato=' + r.dato);
          },
          scales: {
            x: { grid: { display: false } },
            kwh: { type: 'linear', axis: 'y', position: 'left', beginAtZero: true, title: { display: true, text: 'kWh' } },
            ude: { type: 'linear', axis: 'y', position: 'right', grace: '20%', title: { display: true, text: '°C' }, grid: { display: false } },
          },
          plugins: {
            legend: { position: 'bottom', labels: { boxWidth: 12, usePointStyle: true } },
            tooltip: { callbacks: {
              title: function (c) { var r = j.dage[c[0].dataIndex]; return r.dato.split('-').reverse().join('-') + (r.valgt ? ' (valgt)' : ''); },
              label: function (c) { return c.dataset.label + ': ' + n(c.parsed.y, c.dataset.yAxisID === 'ude' ? 1 : 2); },
            } },
          },
        },
      });
    }
  }
  function initGulvvarme() {
    var el = document.getElementById('gulv-data');
    if (!el) return;
    var j = JSON.parse(el.textContent);
    function n(v, d) { return v === null || v === undefined ? '–' : v.toLocaleString('da-DK', { minimumFractionDigits: d, maximumFractionDigits: d }); }
    function kort(navn) { return navn.replace(/\s+udgang\s+\d+$/i, ''); }
    var skjult = {};
    try { skjult = JSON.parse(localStorage.getItem('vp-gulv-skjul') || '{}') || {}; } catch (e) {}
    var unit = j.spand >= 3600 ? 'day' : 'hour';
    var visning = 'temp';
    try { visning = localStorage.getItem('vp-gulv-visning') === 'diff' ? 'diff' : 'temp'; } catch (e) {}
    // Afvigelse = rumtemperatur (PV) minus setpunkt (SP); punkter og setpunkter har samme tidsspand
    function punkter(r) {
      if (visning === 'temp') return r.punkter.map(function (p) { return { x: p[0], y: p[1] }; });
      var sp = {};
      r.sp.forEach(function (p) { sp[p[0]] = p[1]; });
      return r.punkter.map(function (p) {
        var s = sp[p[0]];
        return { x: p[0], y: p[1] === null || s === null || s === undefined ? null : Math.round((p[1] - s) * 100) / 100 };
      });
    }
    var tempChart = makeChart(document.getElementById('gulv-temp'), 'gulv-temp', {
      type: 'line',
      data: { datasets: j.rum.map(function (r, i) {
        var c = palette[i % palette.length];
        return { label: kort(r.navn), rum: r.id, data: punkter(r),
          borderColor: c, backgroundColor: c, borderWidth: 2, pointRadius: 0, tension: 0.25, spanGaps: j.spand * 3000,
          hidden: !!skjult[r.id] };
      }) },
      options: {
        responsive: true, maintainAspectRatio: false, animation: false,
        interaction: { mode: 'nearest', axis: 'x', intersect: false },
        scales: {
          x: { type: 'time', grid: { display: false }, time: { unit: unit, displayFormats: { hour: 'HH:mm', day: 'd/M' } } },
          y: { title: { display: true, text: '°C' } },
        },
        plugins: {
          legend: { display: false },
          tooltip: { callbacks: { label: function (c) {
            return c.dataset.label + ': ' + (visning === 'diff' && c.parsed.y > 0 ? '+' : '') + n(c.parsed.y, visning === 'diff' ? 2 : 1) + ' °C';
          } } },
        },
      },
    });
    function visVisning() {
      tempChart.data.datasets.forEach(function (ds, i) { ds.data = punkter(j.rum[i]); });
      var y = tempChart.options.scales.y;
      y.title.text = visning === 'diff' ? '°C over/under setpunkt' : '°C';
      y.grid = visning === 'diff'
        ? { color: function (c) { return c.tick && c.tick.value === 0 ? 'rgba(128,128,128,.8)' : 'rgba(128,128,128,.15)'; } }
        : {};
      tempChart.update();
      document.getElementById('gulv-titel').textContent = visning === 'diff' ? 'Afvigelse fra setpunkt (rumtemperatur − setpunkt)' : 'Rumtemperatur';
      document.querySelectorAll('[data-gvis]').forEach(function (b) { b.classList.toggle('on', b.dataset.gvis === visning); });
    }
    document.querySelectorAll('[data-gvis]').forEach(function (b) {
      b.addEventListener('click', function () {
        visning = b.dataset.gvis;
        try { localStorage.setItem('vp-gulv-visning', visning); } catch (e) {}
        visVisning();
      });
    });
    visVisning();
    // makeChart kan have gendannet skjulte kurver fra legenden – fliserne styrer dem her
    tempChart.data.datasets.forEach(function (ds, i) { tempChart.setDatasetVisibility(i, !skjult[ds.rum]); });
    tempChart.update();

    document.querySelectorAll('.gulv-tile').forEach(function (t) {
      function vis() { t.classList.toggle('on', !skjult[t.dataset.rum]); t.setAttribute('aria-pressed', skjult[t.dataset.rum] ? 'false' : 'true'); }
      var i = j.rum.findIndex(function (r) { return r.id === t.dataset.rum; });
      if (i >= 0) t.style.setProperty('--c', palette[i % palette.length]);
      function skift() {
        skjult[t.dataset.rum] = !skjult[t.dataset.rum];
        if (!skjult[t.dataset.rum]) delete skjult[t.dataset.rum];
        try { localStorage.setItem('vp-gulv-skjul', JSON.stringify(skjult)); } catch (e) {}
        tempChart.data.datasets.forEach(function (ds, i) { tempChart.setDatasetVisibility(i, !skjult[ds.rum]); });
        tempChart.update();
        vis();
      }
      t.addEventListener('click', skift);
      t.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); skift(); } });
      vis();
    });

    makeChart(document.getElementById('gulv-varme'), 'gulv-varme', {
      type: 'bar',
      data: {
        labels: j.rum.map(function (r) { return kort(r.navn); }),
        datasets: [{ label: 'Varme til (%)', data: j.rum.map(function (r) { return r.varme_pct; }),
          backgroundColor: j.rum.map(function (r, i) { return palette[i % palette.length]; }) }],
      },
      options: {
        responsive: true, maintainAspectRatio: false, animation: false,
        scales: { x: { grid: { display: false } }, y: { beginAtZero: true, max: 100, title: { display: true, text: '%' } } },
        plugins: { legend: { display: false },
          tooltip: { callbacks: { label: function (c) { return 'Varme til ' + n(c.parsed.y, 0) + ' % af tiden'; } } } },
      },
    });

    // Afvigelse fra setpunkt lige nu: farve efter grænserne for gul trekant / rødt udråbstegn
    var gul = j.gul || 1, roed = j.roed || 2;
    var afv = j.rum.map(function (r) { return r.afv; });
    var maks = Math.max(roed + 0.5, Math.max.apply(null, afv.map(function (v) { return Math.abs(v || 0); })) + 0.3);
    makeChart(document.getElementById('gulv-afv'), 'gulv-afv', {
      type: 'bar',
      data: {
        labels: j.rum.map(function (r) { return kort(r.navn); }),
        datasets: [{ label: 'Afvigelse (°C)', data: afv,
          backgroundColor: afv.map(function (v) {
            var a = Math.abs(v || 0);
            return a >= roed ? '#d64545' : (a >= gul ? '#e0b000' : '#1ea672');
          }) }],
      },
      options: {
        responsive: true, maintainAspectRatio: false, animation: false,
        scales: {
          x: { grid: { display: false } },
          y: { min: -Math.ceil(maks), max: Math.ceil(maks), title: { display: true, text: '°C' },
            grid: { color: function (c) { return c.tick.value === 0 ? '#888' : 'rgba(0,0,0,0.06)'; } } },
        },
        plugins: { legend: { display: false },
          tooltip: { callbacks: { label: function (c) {
            var v = c.parsed.y;
            return (v > 0 ? 'For varmt: +' : (v < 0 ? 'For koldt: ' : 'Præcis på setpunktet: ')) + n(v, 1) + ' °C';
          } } } },
      },
    });
  }
})();
