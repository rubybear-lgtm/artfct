(function () {
    'use strict';

    var SERIES_VARS = [
        'var(--chart-series-1)',
        'var(--chart-series-2)',
        'var(--chart-series-3)',
        'var(--chart-series-4)',
        'var(--chart-series-5)',
        'var(--chart-series-6)',
        'var(--chart-series-7)',
        'var(--chart-series-8)',
    ];

    var state = {
        filter: 'all',
        data: null,
        items: [],
        db: null,
        dbAvailable: false,
    };

    var titleEl = document.getElementById('report-title');
    var subtitleEl = document.getElementById('report-subtitle');
    var updatedEl = document.getElementById('updated-badge');
    var dbBadgeEl = document.getElementById('db-badge');
    var errorEl = document.getElementById('data-error');
    var kpiGrid = document.getElementById('kpi-grid');
    var trendHeading = document.getElementById('trend-heading');
    var trendLegend = document.getElementById('trend-legend');
    var trendHost = document.getElementById('trend-chart');
    var trendReadout = document.getElementById('trend-readout');
    var trendTable = document.getElementById('trend-table');
    var rankedHeading = document.getElementById('ranked-heading');
    var rankedHost = document.getElementById('ranked-chart');
    var rankedReadout = document.getElementById('ranked-readout');
    var rankedTable = document.getElementById('ranked-table');
    var trackerList = document.getElementById('tracker-list');
    var filterButtons = Array.prototype.slice.call(
        document.querySelectorAll('.filter-btn'),
    );

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#39;',
            }[c];
        });
    }

    function tipAttributes(tip) {
        return 'data-tip="' + esc(tip) + '" aria-label="' + esc(tip) + '"';
    }

    // SVG text does not wrap. Measure the actual loaded glyphs rather than
    // guessing a character count: wide glyphs and user-supplied labels vary.
    // Full labels remain accessible via aria-label, marks, and the table twin.
    function fitLabels(host) {
        host.querySelectorAll('[data-label-width]').forEach(function (label) {
            var full = label.getAttribute('aria-label');
            var limit = Number(label.getAttribute('data-label-width'));
            label.textContent = full;
            if (label.getComputedTextLength() <= limit) return;

            var characters = Array.from(full);
            var low = 0;
            var high = characters.length;
            while (low < high) {
                var mid = Math.ceil((low + high) / 2);
                label.textContent = characters.slice(0, mid).join('') + '…';
                if (label.getComputedTextLength() <= limit) low = mid;
                else high = mid - 1;
            }
            label.textContent = characters.slice(0, low).join('') + '…';
            if (label.getComputedTextLength() > limit) label.textContent = '';
        });
    }

    // Replace a chart without dropping keyboard focus from its current mark.
    function replaceChart(host, markup) {
        var marks = host.querySelectorAll('[data-tip]');
        var focused = Array.prototype.indexOf.call(
            marks,
            document.activeElement,
        );
        host.innerHTML = markup;
        fitLabels(host);
        // Initial rendering can precede the themed font loading; remeasure.
        if (document.fonts)
            document.fonts.ready.then(function () {
                fitLabels(host);
            });

        if (focused >= 0) {
            var next = host.querySelectorAll('[data-tip]')[focused];

            if (next) next.focus();
        }
    }

    function renderKpis(kpis) {
        kpiGrid.innerHTML = (kpis || [])
            .map(function (k) {
                return (
                    '<article class="kpi-card">' +
                    '<p class="kpi-label">' +
                    esc(k.label) +
                    '</p>' +
                    '<p class="kpi-value">' +
                    esc(k.value) +
                    '</p>' +
                    '<p class="kpi-delta" data-status="' +
                    esc(k.status || 'good') +
                    '">' +
                    esc(k.delta || '') +
                    '</p>' +
                    '</article>'
                );
            })
            .join('');
    }

    function renderTrendChart(trend) {
        if (!trend || !Array.isArray(trend.series) || !trend.series.length) {
            return;
        }
        trendHeading.textContent = trend.heading || 'Trend';
        trendLegend.innerHTML = trend.series
            .map(function (s, idx) {
                var color = SERIES_VARS[idx % SERIES_VARS.length];
                return (
                    '<span class="legend-item">' +
                    '<span class="legend-swatch" style="background:' +
                    color +
                    '"></span>' +
                    esc(s.name) +
                    '</span>'
                );
            })
            .join('');

        var width = Math.max(200, Math.floor(trendHost.clientWidth || 640));
        // The chart is the primary visual: about 42% of the viewport.
        var height = Math.max(
            220,
            Math.min(520, Math.round(window.innerHeight * 0.42)),
        );
        var pad = { top: 16, right: 16, bottom: 28, left: 42 };
        var innerW = width - pad.left - pad.right;
        var innerH = height - pad.top - pad.bottom;

        var allValues = [];
        trend.series.forEach(function (s) {
            (s.values || []).forEach(function (v) {
                allValues.push(Number(v));
            });
        });
        var maxVal = Math.max.apply(null, allValues.concat([1]));
        var minVal = Math.min.apply(null, allValues.concat([0]));
        var span = Math.max(1, maxVal - minVal);
        var labels = trend.labels || [];

        var svgParts = [
            '<svg viewBox="0 0 ' +
                width +
                ' ' +
                height +
                '" role="group" aria-label="' +
                esc(trend.heading || 'Trend chart') +
                '">',
        ];

        for (var g = 0; g <= 3; g += 1) {
            var y = pad.top + (innerH * g) / 3;
            var tickVal = Math.round(maxVal - (span * g) / 3);
            svgParts.push(
                '<line x1="' +
                    pad.left +
                    '" y1="' +
                    y +
                    '" x2="' +
                    (width - pad.right) +
                    '" y2="' +
                    y +
                    '" stroke="var(--chart-grid)" stroke-width="1" />',
            );
            svgParts.push(
                '<text x="' +
                    (pad.left - 8) +
                    '" y="' +
                    (y + 4) +
                    '" text-anchor="end" fill="var(--chart-axis)" font-size="11">' +
                    tickVal +
                    '</text>',
            );
        }

        // Skip x labels that would collide, and keep the end ones inside.
        var every = Math.max(1, Math.ceil((labels.length * 56) / innerW));

        var ticks = labels
            .map(function (label, i) {
                return {
                    label: label,
                    index: i,
                    x:
                        pad.left +
                        (labels.length > 1
                            ? (innerW * i) / (labels.length - 1)
                            : 0),
                };
            })
            .filter(function (tick) {
                var last = labels.length - 1;
                return (
                    tick.index === last ||
                    (tick.index % every === 0 && last - tick.index >= every)
                );
            });

        ticks.forEach(function (tick, i) {
            var anchor =
                i === 0 ? 'start' : i === ticks.length - 1 ? 'end' : 'middle';
            var before = i > 0 ? tick.x - ticks[i - 1].x : innerW;
            var after = i < ticks.length - 1 ? ticks[i + 1].x - tick.x : innerW;
            var limit =
                ticks.length === 1
                    ? innerW
                    : (anchor === 'middle'
                          ? Math.min(before, after)
                          : anchor === 'start'
                            ? after / 2
                            : before / 2) - 4;
            svgParts.push(
                '<text x="' +
                    tick.x +
                    '" y="' +
                    (height - 6) +
                    '" text-anchor="' +
                    anchor +
                    '" fill="var(--chart-axis)" font-size="11" data-label-width="' +
                    Math.max(0, limit) +
                    '" aria-label="' +
                    esc(tick.label) +
                    '">' +
                    esc(tick.label) +
                    '</text>',
            );
        });

        trend.series.forEach(function (s, sIdx) {
            var color = SERIES_VARS[sIdx % SERIES_VARS.length];
            var pts = (s.values || []).map(function (v, i) {
                var x =
                    pad.left +
                    (labels.length > 1
                        ? (innerW * i) / (labels.length - 1)
                        : 0);
                var y =
                    pad.top + innerH - ((Number(v) - minVal) / span) * innerH;
                return { x: x, y: y, v: v, label: labels[i] || String(i + 1) };
            });
            var d = pts
                .map(function (p, i) {
                    return (
                        (i === 0 ? 'M ' : 'L ') +
                        p.x.toFixed(1) +
                        ' ' +
                        p.y.toFixed(1)
                    );
                })
                .join(' ');
            svgParts.push(
                '<path d="' +
                    d +
                    '" fill="none" stroke="' +
                    color +
                    '" stroke-width="2.2" />',
            );
            pts.forEach(function (p) {
                svgParts.push(
                    '<circle cx="' +
                        p.x.toFixed(1) +
                        '" cy="' +
                        p.y.toFixed(1) +
                        '" r="4.5" fill="' +
                        color +
                        '" tabindex="0" role="img" ' +
                        tipAttributes(
                            s.name +
                                ' (' +
                                p.label +
                                '): ' +
                                p.v +
                                ' ' +
                                (trend.unit || ''),
                        ) +
                        ' />',
                );
            });
        });

        svgParts.push('</svg>');
        replaceChart(trendHost, svgParts.join(''));

        trendHost.querySelectorAll('circle[data-tip]').forEach(function (el) {
            var show = function () {
                trendReadout.textContent = el.getAttribute('data-tip') || '';
            };
            el.addEventListener('mouseenter', show);
            el.addEventListener('focus', show);
        });

        var headerCells = ['<th>Series</th>']
            .concat(
                labels.map(function (l) {
                    return '<th>' + esc(l) + '</th>';
                }),
            )
            .join('');
        var bodyRows = trend.series
            .map(function (s) {
                var cells = ['<td>' + esc(s.name) + '</td>']
                    .concat(
                        (s.values || []).map(function (v) {
                            return '<td>' + esc(v) + '</td>';
                        }),
                    )
                    .join('');
                return '<tr>' + cells + '</tr>';
            })
            .join('');
        trendTable.innerHTML =
            '<table><thead><tr>' +
            headerCells +
            '</tr></thead><tbody>' +
            bodyRows +
            '</tbody></table>';
    }

    function renderRankedChart(ranked) {
        if (!ranked || !Array.isArray(ranked.items) || !ranked.items.length) {
            return;
        }
        rankedHeading.textContent = ranked.heading || 'Breakdown';
        var width = Math.max(200, Math.floor(rankedHost.clientWidth || 640));
        var rowH = 48;
        var pad = { top: 4, right: 56, bottom: 4, left: 4 };
        var height = pad.top + pad.bottom + ranked.items.length * rowH;
        var innerW = Math.max(80, width - pad.left - pad.right);
        var maxVal = Math.max.apply(
            null,
            ranked.items
                .map(function (it) {
                    return Number(it.value);
                })
                .concat([1]),
        );
        var svgParts = [
            '<svg viewBox="0 0 ' +
                width +
                ' ' +
                height +
                '" role="group" aria-label="' +
                esc(ranked.heading || 'Ranked bar chart') +
                '">',
        ];
        ranked.items.forEach(function (it, idx) {
            var y = pad.top + idx * rowH;
            var barW = (Number(it.value) / maxVal) * innerW;
            var label = String(it.label);
            svgParts.push(
                '<text x="' +
                    pad.left +
                    '" y="' +
                    (y + 14) +
                    '" fill="var(--ink)" font-size="13" data-label-width="' +
                    (width - 2 * pad.left) +
                    '" aria-label="' +
                    esc(label) +
                    '">' +
                    esc(label) +
                    '</text>',
            );
            svgParts.push(
                '<rect x="' +
                    pad.left +
                    '" y="' +
                    (y + 22) +
                    '" width="' +
                    barW.toFixed(1) +
                    '" height="18" rx="4" fill="' +
                    SERIES_VARS[0] +
                    '" tabindex="0" role="img" ' +
                    tipAttributes(
                        it.label + ': ' + it.value + ' ' + (ranked.unit || ''),
                    ) +
                    ' />',
            );
            svgParts.push(
                '<text x="' +
                    (pad.left + barW + 8).toFixed(1) +
                    '" y="' +
                    (y + 35) +
                    '" fill="var(--muted)" font-size="12">' +
                    esc(it.value) +
                    '</text>',
            );
        });
        svgParts.push('</svg>');
        replaceChart(rankedHost, svgParts.join(''));

        rankedHost.querySelectorAll('rect[data-tip]').forEach(function (el) {
            var show = function () {
                rankedReadout.textContent = el.getAttribute('data-tip') || '';
            };
            el.addEventListener('mouseenter', show);
            el.addEventListener('focus', show);
        });

        rankedTable.innerHTML =
            '<table><thead><tr><th>Item</th><th>Value (' +
            esc(ranked.unit || '') +
            ')</th></tr></thead><tbody>' +
            ranked.items
                .map(function (it) {
                    return (
                        '<tr><td>' +
                        esc(it.label) +
                        '</td><td>' +
                        esc(it.value) +
                        '</td></tr>'
                    );
                })
                .join('') +
            '</tbody></table>';
    }

    function renderTracker() {
        var visible = state.items.filter(function (row) {
            return (
                state.filter === 'all' ||
                (row.data && row.data.status === state.filter)
            );
        });
        if (!visible.length) {
            trackerList.innerHTML =
                '<p class="tracker-meta">' +
                (state.dbAvailable
                    ? 'No workstreams match this filter.'
                    : 'Shared status is not available here.') +
                '</p>';
            return;
        }
        var canWrite = Boolean(state.db && state.db.canWrite);
        trackerList.innerHTML = visible
            .map(function (row) {
                var d = row.data || {};
                var select = canWrite
                    ? '<select data-doc="' +
                      esc(row.id) +
                      '" data-version="' +
                      esc(row.version) +
                      '" aria-label="Status for ' +
                      esc(d.title) +
                      '">' +
                      ['on_track', 'at_risk', 'done']
                          .map(function (opt) {
                              return (
                                  '<option value="' +
                                  opt +
                                  '"' +
                                  (d.status === opt ? ' selected' : '') +
                                  '>' +
                                  opt.replace('_', ' ') +
                                  '</option>'
                              );
                          })
                          .join('') +
                      '</select>'
                    : '<span class="badge">' +
                      esc(String(d.status || 'unknown').replace('_', ' ')) +
                      '</span>';

                return (
                    '<div class="tracker-row">' +
                    '<div>' +
                    '<strong>' +
                    esc(d.title || row.id) +
                    '</strong>' +
                    '<div class="tracker-meta">Owner: ' +
                    esc(d.owner || 'Unassigned') +
                    ' · Blocker: ' +
                    esc(d.blocker || 'None') +
                    '</div>' +
                    '<div class="tracker-meta">Evidence: ' +
                    esc(d.evidence || 'None') +
                    '</div>' +
                    '</div>' +
                    '<div class="tracker-controls">' +
                    select +
                    '</div>' +
                    '</div>'
                );
            })
            .join('');

        trackerList
            .querySelectorAll('select[data-doc]')
            .forEach(function (sel) {
                sel.addEventListener('change', function () {
                    if (!state.db) return;
                    var docId = sel.getAttribute('data-doc');
                    var ver = Number(sel.getAttribute('data-version'));
                    state.db
                        .update('items', docId, { status: sel.value }, ver)
                        .then(loadDbItems);
                });
            });
    }

    function applyFilter(next) {
        state.filter = next;
        filterButtons.forEach(function (btn) {
            btn.setAttribute(
                'aria-pressed',
                btn.getAttribute('data-filter') === next ? 'true' : 'false',
            );
        });
        renderTracker();
    }

    filterButtons.forEach(function (btn) {
        btn.addEventListener('click', function () {
            applyFilter(btn.getAttribute('data-filter') || 'all');
        });
    });

    function loadDbItems() {
        if (!state.db) {
            dbBadgeEl.textContent = 'Shared status: read-only fallback';
            renderTracker();
            return Promise.resolve();
        }
        return state.db.list('items', { limit: 50 }).then(function (res) {
            if (!res || !res.ok || !res.data) {
                dbBadgeEl.textContent = 'Shared status: unavailable';
                renderTracker();
                return;
            }
            state.dbAvailable = true;
            state.items = res.data.documents || [];
            dbBadgeEl.textContent = state.db.canWrite
                ? 'Shared db: editable'
                : 'Shared db: read-only';
            renderTracker();
        });
    }

    function loadMetrics() {
        return window
            .fetch('./data.json')
            .then(function (res) {
                if (!res.ok) {
                    throw new Error('HTTP ' + res.status);
                }
                return res.json();
            })
            .then(function (data) {
                if (!data || typeof data !== 'object') {
                    throw new Error('Malformed dashboard data payload');
                }
                state.data = data;
                titleEl.textContent = data.title || 'Living dashboard';
                subtitleEl.textContent = data.subtitle || '';
                updatedEl.textContent =
                    'Metrics: ' + (data.updated_at || 'live');
                renderKpis(data.kpis);
                renderTrendChart(data.trend);
                renderRankedChart(data.ranked);
            })
            .catch(function (err) {
                titleEl.textContent = 'Living dashboard';
                errorEl.textContent =
                    'Could not load metrics from data.json (' +
                    String(err && err.message ? err.message : 'unavailable') +
                    ').';
                errorEl.hidden = false;
            });
    }

    if (typeof window.ResizeObserver === 'function') {
        var ro = new window.ResizeObserver(function () {
            if (!state.data) return;
            renderTrendChart(state.data.trend);
            renderRankedChart(state.data.ranked);
        });
        ro.observe(trendHost);
        ro.observe(rankedHost);
    }

    if (window.artfct && window.artfct.hot) {
        window.artfct.hot.snapshot(function () {
            return { filter: state.filter };
        });
        window.artfct.hot.ready(function (snap) {
            if (snap && typeof snap.filter === 'string') {
                applyFilter(snap.filter);
            }
        });
    }

    loadMetrics();
    if (window.artfct && typeof window.artfct.use === 'function') {
        window.artfct.use('db').then(function (db) {
            state.db = db;
            return loadDbItems();
        });
    } else {
        loadDbItems();
    }
})();
