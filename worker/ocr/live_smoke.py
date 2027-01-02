#!/usr/bin/env python3
"""Live HTTP smoke test for the isolated OCR container using real Poppler/Tesseract."""
import argparse
import hashlib
import hmac
import json
import os
import secrets
import time
import urllib.request
from pathlib import Path

WORKER_PATH = "/v1/ocr/extract"


def one_page_pdf():
    stream = b"BT /F1 72 Tf 72 500 Td (HELLO WORLD) Tj ET"
    objects = [
        b"<< /Type /Catalog /Pages 2 0 R >>",
        b"<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
        b"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>",
        b"<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
        b"<< /Length " + str(len(stream)).encode() + b" >>\nstream\n" + stream + b"\nendstream",
    ]
    output = [b"%PDF-1.4\n"]
    offsets = [0]
    for number, obj in enumerate(objects, 1):
        offsets.append(sum(len(part) for part in output))
        output.append(str(number).encode() + b" 0 obj\n" + obj + b"\nendobj\n")
    xref_offset = sum(len(part) for part in output)
    output.append(b"xref\n0 6\n0000000000 65535 f \n")
    output.extend(("%010d 00000 n \n" % offset).encode() for offset in offsets[1:])
    output.append(b"trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n")
    output.append(str(xref_offset).encode() + b"\n%%EOF\n")
    return b"".join(output)


def extract(endpoint, secret, body, mime, correlation):
    timestamp = str(int(time.time()))
    nonce = secrets.token_hex(16)
    digest = hashlib.sha256(body).hexdigest()
    values = [
        "POST", WORKER_PATH, timestamp, nonce, "41", "812", "3", mime, digest,
        "amh,eng", "4", "200", "45", correlation,
    ]
    canonical = "\n".join(values)
    signature = hmac.new(secret.encode(), canonical.encode(), hashlib.sha256).hexdigest()
    headers = {
        "Content-Type": mime,
        "X-Arna-Timestamp": timestamp,
        "X-Arna-Nonce": nonce,
        "X-Arna-Tenant": "41",
        "X-Arna-File": "812",
        "X-Arna-Version": "3",
        "X-Arna-Mime": mime,
        "X-Arna-SHA256": digest,
        "X-Arna-Languages": "amh,eng",
        "X-Arna-Max-Pages": "4",
        "X-Arna-DPI": "200",
        "X-Arna-Timeout": "45",
        "X-Arna-Correlation": correlation,
        "X-Arna-Signature": signature,
    }
    request = urllib.request.Request(endpoint.rstrip("/") + WORKER_PATH, data=body, headers=headers, method="POST")
    with urllib.request.urlopen(request, timeout=65) as response:
        payload = json.loads(response.read(10 * 1024 * 1024 + 1))
    if len(payload.get("pages", [])) != 1 or "HELLO" not in payload.get("text", "").upper():
        raise AssertionError("Live OCR failed to recognize the generated document.")
    return payload


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--endpoint", required=True)
    parser.add_argument("--image", required=True)
    args = parser.parse_args()
    secret = os.environ.get("ARNA_OCR_SMOKE_SECRET", "")
    if len(secret) < 32:
        raise SystemExit("ARNA_OCR_SMOKE_SECRET must be at least 32 characters")
    image = Path(args.image).read_bytes()
    pdf_result = extract(args.endpoint, secret, one_page_pdf(), "application/pdf", "live-smoke-pdf")
    image_result = extract(args.endpoint, secret, image, "image/png", "live-smoke-image")
    print("Live PDF OCR: one page, recognized HELLO.")
    print("Live PNG OCR: one page, recognized HELLO.")
    print("Worker version: " + pdf_result["worker_version"])
    if image_result["worker_version"] != pdf_result["worker_version"]:
        raise AssertionError("Worker version changed between requests.")


if __name__ == "__main__":
    main()
