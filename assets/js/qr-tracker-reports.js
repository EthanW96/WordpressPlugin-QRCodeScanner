/**
 * QR Tracker Reports page: apply filters as they change, copy the page link,
 * and draw the daily trend chart.
 */
(function () {
    'use strict';

    var page = document.querySelector('.qr-rp');
    if (!page) {
        return;
    }
    page.classList.add('qr-rp-js');

    // Filters reload the page as soon as they change, except custom dates,
    // which wait for the Apply button once both are filled in.
    var form = document.getElementById('qr-rp-form');
    var range = document.getElementById('qr-rp-range');
    var custom = form && form.querySelector('.qr-rp-custom');
    var apply = form && form.querySelector('.qr-rp-apply');
    if (form) {
        apply.hidden = custom.hidden;
        form.addEventListener('change', function (event) {
            var target = event.target;
            if (target === range && range.value === 'custom') {
                custom.hidden = false;
                apply.hidden = false;
                return;
            }
            if (target.type === 'date') {
                return;
            }
            form.submit();
        });
    }
    document.querySelectorAll('.qr-rp-autosubmit').forEach(function (select) {
        select.addEventListener('change', function () {
            document.getElementById(select.getAttribute('form')).submit();
        });
    });

    var copy = document.getElementById('qr-rp-copy');
    var copied = document.getElementById('qr-rp-copied');
    if (copy) {
        copy.addEventListener('click', function () {
            var url = copy.getAttribute('data-url');
            var done = function () {
                copied.hidden = false;
                setTimeout(function () { copied.hidden = true; }, 2500);
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(url).then(done, function () { window.prompt('Copy this link:', url); });
            } else {
                window.prompt('Copy this link:', url);
            }
        });
    }

    var trend = document.getElementById('qr-rp-trend');
    if (!trend) {
        return;
    }
    var bars = [];
    try {
        bars = JSON.parse(trend.getAttribute('data-bars') || '[]');
    } catch (e) {
        bars = [];
    }

    var svgNS = 'http://www.w3.org/2000/svg';
    function el(name, attrs, text) {
        var node = document.createElementNS(svgNS, name);
        Object.keys(attrs).forEach(function (key) { node.setAttribute(key, attrs[key]); });
        if (text !== undefined) {
            node.textContent = text;
        }
        return node;
    }

    function niceStep(max) {
        var raw = max / 4, mag = Math.pow(10, Math.floor(Math.log10(raw)));
        var norm = raw / mag;
        return (norm <= 1 ? 1 : norm <= 2 ? 2 : norm <= 5 ? 5 : 10) * mag;
    }

    function draw() {
        var W = trend.clientWidth, H = trend.clientHeight;
        if (!W || !H) {
            return;
        }
        var m = { l: 40, r: 12, t: 10, b: 24 }, iw = W - m.l - m.r, ih = H - m.t - m.b;
        var max = Math.max(4, Math.max.apply(null, bars.map(function (b) { return b.scan + b.social; }).concat([0])));
        var step = Math.max(1, niceStep(max)), top = Math.ceil(max / step) * step;
        var y = function (v) { return m.t + ih - v / top * ih; };
        var svg = el('svg', { role: 'img', 'aria-label': 'Visits per day' });

        for (var v = 0; v <= top; v += step) {
            svg.appendChild(el('line', { x1: m.l, x2: W - m.r, y1: y(v), y2: y(v), stroke: '#dcdcde' }));
            svg.appendChild(el('text', { x: m.l - 6, y: y(v) + 4, 'text-anchor': 'end' }, String(v)));
        }
        if (!bars.length) {
            trend.innerHTML = '';
            trend.appendChild(svg);
            return;
        }
        var bw = iw / bars.length, gap = bw > 6 ? Math.max(1, bw * 0.2) : 0;
        var every = Math.max(1, Math.ceil(bars.length / (W < 520 ? 4 : 8)));
        bars.forEach(function (b, i) {
            var x = m.l + i * bw + gap / 2, w = Math.max(1, bw - gap);
            var scan = el('rect', { x: x, y: y(b.scan), width: w, height: Math.max(0, y(0) - y(b.scan)), fill: '#2271b1' });
            scan.appendChild(el('title', {}, b.label + ': ' + b.scan + ' scans, ' + b.social + ' social shares'));
            svg.appendChild(scan);
            if (b.social) {
                svg.appendChild(el('rect', { x: x, y: y(b.scan + b.social), width: w, height: y(b.scan) - y(b.scan + b.social), fill: '#00a32a' }));
            }
            if ((bars.length - 1 - i) % every === 0) {
                var cx = x + w / 2, end = cx > W - m.r - 24;
                svg.appendChild(el('text', { x: end ? W - m.r : cx, y: H - 6, 'text-anchor': end ? 'end' : 'middle' }, b.label));
            }
        });
        trend.innerHTML = '';
        trend.appendChild(svg);
    }

    draw();
    if (window.ResizeObserver) {
        new ResizeObserver(draw).observe(trend);
    } else {
        window.addEventListener('resize', draw);
    }
})();

// Close the view menus when clicking elsewhere or pressing Escape.
(function () {
    'use strict';
    var pops = document.querySelectorAll('.qr-rp-pop');
    document.addEventListener('click', function (event) {
        pops.forEach(function (pop) {
            if (pop.open && !pop.contains(event.target)) {
                pop.open = false;
            }
        });
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            pops.forEach(function (pop) { pop.open = false; });
        }
    });
    pops.forEach(function (pop) {
        pop.addEventListener('toggle', function () {
            if (pop.open) {
                pops.forEach(function (other) { if (other !== pop) { other.open = false; } });
                var field = pop.querySelector('input[type=text]');
                if (field) { field.focus(); }
            }
        });
    });
})();

// Map of visits by tree, and the live feed of new visits.
(function () {
    'use strict';
    var mapEl = document.getElementById('qr-rp-map');
    var markers = {};
    var map = null;

    function circleRadius(visits, max) {
        return 5 + 17 * Math.sqrt(visits / Math.max(1, max));
    }

    if (mapEl && window.L) {
        var points = [];
        try {
            points = JSON.parse(mapEl.getAttribute('data-points') || '[]');
        } catch (e) {
            points = [];
        }
        if (points.length) {
            map = L.map(mapEl, { scrollWheelZoom: false });
            map.attributionControl.setPrefix('<a href="https://leafletjs.com">Leaflet</a>');
            L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                maxZoom: 18,
                attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
            }).addTo(map);

            var max = Math.max.apply(null, points.map(function (p) { return p.visits; }));
            var byCountry = {};
            // Biggest first, so smaller dots stay clickable on top.
            points.slice().sort(function (a, b) { return b.visits - a.visits; }).forEach(function (p) {
                var marker = L.circleMarker([p.lat, p.lng], {
                    radius: circleRadius(p.visits, max), color: '#fff', weight: 1.5, fillColor: '#2271b1', fillOpacity: 0.6
                }).addTo(map);
                marker.bindTooltip(p.title + (p.title.indexOf('\n') === -1 ? ' visits' : ''), { direction: 'top' });
                marker.on('click', function () { window.location.href = p.url; });
                markers[p.lat + ',' + p.lng] = marker;
                (byCountry[p.country] = byCountry[p.country] || { visits: 0, bounds: [] });
                byCountry[p.country].visits += p.visits;
                byCountry[p.country].bounds.push([p.lat, p.lng]);
            });

            var names = { uk: 'UK', us: 'US' };
            var seg = document.getElementById('qr-rp-countries');
            var countries = Object.keys(byCountry).sort(function (a, b) { return byCountry[b].visits - byCountry[a].visits; });
            function show(country) {
                map.fitBounds(byCountry[country].bounds, { padding: [30, 30], maxZoom: 12 });
                seg.querySelectorAll('button').forEach(function (b) { b.setAttribute('aria-pressed', String(b.getAttribute('data-c') === country)); });
            }
            if (countries.length > 1) {
                countries.forEach(function (c) {
                    var b = document.createElement('button');
                    b.type = 'button';
                    b.setAttribute('data-c', c);
                    b.textContent = (names[c] || 'Other') + ' ' + byCountry[c].visits.toLocaleString();
                    b.addEventListener('click', function () { show(c); });
                    seg.appendChild(b);
                });
            }
            show(countries[0]);
        }
    }

    var live = document.getElementById('qr-rp-live');
    if (!live) {
        return;
    }
    var settings = JSON.parse(live.getAttribute('data-live') || '{}');
    var toggle = document.getElementById('qr-rp-live-on');
    var status = document.getElementById('qr-rp-live-status');
    var feed = document.getElementById('qr-rp-feed');
    var after = settings.after || 0;
    var recent = [];

    function pulse(v) {
        if (!map || v.lat === null) {
            return;
        }
        var ring = L.circleMarker([v.lat, v.lng], { radius: 10, color: '#00a32a', weight: 3, fill: false, className: 'qr-rp-pulse', interactive: false }).addTo(map);
        setTimeout(function () { map.removeLayer(ring); }, 1700);
    }

    function bump(key) {
        var tile = document.querySelector('.qr-rp-tile-value[data-key="' + key + '"]');
        if (tile) {
            var value = parseInt(tile.getAttribute('data-value'), 10) + 1;
            tile.setAttribute('data-value', value);
            tile.textContent = value.toLocaleString();
        }
    }

    function add(v) {
        var empty = feed.querySelector('.qr-rp-feed-empty');
        if (empty) {
            empty.remove();
        }
        var li = document.createElement('li');
        li.className = 'qr-rp-new';
        var time = document.createElement('time');
        time.textContent = v.time;
        var text = document.createElement('span');
        text.textContent = v.label + ' · ' + (v.social ? 'Social share' : 'Scan');
        li.appendChild(time);
        li.appendChild(text);
        feed.insertBefore(li, feed.firstChild);
        while (feed.children.length > 12) {
            feed.removeChild(feed.lastChild);
        }
        setTimeout(function () { li.className = ''; }, 4000);
        bump(v.social ? 'shares' : 'scans');
        pulse(v);
        recent.push(Date.now());
    }

    function describe() {
        var minute = Date.now() - 60000;
        recent = recent.filter(function (t) { return t > minute; });
        status.textContent = (recent.length ? recent.length + ' new in the last minute. ' : '') + 'Checks for new visits every 15 seconds.';
    }

    function check() {
        if (!settings.enabled || !toggle.checked || document.hidden) {
            return;
        }
        fetch(settings.url + '&after=' + encodeURIComponent(after), { credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : Promise.reject(r.status); })
            .then(function (body) {
                if (!body || !body.success) {
                    return;
                }
                body.data.visits.slice().reverse().forEach(add);
                after = body.data.after;
                describe();
            })
            .catch(function () {
                status.textContent = 'Couldn’t check for new visits; trying again shortly.';
            });
    }

    if (settings.enabled) {
        setInterval(check, 15000);
        document.addEventListener('visibilitychange', function () { if (!document.hidden) { check(); } });
        toggle.addEventListener('change', function () {
            status.textContent = toggle.checked ? 'Checks for new visits every 15 seconds.' : 'Auto-update is off.';
            live.classList.toggle('qr-rp-live-off', !toggle.checked);
            if (toggle.checked) {
                check();
            }
        });
    } else {
        live.classList.add('qr-rp-live-off');
    }
})();
