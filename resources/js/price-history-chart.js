const numberFormat = new Intl.NumberFormat('vi-VN');
let chartReadoutCounter = 0;

function formatVnd(amount) {
    return `${numberFormat.format(Math.round(Number(amount) || 0))}đ`;
}

function formatAxisPrice(value, range) {
    if (value < 1000 || range < 2000) return formatVnd(value);
    if (value >= 1_000_000) {
        const decimals = range < 50_000 ? 3 : range < 300_000 ? 2 : 1;
        return `${Number((value / 1_000_000).toFixed(decimals)).toLocaleString('vi-VN', { maximumFractionDigits: decimals })}tr`;
    }
    if (range < 10_000) {
        return `${Number((value / 1000).toFixed(1)).toLocaleString('vi-VN', { maximumFractionDigits: 1 })}k`;
    }
    return `${Math.round(value / 1000)}k`;
}

function formatPct(value) {
    const num = Number(value);
    if (!Number.isFinite(num)) return '0%';
    return `${num.toLocaleString('vi-VN', { maximumFractionDigits: 2 })}%`;
}

function formatShortDate(iso) {
    if (typeof iso !== 'string' || !/^\d{4}-\d{2}-\d{2}/.test(iso)) return iso || '';
    const [year, month, day] = iso.slice(0, 10).split('-');
    return `${day}/${month}/${year.slice(2)}`;
}

function formatFullDate(iso) {
    if (typeof iso !== 'string' || !/^\d{4}-\d{2}-\d{2}/.test(iso)) return iso || '';
    const [year, month, day] = iso.slice(0, 10).split('-');
    return `${day}/${month}/${year}`;
}

function createSvgElement(tag, attrs = {}) {
    const el = document.createElementNS('http://www.w3.org/2000/svg', tag);
    for (const [k, v] of Object.entries(attrs)) {
        el.setAttribute(k, String(v));
    }
    return el;
}

/**
 * Renders KPI summary tiles and an interactive, accessible time-based linear area SVG chart
 * from AddLiveTag `price-tracking/history.php?format=chart&changes_only=1` data.
 */
export function renderHistoryView({ kpisEl, readoutEl, chartHostEl, footnoteEl }, payload, metric = 'price') {
    const isCommission = metric === 'commission';
    const section = isCommission ? payload.commission : payload.price;
    const chart = section?.chart;
    const stats = section?.stats || {};
    const allTime = payload.price?.allTime || null;

    if (!chart || !Array.isArray(chart.labels) || chart.labels.length === 0) {
        return false;
    }

    const rawSeries = isCommission ? chart.totalRatePercent : chart.price;
    if (!Array.isArray(rawSeries)) return false;

    // Preserve source indices for discounts and commission breakdowns; never invent observations.
    const byTime = new Map();
    chart.labels.forEach((label, sourceIndex) => {
        const raw = rawSeries[sourceIndex];
        const time = typeof label === 'string' && /^\d{4}-\d{2}-\d{2}/.test(label) ? Date.parse(label) : NaN;
        const val = Number(raw);
        if (!Number.isFinite(time) || !['number', 'string'].includes(typeof raw)
            || String(raw).trim() === '' || !Number.isFinite(val) || val < 0) return;
        byTime.set(time, { label, time, val, sourceIndex });
    });
    const points = [...byTime.values()].sort((a, b) => a.time - b.time);
    if (!points.length) return false;
    const labels = points.map(point => point.label);
    const series = points.map(point => point.val);

    // 1. Render 3 KPI summary tiles (when container provided)
    if (kpisEl) {
    const kpiItems = isCommission
        ? [
            {
                label: 'HH thấp nhất',
                value: formatPct(stats.minTotalRatePercent ?? Math.min(...series)),
                sub: stats.minCommission ? formatVnd(stats.minCommission) : '',
                tone: '',
            },
            {
                label: 'HH hiện tại',
                value: formatPct(stats.lastTotalRatePercent ?? series.at(-1)),
                sub: stats.lastCommission ? formatVnd(stats.lastCommission) : '',
                tone: 'success',
            },
            {
                label: 'HH cao nhất',
                value: formatPct(stats.maxTotalRatePercent ?? Math.max(...series)),
                sub: stats.maxCommission ? formatVnd(stats.maxCommission) : '',
                tone: '',
            },
        ]
        : [
            {
                label: 'Giá thấp nhất',
                value: formatVnd(stats.min ?? Math.min(...series)),
                sub: stats.minDate ? formatShortDate(stats.minDate) : '',
                badge: stats.isLowest ? 'Đang thấp nhất' : '',
                tone: 'success',
            },
            {
                label: 'Giá gần nhất',
                value: formatVnd(series.at(-1)),
                sub: allTime?.minPrice ? `Đáy mọi lúc ${formatVnd(allTime.minPrice)}` : `${stats.changeCount ?? 0} lần đổi giá`,
                tone: '',
            },
            {
                label: 'Giá cao nhất',
                value: formatVnd(stats.max ?? Math.max(...series)),
                sub: stats.maxDate ? formatShortDate(stats.maxDate) : '',
                tone: '',
            },
        ];

    const kpiFrag = document.createDocumentFragment();
    for (const item of kpiItems) {
        const card = document.createElement('div');
        card.className = 'history-kpi';
        if (item.tone) card.dataset.tone = item.tone;

        const labelRow = document.createElement('div');
        labelRow.className = 'history-kpi-head';
        const labelEl = document.createElement('span');
        labelEl.textContent = item.label;
        labelRow.append(labelEl);

        if (item.badge) {
            const badge = document.createElement('span');
            badge.className = 'history-lowest-badge';
            badge.textContent = item.badge;
            labelRow.append(badge);
        }

        const valueEl = document.createElement('strong');
        valueEl.className = 'num-tabular';
        valueEl.textContent = item.value;

        card.append(labelRow, valueEl);
        if (item.sub) {
            const subEl = document.createElement('small');
            subEl.className = 'num-tabular';
            subEl.textContent = item.sub;
            card.append(subEl);
        }
        kpiFrag.append(card);
    }
    kpisEl.replaceChildren(kpiFrag);
    }

    // 2. Build Linear Area SVG Chart
    const width = 560;
    const height = 232;
    const pad = { top: 14, right: 14, bottom: 26, left: 62 };
    const plotW = width - pad.left - pad.right;
    const plotH = height - pad.top - pad.bottom;

    const minVal = Math.min(...series);
    const maxVal = Math.max(...series);
    const span = maxVal - minVal;
    const yMin = span === 0 ? Math.max(0, minVal * 0.85) : Math.max(0, minVal - span * 0.12);
    const yMax = span === 0 ? (maxVal > 0 ? maxVal * 1.15 : 10) : maxVal + span * 0.12;
    const yRange = Math.max(0.0001, yMax - yMin);

    const firstTime = points[0].time;
    const lastTime = points.at(-1).time;
    const xAt = (idx) => firstTime === lastTime
        ? pad.left + plotW / 2
        : pad.left + ((points[idx].time - firstTime) / (lastTime - firstTime)) * plotW;
    const yAt = (val) => pad.top + plotH - ((val - yMin) / yRange) * plotH;

    const strokeColor = isCommission ? 'var(--success)' : 'var(--chart-price, var(--primary))';

    const svg = createSvgElement('svg', {
        viewBox: `0 0 ${width} ${height}`,
        class: 'history-svg',
        role: 'presentation',
    });
    svg.style.cursor = 'crosshair';

    // Horizontal reference gridlines (3 ticks: min, mid, max)
    const ticks = [yMin, (yMin + yMax) / 2, yMax];
    for (const tickVal of ticks) {
        const y = yAt(tickVal);
        svg.append(createSvgElement('line', {
            x1: pad.left,
            y1: y.toFixed(1),
            x2: width - pad.right,
            y2: y.toFixed(1),
            stroke: 'var(--border-strong)',
            'stroke-opacity': '0.55',
            'stroke-width': '1',
            'stroke-dasharray': '3 3',
        }));
        const label = createSvgElement('text', {
            x: pad.left - 8,
            y: (y + 3.5).toFixed(1),
            'text-anchor': 'end',
            fill: 'var(--muted-foreground)',
            'font-size': '12',
            class: 'num-tabular',
        });
        label.textContent = isCommission
            ? formatPct(tickVal)
            : formatAxisPrice(tickVal, yRange);
        svg.append(label);
    }

    const coords = points.map((point, idx) => ({ ...point, x: xAt(idx), y: yAt(point.val) }));
    const lineD = coords.map((pt, idx) => `${idx === 0 ? 'M' : 'L'} ${pt.x.toFixed(2)} ${pt.y.toFixed(2)}`).join(' ');
    if (coords.length > 1) {
        const bottom = pad.top + plotH;
        svg.append(createSvgElement('path', {
            class: 'history-area',
            d: `${lineD} L ${coords.at(-1).x} ${bottom} L ${coords[0].x} ${bottom} Z`,
            fill: strokeColor,
            'fill-opacity': '0.075',
            stroke: 'none',
        }));
    }

    svg.append(createSvgElement('path', {
        class: 'history-line',
        d: lineD,
        fill: 'none',
        stroke: strokeColor,
        'stroke-width': '2.2',
        'stroke-linejoin': 'round',
        'stroke-linecap': 'round',
    }));

    // Calendar ticks remain evenly spaced even when observations are not.
    const dateTicks = firstTime === lastTime
        ? [{ time: firstTime, x: pad.left + plotW / 2, anchor: 'middle' }]
        : [0, 0.5, 1].map(ratio => ({
            time: firstTime + (lastTime - firstTime) * ratio,
            x: pad.left + plotW * ratio,
            anchor: ratio === 0 ? 'start' : ratio === 1 ? 'end' : 'middle',
        }));
    for (const tick of dateTicks) {
        const label = createSvgElement('text', {
            x: tick.x.toFixed(1),
            y: (height - 6).toFixed(1),
            'text-anchor': tick.anchor,
            fill: 'var(--muted-foreground)',
            'font-size': '12',
            class: 'num-tabular',
        });
        label.textContent = formatShortDate(new Date(tick.time).toISOString());
        svg.append(label);
    }

    // Active crosshair + highlight dot
    const crosshair = createSvgElement('line', {
        x1: coords.at(-1).x.toFixed(1),
        y1: pad.top,
        x2: coords.at(-1).x.toFixed(1),
        y2: pad.top + plotH,
        stroke: strokeColor,
        'stroke-width': '1',
        'stroke-dasharray': '2 2',
        opacity: '0.6',
    });
    const activeDot = createSvgElement('circle', {
        cx: coords.at(-1).x.toFixed(1),
        cy: coords.at(-1).y.toFixed(1),
        r: '4.5',
        fill: 'var(--card)',
        stroke: strokeColor,
        'stroke-width': '2.5',
    });
    // Only mark genuine extremes and the latest observation, avoiding visual clutter.
    if (!isCommission && span > 0) {
        for (const [value, color, kind] of [[minVal, 'var(--success)', 'min'], [maxVal, 'var(--destructive)', 'max']]) {
            const pt = coords.find(point => point.val === value);
            svg.append(createSvgElement('circle', {
                class: `history-extreme history-extreme-${kind}`,
                cx: pt.x, cy: pt.y, r: 3.5, fill: color, stroke: 'var(--card)', 'stroke-width': 1.5,
            }));
        }
    }
    const latest = coords.at(-1);
    svg.append(createSvgElement('circle', {
        class: 'history-latest', cx: latest.x, cy: latest.y, r: 3.5,
        fill: strokeColor, stroke: 'var(--card)', 'stroke-width': 1.5,
    }));
    const latestLabel = createSvgElement('text', {
        class: 'history-latest-label',
        x: latest.x - 7,
        y: latest.y < pad.top + 20 ? latest.y + 18 : latest.y - 9,
        'text-anchor': 'end',
        fill: strokeColor, 'font-size': 13, 'font-weight': 650,
        stroke: 'var(--card)', 'stroke-width': 3, 'paint-order': 'stroke',
    });
    latestLabel.textContent = isCommission ? formatPct(latest.val) : formatVnd(latest.val);
    svg.append(latestLabel, crosshair, activeDot);

    let activeIndex = -1;

    function selectIndex(idx) {
        const nextIndex = Math.max(0, Math.min(coords.length - 1, idx));
        if (nextIndex === activeIndex) return;
        activeIndex = nextIndex;
        const pt = coords[activeIndex];
        crosshair.setAttribute('x1', pt.x.toFixed(1));
        crosshair.setAttribute('x2', pt.x.toFixed(1));
        activeDot.setAttribute('cx', pt.x.toFixed(1));
        activeDot.setAttribute('cy', pt.y.toFixed(1));

        if (!readoutEl) return;
        const dateText = formatFullDate(labels[activeIndex]);
        if (isCommission) {
            const sellerP = chart.sellerRatePercent?.[pt.sourceIndex];
            const shopeeP = chart.shopeeRatePercent?.[pt.sourceIndex];
            const commVnd = chart.commission?.[pt.sourceIndex];
            const parts = [formatPct(pt.val)];
            if (sellerP != null || shopeeP != null) {
                parts.push(`Shop ${formatPct(sellerP ?? 0)} + Sàn ${formatPct(shopeeP ?? 0)}`);
            }
            if (commVnd > 0) parts.push(formatVnd(commVnd));
            readoutEl.textContent = `${dateText} · ${parts.join(' · ')}`;
        } else {
            const disc = Number(chart.discountPercent?.[pt.sourceIndex] || 0);
            const parts = [formatVnd(pt.val)];
            if (disc > 0) parts.push(`Giảm ${disc}%`);
            const previous = coords[activeIndex - 1];
            if (previous) {
                const change = pt.val - previous.val;
                const signed = change > 0 ? '+' : change < 0 ? '−' : '';
                parts.push(change === 0 ? 'Không đổi so với mốc trước' : `${signed}${formatVnd(Math.abs(change))} so với mốc trước`);
            }
            readoutEl.textContent = `${dateText} · ${parts.join(' · ')}`;
        }
    }

    function indexFromClientX(clientX) {
        const rect = svg.getBoundingClientRect();
        if (!rect.width || coords.length <= 1) return 0;
        const svgX = ((clientX - rect.left) / rect.width) * width;
        let closest = 0;
        let bestDist = Infinity;
        for (let i = 0; i < coords.length; i++) {
            const d = Math.abs(coords[i].x - svgX);
            if (d < bestDist) {
                bestDist = d;
                closest = i;
            }
        }
        return closest;
    }

    svg.addEventListener('pointermove', (event) => {
        if (event.pointerType === 'mouse' || event.buttons || svg.hasPointerCapture?.(event.pointerId)) {
            selectIndex(indexFromClientX(event.clientX));
        }
    });
    svg.addEventListener('pointerdown', (event) => {
        if (event.pointerType !== 'mouse') {
            try { svg.setPointerCapture(event.pointerId); } catch { /* Optional pointer capture */ }
        }
        selectIndex(indexFromClientX(event.clientX));
    });
    chartHostEl.setAttribute('aria-roledescription', 'biểu đồ tương tác');
    if (readoutEl) {
        if (!readoutEl.id) readoutEl.id = `price-chart-readout-${++chartReadoutCounter}`;
        chartHostEl.setAttribute('aria-describedby', readoutEl.id);
    }
    chartHostEl.onkeydown = (event) => {
        if (event.key === 'ArrowLeft') {
            event.preventDefault();
            selectIndex(activeIndex - 1);
        } else if (event.key === 'ArrowRight') {
            event.preventDefault();
            selectIndex(activeIndex + 1);
        } else if (event.key === 'Home') {
            event.preventDefault();
            selectIndex(0);
        } else if (event.key === 'End') {
            event.preventDefault();
            selectIndex(coords.length - 1);
        }
    };

    chartHostEl.replaceChildren(svg);
    selectIndex(coords.length - 1);

    if (footnoteEl) {
    const rangeDays = payload.range?.days || 90;
    if (isCommission) {
        footnoteEl.textContent = payload.normalized
            ? `Chuỗi hoa hồng ${rangeDays} ngày đã chuẩn hóa theo tier tài khoản trong Cài đặt.`
            : (payload.notice || `Chuỗi hoa hồng ${rangeDays} ngày (nhập base_rate trong Cài đặt để chuẩn hóa theo tier).`);
    } else {
        const position = span > 0 ? (latest.val - minVal) / span : null;
        const [status, tone] = coords.length === 1 ? ['Chưa đủ mốc để đánh giá', 'neutral']
            : position === null ? ['Giá không đổi', 'neutral']
            : position <= 0.15 ? ['Giá rất tốt', 'very-good']
            : position <= 0.35 ? ['Giá tốt', 'good']
            : position <= 0.65 ? ['Giá trung bình', 'neutral']
            : position <= 0.85 ? ['Giá khá cao', 'warning'] : ['Giá cao', 'high'];
        const badge = document.createElement('strong');
        badge.className = 'history-price-assessment';
        badge.dataset.tone = tone;
        badge.textContent = status;
        const detail = minVal > 0 && span > 0
            ? ` · Cao hơn đáy ${formatPct((latest.val - minVal) / minVal * 100)}, thấp hơn đỉnh ${formatPct((maxVal - latest.val) / maxVal * 100)}.`
            : '.';
        footnoteEl.replaceChildren(badge, document.createTextNode(`${detail} Dựa trên ${coords.length} mốc ghi nhận trong ${rangeDays} ngày; không dự báo giá. Các mốc được nối để dễ quan sát; không suy diễn giá vào những ngày không có dữ liệu. Chạm, di chuột hoặc dùng phím mũi tên để xem từng mốc.`));
    }
    }

    return true;
}

/**
 * Progressively enhances static SSR price charts (`[data-public-price-chart]`) on public price detail pages.
 * Accepts `data-history-points` as either `{"YYYY-MM-DD": price}` or `[{date, label, price}]`.
 */
export function initPublicPriceCharts(root = document) {
    for (const container of root.querySelectorAll('[data-public-price-chart]')) {
        if (container.dataset.publicPriceInitialized === '1') continue;
        const raw = container.dataset.historyPoints;
        if (!raw) continue;

        let parsed;
        try {
            parsed = JSON.parse(raw);
        } catch {
            continue;
        }

        const labels = [];
        const prices = [];
        if (Array.isArray(parsed)) {
            for (const entry of parsed) {
                if (!entry || typeof entry !== 'object') continue;
                const date = String(entry.date ?? entry.label ?? '');
                const price = Number(entry.price);
                if (date && Number.isFinite(price) && price >= 0) {
                    labels.push(date);
                    prices.push(price);
                }
            }
        } else if (parsed && typeof parsed === 'object') {
            for (const [date, value] of Object.entries(parsed)) {
                const price = Number(value);
                if (date && Number.isFinite(price) && price >= 0) {
                    labels.push(date);
                    prices.push(price);
                }
            }
        }

        if (!labels.length) continue;

        const host = container.querySelector('[data-public-price-host]') || container;
        let readout = container.querySelector('[data-public-price-readout]');
        if (!readout) {
            readout = document.createElement('p');
            readout.className = 'history-readout num-tabular';
            readout.setAttribute('aria-live', 'polite');
            host.before(readout);
        }
        readout.hidden = false;
        host.classList.add('history-chart-host');
        if (!host.hasAttribute('tabindex')) host.setAttribute('tabindex', '0');
        if (!host.hasAttribute('role')) host.setAttribute('role', 'group');
        if (!host.hasAttribute('aria-label')) host.setAttribute('aria-label', 'Biểu đồ lịch sử giá sản phẩm');

        const firstDate = new Date(labels[0] + 'T00:00:00');
        const lastDate = new Date(labels[labels.length - 1] + 'T00:00:00');
        const spanDays = Number.isFinite(firstDate.getTime()) && Number.isFinite(lastDate.getTime())
            ? Math.max(1, Math.round((lastDate - firstDate) / 86400000))
            : 90;
        const rendered = renderHistoryView(
            {
                kpisEl: container.querySelector('[data-public-price-kpis]') || null,
                readoutEl: readout,
                chartHostEl: host,
                footnoteEl: container.querySelector('[data-public-price-footnote]') || null,
            },
            {
                price: { chart: { labels, price: prices } },
                range: { days: spanDays },
            },
            'price',
        );

        if (rendered) {
            container.dataset.publicPriceInitialized = '1';
        }
    }
}
