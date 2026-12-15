import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { gzipSync } from 'node:zlib';

const root = resolve('public/build');
const manifest = JSON.parse(readFileSync(resolve(root, 'manifest.json'), 'utf8'));

function measureEntries(entries) {
    const assets = new Set();
    const visited = new Set();
    function visit(key) {
        if (visited.has(key)) return;
        visited.add(key);
        const item = manifest[key];
        if (!item) throw new Error('Missing Vite entry: ' + key);
        if (/\.(js|css)$/.test(item.file)) assets.add(item.file);
        for (const file of item.css || []) assets.add(file);
        for (const imported of item.imports || []) visit(imported);
    }
    for (const entry of entries) visit(entry);
    const totals = { js: 0, css: 0 };
    for (const file of assets) {
        const type = file.endsWith('.js') ? 'js' : 'css';
        totals[type] += gzipSync(readFileSync(resolve(root, file))).length;
    }
    return totals;
}

const suites = [
    {
        name: 'web',
        entries: ['resources/js/app.js', 'resources/css/app.css'],
        budget: { js: 150 * 1024, css: 50 * 1024 },
    },
    {
        name: 'mini-app',
        entries: ['resources/js/telegram-mini-app.tsx', 'resources/css/telegram-mini-app.css'],
        budget: { js: 95 * 1024, css: 20 * 1024 },
    },
];

for (const suite of suites) {
    const totals = measureEntries(suite.entries);
    for (const type of Object.keys(suite.budget)) {
        const label = suite.name === 'web' ? type : `${suite.name}.${type}`;
        console.log(`${label}: ${(totals[type] / 1024).toFixed(2)} KiB gzip / ${suite.budget[type] / 1024} KiB`);
        if (totals[type] > suite.budget[type]) process.exitCode = 1;
    }
}
