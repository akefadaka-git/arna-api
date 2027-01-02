import { BrowserOcrError, recognizeDocument } from './browser-ocr.js';

function fail(response, body) {
  return new BrowserOcrError(body?.error?.code || 'OCR_API_FAILED',
    body?.error?.message || body?.message || `Document OCR request failed (HTTP ${response.status}).`);
}
async function json(response) {
  let body;
  try { body = await response.json(); } catch { body = null; }
  if (!response.ok || body?.success !== true) throw fail(response, body);
  return body.data;
}
function csrf() {
  const item = document.cookie.split('; ').find(value => value.startsWith('XSRF-TOKEN='));
  return item ? decodeURIComponent(item.slice(11)) : '';
}
async function digest(blob) {
  if (!globalThis.crypto?.subtle) throw new BrowserOcrError('CRYPTO_UNAVAILABLE', 'Secure source hashing is unavailable.');
  const bytes = await crypto.subtle.digest('SHA-256', await blob.arrayBuffer());
  return [...new Uint8Array(bytes)].map(value => value.toString(16).padStart(2, '0')).join('');
}
function progress(callback, value) { try { callback?.(value); } catch { /* UI callback is isolated */ } }

export async function runDocumentOcr({ fileId, languages = ['amh', 'eng'], signal, onProgress, fetchImpl = fetch }) {
  if (!Number.isInteger(Number(fileId)) || Number(fileId) < 1) throw new BrowserOcrError('INVALID_FILE_ID', 'A valid file ID is required.');
  const base = `/api/ai/documents/${encodeURIComponent(fileId)}/ocr`;
  const headers = { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
  const token = csrf();
  if (token) headers['X-XSRF-TOKEN'] = token;

  progress(onProgress, { stage: 'request-handoff' });
  const handoff = await json(await fetchImpl(`${base}/handoff`, {
    method: 'POST', credentials: 'same-origin', headers, signal,
  }));
  if (!handoff?.handoff_token || !handoff?.source || !handoff?.source_url) {
    throw new BrowserOcrError('INVALID_HANDOFF_RESPONSE', 'The server returned an incomplete OCR handoff.');
  }
  const sourceUrl = new URL(handoff.source_url, window.location.origin);
  if (sourceUrl.origin !== window.location.origin) throw new BrowserOcrError('UNSAFE_SOURCE_URL', 'The source URL must remain on this application origin.');

  progress(onProgress, { stage: 'retrieve-source' });
  const sourceResponse = await fetchImpl(sourceUrl.href, {
    method: 'GET', credentials: 'same-origin',
    headers: { Accept: handoff.source.mime_type, 'X-ARNA-OCR-Handoff': handoff.handoff_token }, signal,
  });
  if (!sourceResponse.ok) throw fail(sourceResponse, null);
  const blob = await sourceResponse.blob();
  if (blob.size !== Number(handoff.source.size)) throw new BrowserOcrError('SOURCE_SIZE_MISMATCH', 'Retrieved source size does not match the authenticated metadata.');
  if (await digest(blob) !== handoff.source.sha256) throw new BrowserOcrError('SOURCE_DIGEST_MISMATCH', 'Retrieved source digest does not match the server handoff.');

  const file = new File([blob], `document-${handoff.source.file_id}`, { type: handoff.source.mime_type });
  const result = await recognizeDocument(file, {
    source: handoff.source, languages, signal,
    maxBytes: handoff.runtime?.max_source_bytes, maxPages: handoff.runtime?.max_pages, onProgress,
  });
  progress(onProgress, { stage: 'submit-result' });
  const accepted = await json(await fetchImpl(`${base}/results`, {
    method: 'POST', credentials: 'same-origin', headers, signal,
    body: JSON.stringify({ handoff_token: handoff.handoff_token, result }),
  }));
  progress(onProgress, { stage: 'server-accepted' });
  return accepted;
}
