// Cash-flow forecast calculator. Everything here runs in the browser: no network request,
// no data collected, nothing stored. Projects a constant monthly revenue/expense business
// forward, modeling the delay between billing a customer and actually being paid.
(function () {
    'use strict';

    function project(inputs) {
        var startingCash = inputs.startingCash;
        var monthlyRevenue = inputs.monthlyRevenue;
        var monthlyExpenses = inputs.monthlyExpenses;
        var collectionDays = inputs.collectionDays;
        var months = inputs.months;

        // How many months of billed revenue are still "in transit" as receivables before
        // they actually arrive as cash. A fractional delay (e.g. 45 days = 1.5 months) splits
        // across the two nearest months, rather than rounding to one or the other.
        var delayMonths = collectionDays / 30;
        var intPart = Math.floor(delayMonths);
        var frac = delayMonths - intPart;

        function billedRevenueForMonth(m) {
            // Nothing was billed before the projection starts.
            return m >= 1 ? monthlyRevenue : 0;
        }

        function cashCollectedInMonth(m) {
            var nearShare = billedRevenueForMonth(m - intPart) * (1 - frac);
            var farShare = billedRevenueForMonth(m - intPart - 1) * frac;
            return nearShare + farShare;
        }

        var rows = [];
        var balance = startingCash;
        rows.push({ month: 0, label: 'Start', billed: null, collected: null, expenses: null, profit: null, balance: balance });

        for (var m = 1; m <= months; m++) {
            var billed = monthlyRevenue;
            var collected = cashCollectedInMonth(m);
            var expenses = monthlyExpenses;
            var profit = billed - expenses;
            balance = balance + collected - expenses;
            rows.push({ month: m, label: 'Month ' + m, billed: billed, collected: collected, expenses: expenses, profit: profit, balance: balance });
        }

        return rows;
    }

    function money(n) {
        var sign = n < 0 ? '-' : '';
        return sign + '$' + Math.abs(n).toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 0 });
    }

    function clampNumber(value, min, max, fallback) {
        var n = parseFloat(value);
        if (!isFinite(n)) {
            return fallback;
        }
        return Math.min(max, Math.max(min, n));
    }

    function drawChart(svg, rows) {
        while (svg.firstChild) {
            svg.removeChild(svg.firstChild);
        }

        var width = 640;
        var height = 220;
        var padding = { top: 12, right: 16, bottom: 24, left: 60 };
        svg.setAttribute('viewBox', '0 0 ' + width + ' ' + height);
        svg.setAttribute('preserveAspectRatio', 'xMidYMid meet');

        var balances = rows.map(function (r) { return r.balance; });
        var minBalance = Math.min.apply(null, balances.concat([0]));
        var maxBalance = Math.max.apply(null, balances.concat([0]));
        var range = maxBalance - minBalance || 1;

        var plotWidth = width - padding.left - padding.right;
        var plotHeight = height - padding.top - padding.bottom;

        function x(i) {
            return padding.left + (i / (rows.length - 1)) * plotWidth;
        }
        function y(value) {
            return padding.top + plotHeight - ((value - minBalance) / range) * plotHeight;
        }

        var ns = 'http://www.w3.org/2000/svg';

        // Zero line, only drawn if zero actually falls within the plotted range.
        if (minBalance < 0 && maxBalance > 0) {
            var zeroLine = document.createElementNS(ns, 'line');
            zeroLine.setAttribute('x1', String(padding.left));
            zeroLine.setAttribute('x2', String(width - padding.right));
            zeroLine.setAttribute('y1', String(y(0)));
            zeroLine.setAttribute('y2', String(y(0)));
            zeroLine.setAttribute('stroke', '#c0392b');
            zeroLine.setAttribute('stroke-dasharray', '4 3');
            zeroLine.setAttribute('stroke-width', '1');
            svg.appendChild(zeroLine);
        }

        var points = rows.map(function (r, i) { return x(i) + ',' + y(r.balance); }).join(' ');
        var polyline = document.createElementNS(ns, 'polyline');
        polyline.setAttribute('points', points);
        polyline.setAttribute('fill', 'none');
        polyline.setAttribute('stroke', '#1f6f54');
        polyline.setAttribute('stroke-width', '2');
        svg.appendChild(polyline);

        rows.forEach(function (r, i) {
            var dot = document.createElementNS(ns, 'circle');
            dot.setAttribute('cx', String(x(i)));
            dot.setAttribute('cy', String(y(r.balance)));
            dot.setAttribute('r', r.balance < 0 ? '3.5' : '2.5');
            dot.setAttribute('fill', r.balance < 0 ? '#c0392b' : '#1f6f54');
            svg.appendChild(dot);
        });

        [minBalance, 0, maxBalance].forEach(function (value) {
            var label = document.createElementNS(ns, 'text');
            label.setAttribute('x', String(padding.left - 8));
            label.setAttribute('y', String(y(value) + 4));
            label.setAttribute('text-anchor', 'end');
            label.setAttribute('font-size', '10');
            label.setAttribute('fill', 'currentColor');
            label.textContent = money(Math.round(value));
            svg.appendChild(label);
        });
    }

    function renderTable(tbody, rows) {
        tbody.innerHTML = '';
        rows.forEach(function (r) {
            var tr = document.createElement('tr');
            if (r.balance < 0) {
                tr.className = 'is-negative';
            }
            var cells = [
                r.label,
                r.billed === null ? '—' : money(r.billed),
                r.collected === null ? '—' : money(Math.round(r.collected)),
                r.expenses === null ? '—' : money(r.expenses),
                r.profit === null ? '—' : money(r.profit),
                money(Math.round(r.balance)),
            ];
            cells.forEach(function (text) {
                var td = document.createElement('td');
                td.textContent = text;
                tr.appendChild(td);
            });
            tbody.appendChild(tr);
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        var form = document.getElementById('calc-form');
        var warning = document.getElementById('calc-warning');
        var chart = document.getElementById('calc-chart');
        var tbody = document.querySelector('#calc-table tbody');

        if (!form || !chart || !tbody) {
            return;
        }

        function recalculate() {
            var inputs = {
                startingCash: clampNumber(form.startingCash.value, 0, 100000000, 0),
                monthlyRevenue: clampNumber(form.monthlyRevenue.value, 0, 100000000, 0),
                monthlyExpenses: clampNumber(form.monthlyExpenses.value, 0, 100000000, 0),
                collectionDays: clampNumber(form.collectionDays.value, 0, 365, 0),
                months: Math.round(clampNumber(form.months.value, 1, 36, 12)),
            };

            var rows = project(inputs);
            var wentNegative = rows.some(function (r) { return r.balance < 0; });
            var firstNegative = rows.find(function (r) { return r.balance < 0; });

            if (wentNegative) {
                warning.textContent = 'This business is profitable every month, but its cash balance ' +
                    'would still go negative in ' + firstNegative.label.toLowerCase() + ' -- ' +
                    'because customers take ' + inputs.collectionDays + ' days to actually pay, ' +
                    'while expenses are paid right away.';
                warning.classList.add('is-visible');
            } else {
                warning.classList.remove('is-visible');
            }

            drawChart(chart, rows);
            renderTable(tbody, rows);
        }

        form.addEventListener('input', recalculate);
        recalculate();
    });
})();
