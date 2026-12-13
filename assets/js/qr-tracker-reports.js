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
