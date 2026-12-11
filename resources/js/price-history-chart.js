const numberFormat = new Intl.NumberFormat('vi-VN');

function formatVnd(amount) {
    return `${numberFormat.format(Math.round(Number(amount) || 0))}đ`;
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
 * Renders KPI summary tiles and an interactive, accessible stepped SVG chart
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

    const labels = chart.labels;
    const series = isCommission
        ? (chart.totalRatePercent || []).map(Number)
        : (chart.price || []).map(Number);

    if (series.length === 0 || series.every((v) => !Number.isFinite(v))) {
        return false;
    }

    // 1. Render 3 KPI summary tiles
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
                label: 'Giá trung bình',
                value: formatVnd(stats.avg ?? (series.reduce((a, b) => a + b, 0) / series.length)),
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

    // 2. Build Stepped SVG Chart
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

    const xAt = (idx) => (
        series.length === 1
            ? pad.left + plotW / 2
            : pad.left + (idx / (series.length - 1)) * plotW
    );
    const yAt = (val) => pad.top + plotH - ((val - yMin) / yRange) * plotH;

    const strokeColor = isCommission ? '#166044' : '#d13d22';
    const fillColor = isCommission ? '#166044' : '#d13d22';
    const gradId = `hist-grad-${isCommission ? 'comm' : 'price'}-${Math.random().toString(36).slice(2, 7)}`;

    const svg = createSvgElement('svg', {
        viewBox: `0 0 ${width} ${height}`,
        class: 'history-svg',
        role: 'presentation',
    });

    const defs = createSvgElement('defs');
    const grad = createSvgElement('linearGradient', { id: gradId, x1: '0', y1: '0', x2: '0', y2: '1' });
    grad.append(
        createSvgElement('stop', { offset: '0%', 'stop-color': fillColor, 'stop-opacity': '0.08' }),
        createSvgElement('stop', { offset: '100%', 'stop-color': fillColor, 'stop-opacity': '0.01' }),
    );
    defs.append(grad);
    svg.append(defs);

    // Horizontal reference gridlines (3 ticks: min, mid, max)
    const ticks = [yMin, (yMin + yMax) / 2, yMax];
    for (const tickVal of ticks) {
        const y = yAt(tickVal);
        svg.append(createSvgElement('line', {
            x1: pad.left,
            y1: y.toFixed(1),
            x2: width - pad.right,
            y2: y.toFixed(1),
            stroke: '#e7e5e4',
            'stroke-width': '1',
            'stroke-dasharray': '3 3',
        }));
        const label = createSvgElement('text', {
            x: pad.left - 8,
            y: (y + 3.5).toFixed(1),
            'text-anchor': 'end',
            fill: '#57534e',
            'font-size': '12',
            class: 'num-tabular',
        });
        label.textContent = isCommission
            ? formatPct(tickVal)
            : (tickVal >= 1_000_000 ? `${(tickVal / 1_000_000).toFixed(1)}tr` : `${Math.round(tickVal / 1000)}k`);
        svg.append(label);
    }

    // Stepped path (matching AddLiveTag `changes_only=1` stepped semantics)
    const coords = series.map((val, idx) => ({ x: xAt(idx), y: yAt(val), val, idx }));
    let lineD = `M ${coords[0].x.toFixed(1)} ${coords[0].y.toFixed(1)}`;
    for (let i = 1; i < coords.length; i++) {
        lineD += ` H ${coords[i].x.toFixed(1)} V ${coords[i].y.toFixed(1)}`;
    }
    if (coords.length === 1) {
        lineD = `M ${pad.left} ${coords[0].y.toFixed(1)} H ${width - pad.right}`;
    }

    const baseLineY = (pad.top + plotH).toFixed(1);
    const areaD = coords.length === 1
        ? `${lineD} V ${baseLineY} H ${pad.left} Z`
        : `${lineD} V ${baseLineY} H ${coords[0].x.toFixed(1)} Z`;

    svg.append(createSvgElement('path', { d: areaD, fill: `url(#${gradId})` }));
    svg.append(createSvgElement('path', {
        d: lineD,
        fill: 'none',
        stroke: strokeColor,
        'stroke-width': '2.2',
        'stroke-linejoin': 'round',
        'stroke-linecap': 'round',
    }));

    // X-axis first, middle, last dates
    const xIndices = series.length === 1
        ? [0]
        : (series.length === 2 ? [0, 1] : [0, Math.floor((series.length - 1) / 2), series.length - 1]);
    for (const idx of xIndices) {
        const anchor = idx === 0 ? 'start' : (idx === series.length - 1 ? 'end' : 'middle');
        const label = createSvgElement('text', {
            x: xAt(idx).toFixed(1),
            y: (height - 6).toFixed(1),
            'text-anchor': anchor,
            fill: '#57534e',
            'font-size': '12',
            class: 'num-tabular',
        });
        label.textContent = formatShortDate(labels[idx]);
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
        opacity: '0.55',
    });
    const activeDot = createSvgElement('circle', {
        cx: coords.at(-1).x.toFixed(1),
        cy: coords.at(-1).y.toFixed(1),
        r: '4.5',
        fill: '#fffffe',
        stroke: strokeColor,
        'stroke-width': '2.5',
    });
    svg.append(crosshair, activeDot);

    // Render small points on each change node (up to 30 points for visual clarity)
    if (coords.length <= 30) {
        for (const pt of coords) {
            svg.append(createSvgElement('circle', {
                cx: pt.x.toFixed(1),
                cy: pt.y.toFixed(1),
                r: '2.5',
                fill: strokeColor,
                opacity: '0.7',
            }));
        }
    }

    let activeIndex = coords.length - 1;

    function selectIndex(idx) {
        activeIndex = Math.max(0, Math.min(coords.length - 1, idx));
        const pt = coords[activeIndex];
        crosshair.setAttribute('x1', pt.x.toFixed(1));
        crosshair.setAttribute('x2', pt.x.toFixed(1));
        activeDot.setAttribute('cx', pt.x.toFixed(1));
        activeDot.setAttribute('cy', pt.y.toFixed(1));

        const dateText = formatFullDate(labels[activeIndex]);
        if (isCommission) {
            const sellerP = chart.sellerRatePercent?.[activeIndex];
            const shopeeP = chart.shopeeRatePercent?.[activeIndex];
            const commVnd = chart.commission?.[activeIndex];
            const parts = [formatPct(pt.val)];
            if (sellerP != null || shopeeP != null) {
                parts.push(`Shop ${formatPct(sellerP ?? 0)} + Sàn ${formatPct(shopeeP ?? 0)}`);
            }
            if (commVnd > 0) parts.push(formatVnd(commVnd));
            readoutEl.textContent = `${dateText} · ${parts.join(' · ')}`;
        } else {
            const disc = Number(chart.discountPercent?.[activeIndex] || 0);
            const parts = [formatVnd(pt.val)];
            if (disc > 0) parts.push(`Giảm ${disc}%`);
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

    svg.addEventListener('pointermove', (event) => selectIndex(indexFromClientX(event.clientX)));
    svg.addEventListener('pointerdown', (event) => selectIndex(indexFromClientX(event.clientX)));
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

    const rangeDays = payload.range?.days || 90;
    if (isCommission) {
        footnoteEl.textContent = payload.normalized
            ? `Chuỗi hoa hồng ${rangeDays} ngày đã chuẩn hóa theo tier tài khoản trong Cài đặt.`
            : (payload.notice || `Chuỗi hoa hồng ${rangeDays} ngày (nhập base_rate trong Cài đặt để chuẩn hóa theo tier).`);
    } else {
        footnoteEl.textContent = `Hiển thị ${coords.length} mốc biến động giá trong ${rangeDays} ngày gần nhất. Di chuột hoặc bấm phím mũi tên để xem từng mốc.`;
    }

    return true;
}
