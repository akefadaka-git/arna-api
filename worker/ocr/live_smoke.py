#!/usr/bin/env python3
"""Live HTTP smoke test for the isolated OCR container using real Poppler/Tesseract."""
import argparse
import hashlib
import hmac
import json
import os
import secrets
import struct
import time
import urllib.request
import zlib
from pathlib import Path

WORKER_PATH = "/v1/ocr/extract"
GLYPHS = {
    "H": ("10001", "10001", "10001", "11111", "10001", "10001", "10001"),
    "E": ("11111", "10000", "10000", "11110", "10000", "10000", "11111"),
    "L": ("10000", "10000", "10000", "10000", "10000", "10000", "11111"),
    "O": ("01110", "10001", "10001", "10001", "10001", "10001", "01110"),
    "W": ("10001", "10001", "10001", "10101", "10101", "10101", "01010"),
    "R": ("11110", "10001", "10001", "11110", "10100", "10010", "10001"),
    "D": ("11110", "10001", "10001", "10001", "10001", "10001", "11110"),
    " ": ("00000",) * 7,
}


def png_chunk(kind, data):
    return struct.pack(">I", len(data)) + kind + data + struct.pack(">I", zlib.crc32(kind + data) & 0xffffffff)


def make_text_png():
    width, height, scale, margin = 840, 140, 12, 24
    pixels = bytearray([255]) * (width * height * 3)
    cursor = margin
    for char in "HELLO WORLD":
        glyph = GLYPHS[char]
        for row, bits in enumerate(glyph):
            for column, bit in enumerate(bits):
                if bit == "1":
                    for dy in range(scale):
                        for dx in range(scale):
                            x = cursor + column * scale + dx
                            y = margin + row * scale + dy
                            offset = (y * width + x) * 3
                            pixels[offset:offset + 3] = b"\x00\x00\x00"
        cursor += 6 * scale
    raw = b"".join(b"\x00" + pixels[y * width * 3:(y + 1) * width * 3] for y in range(height))
    ihdr = struct.pack(">IIBBBBB", width, height, 8, 2, 0, 0, 0)
    return b"\x89PNG\r\n\x1a\n" + png_chunk(b"IHDR", ihdr) + png_chunk(b"IDAT", zlib.compress(raw)) + png_chunk(b"IEND", b"")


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
    image_path = Path(args.image)
    image_path.write_bytes(make_text_png())
    pdf_result = extract(args.endpoint, secret, one_page_pdf(), "application/pdf", "live-smoke-pdf")
    image_result = extract(args.endpoint, secret, image_path.read_bytes(), "image/png", "live-smoke-image")
    print("Live PDF OCR: one page, recognized HELLO.")
    print("Live PNG OCR: one page, recognized HELLO.")
    print("Worker version: " + pdf_result["worker_version"])
    if image_result["worker_version"] != pdf_result["worker_version"]:
        raise AssertionError("Worker version changed between requests.")


if __name__ == "__main__":
    main()
