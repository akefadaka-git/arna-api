import { createHash } from 'node:crypto';
import { cpSync, existsSync, mkdirSync, readdirSync, rmSync, writeFileSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const packages = path.join(root, 'node_modules');
const output = path.join(root, 'public/vendor/arna-ocr');

function walk(dir) {
  if (!existsSync(dir)) throw new Error(`Required OCR package missing: ${dir}`);
  return readdirSync(dir, { withFileTypes: true }).flatMap(entry => {
    const full = path.join(dir, entry.name);
    return entry.isDirectory() ? walk(full) : [full];
  });
}
function findOne(dir, predicate, label) {
  const match = walk(dir).filter(predicate).sort((a,b) => a.length-b.length)[0];
  if (!match) throw new Error(`Required local OCR asset missing: ${label}`);
  return match;
}
function copy(source, target) {
  mkdirSync(path.dirname(target), { recursive: true });
  cpSync(source, target);
  const bytes = readFileSync(target);
  return { file: path.relative(output, target).split(path.sep).join('/'), bytes: bytes.length, sha256: createHash('sha256').update(bytes).digest('hex') };
}

rmSync(output, { recursive: true, force: true });
mkdirSync(path.join(output, 'core'), { recursive: true });
mkdirSync(path.join(output, 'lang'), { recursive: true });
const manifest = [];
const worker = findOne(path.join(packages, 'tesseract.js'), f => path.basename(f) === 'worker.min.js', 'tesseract.js worker.min.js');
manifest.push(copy(worker, path.join(output, 'worker.min.js')));

const coreFiles = walk(path.join(packages, 'tesseract.js-core')).filter(f => /^tesseract-core.*\.(?:js|wasm)$/.test(path.basename(f)));
if (!coreFiles.some(f => /simd-lstm.*\.js$/.test(f))) throw new Error('Tesseract SIMD/LSTM WASM core is missing.');
for (const source of coreFiles) manifest.push(copy(source, path.join(output, 'core', path.basename(source))));

for (const lang of ['amh', 'eng']) {
  const source = findOne(path.join(packages, '@tesseract.js-data', lang), f => path.basename(f) === `${lang}.traineddata.gz`, `${lang}.traineddata.gz`);
  manifest.push(copy(source, path.join(output, 'lang', `${lang}.traineddata.gz`)));
}
writeFileSync(path.join(output, 'assets-manifest.json'), JSON.stringify({
  schema: 'arna.browser-ocr-assets.v1',
  versions: { pdfjs: '6.5.438', tesseract: '7.0.0', tesseractCore: '6.1.2', trainedData: '4.0.0' },
  files: manifest,
}, null, 2) + '\n');
console.log(`Prepared ${manifest.length} local OCR assets; runtime uses no external CDN.`);
