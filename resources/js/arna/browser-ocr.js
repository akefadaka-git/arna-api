import { createWorker } from 'tesseract.js';
import * as pdfjs from 'pdfjs-dist';
import pdfWorkerUrl from 'pdfjs-dist/build/pdf.worker.min.mjs?url';

pdfjs.GlobalWorkerOptions.workerSrc = pdfWorkerUrl;

const MIME = new Set(['application/pdf', 'image/jpeg', 'image/png']);
const LANGS = new Set(['amh', 'eng']);
const MAX_BYTES = 25 * 1024 * 1024;
const MAX_PAGES = 20;
const MAX_IMAGE_PIXELS = 16_000_000;
const MAX_PDF_PIXELS = 40_000_000;
const MAX_PAGE_PIXELS = 4_000_000;
const MAX_EDGE = 3600;

export class BrowserOcrError extends Error {
  constructor(code, message, cause) {
    super(message, cause ? { cause } : undefined);
    this.name = 'BrowserOcrError';
    this.code = code;
  }
}
const abortError = signal => new BrowserOcrError('OCR_ABORTED', 'Document OCR was cancelled.', signal?.reason);
const checkAbort = signal => { if (signal?.aborted) throw abortError(signal); };
function progress(callback, data) {
  try { callback?.(data); } catch { /* progress UI must not fail OCR */ }
}
function localAssets() {
  const base = new URL('/build/vendor/arna-ocr/', window.location.origin);
  return {
    workerPath: new URL('worker.min.js', base).href,
    corePath: new URL('core/', base).href,
    langPath: new URL('lang', base).href,
  };
}
function validate(file, maxBytes) {
  if (!(file instanceof Blob)) throw new BrowserOcrError('INVALID_FILE', 'A browser File or Blob is required.');
  if (!MIME.has(file.type)) throw new BrowserOcrError('UNSUPPORTED_MIME', 'Only PDF, JPEG and PNG files are supported.');
  if (file.size < 1 || file.size > maxBytes) throw new BrowserOcrError('SOURCE_SIZE_LIMIT', 'The source is empty or exceeds the permitted size.');
}
function normalizeLanguages(languages) {
  const selected = [...new Set(Array.isArray(languages) && languages.length ? languages : ['amh', 'eng'])];
  if (selected.some(language => !LANGS.has(language))) throw new BrowserOcrError('UNSUPPORTED_LANGUAGE', 'Only bundled Amharic and English are supported.');
  return selected;
}
function canvasFor(width, height) {
  if (typeof OffscreenCanvas !== 'undefined') return new OffscreenCanvas(width, height);
  const canvas = document.createElement('canvas');
  canvas.width = width; canvas.height = height;
  return canvas;
}
async function rasterImage(file, signal) {
  checkAbort(signal);
  let bitmap;
  try {
    bitmap = await createImageBitmap(file);
    checkAbort(signal);
    if (!bitmap.width || !bitmap.height || bitmap.width * bitmap.height > MAX_IMAGE_PIXELS) {
      throw new BrowserOcrError('IMAGE_PIXEL_LIMIT', 'Image dimensions exceed the safe browser OCR limit.');
    }
    const scale = Math.min(1, MAX_EDGE / Math.max(bitmap.width, bitmap.height));
    const width = Math.max(1, Math.floor(bitmap.width * scale));
    const height = Math.max(1, Math.floor(bitmap.height * scale));
    const canvas = canvasFor(width, height);
    const context = canvas.getContext('2d', { alpha: false });
    if (!context) throw new BrowserOcrError('CANVAS_UNAVAILABLE', 'The browser could not allocate an image canvas.');
    context.fillStyle = '#fff'; context.fillRect(0, 0, width, height);
    context.drawImage(bitmap, 0, 0, width, height);
    return [{ page: 1, canvas, cleanup: () => { canvas.width = 0; canvas.height = 0; } }];
  } catch (error) {
    if (error instanceof BrowserOcrError) throw error;
    throw new BrowserOcrError('IMAGE_DECODE_FAILED', 'The image could not be decoded.', error);
  } finally { bitmap?.close(); }
}
async function rasterPdf(file, signal, maxPages, onProgress) {
  checkAbort(signal);
  const data = new Uint8Array(await file.arrayBuffer());
  checkAbort(signal);
  const loading = pdfjs.getDocument({ data, isEvalSupported: false, useSystemFonts: false });
  let pdf;
  try {
    const cancelLoading = () => { void loading.destroy(); };
    signal?.addEventListener('abort', cancelLoading, { once: true });
    pdf = await loading.promise;
    signal?.removeEventListener('abort', cancelLoading);
    checkAbort(signal);
    if (pdf.numPages < 1 || pdf.numPages > maxPages) {
      throw new BrowserOcrError('PDF_PAGE_LIMIT', `PDF page count ${pdf.numPages} exceeds the permitted maximum of ${maxPages}.`);
    }
    const pages = [];
    let totalPixels = 0;
    for (let number = 1; number <= pdf.numPages; number += 1) {
      checkAbort(signal);
      progress(onProgress, { stage: 'render', page: number, totalPages: pdf.numPages });
      const page = await pdf.getPage(number);
      const base = page.getViewport({ scale: 1 });
      const scale = Math.min(150 / 72, MAX_EDGE / Math.max(base.width, base.height),
        Math.sqrt(MAX_PAGE_PIXELS / (base.width * base.height)),
        Math.sqrt((MAX_PDF_PIXELS - totalPixels) / (base.width * base.height)));
      if (!Number.isFinite(scale) || scale <= 0) throw new BrowserOcrError('PDF_PIXEL_BUDGET', 'PDF rendering exceeded the safe memory budget.');
      const viewport = page.getViewport({ scale });
      const width = Math.max(1, Math.floor(viewport.width));
      const height = Math.max(1, Math.floor(viewport.height));
      const pixels = width * height;
      if (totalPixels + pixels > MAX_PDF_PIXELS) throw new BrowserOcrError('PDF_PIXEL_BUDGET', 'PDF rendering exceeded the safe memory budget.');
      totalPixels += pixels;
      const canvas = canvasFor(width, height);
      const context = canvas.getContext('2d', { alpha: false });
      if (!context) throw new BrowserOcrError('CANVAS_UNAVAILABLE', 'The browser could not allocate a PDF page canvas.');
      const render = page.render({ canvas, canvasContext: context, viewport });
      const cancelRender = () => { try { render.cancel(); } catch { /* best effort */ } };
      signal?.addEventListener('abort', cancelRender, { once: true });
      try { await render.promise; } finally { signal?.removeEventListener('abort', cancelRender); }
      pages.push({ page: number, canvas, cleanup: () => { canvas.width = 0; canvas.height = 0; } });
      page.cleanup();
    }
    return pages;
  } catch (error) {
    if (error instanceof BrowserOcrError) throw error;
    if (signal?.aborted) throw abortError(signal);
    throw new BrowserOcrError('PDF_RENDER_FAILED', 'The PDF could not be rendered for OCR.', error);
  } finally {
    if (pdf) await pdf.destroy();
    else await loading.destroy();
  }
}

export async function recognizeDocument(file, options = {}) {
  const maxBytes = Math.min(MAX_BYTES, Number(options.maxBytes) || MAX_BYTES);
  const maxPages = Math.min(MAX_PAGES, Number(options.maxPages) || MAX_PAGES);
  const timeoutMs = Math.max(1000, Math.min(300_000, Number(options.timeoutMs) || 180_000));
  const languages = normalizeLanguages(options.languages);
  validate(file, maxBytes);

  const controller = new AbortController();
  const external = options.signal;
  const relayAbort = () => controller.abort(external?.reason);
  if (external?.aborted) relayAbort();
  else external?.addEventListener('abort', relayAbort, { once: true });

  let worker;
  let pages = [];
  const terminate = () => {
    if (!worker) return;
    const current = worker; worker = undefined;
    void current.terminate().catch(() => {});
  };
  const timer = setTimeout(() => { controller.abort(new Error('OCR deadline exceeded')); terminate(); }, timeoutMs);
  controller.signal.addEventListener('abort', terminate, { once: true });

  try {
    checkAbort(controller.signal);
    progress(options.onProgress, { stage: 'initializing', languages });
    worker = await createWorker(languages.join('+'), 1, {
      ...localAssets(), gzip: true, cacheMethod: 'none', workerBlobURL: false,
      logger: message => progress(options.onProgress, { stage: 'recognize', ...message }),
    });
    checkAbort(controller.signal);
    pages = file.type === 'application/pdf'
      ? await rasterPdf(file, controller.signal, maxPages, options.onProgress)
      : await rasterImage(file, controller.signal);
    const results = [];
    for (const page of pages) {
      checkAbort(controller.signal);
      progress(options.onProgress, { stage: 'recognize-page', page: page.page, totalPages: pages.length });
      const output = await worker.recognize(page.canvas);
      checkAbort(controller.signal);
      results.push({
        page: page.page,
        text: String(output?.data?.text ?? '').trim(),
        confidence: Math.max(0, Math.min(1, Number(output?.data?.confidence ?? 0) / 100)),
      });
    }
    const text = results.map(page => page.text).join('\n').trim();
    if (!text) throw new BrowserOcrError('OCR_EMPTY_RESULT', 'No readable text was detected.');
    progress(options.onProgress, { stage: 'complete', pages: results.length });
    return { schema: 'arna.document-extraction.v1', source: options.source, text, pages: results, languages, engine: 'tesseract.js@7.0.0' };
  } catch (error) {
    if (controller.signal.aborted) {
      if (controller.signal.reason?.message === 'OCR deadline exceeded') throw new BrowserOcrError('OCR_TIMEOUT', 'Browser OCR exceeded its time limit.');
      throw abortError(controller.signal);
    }
    if (error instanceof BrowserOcrError) throw error;
    throw new BrowserOcrError('OCR_ENGINE_FAILED', 'The local OCR engine failed; no result was submitted.', error);
  } finally {
    clearTimeout(timer);
    external?.removeEventListener('abort', relayAbort);
    controller.signal.removeEventListener('abort', terminate);
    terminate();
    for (const page of pages) page.cleanup();
  }
}
