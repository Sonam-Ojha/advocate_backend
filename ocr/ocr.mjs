// Local OCR helper for the Laravel backend (OCR engine "tesseract-js").
//
//   node ocr.mjs --langs eng+hin <image> [<image> ...]
//
// Prints one JSON object to stdout: {"pages":[{"text":"…","confidence":87.5}, …]}.
// Everything runs on this machine: the language data comes from the
// @tesseract.js-data npm packages (no download at run time), and nothing is
// sent anywhere. Errors go to stderr with a non-zero exit code.

import { copyFileSync, existsSync, mkdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { createRequire } from 'node:module';
import Tesseract from 'tesseract.js';

const here = dirname(fileURLToPath(import.meta.url));
const require = createRequire(import.meta.url);
const SUPPORTED = ['eng', 'hin'];

function fail(message) {
  process.stderr.write(`${message}\n`);
  process.exit(1);
}

const args = process.argv.slice(2);
const langIndex = args.indexOf('--langs');
const langs = (langIndex >= 0 ? args[langIndex + 1] : 'eng+hin').split('+').filter(Boolean);
const images = args.filter((_, i) => i !== langIndex && i !== langIndex + 1);

if (images.length === 0) fail('Usage: node ocr.mjs --langs eng+hin <image> [<image> ...]');
for (const lang of langs) if (!SUPPORTED.includes(lang)) fail(`Unsupported language: ${lang}`);
for (const image of images) if (!existsSync(image)) fail(`File not found: ${image}`);

// tesseract.js reads every language from one folder: gather the packaged files there once.
const langDir = join(here, 'lang');
mkdirSync(langDir, { recursive: true });
for (const lang of langs) {
  const target = join(langDir, `${lang}.traineddata.gz`);
  if (!existsSync(target)) {
    const pkg = dirname(require.resolve(`@tesseract.js-data/${lang}/package.json`));
    copyFileSync(join(pkg, '4.0.0_best_int', `${lang}.traineddata.gz`), target);
  }
}

const worker = await Tesseract.createWorker(langs, Tesseract.OEM.LSTM_ONLY, {
  langPath: langDir,
  gzip: true,
  cacheMethod: 'none',
});

try {
  const pages = [];
  for (const image of images) {
    const { data } = await worker.recognize(image);
    pages.push({ text: data.text ?? '', confidence: Math.round((data.confidence ?? 0) * 10) / 10 });
  }
  process.stdout.write(JSON.stringify({ pages }));
} catch (error) {
  fail(`OCR failed: ${error instanceof Error ? error.message : String(error)}`);
} finally {
  await worker.terminate();
}
