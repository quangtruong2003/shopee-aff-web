import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { gzipSync } from 'node:zlib';

const root = resolve('public/build');
const manifest = JSON.parse(readFileSync(resolve(root, 'manifest.json'), 'utf8'));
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
visit('resources/js/app.js');
visit('resources/css/app.css');
const totals = { js: 0, css: 0 };
for (const file of assets) {
    const type = file.endsWith('.js') ? 'js' : 'css';
    totals[type] += gzipSync(readFileSync(resolve(root, file))).length;
}
const budget = { js: 150 * 1024, css: 50 * 1024 };
for (const type of Object.keys(budget)) {
    console.log(type + ': ' + (totals[type] / 1024).toFixed(2) + ' KiB gzip / ' + budget[type] / 1024 + ' KiB');
    if (totals[type] > budget[type]) process.exitCode = 1;
}
