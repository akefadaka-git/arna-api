import { recognizeDocument } from './arna/browser-ocr.js';
import { runDocumentOcr } from './arna/document-ocr-client.js';

window.ArnaDocumentOcr = Object.freeze({
  recognize: recognizeDocument,
  run: runDocumentOcr,
});
