import { copyToClipboard, formatVnd, showToast } from './app';

/* ============================================================================
   1. Pure-JS ISO/IEC 18004 QR Code Matrix Generator (Byte Mode, EC Level M)
      Supports Versions 1–10 (up to 213 UTF-8 bytes) with zero dependencies.
   ============================================================================ */

const GF_EXP = new Uint8Array(512);
const GF_LOG = new Uint8Array(256);
(() => {
    let x = 1;
    for (let i = 0; i < 255; i += 1) {
        GF_EXP[i] = x;
        GF_LOG[x] = i;
        x <<= 1;
        if (x & 0x100) x ^= 0x11d;
    }
    for (let i = 255; i < 512; i += 1) {
        GF_EXP[i] = GF_EXP[i - 255];
    }
})();

function gfMul(a, b) {
    if (a === 0 || b === 0) return 0;
    return GF_EXP[GF_LOG[a] + GF_LOG[b]];
}

function rsGenerator(ecCount) {
    let poly = [1];
    for (let i = 0; i < ecCount; i += 1) {
        const next = new Array(poly.length + 1).fill(0);
        for (let j = 0; j < poly.length; j += 1) {
            next[j] ^= poly[j];
            next[j + 1] ^= gfMul(poly[j], GF_EXP[i]);
        }
        poly = next;
    }
    return poly;
}

function rsRemainder(data, ecCount) {
    const gen = rsGenerator(ecCount);
    const rem = new Uint8Array(ecCount);
    for (let i = 0; i < data.length; i += 1) {
        const factor = data[i] ^ rem[0];
        rem.copyWithin(0, 1);
        rem[ecCount - 1] = 0;
        if (factor !== 0) {
            for (let j = 0; j < ecCount; j += 1) {
                rem[j] ^= gfMul(gen[j + 1], factor);
            }
        }
    }
    return rem;
}

// ISO/IEC 18004 Table 9 — EC Level M: [maxBytes, ecPerBlock, [[blockCount, dataPerBlock], ...], alignmentCenters]
const QR_SPECS = [
    null,
    [14, 10, [[1, 16]], []],
    [26, 16, [[1, 28]], [6, 18]],
    [42, 26, [[1, 44]], [6, 22]],
    [62, 18, [[2, 32]], [6, 26]],
    [84, 24, [[2, 43]], [6, 30]],
    [106, 16, [[4, 27]], [6, 34]],
    [122, 18, [[4, 31]], [6, 22, 38]],
    [152, 22, [[2, 38], [2, 39]], [6, 24, 42]],
    [180, 22, [[3, 36], [2, 37]], [6, 26, 46]],
    [213, 26, [[4, 43], [1, 44]], [6, 28, 50]],
];

function bchFormatBits(mask) {
    const data = mask & 7; // EC Level M = 00
    let rem = data << 10;
    for (let bit = 14; bit >= 10; bit -= 1) {
        if ((rem >>> bit) & 1) rem ^= 0x537 << (bit - 10);
    }
    return ((data << 10) | rem) ^ 0x5412;
}

function bchVersionBits(version) {
    let rem = version << 12;
    for (let bit = 17; bit >= 12; bit -= 1) {
        if ((rem >>> bit) & 1) rem ^= 0x1f25 << (bit - 12);
    }
    return (version << 12) | rem;
}

export function generateQrMatrix(text) {
    const encoder = new TextEncoder();
    let bytes = encoder.encode(String(text || ''));
    if (bytes.length > 213) {
        bytes = bytes.slice(0, 213);
    }

    let version = 1;
    while (version <= 10 && bytes.length > QR_SPECS[version][0]) {
        version += 1;
    }
    if (version > 10) version = 10;

    const [, ecPerBlock, groups, alignments] = QR_SPECS[version];
    const totalDataCodewords = groups.reduce((sum, [cnt, dc]) => sum + cnt * dc, 0);

    const bits = [];
    const pushBits = (val, len) => {
        for (let i = len - 1; i >= 0; i -= 1) {
            bits.push((val >>> i) & 1);
        }
    };

    pushBits(0b0100, 4); // Byte mode
    pushBits(bytes.length, version >= 10 ? 16 : 8);
    for (let i = 0; i < bytes.length; i += 1) {
        pushBits(bytes[i], 8);
    }

    const totalDataBits = totalDataCodewords * 8;
    const terminator = Math.min(4, totalDataBits - bits.length);
    pushBits(0, terminator);
    while (bits.length % 8 !== 0) bits.push(0);

    const dataCodewords = new Uint8Array(totalDataCodewords);
    let idx = 0;
    for (let i = 0; i < bits.length; i += 8) {
        let b = 0;
        for (let k = 0; k < 8; k += 1) b = (b << 1) | bits[i + k];
        dataCodewords[idx] = b;
        idx += 1;
    }
    let padToggle = true;
    while (idx < totalDataCodewords) {
        dataCodewords[idx] = padToggle ? 0xec : 0x11;
        padToggle = !padToggle;
        idx += 1;
    }

    const blocks = [];
    const ecBlocks = [];
    let offset = 0;
    for (const [count, dc] of groups) {
        for (let i = 0; i < count; i += 1) {
            const slice = dataCodewords.slice(offset, offset + dc);
            offset += dc;
            blocks.push(slice);
            ecBlocks.push(rsRemainder(slice, ecPerBlock));
        }
    }

    const interleaved = [];
    const maxDataLen = Math.max(...blocks.map((b) => b.length));
    for (let i = 0; i < maxDataLen; i += 1) {
        for (const block of blocks) {
            if (i < block.length) interleaved.push(block[i]);
        }
    }
    for (let i = 0; i < ecPerBlock; i += 1) {
        for (const ec of ecBlocks) interleaved.push(ec[i]);
    }

    const size = version * 4 + 17;
    const grid = Array.from({ length: size }, () => new Uint8Array(size));
    const isFunc = Array.from({ length: size }, () => new Uint8Array(size));

    const setModule = (r, c, val, func = true) => {
        if (r < 0 || c < 0 || r >= size || c >= size) return;
        grid[r][c] = val ? 1 : 0;
        if (func) isFunc[r][c] = 1;
    };

    const drawFinder = (top, left) => {
        for (let r = -1; r <= 7; r += 1) {
            for (let c = -1; c <= 7; c += 1) {
                const rr = top + r;
                const cc = left + c;
                if (rr < 0 || cc < 0 || rr >= size || cc >= size) continue;
                const inOuter = r >= 0 && r <= 6 && c >= 0 && c <= 6;
                const dark = inOuter && (
                    r === 0 || r === 6 || c === 0 || c === 6
                    || (r >= 2 && r <= 4 && c >= 2 && c <= 4)
                );
                setModule(rr, cc, dark, true);
            }
        }
    };

    drawFinder(0, 0);
    drawFinder(0, size - 7);
    drawFinder(size - 7, 0);

    for (let i = 8; i < size - 8; i += 1) {
        setModule(6, i, i % 2 === 0, true);
        setModule(i, 6, i % 2 === 0, true);
    }

    for (const r of alignments) {
        for (const c of alignments) {
            if ((r <= 8 && c <= 8) || (r <= 8 && c >= size - 9) || (r >= size - 9 && c <= 8)) continue;
            for (let dr = -2; dr <= 2; dr += 1) {
                for (let dc = -2; dc <= 2; dc += 1) {
                    const dist = Math.max(Math.abs(dr), Math.abs(dc));
                    setModule(r + dr, c + dc, dist !== 1, true);
                }
            }
        }
    }

    // Reserve format & dark module
    for (let i = 0; i < 9; i += 1) {
        if (i !== 6) {
            isFunc[8][i] = 1;
            isFunc[i][8] = 1;
        }
    }
    for (let i = 0; i < 8; i += 1) {
        isFunc[8][size - 1 - i] = 1;
        isFunc[size - 1 - i][8] = 1;
    }
    setModule(size - 8, 8, 1, true);

    if (version >= 7) {
        const vBits = bchVersionBits(version);
        for (let i = 0; i < 18; i += 1) {
            const bit = (vBits >>> i) & 1;
            const r = Math.floor(i / 3);
            const c = size - 11 + (i % 3);
            setModule(r, c, bit, true);
            setModule(c, r, bit, true);
        }
    }

    // Place data bits in zig-zag columns
    let bitIdx = 0;
    const totalBits = interleaved.length * 8;
    let upward = true;
    for (let right = size - 1; right >= 1; right -= 2) {
        if (right === 6) right = 5;
        for (let step = 0; step < size; step += 1) {
            const r = upward ? size - 1 - step : step;
            for (let dx = 0; dx < 2; dx += 1) {
                const c = right - dx;
                if (isFunc[r][c]) continue;
                let dark = 0;
                if (bitIdx < totalBits) {
                    dark = (interleaved[bitIdx >>> 3] >>> (7 - (bitIdx & 7))) & 1;
                    bitIdx += 1;
                }
                grid[r][c] = dark;
            }
        }
        upward = !upward;
    }

    const maskPredicates = [
        (r, c) => (r + c) % 2 === 0,
        (r) => r % 2 === 0,
        (_r, c) => c % 3 === 0,
        (r, c) => (r + c) % 3 === 0,
        (r, c) => (Math.floor(r / 2) + Math.floor(c / 3)) % 2 === 0,
        (r, c) => ((r * c) % 2) + ((r * c) % 3) === 0,
        (r, c) => (((r * c) % 2) + ((r * c) % 3)) % 2 === 0,
        (r, c) => (((r + c) % 2) + ((r * c) % 3)) % 2 === 0,
    ];

    const applyFormat = (mat, mask) => {
        const fmt = bchFormatBits(mask);
        const bit = (i) => (fmt >>> i) & 1;
        for (let i = 0; i <= 5; i += 1) mat[i][8] = bit(i);
        mat[7][8] = bit(6);
        mat[8][8] = bit(7);
        mat[8][7] = bit(8);
        for (let i = 9; i < 15; i += 1) mat[8][14 - i] = bit(i);
        for (let i = 0; i < 8; i += 1) mat[8][size - 1 - i] = bit(i);
        for (let i = 8; i < 15; i += 1) mat[size - 15 + i][8] = bit(i);
    };

    const penalty = (mat) => {
        let score = 0;
        let darkCount = 0;
        for (let r = 0; r < size; r += 1) {
            let rowRun = 1;
            let colRun = 1;
            for (let c = 0; c < size; c += 1) {
                darkCount += mat[r][c];
                if (c > 0) {
                    if (mat[r][c] === mat[r][c - 1]) rowRun += 1;
                    else {
                        if (rowRun >= 5) score += 3 + (rowRun - 5);
                        rowRun = 1;
                    }
                    if (mat[c][r] === mat[c - 1][r]) colRun += 1;
                    else {
                        if (colRun >= 5) score += 3 + (colRun - 5);
                        colRun = 1;
                    }
                }
                if (r > 0 && c > 0) {
                    const v = mat[r][c];
                    if (v === mat[r - 1][c] && v === mat[r][c - 1] && v === mat[r - 1][c - 1]) {
                        score += 3;
                    }
                }
            }
            if (rowRun >= 5) score += 3 + (rowRun - 5);
            if (colRun >= 5) score += 3 + (colRun - 5);
        }
        const ratio = Math.abs((darkCount * 100) / (size * size) - 50);
        score += Math.floor(ratio / 5) * 10;
        return score;
    };

    let bestMask = 0;
    let bestScore = Infinity;
    let bestMatrix = null;

    for (let m = 0; m < 8; m += 1) {
        const pred = maskPredicates[m];
        const candidate = grid.map((row, r) => {
            const copy = new Uint8Array(row);
            for (let c = 0; c < size; c += 1) {
                if (!isFunc[r][c] && pred(r, c)) copy[c] ^= 1;
            }
            return copy;
        });
        applyFormat(candidate, m);
        const score = penalty(candidate);
        if (score < bestScore) {
            bestScore = score;
            bestMask = m;
            bestMatrix = candidate;
        }
    }

    if (!bestMatrix) {
        applyFormat(grid, bestMask);
        return grid;
    }

    return bestMatrix;
}

function buildQrSvg(matrix, label = 'Mã QR') {
    const n = matrix.length;
    const quiet = 3;
    const total = n + quiet * 2;
    const segments = [];
    for (let r = 0; r < n; r += 1) {
        for (let c = 0; c < n; c += 1) {
            if (matrix[r][c]) {
                segments.push(`M${c + quiet} ${r + quiet}h1v1h-1z`);
            }
        }
    }
    const ns = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('viewBox', `0 0 ${total} ${total}`);
    svg.setAttribute('shape-rendering', 'crispEdges');
    svg.setAttribute('role', 'img');
    svg.setAttribute('aria-label', label);

    const bg = document.createElementNS(ns, 'rect');
    bg.setAttribute('width', String(total));
    bg.setAttribute('height', String(total));
    bg.setAttribute('fill', '#ffffff');

    const path = document.createElementNS(ns, 'path');
    path.setAttribute('d', segments.join(''));
    path.setAttribute('fill', '#1c1917');

    svg.append(bg, path);
    return svg;
}

function drawQrOnCanvas(ctx, matrix, x, y, pixelSize, fg = '#1c1917', bg = '#ffffff') {
    const n = matrix.length;
    const quiet = 3;
    const total = n + quiet * 2;
    const cell = pixelSize / total;
    ctx.fillStyle = bg;
    ctx.fillRect(x, y, pixelSize, pixelSize);
    ctx.fillStyle = fg;
    for (let r = 0; r < n; r += 1) {
        for (let c = 0; c < n; c += 1) {
            if (!matrix[r][c]) continue;
            const px = Math.floor(x + (c + quiet) * cell);
            const py = Math.floor(y + (r + quiet) * cell);
            const pw = Math.ceil(x + (c + quiet + 1) * cell) - px;
            const ph = Math.ceil(y + (r + quiet + 1) * cell) - py;
            ctx.fillRect(px, py, pw, ph);
        }
    }
}

/* ============================================================================
   2. Utility Helpers (UUID, Countdown, Text Wrapping)
   ============================================================================ */

function generateUuid() {
    if (globalThis.crypto?.randomUUID) {
        return globalThis.crypto.randomUUID();
    }
    const bytes = new Uint8Array(16);
    if (globalThis.crypto?.getRandomValues) {
        globalThis.crypto.getRandomValues(bytes);
    } else {
        for (let i = 0; i < 16; i += 1) bytes[i] = Math.floor(Math.random() * 256);
    }
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

function formatCountdown(ms) {
    if (ms <= 0) return 'Đã kết thúc';
    const totalSec = Math.floor(ms / 1000);
    const days = Math.floor(totalSec / 86400);
    const hours = Math.floor((totalSec % 86400) / 3600);
    const minutes = Math.floor((totalSec % 3600) / 60);
    const seconds = totalSec % 60;
    const pad = (n) => String(n).padStart(2, '0');
    if (days > 0) {
        return `${days} ngày ${pad(hours)}:${pad(minutes)}:${pad(seconds)}`;
    }
    return `${pad(hours)}:${pad(minutes)}:${pad(seconds)}`;
}

function wrapCanvasText(ctx, text, maxWidth, maxLines) {
    const words = String(text || '').trim().split(/\s+/).filter(Boolean);
    const lines = [];
    let current = '';
    for (const word of words) {
        const probe = current ? `${current} ${word}` : word;
        if (ctx.measureText(probe).width <= maxWidth) {
            current = probe;
        } else {
            if (current) lines.push(current);
            current = word;
            if (lines.length === maxLines - 1) break;
        }
    }
    if (current && lines.length < maxLines) lines.push(current);
    const usedWordCount = lines.join(' ').split(/\s+/).filter(Boolean).length;
    if (usedWordCount < words.length && lines.length > 0) {
        let last = lines[lines.length - 1];
        while (last.length > 4 && ctx.measureText(`${last}…`).width > maxWidth) {
            last = last.slice(0, -1).trimEnd();
        }
        lines[lines.length - 1] = `${last}…`;
    }
    return lines;
}

function drawRoundedRect(ctx, x, y, w, h, r) {
    ctx.beginPath();
    ctx.moveTo(x + r, y);
    ctx.arcTo(x + w, y, x + w, y + h, r);
    ctx.arcTo(x + w, y + h, x, y + h, r);
    ctx.arcTo(x, y + h, x, y, r);
    ctx.arcTo(x, y, x + w, y, r);
    ctx.closePath();
}

/* ============================================================================
   3. Feature Initializers
   ============================================================================ */

let countdownTimerId = null;

function initCountdowns(signal) {
    if (countdownTimerId !== null) {
        clearInterval(countdownTimerId);
        countdownTimerId = null;
    }

    const nodes = Array.from(document.querySelectorAll('[data-countdown-end]'));
    if (nodes.length === 0) return;

    const tick = () => {
        const now = Date.now();
        let active = 0;
        for (const el of nodes) {
            if (!el.isConnected) continue;
            const endTs = Date.parse(el.dataset.countdownEnd || '');
            if (!Number.isFinite(endTs)) continue;
            const diff = endTs - now;
            el.textContent = formatCountdown(diff);
            if (diff > 0) active += 1;
        }
        if (active === 0 && countdownTimerId !== null) {
            clearInterval(countdownTimerId);
            countdownTimerId = null;
        }
    };

    tick();
    countdownTimerId = window.setInterval(tick, 1000);
    signal?.addEventListener('abort', () => {
        if (countdownTimerId !== null) {
            clearInterval(countdownTimerId);
            countdownTimerId = null;
        }
    }, { once: true });
}

function initInlineQrNodes() {
    for (const host of document.querySelectorAll('[data-qr-value]')) {
        const value = (host.dataset.qrValue || '').trim();
        if (!value || host.dataset.qrRendered === value) continue;
        const matrix = generateQrMatrix(value);
        const svg = buildQrSvg(matrix, host.dataset.qrLabel || 'Mã QR giới thiệu');
        host.replaceChildren(svg);
        host.dataset.qrRendered = value;
    }

    for (const btn of document.querySelectorAll('[data-qr-download]')) {
        if (btn.dataset.qrDownloadBound === '1') continue;
        btn.dataset.qrDownloadBound = '1';
        btn.addEventListener('click', () => {
            const value = (btn.dataset.qrSource || '').trim();
            if (!value) return;
            const matrix = generateQrMatrix(value);
            const canvas = document.createElement('canvas');
            canvas.width = 512;
            canvas.height = 512;
            const ctx = canvas.getContext('2d');
            if (!ctx) return;
            drawQrOnCanvas(ctx, matrix, 0, 0, 512, '#1c1917', '#ffffff');
            const link = document.createElement('a');
            link.href = canvas.toDataURL('image/png');
            link.download = btn.dataset.qrFilename || 'ma-qr-gioi-thieu.png';
            link.click();
            showToast('Đã tải ảnh mã QR PNG.', 'success', 2400);
        });
    }
}

function initWebShareButtons() {
    for (const btn of document.querySelectorAll('[data-web-share]')) {
        if (btn.dataset.webShareBound === '1') continue;
        btn.dataset.webShareBound = '1';
        btn.addEventListener('click', async () => {
            const title = btn.dataset.shareTitle || document.title;
            const text = btn.dataset.shareText || '';
            const url = btn.dataset.shareUrl || window.location.href;
            if (typeof navigator.share === 'function') {
                try {
                    await navigator.share({ title, text, url });
                    return;
                } catch (err) {
                    if (err && err.name === 'AbortError') return;
                }
            }
            const ok = await copyToClipboard(text ? `${text} ${url}` : url);
            showToast(ok ? 'Đã sao chép nội dung và link chia sẻ.' : 'Không thể sao chép tự động.', ok ? 'success' : 'warning');
        });
    }
}

function initIdempotencyInputs() {
    for (const input of document.querySelectorAll('[data-idempotency-input]')) {
        if (!input.value || input.dataset.idempotencyFresh !== '1') {
            input.value = generateUuid();
            input.dataset.idempotencyFresh = '1';
        }
    }
}

/* ============================================================================
   4. Viral Share Card Canvas Studio (<dialog id="viral-share-card-dialog">)
   ============================================================================ */

function renderShareCardCanvas(canvas, payload) {
    const ctx = canvas.getContext('2d');
    if (!ctx) return;

    const w = canvas.width;
    const h = canvas.height;
    const primary = /^#[0-9a-f]{6}$/i.test(payload.brandPrimary || '') ? payload.brandPrimary : '#d13d22';

    // Warm Stone canvas backdrop
    ctx.fillStyle = '#fafaf9';
    ctx.fillRect(0, 0, w, h);

    // Inner crisp Stone Finance card
    drawRoundedRect(ctx, 28, 28, w - 56, h - 56, 14);
    ctx.fillStyle = '#fffffe';
    ctx.fill();
    ctx.lineWidth = 2;
    ctx.strokeStyle = '#e7e5e4';
    ctx.stroke();

    // Top brand stripe
    ctx.save();
    drawRoundedRect(ctx, 28, 28, w - 56, h - 56, 14);
    ctx.clip();
    ctx.fillStyle = primary;
    ctx.fillRect(28, 28, w - 56, 8);
    ctx.restore();

    const leftX = 64;
    const contentWidth = 540;
    const fontFamily = '"Be Vietnam Pro", system-ui, -apple-system, "Segoe UI", Roboto, sans-serif';

    // Brand name & category badge
    ctx.font = `700 22px ${fontFamily}`;
    ctx.fillStyle = '#1c1917';
    ctx.fillText(payload.brandName || 'Hoàn Tiền Shopee', leftX, 88);

    if (payload.badge) {
        ctx.font = `600 17px ${fontFamily}`;
        const badgeText = payload.badge.slice(0, 38);
        const badgeWidth = Math.min(340, ctx.measureText(badgeText).width + 28);
        drawRoundedRect(ctx, leftX, 106, badgeWidth, 34, 6);
        ctx.fillStyle = '#fff1eb';
        ctx.fill();
        ctx.strokeStyle = '#f3c4b5';
        ctx.lineWidth = 1.5;
        ctx.stroke();
        ctx.fillStyle = primary;
        ctx.fillText(badgeText, leftX + 14, 129);
    }

    // Headline (wrapped up to 3 lines)
    ctx.font = `700 34px ${fontFamily}`;
    ctx.fillStyle = '#1c1917';
    const titleLines = wrapCanvasText(ctx, payload.title || 'Hoàn tiền Shopee mỗi đơn', contentWidth, 3);
    let cursorY = 192;
    for (const line of titleLines) {
        ctx.fillText(line, leftX, cursorY);
        cursorY += 44;
    }

    // Highlight callout pill
    const highlightY = Math.max(cursorY + 10, 304);
    if (payload.highlight) {
        drawRoundedRect(ctx, leftX, highlightY, contentWidth, 72, 10);
        ctx.fillStyle = '#edf7f1';
        ctx.fill();
        ctx.strokeStyle = '#b8d8c7';
        ctx.lineWidth = 1.5;
        ctx.stroke();
        ctx.font = `700 28px ${fontFamily}`;
        ctx.fillStyle = '#166044';
        const hlLines = wrapCanvasText(ctx, payload.highlight, contentWidth - 36, 1);
        ctx.fillText(hlLines[0] || '', leftX + 20, highlightY + 46);
    }

    // Subtitle
    ctx.font = `500 18px ${fontFamily}`;
    ctx.fillStyle = '#57534e';
    const subLines = wrapCanvasText(ctx, payload.subtitle || 'Quét mã QR để nhận ưu đãi hoàn tiền tự động', contentWidth, 2);
    let subY = highlightY + 106;
    for (const line of subLines) {
        ctx.fillText(line, leftX, subY);
        subY += 26;
    }

    // Right QR panel
    const qrBoxX = 640;
    const qrBoxY = 82;
    const qrBoxW = 256;
    const qrBoxH = 376;
    drawRoundedRect(ctx, qrBoxX, qrBoxY, qrBoxW, qrBoxH, 12);
    ctx.fillStyle = '#f5f5f4';
    ctx.fill();
    ctx.strokeStyle = '#e7e5e4';
    ctx.lineWidth = 1.5;
    ctx.stroke();

    const qrMatrix = generateQrMatrix(payload.shareUrl);
    drawQrOnCanvas(ctx, qrMatrix, qrBoxX + 22, qrBoxY + 22, 212, '#1c1917', '#ffffff');

    ctx.textAlign = 'center';
    ctx.font = `600 16px ${fontFamily}`;
    ctx.fillStyle = '#1c1917';
    ctx.fillText('Quét QR để mở ngay', qrBoxX + qrBoxW / 2, qrBoxY + 270);

    if (payload.referralCode) {
        drawRoundedRect(ctx, qrBoxX + 30, qrBoxY + 288, qrBoxW - 60, 42, 8);
        ctx.fillStyle = '#fffffe';
        ctx.fill();
        ctx.strokeStyle = '#d6d3d1';
        ctx.lineWidth = 1.5;
        ctx.stroke();
        ctx.font = `700 19px ${fontFamily}`;
        ctx.fillStyle = primary;
        ctx.fillText(`MÃ: ${payload.referralCode}`, qrBoxX + qrBoxW / 2, qrBoxY + 316);
    } else {
        ctx.font = `500 14px ${fontFamily}`;
        ctx.fillStyle = '#57534e';
        const hostLabel = (payload.siteOrigin || '').replace(/^https?:\/\//i, '');
        ctx.fillText(hostLabel, qrBoxX + qrBoxW / 2, qrBoxY + 314);
    }

    ctx.textAlign = 'start';
}

let shareCardBound = false;

function initShareCardStudio() {
    if (shareCardBound) return;
    shareCardBound = true;

    let activeTrigger = null;
    let activeKind = 'share';
    let activeTitle = '';

    document.addEventListener('click', async (event) => {
        const trigger = event.target.closest('[data-share-card-trigger]');
        if (trigger) {
            const dialog = document.getElementById('viral-share-card-dialog');
            const canvas = document.getElementById('viral-share-card-canvas');
            const urlInput = document.getElementById('viral-share-card-url');
            if (!dialog || !canvas || !urlInput) return;

            activeTrigger = trigger;
            activeKind = trigger.dataset.shareKind || 'card';
            activeTitle = trigger.dataset.shareTitle || dialog.dataset.brandName || 'Chia sẻ ưu đãi';

            const referralBase = (dialog.dataset.referralBase || '').trim();
            const toPath = (trigger.dataset.shareTo || '').trim();
            let shareUrl = (trigger.dataset.shareUrl || '').trim();
            if (referralBase !== '') {
                if (toPath && toPath !== '/' && toPath.startsWith('/') && !toPath.startsWith('//')) {
                    shareUrl = `${referralBase}?to=${encodeURIComponent(toPath)}`;
                } else if (!shareUrl || toPath === '/') {
                    shareUrl = referralBase;
                }
            }
            if (!shareUrl) {
                shareUrl = window.location.href;
            }

            urlInput.value = shareUrl;
            renderShareCardCanvas(canvas, {
                brandName: dialog.dataset.brandName || 'Hoàn Tiền Shopee',
                brandPrimary: dialog.dataset.brandPrimary || '#d13d22',
                siteOrigin: dialog.dataset.siteOrigin || window.location.origin,
                referralCode: dialog.dataset.referralCode || '',
                badge: trigger.dataset.shareBadge || 'Hoàn tiền Shopee',
                title: activeTitle,
                highlight: trigger.dataset.shareHighlight || '',
                subtitle: trigger.dataset.shareSubtitle || '',
                shareUrl,
            });

            if (!dialog.open && typeof dialog.showModal === 'function') {
                dialog.showModal();
            }
            return;
        }

        const dialog = document.getElementById('viral-share-card-dialog');
        if (!dialog?.open) return;

        if (event.target === dialog || event.target.closest('[data-share-card-close]')) {
            dialog.close();
            return;
        }

        if (event.target.closest('[data-share-card-download]')) {
            const canvas = document.getElementById('viral-share-card-canvas');
            if (!canvas) return;
            const link = document.createElement('a');
            link.href = canvas.toDataURL('image/png');
            link.download = `the-chia-se-${activeKind}.png`;
            link.click();
            showToast('Đã tải ảnh thẻ chia sẻ PNG.', 'success', 2400);
            return;
        }

        if (event.target.closest('[data-share-card-native]')) {
            const canvas = document.getElementById('viral-share-card-canvas');
            const urlInput = document.getElementById('viral-share-card-url');
            const shareUrl = urlInput?.value || window.location.href;
            if (canvas && typeof navigator.share === 'function') {
                try {
                    const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/png'));
                    if (blob) {
                        const file = new File([blob], `the-chia-se-${activeKind}.png`, { type: 'image/png' });
                        if (navigator.canShare?.({ files: [file] })) {
                            await navigator.share({ title: activeTitle, text: activeTitle, url: shareUrl, files: [file] });
                            return;
                        }
                    }
                    await navigator.share({ title: activeTitle, text: activeTitle, url: shareUrl });
                    return;
                } catch (err) {
                    if (err && err.name === 'AbortError') return;
                }
            }
            const ok = await copyToClipboard(shareUrl);
            showToast(ok ? 'Đã sao chép link chia sẻ.' : 'Không thể sao chép link.', ok ? 'success' : 'warning');
        }
    });

    document.addEventListener('close', (event) => {
        if (event.target?.id === 'viral-share-card-dialog') {
            if (activeTrigger?.isConnected) activeTrigger.focus({ preventScroll: true });
            activeTrigger = null;
        }
    }, true);
}

/* ============================================================================
   5. VIP Checkout Dialog + Live Server-Side /vip/quote Updater
   ============================================================================ */

function initVipCheckout(signal) {
    const dialog = document.getElementById('vip-checkout-dialog');
    if (!dialog || dialog.dataset.vipBound === '1') return;
    dialog.dataset.vipBound = '1';

    const quoteUrl = dialog.dataset.quoteUrl || '';
    const walletAction = dialog.dataset.walletAction || '';
    const vietqrAction = dialog.dataset.vietqrAction || '';
    const walletEnabled = dialog.dataset.walletEnabled === '1';
    const vietqrEnabled = dialog.dataset.vietqrEnabled === '1';
    const form = dialog.querySelector('#vip-checkout-form');
    const promoInput = dialog.querySelector('[data-vip-promo-input]');
    const applyPromoBtn = dialog.querySelector('[data-vip-apply-promo]');
    const errorBox = dialog.querySelector('[data-vip-quote-error]');
    const submitBtn = dialog.querySelector('[data-vip-submit-btn]');

    const planNameEl = dialog.querySelector('[data-vip-plan-name]');
    const planMetaEl = dialog.querySelector('[data-vip-plan-meta]');
    const planBaseEl = dialog.querySelector('[data-vip-plan-base-price]');
    const quotePriceEl = dialog.querySelector('[data-vip-quote-price]');
    const quoteWalletRow = dialog.querySelector('[data-vip-quote-wallet-row]');
    const quoteWalletEl = dialog.querySelector('[data-vip-quote-wallet-discount]');
    const quotePromoRow = dialog.querySelector('[data-vip-quote-promo-row]');
    const quotePromoEl = dialog.querySelector('[data-vip-quote-promo-discount]');
    const quoteTotalEl = dialog.querySelector('[data-vip-quote-total]');

    const planIdField = form?.querySelector('[data-vip-field="plan_id"]');
    const promoField = form?.querySelector('[data-vip-field="promo_code"]');
    const idempField = form?.querySelector('[data-vip-field="idempotency_key"]');

    let triggerBtn = null;
    let currentPlanId = 0;
    let quoteController = null;
    let submitting = false;

    const selectedMethod = () => {
        const checked = dialog.querySelector('[data-vip-method-radio]:checked');
        if (checked) return checked.value;
        return walletEnabled ? 'wallet' : 'vietqr';
    };

    const setError = (msg) => {
        if (!errorBox) return;
        errorBox.textContent = msg || '';
        errorBox.hidden = !msg;
    };

    const syncFormTarget = (method, paidAmountVnd, canAfford) => {
        if (!form || !submitBtn) return;
        form.action = method === 'wallet' ? walletAction : vietqrAction;
        if (method === 'wallet') {
            submitBtn.textContent = `Đổi từ ví (${formatVnd(paidAmountVnd)})`;
            submitBtn.disabled = !canAfford || submitting;
            if (!canAfford) {
                setError(vietqrEnabled
                    ? 'Số dư ví khả dụng hiện chưa đủ. Bạn có thể chọn Chuyển khoản VietQR 0% phí.'
                    : 'Số dư ví khả dụng hiện chưa đủ để quy đổi gói VIP này.');
            }
        } else {
            submitBtn.textContent = `Tạo mã VietQR (${formatVnd(paidAmountVnd)})`;
            submitBtn.disabled = paidAmountVnd <= 0 || submitting;
        }
    };

    const fetchQuote = async () => {
        if (!currentPlanId || !quoteUrl) return;
        quoteController?.abort();
        const controller = new AbortController();
        quoteController = controller;

        const method = selectedMethod();
        const promoCode = (promoInput?.value || '').trim();
        setError('');
        if (submitBtn) submitBtn.disabled = true;

        try {
            const response = await fetch(quoteUrl, {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                signal: controller.signal,
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                },
                body: JSON.stringify({
                    vip_plan_id: currentPlanId,
                    payment_method: method,
                    promo_code: promoCode || null,
                }),
            });
            const payload = await response.json().catch(() => ({}));
            if (quoteController !== controller) return;

            if (!response.ok || !payload.ok || !payload.quote) {
                if (promoField) promoField.value = '';
                setError(payload.message || 'Không thể tính báo giá VIP lúc này. Vui lòng thử lại.');
                if (submitBtn) submitBtn.disabled = true;
                return;
            }

            const q = payload.quote;
            if (quotePriceEl) quotePriceEl.textContent = formatVnd(q.price_vnd);
            if (quoteWalletRow && quoteWalletEl) {
                quoteWalletRow.hidden = !(q.wallet_discount_vnd > 0);
                quoteWalletEl.textContent = `-${formatVnd(q.wallet_discount_vnd)}`;
            }
            if (quotePromoRow && quotePromoEl) {
                quotePromoRow.hidden = !(q.promo_discount_vnd > 0);
                quotePromoEl.textContent = `-${formatVnd(q.promo_discount_vnd)}`;
            }
            if (quoteTotalEl) quoteTotalEl.textContent = formatVnd(q.paid_amount_vnd);
            if (promoField) promoField.value = q.promo_code || '';

            syncFormTarget(method, Number(q.paid_amount_vnd || 0), Boolean(payload.can_afford_wallet));
        } catch (err) {
            if (err?.name === 'AbortError' || quoteController !== controller) return;
            setError('Kết nối gián đoạn khi kiểm tra báo giá. Vui lòng thử lại.');
            if (submitBtn) submitBtn.disabled = true;
        }
    };

    const openForButton = (btn) => {
        triggerBtn = btn;
        currentPlanId = Number(btn.dataset.planId || 0);
        const planPrice = Number(btn.dataset.planPrice || 0);
        const planDays = Number(btn.dataset.planDays || 30);
        const planBoost = Number(btn.dataset.planBoost || 0);
        const planCap = Number(btn.dataset.planCap || 0);

        if (planNameEl) planNameEl.textContent = btn.dataset.planName || 'Gói VIP';
        if (planMetaEl) planMetaEl.textContent = `${planDays} ngày · +${planBoost}% thưởng hoàn tiền · Tối đa ${formatVnd(planCap)}/tháng`;
        if (planBaseEl) planBaseEl.textContent = formatVnd(planPrice);
        if (quotePriceEl) quotePriceEl.textContent = formatVnd(planPrice);
        if (quoteTotalEl) quoteTotalEl.textContent = formatVnd(planPrice);
        if (quoteWalletRow) quoteWalletRow.hidden = true;
        if (quotePromoRow) quotePromoRow.hidden = true;
        if (planIdField) planIdField.value = String(currentPlanId);
        if (promoInput) promoInput.value = '';
        if (promoField) promoField.value = '';
        if (idempField) idempField.value = generateUuid();
        submitting = false;
        setError('');

        if (!dialog.open && typeof dialog.showModal === 'function') {
            dialog.showModal();
        }
        fetchQuote();
    };

    document.addEventListener('click', (event) => {
        const openBtn = event.target.closest('[data-vip-checkout-open]');
        if (openBtn) {
            openForButton(openBtn);
            return;
        }
        if (dialog.open && (event.target === dialog || event.target.closest('[data-vip-checkout-close]'))) {
            dialog.close();
        }
    }, { signal });

    dialog.addEventListener('change', (event) => {
        if (event.target.matches('[data-vip-method-radio]')) {
            if (idempField) idempField.value = generateUuid();
            fetchQuote();
        }
    }, { signal });

    applyPromoBtn?.addEventListener('click', () => {
        fetchQuote();
    }, { signal });

    dialog.addEventListener('close', () => {
        quoteController?.abort();
        if (triggerBtn?.isConnected) triggerBtn.focus({ preventScroll: true });
        triggerBtn = null;
    }, { signal });

    form?.addEventListener('submit', () => {
        if (submitting) return;
        submitting = true;
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.textContent = 'Đang xử lý…';
        }
    }, { signal });
}

/* ============================================================================
   6. Converter Result Dynamic Share Card Updater & Main Entrypoint
   ============================================================================ */

export function syncConverterShareCard(data) {
    const btn = document.getElementById('shareCardResultBtn');
    if (!btn || !data) return;

    const title = data.product_name || (data.item_id ? `Sản phẩm Shopee #${data.item_id}` : 'Sản phẩm Shopee');
    const hasPrice = Number(data.product_price_vnd) > 0;
    const hasEst = data.estimated_cashback_vnd != null && Number(data.estimated_cashback_vnd) > 0;

    btn.dataset.shareTitle = title;
    btn.dataset.shareHighlight = hasEst
        ? `Hoàn dự kiến ~${formatVnd(data.estimated_cashback_vnd)}`
        : hasPrice
            ? `Giá ${formatVnd(data.product_price_vnd)}`
            : 'Đổi link nhận hoàn tiền';
    btn.dataset.shareSubtitle = hasPrice
        ? `Giá tham khảo: ${formatVnd(data.product_price_vnd)} · Quét QR để tạo link mua Shopee nhận hoàn tiền`
        : 'Quét QR để tạo link mua Shopee nhận hoàn tiền tự động';
    btn.dataset.shareTo = '/';
}

export function initGrowthFeatures(signal) {
    initCountdowns(signal);
    initInlineQrNodes();
    initWebShareButtons();
    initIdempotencyInputs();
    initShareCardStudio();
    initVipCheckout(signal);
}
