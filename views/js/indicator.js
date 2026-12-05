/**
 * LMN MCP connector - back office header indicator.
 * Shows that an AI assistant session is active, counts down to its end and
 * refreshes the query statistics in the background.
 *
 * @author    Roman Pospíšilík
 * @license   PolyForm-Shield-1.0.0 https://polyformproject.org/licenses/shield/1.0.0
 */
(function () {
    'use strict';

    var cfg = window.lmnMcpIndicator;
    if (!cfg || !cfg.active || document.getElementById('lmn-mcp-indicator')) {
        return;
    }

    var POLL_MS = 15000;
    var WARN_S = 300;
    var DANGER_S = 60;
    var t = cfg.i18n || {};

    var state = cfg;
    var deadline = Date.now() + cfg.remaining * 1000;
    var fetchedAt = Date.now();
    var failures = 0;
    var pollTimer = null;
    var tickTimer = null;
    var ui = {};

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined && text !== null) {
            node.textContent = String(text); // never innerHTML: the client name comes from outside
        }
        return node;
    }

    function pad(n) {
        return n < 10 ? '0' + n : String(n);
    }

    function formatCountdown(s) {
        s = Math.max(0, Math.floor(s));
        var h = Math.floor(s / 3600);
        var m = Math.floor((s % 3600) / 60);
        var sec = s % 60;
        return h > 0 ? h + ':' + pad(m) + ':' + pad(sec) : m + ':' + pad(sec);
    }

    function formatAgo(s) {
        s = Math.max(0, Math.floor(s));
        var v;
        if (s < 60) {
            v = s + ' s';
        } else if (s < 3600) {
            v = Math.floor(s / 60) + ' min';
        } else {
            v = Math.floor(s / 3600) + ' h ' + Math.floor((s % 3600) / 60) + ' min';
        }
        return (t.ago || '%s ago').replace('%s', v);
    }

    function row(label) {
        var dt = el('dt', '', label);
        var dd = el('dd');
        ui.rows.appendChild(dt);
        ui.rows.appendChild(dd);
        return { dt: dt, dd: dd };
    }

    function build() {
        var root = el('div', 'component lmn-mcp');
        root.id = 'lmn-mcp-indicator';

        var pill = el('a', 'lmn-mcp__pill');
        pill.href = cfg.config_url;
        var radar = el('span', 'lmn-mcp__radar');
        radar.appendChild(el('span', 'lmn-mcp__dot'));
        pill.appendChild(radar);
        pill.appendChild(el('span', 'lmn-mcp__label', 'MCP'));
        ui.time = pill.appendChild(el('span', 'lmn-mcp__time'));
        ui.count = pill.appendChild(el('span', 'lmn-mcp__count'));
        pill.setAttribute('aria-describedby', 'lmn-mcp-card');
        root.appendChild(pill);

        var card = el('div', 'lmn-mcp__card');
        card.id = 'lmn-mcp-card';
        card.setAttribute('role', 'tooltip');
        var inner = card.appendChild(el('div', 'lmn-mcp__card-inner'));

        var head = inner.appendChild(el('div', 'lmn-mcp__head'));
        ui.title = head.appendChild(el('span', 'lmn-mcp__title', t.title));
        ui.hint = head.appendChild(el('span', 'lmn-mcp__hint'));

        var bar = inner.appendChild(el('div', 'lmn-mcp__bar'));
        ui.bar = bar.appendChild(el('div', 'lmn-mcp__bar-fill'));

        ui.rows = inner.appendChild(el('dl', 'lmn-mcp__rows'));
        ui.until = row(t.valid_until);
        ui.remaining = row(t.remaining);
        ui.queries = row(t.queries);
        ui.last = row(t.last_query);
        ui.client = row(t.client);
        ui.denied = row(t.denied);

        inner.appendChild(el('div', 'lmn-mcp__foot', t.manage));
        root.appendChild(card);

        ui.root = root;
        return root;
    }

    function mount(root) {
        // New (Symfony) pages wrap the search in #header-search-container,
        // legacy pages (e.g. Dashboard) have the form#header_search directly in the header.
        var search = document.getElementById('header-search-container')
            || document.querySelector('#header_infos > #header_search');
        if (search && search.parentNode) {
            search.parentNode.insertBefore(root, search.nextSibling);
            return;
        }
        var right = document.querySelector(
            '#header-header-right, .main-header .header-right-component, #header_infos > #header-list, #header_infos > #header_employee_box'
        );
        if (right && right.parentNode) {
            right.parentNode.insertBefore(root, right);
            return;
        }
        root.className += ' lmn-mcp--floating';
        document.body.appendChild(root);
    }

    function setRowVisible(r, visible) {
        r.dt.style.display = visible ? '' : 'none';
        r.dd.style.display = visible ? '' : 'none';
    }

    /** Static values: re-rendered after every poll. */
    function render() {
        ui.hint.textContent = state.token_hint ? t.token + ' …' + state.token_hint : '';
        ui.until.dd.textContent = state.expires_today
            ? state.expires_time
            : state.expires_time + ' (' + state.expires_date + ')';

        ui.count.textContent = String(state.calls || 0);
        ui.queries.dd.textContent = '';
        ui.queries.dd.appendChild(document.createTextNode(String(state.calls || 0)));
        if (state.errors > 0) {
            ui.queries.dd.appendChild(el('span', 'lmn-mcp__bad', ' · ' + state.errors + ' ' + t.errors));
        }

        ui.client.dd.textContent = state.client || '';
        setRowVisible(ui.client, !!state.client);

        ui.denied.dd.textContent = String(state.denied || 0);
        ui.denied.dd.className = 'lmn-mcp__bad';
        setRowVisible(ui.denied, state.denied > 0);

        renderLast();
    }

    function renderLast() {
        var dd = ui.last.dd;
        dd.textContent = '';
        if (state.last_ago === null || state.last_ago === undefined || !state.last_tool) {
            dd.appendChild(el('span', 'lmn-mcp__muted', t.no_query));
            return;
        }
        var ago = state.last_ago + (Date.now() - fetchedAt) / 1000;
        dd.appendChild(el('span', 'lmn-mcp__tool' + (state.last_status !== 'ok' ? ' lmn-mcp__bad' : ''), state.last_tool));
        dd.appendChild(el('span', 'lmn-mcp__muted', ' · ' + formatAgo(ago)));
    }

    /** Every second: countdown, progress bar and colour. */
    function tick() {
        var left = (deadline - Date.now()) / 1000;
        if (left <= 0 || !state.active) {
            expire();
            return;
        }
        var text = formatCountdown(left);
        ui.time.textContent = text;
        ui.remaining.dd.textContent = text;
        ui.bar.style.width = Math.max(0, Math.min(100, (left / Math.max(1, state.total)) * 100)) + '%';
        toggle('lmn-mcp--warn', left <= WARN_S && left > DANGER_S);
        toggle('lmn-mcp--danger', left <= DANGER_S);
        renderLast();
    }

    function toggle(cls, on) {
        if (ui.root.classList.contains(cls) !== on) {
            ui.root.classList.toggle(cls, on);
        }
    }

    function expire() {
        clearInterval(tickTimer);
        clearTimeout(pollTimer);
        toggle('lmn-mcp--warn', false);
        toggle('lmn-mcp--danger', false);
        toggle('lmn-mcp--expired', true);
        ui.time.textContent = t.expired;
        ui.remaining.dd.textContent = t.expired;
        ui.title.textContent = t.expired_title;
        ui.bar.style.width = '0%';
        setTimeout(function () {
            toggle('lmn-mcp--gone', true);
            setTimeout(function () {
                if (ui.root.parentNode) {
                    ui.root.parentNode.removeChild(ui.root);
                }
            }, 700);
        }, 15000);
    }

    function blip() {
        ui.root.classList.remove('lmn-mcp--blip');
        void ui.root.offsetWidth; // restart the animation
        ui.root.classList.add('lmn-mcp--blip');
    }

    function schedulePoll(delay) {
        clearTimeout(pollTimer);
        if (failures >= 3 || ui.root.classList.contains('lmn-mcp--expired')) {
            return;
        }
        pollTimer = setTimeout(poll, delay);
    }

    function poll() {
        if (document.hidden) {
            return; // resumed by visibilitychange
        }
        var xhr = new XMLHttpRequest();
        xhr.open('GET', cfg.status_url + '&_=' + Date.now(), true);
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        xhr.onload = function () {
            var data = null;
            try {
                data = JSON.parse(xhr.responseText);
            } catch (e) {
                data = null;
            }
            if (xhr.status !== 200 || !data || typeof data.active === 'undefined') {
                failures++;
                schedulePoll(POLL_MS * 2);
                return;
            }
            failures = 0;
            var before = state.calls || 0;
            data.i18n = t;
            state = data;
            fetchedAt = Date.now();
            if (!data.active) {
                expire();
                return;
            }
            deadline = Date.now() + data.remaining * 1000; // also picks up "extend"
            render();
            tick();
            if ((data.calls || 0) > before) {
                blip();
            }
            schedulePoll(POLL_MS);
        };
        xhr.onerror = function () {
            failures++;
            schedulePoll(POLL_MS * 2);
        };
        xhr.send();
    }

    function start() {
        mount(build());
        render();
        tick();
        tickTimer = setInterval(tick, 1000);
        schedulePoll(POLL_MS);
        document.addEventListener('visibilitychange', function () {
            if (!document.hidden) {
                schedulePoll(0);
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
