(function () {
  'use strict';

  // --- Filter på "Alle parametre" ---
  var filter = document.getElementById('filter');
  if (filter) {
    filter.addEventListener('input', function () {
      var q = filter.value.trim().toLowerCase();
      document.querySelectorAll('#params tbody tr').forEach(function (tr) {
        tr.style.display = !q || tr.textContent.toLowerCase().indexOf(q) !== -1 ? '' : 'none';
      });
    });
    return;
  }

  if (typeof Chart === 'undefined') return;

  var palette = ['#2a78d6', '#e8743b', '#1ea672', '#a05fd1', '#d64545', '#c9a227', '#3fb6c6', '#7a7f87'];
  var charts = [];
  var css = getComputedStyle(document.documentElement);
  Chart.defaults.color = css.getPropertyValue('--muted').trim() || '#666';
  Chart.defaults.borderColor = css.getPropertyValue('--grid').trim() || '#e5e5e5';
  Chart.defaults.font.family = 'system-ui, -apple-system, "Segoe UI", sans-serif';

  function fmt(v, unit) {
    return v.toLocaleString('da-DK', { maximumFractionDigits: 1 }) + (unit ? ' ' + unit : '');
  }

  function load(canvas, range) {
    var daily = canvas.dataset.mode === 'daily';
    if (daily && range === '24h') range = '7d';
    var url = 'api.php?ids=' + encodeURIComponent(canvas.dataset.ids) + '&range=' + range + (daily ? '&mode=daily' : '');

    return fetch(url, { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (json) {
        var units = [];
        var datasets = (json.series || []).map(function (s, i) {
          if (units.indexOf(s.unit) === -1) units.push(s.unit);
          var axis = units.indexOf(s.unit) === 0 ? 'y' : 'y' + units.indexOf(s.unit);
          var color = palette[i % palette.length];
          return {
            label: s.name + (s.unit ? ' (' + s.unit + ')' : ''),
            unit: s.unit,
            data: s.data.map(function (p) { return { x: p[0], y: p[1] }; }),
            borderColor: color,
            backgroundColor: daily ? color : color + '22',
            borderWidth: 2,
            pointRadius: 0,
            tension: 0.25,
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
                    return ctx.dataset.label.replace(/ \(.*\)$/, '') + ': ' + fmt(ctx.parsed.y, ctx.dataset.unit);
                  },
                },
              },
            },
          },
        };

        if (canvas._chart) canvas._chart.destroy();
        canvas._chart = new Chart(canvas, cfg);
      })
      .catch(function () {
        canvas.parentNode.setAttribute('data-error', 'Kunne ikke hente grafdata');
      });
  }

  var current = '24h';
  function loadAll() {
    document.querySelectorAll('canvas[data-ids]').forEach(function (c) { load(c, current); });
  }

  document.querySelectorAll('.ranges button').forEach(function (b) {
    b.addEventListener('click', function () {
      current = b.dataset.range;
      document.querySelectorAll('.ranges button').forEach(function (x) { x.classList.toggle('on', x === b); });
      loadAll();
    });
  });

  loadAll();
  // Genindlæs siden hvert 5. minut, så kort og alarmer også opdateres
  setTimeout(function () { location.reload(); }, 5 * 60 * 1000);
})();
