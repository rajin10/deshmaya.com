// Binary assets (images/favicon/video) are stored base64-encoded in
// binary-assets/ because the GitHub connector used for pushes cannot
// transfer binary files. `npm run build` decodes them into public/
// before Vite and before CI tests/deploy. Once the real binaries are
// committed to the repository, delete binary-assets/ and this script.
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const manifest = fs.readFileSync(path.join(root, 'binary-assets/manifest.tsv'), 'utf8').trim().split('\n');
for (const line of manifest) {
    const [name, target, sha] = line.split('\t');
    const data = Buffer.from(fs.readFileSync(path.join(root, 'binary-assets', name), 'utf8'), 'base64');
    const actual = crypto.createHash('sha256').update(data).digest('hex');
    if (actual !== sha) throw new Error(`Binary asset hash mismatch: ${target}`);
    const dest = path.join(root, target.replace(/^deshmaya\//, ''));
    fs.mkdirSync(path.dirname(dest), { recursive: true });
    fs.writeFileSync(dest, data);
}
console.log(`Decoded ${manifest.length} binary assets.`);
