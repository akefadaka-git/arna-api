#!/usr/bin/env python3
"""Single-process, authenticated OCR worker. No caller-controlled paths or URLs."""
import csv
import hashlib
import hmac
import io
import json
import os
import re
import subprocess
import tempfile
import time
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path

VERSION = "arna-ocr-1.0.0"
MAX_BYTES = int(os.getenv("ARNA_OCR_MAX_BYTES", "26214400"))
MAX_PIXELS = int(os.getenv("ARNA_OCR_MAX_PIXELS", "40000000"))
MAX_PAGES = min(20, int(os.getenv("ARNA_OCR_MAX_PAGES", "20")))
SECRET = os.getenv("ARNA_OCR_SHARED_SECRET", "")
NONCES = {}
ALLOWED = {"application/pdf", "image/jpeg", "image/png", "image/tiff"}
PATH = "/v1/ocr/extract"


class Rejected(Exception):
    pass


def run(command, timeout):
    return subprocess.run(command, check=True, capture_output=True, text=True, timeout=timeout)


def authenticate(headers, body):
    names = ["Timestamp", "Nonce", "Tenant", "File", "Version", "Mime", "SHA256",
             "Languages", "Max-Pages", "DPI", "Timeout", "Correlation", "Signature"]
    values = {name: headers.get("X-Arna-" + name, "") for name in names}
    if len(SECRET) < 32:
        raise Rejected("worker authentication is not configured")
    if not re.fullmatch(r"[0-9]{10}", values["Timestamp"]) or abs(int(time.time()) - int(values["Timestamp"])) > 60:
        raise Rejected("stale request")
    if not re.fullmatch(r"[a-f0-9]{32}", values["Nonce"]):
        raise Rejected("invalid nonce")
    if any(not re.fullmatch(r"[0-9]{1,12}", values[key]) or int(values[key]) < 1 for key in ("Tenant", "File", "Version")):
        raise Rejected("invalid immutable source reference")
    if values["Mime"] not in ALLOWED or not hmac.compare_digest(values["SHA256"], hashlib.sha256(body).hexdigest()):
        raise Rejected("source digest or media type mismatch")
    if not re.fullmatch(r"[A-Za-z0-9._:-]{1,128}", values["Correlation"]):
        raise Rejected("invalid correlation identifier")
    langs = values["Languages"].split(",")
    if not langs or len(langs) > 2 or len(set(langs)) != len(langs) or set(langs) - {"amh", "eng"}:
        raise Rejected("unsupported OCR language")
    numeric = [values["Max-Pages"], values["DPI"], values["Timeout"]]
    if any(not re.fullmatch(r"[0-9]{1,3}", value) for value in numeric):
        raise Rejected("invalid resource limits")
    limits = [int(value) for value in numeric]
    if not (1 <= limits[0] <= MAX_PAGES and 100 <= limits[1] <= 300 and 5 <= limits[2] <= 60):
        raise Rejected("resource limits exceeded")
    canonical = "\n".join(["POST", PATH, values["Timestamp"], values["Nonce"],
        values["Tenant"], values["File"], values["Version"], values["Mime"], values["SHA256"],
        values["Languages"], values["Max-Pages"], values["DPI"], values["Timeout"], values["Correlation"]])
    expected = hmac.new(SECRET.encode(), canonical.encode(), hashlib.sha256).hexdigest()
    if not hmac.compare_digest(expected, values["Signature"]):
        raise Rejected("invalid request signature")
    now = time.time()
    for nonce, expiry in list(NONCES.items()):
        if expiry < now:
            NONCES.pop(nonce, None)
    if values["Nonce"] in NONCES:
        raise Rejected("replayed request")
    NONCES[values["Nonce"]] = now + 120
    return values, langs, limits


def image_dimensions(path, timeout):
    result = run(["identify", "-format", "%w %h\n", str(path)], timeout)
    lines = [line.split() for line in result.stdout.splitlines() if line.strip()]
    if not lines or len(lines) > MAX_PAGES or any(len(line) != 2 for line in lines):
        raise Rejected("invalid raster dimensions or frame count")
    for width_text, height_text in lines:
        width, height = int(width_text), int(height_text)
        if width < 1 or height < 1 or width * height > MAX_PIXELS:
            raise Rejected("raster dimensions exceed limits")
    return len(lines)


def ocr_page(path, languages, timeout):
    result = run(["tesseract", str(path), "stdout", "-l", "+".join(languages), "tsv"], timeout)
    rows = list(csv.DictReader(io.StringIO(result.stdout), delimiter="\t"))
    words, confidences = [], []
    for row in rows:
        text = (row.get("text") or "").strip()
        try:
            confidence = float(row.get("conf", "-1"))
        except ValueError:
            confidence = -1
        if text and confidence >= 0:
            words.append(text)
            confidences.append(confidence / 100.0)
    return " ".join(words), (sum(confidences) / len(confidences) if confidences else 0.0)


def extract(body, meta, languages, limits):
    mime = meta["Mime"]
    if mime == "application/pdf" and not body.startswith(b"%PDF-"):
        raise Rejected("invalid PDF signature")
    if mime == "image/png" and not body.startswith(b"\x89PNG\r\n\x1a\n"):
        raise Rejected("invalid PNG signature")
    if mime == "image/jpeg" and not body.startswith(b"\xff\xd8\xff"):
        raise Rejected("invalid JPEG signature")
    if mime == "image/tiff" and body[:4] not in (b"II*\x00", b"MM\x00*"):
        raise Rejected("invalid TIFF signature")

    max_pages, dpi, timeout = limits
    pages = []
    with tempfile.TemporaryDirectory(prefix="arna-ocr-") as tmp:
        root = Path(tmp)
        source = root / ("source.pdf" if mime == "application/pdf" else "source.img")
        source.write_bytes(body)
        inputs = []
        if mime == "application/pdf":
            info = run(["pdfinfo", str(source)], min(timeout, 10)).stdout
            match = re.search(r"^Pages:\s+(\d+)", info, re.MULTILINE)
            if not match:
                raise Rejected("PDF page count unavailable")
            count = int(match.group(1))
            if count < 1 or count > max_pages:
                raise Rejected("PDF page count exceeds limit")
            prefix = root / "page"
            run(["pdftoppm", "-f", "1", "-l", str(count), "-r", str(dpi), "-png", str(source), str(prefix)], timeout)
            inputs = sorted(root.glob("page-*.png"))
            if len(inputs) != count:
                raise Rejected("PDF renderer returned an incomplete page set")
        elif mime in ("image/jpeg", "image/png"):
            image_dimensions(source, min(timeout, 10))
            inputs = [source]
        else:
            count = image_dimensions(source, min(timeout, 10))
            for index in range(count):
                output = root / ("frame-%03d.png" % index)
                run(["convert", str(source) + "[%d]" % index, "-strip", "-colorspace", "Gray", str(output)], timeout)
                inputs.append(output)
        for number, page_path in enumerate(inputs, 1):
            image_dimensions(page_path, min(timeout, 10))
            text, confidence = ocr_page(page_path, languages, timeout)
            pages.append({"page": number, "text": text, "confidence": round(confidence, 4)})
    return {"text": "\n".join(p["text"] for p in pages).strip(), "pages": pages,
            "languages": languages, "worker_version": VERSION}


class Handler(BaseHTTPRequestHandler):
    server_version = "ArnaOCR/1"

    def setup(self):
        super().setup()
        self.connection.settimeout(10)

    def do_GET(self):
        if self.path == "/health":
            self.send_response(200)
            self.send_header("Content-Type", "application/json")
            self.end_headers()
            self.wfile.write(b'{"status":"ok","worker_version":"' + VERSION.encode() + b'"}')
        else:
            self.send_error(404)

    def do_POST(self):
        if self.path != PATH:
            self.send_error(404)
            return
        try:
            length = int(self.headers.get("Content-Length", "0"))
            if length < 1 or length > MAX_BYTES:
                raise Rejected("source byte limit exceeded")
            body = self.rfile.read(length)
            if len(body) != length:
                raise Rejected("truncated source body")
            meta, languages, limits = authenticate(self.headers, body)
            if self.headers.get("Content-Type", "").split(";")[0].lower() != meta["Mime"]:
                raise Rejected("content type mismatch")
            result = extract(body, meta, languages, limits)
            payload = json.dumps(result, ensure_ascii=False, separators=(",", ":")).encode()
            if len(payload) > 10 * 1024 * 1024:
                raise Rejected("OCR output limit exceeded")
            self.send_response(200)
            self.send_header("Content-Type", "application/json; charset=utf-8")
            self.send_header("Content-Length", str(len(payload)))
            self.end_headers()
            self.wfile.write(payload)
        except Rejected as error:
            self.send_error(400, str(error))
        except (subprocess.TimeoutExpired, ValueError):
            self.send_error(408, "OCR execution timed out or request values were invalid")
        except (subprocess.CalledProcessError, OSError):
            self.send_error(422, "OCR source could not be processed")

    def log_message(self, fmt, *args):
        print("ocr-worker: " + (fmt % args).split(" ")[0], flush=True)


if __name__ == "__main__":
    if len(SECRET) < 32:
        raise SystemExit("ARNA_OCR_SHARED_SECRET must contain at least 32 characters")
    HTTPServer(("0.0.0.0", int(os.getenv("PORT", "8080"))), Handler).serve_forever()
