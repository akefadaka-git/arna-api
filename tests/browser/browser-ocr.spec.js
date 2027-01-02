import { test, expect } from '@playwright/test';
import { PDFDocument } from 'pdf-lib';

async function imageBytes(page) {
  const encoded = await page.evaluate(() => {
    const canvas = document.createElement('canvas');
    canvas.width = 1500; canvas.height = 360;
    const context = canvas.getContext('2d');
    context.fillStyle = '#fff'; context.fillRect(0, 0, canvas.width, canvas.height);
    context.fillStyle = '#111'; context.font = 'bold 112px Arial, sans-serif'; context.textBaseline = 'middle';
    context.fillText('ARNA OCR TEST 2027', 48, 180);
    return canvas.toDataURL('image/png').split(',')[1];
  });
  return Buffer.from(encoded, 'base64');
}
async function run(page, bytes, type, name) {
  return page.evaluate(async input => {
    const file = new File([Uint8Array.from(input.bytes)], input.name, { type: input.type });
    return window.ArnaDocumentOcr.recognize(file, { languages: ['amh', 'eng'], timeoutMs: 180000 });
  }, { bytes: [...bytes], type, name });
}
test.beforeEach(async ({ page }) => {
  await page.goto('/tests/browser/fixtures/harness.html');
  await page.waitForFunction(() => Boolean(window.ArnaDocumentOcr?.recognize));
});
test('recognizes an image with local Amharic and English models', async ({ page }) => {
  const result = await run(page, await imageBytes(page), 'image/png', 'scan.png');
  expect(result.schema).toBe('arna.document-extraction.v1');
  expect(result.languages).toEqual(['amh', 'eng']);
  expect(result.engine).toBe('tesseract.js@7.0.0');
  expect(result.pages).toHaveLength(1);
  expect(result.text.toUpperCase()).toContain('ARNA OCR TEST');
});
test('renders a PDF with the bundled PDF.js worker and OCRs its page', async ({ page }) => {
  const pdf = await PDFDocument.create();
  const image = await pdf.embedPng(await imageBytes(page));
  const sheet = pdf.addPage([612, 792]);
  sheet.drawImage(image, { x: 35, y: 320, width: 542, height: 130 });
  const result = await run(page, Buffer.from(await pdf.save()), 'application/pdf', 'scan.pdf');
  expect(result.pages).toHaveLength(1);
  expect(result.text.toUpperCase()).toContain('ARNA OCR TEST');
});
test('rejects unsupported formats and pre-cancelled OCR', async ({ page }) => {
  const unsupported = await page.evaluate(async () => {
    try { await window.ArnaDocumentOcr.recognize(new File(['x'], 'scan.tiff', { type: 'image/tiff' })); return null; }
    catch (error) { return error.code; }
  });
  expect(unsupported).toBe('UNSUPPORTED_MIME');
  const cancelled = await page.evaluate(async () => {
    const controller = new AbortController(); controller.abort();
    try { await window.ArnaDocumentOcr.recognize(new File(['x'], 'scan.png', { type: 'image/png' }), { signal: controller.signal }); return null; }
    catch (error) { return error.code; }
  });
  expect(cancelled).toBe('OCR_ABORTED');
});
test('rejects PDFs above the maximum page count before OCR', async ({ page }) => {
  const pdf = await PDFDocument.create();
  for (let index = 0; index < 21; index += 1) pdf.addPage([300, 300]);
  const code = await page.evaluate(async bytes => {
    try {
      await window.ArnaDocumentOcr.recognize(new File([Uint8Array.from(bytes)], 'pages.pdf', { type: 'application/pdf' }), { maxPages: 20 });
      return null;
    } catch (error) { return error.code; }
  }, [...Buffer.from(await pdf.save())]);
  expect(code).toBe('PDF_PAGE_LIMIT');
});
