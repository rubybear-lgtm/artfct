(function () {
    'use strict';

    var listEl = document.getElementById('handoff-list');
    var statusEl = document.getElementById('status-pill');
    var searchEl = document.getElementById('filter-search');
    var stateEl = document.getElementById('filter-state');
    var refreshBtn = document.getElementById('refresh-btn');
    var countOpenEl = document.getElementById('count-open');
    var countClaimedEl = document.getElementById('count-claimed');
    var countCompletedEl = document.getElementById('count-completed');
    var countTotalEl = document.getElementById('count-total');

    var rows = [];

    function text(el, value) {
        el.textContent = value == null ? '' : String(value);
    }

    function createEl(tag, className, content) {
        var el = document.createElement(tag);
        if (className) el.className = className;
        if (content !== undefined) text(el, content);
        return el;
    }

    function updateCounts(allRows) {
        var openCount = 0;
        var claimedCount = 0;
        var completedCount = 0;
        for (var i = 0; i < allRows.length; i++) {
            var st = (allRows[i].data && allRows[i].data.state) || '';
            if (st === 'open') openCount++;
            else if (st === 'claimed') claimedCount++;
            else if (
                st === 'approved' ||
                st === 'completed' ||
                st === 'changes_requested' ||
                st === 'closed'
            ) {
                completedCount++;
            }
        }
        text(countOpenEl, openCount);
        text(countClaimedEl, claimedCount);
        text(countCompletedEl, completedCount);
        text(countTotalEl, allRows.length);
    }

    function render() {
        var q = (searchEl.value || '').trim().toLowerCase();
        var stFilter = stateEl.value || '';

        var filtered = rows.filter(function (row) {
            var d = row.data || {};
            if (stFilter && d.state !== stFilter) return false;
            if (!q) return true;
            var hay = [
                row.id,
                d.routing_key,
                d.kind,
                d.state,
                d.assignee,
                d.claimed_by,
                d.target_artifact_id,
                d.summary,
                d.verdict,
                d.verdict_summary,
            ]
                .filter(Boolean)
                .join(' ')
                .toLowerCase();
            return hay.indexOf(q) !== -1;
        });

        listEl.textContent = '';

        if (filtered.length === 0) {
            var empty = createEl(
                'div',
                'empty',
                rows.length === 0
                    ? 'No handoffs yet. Agents open rows with handoff_open.'
                    : 'No handoffs match the current filter.',
            );
            listEl.appendChild(empty);
            return;
        }

        filtered.forEach(function (row) {
            var d = row.data || {};
            var card = createEl('article', 'card');

            var head = createEl('div', 'card-head');
            head.appendChild(
                createEl('span', 'card-id', row.id + ' (v' + row.version + ')'),
            );

            var badges = createEl('div', 'badges');
            if (d.state) {
                badges.appendChild(
                    createEl('span', 'badge state-' + d.state, d.state),
                );
            }
            if (d.kind) {
                badges.appendChild(createEl('span', 'badge', d.kind));
            }
            if (d.routing_key) {
                badges.appendChild(createEl('span', 'badge', d.routing_key));
            }
            head.appendChild(badges);
            card.appendChild(head);

            if (d.summary) {
                card.appendChild(createEl('p', 'card-summary', d.summary));
            }
            if (d.verdict_summary) {
                card.appendChild(
                    createEl(
                        'p',
                        'card-summary',
                        'Verdict: ' + d.verdict_summary,
                    ),
                );
            }

            var meta = createEl('div', 'meta');
            if (d.assignee)
                meta.appendChild(
                    createEl('span', '', 'assignee=' + d.assignee),
                );
            if (d.target_artifact_id) {
                var targetText =
                    'target=' +
                    d.target_artifact_id +
                    '@v' +
                    (d.target_version || '?');
                if (d.result_version) targetText += ' -> v' + d.result_version;
                meta.appendChild(createEl('span', '', targetText));
            }
            if (d.claimed_by)
                meta.appendChild(
                    createEl('span', '', 'claimed_by=' + d.claimed_by),
                );
            if (d.lease_until)
                meta.appendChild(
                    createEl('span', '', 'lease_until=' + d.lease_until),
                );
            if (d.evidence_artifact_id) {
                meta.appendChild(
                    createEl('span', '', 'evidence=' + d.evidence_artifact_id),
                );
            }
            if (row.updated_at)
                meta.appendChild(
                    createEl('span', '', 'updated=' + row.updated_at),
                );
            card.appendChild(meta);

            listEl.appendChild(card);
        });
    }

    function loadAll() {
        text(statusEl, 'Loading handoffs...');
        var collected = [];

        function fetchSession() {
            return fetch('/__artfct/db/session', {
                method: 'GET',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Artfct-Db': '1',
                },
            }).then(function (res) {
                if (!res.ok) throw new Error('HTTP ' + res.status);
                return res.json();
            });
        }

        function fetchPage(token, cursor) {
            var url = '/__artfct/db/handoffs?limit=100';
            if (cursor) url += '&cursor=' + encodeURIComponent(cursor);
            return fetch(url, {
                method: 'GET',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    Authorization: 'Bearer ' + token,
                    'X-Artfct-Db': '1',
                },
            })
                .then(function (res) {
                    if (!res.ok) throw new Error('HTTP ' + res.status);
                    return res.json();
                })
                .then(function (page) {
                    var docs = page.documents || [];
                    for (var i = 0; i < docs.length; i++)
                        collected.push(docs[i]);
                    if (page.next_cursor)
                        return fetchPage(token, page.next_cursor);
                    return collected;
                });
        }

        fetchSession()
            .then(function (session) {
                if (!session || !session.token) {
                    throw new Error('no database session');
                }
                return fetchPage(session.token, null);
            })
            .then(function (all) {
                rows = all;
                updateCounts(rows);
                render();
                text(
                    statusEl,
                    'Read-only board view · ' + rows.length + ' handoff(s)',
                );
            })
            .catch(function (err) {
                text(statusEl, 'Could not load handoffs (' + err.message + ')');
            });
    }

    searchEl.addEventListener('input', render);
    stateEl.addEventListener('change', render);
    refreshBtn.addEventListener('click', loadAll);

    loadAll();
})();
