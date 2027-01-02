import hashlib
import hmac
import sys
import time
import unittest
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).parent))
import worker


class OcrWorkerIntegrationTest(unittest.TestCase):
    def setUp(self):
        worker.SECRET = "test-secret-material-at-least-32-bytes"
        worker.NONCES.clear()

    def signed_headers(self, body, mime, nonce="a" * 32):
        values = {
            "Timestamp": str(int(time.time())), "Nonce": nonce, "Tenant": "41",
            "File": "812", "Version": "3", "Mime": mime,
            "SHA256": hashlib.sha256(body).hexdigest(), "Languages": "amh,eng",
            "Max-Pages": "4", "DPI": "200", "Timeout": "20", "Correlation": "test-ocr-1",
        }
        canonical = "\n".join(["POST", worker.PATH, values["Timestamp"], values["Nonce"],
            values["Tenant"], values["File"], values["Version"], values["Mime"], values["SHA256"],
            values["Languages"], values["Max-Pages"], values["DPI"], values["Timeout"], values["Correlation"]])
        values["Signature"] = hmac.new(worker.SECRET.encode(), canonical.encode(), hashlib.sha256).hexdigest()
        return {"X-Arna-" + k: v for k, v in values.items()}

    def headers(self, values):
        return type("Headers", (), {"get": lambda _, key, default="": values.get(key, default)})()

    def test_pdf_handoff_checks_signature_and_extracts_bounded_pages(self):
        body = b"%PDF-1.7 test-fixture"
        meta, langs, limits = worker.authenticate(self.headers(self.signed_headers(body, "application/pdf")), body)
        info = type("Result", (), {"stdout": "Pages:          2\n"})()
        empty = type("Result", (), {"stdout": ""})()
        dimensions = type("Result", (), {"stdout": "100 100\n"})()
        tsv = "level\tpage_num\tblock_num\tpar_num\tline_num\tword_num\tleft\ttop\twidth\theight\tconf\ttext\n5\t1\t1\t1\t1\t1\t0\t0\t1\t1\t92.0\tAmharic\n"
        with patch.object(worker, "run", side_effect=[info, empty, dimensions, type("Result", (), {"stdout": tsv})(), dimensions, type("Result", (), {"stdout": tsv})()]):
            with patch.object(worker, "tempfile") as fake_tempfile:
                import tempfile
                from contextlib import contextmanager
                @contextmanager
                def tmpdir(*args, **kwargs):
                    with tempfile.TemporaryDirectory() as folder:
                        with patch.object(Path, "glob", return_value=[Path(folder)/"page-1.png", Path(folder)/"page-2.png"]):
                            yield folder
                fake_tempfile.TemporaryDirectory = tmpdir
                with patch.object(Path, "write_bytes", return_value=len(body)):
                    result = worker.extract(body, meta, langs, limits)
        self.assertEqual([1, 2], [p["page"] for p in result["pages"]])
        self.assertEqual("Amharic\nAmharic", result["text"])
        self.assertEqual("arna-ocr-1.0.0", result["worker_version"])

    def test_png_image_handoff_validates_dimensions_and_returns_text(self):
        body = b"\x89PNG\r\n\x1a\nfixture"
        meta, langs, limits = worker.authenticate(self.headers(self.signed_headers(body, "image/png", "b" * 32)), body)
        with patch.object(worker, "image_dimensions", return_value=1), patch.object(worker, "ocr_page", return_value=("Hello", .88)):
            result = worker.extract(body, meta, langs, limits)
        self.assertEqual("Hello", result["text"])
        self.assertEqual(.88, result["pages"][0]["confidence"])

    def test_rejects_replayed_and_tampered_tenant_scoped_handoffs(self):
        body = b"\x89PNG\r\n\x1a\nfixture"
        headers = self.signed_headers(body, "image/png", "c" * 32)
        worker.authenticate(self.headers(headers), body)
        with self.assertRaises(worker.Rejected):
            worker.authenticate(self.headers(headers), body)
        altered = dict(headers)
        altered["X-Arna-Tenant"] = "42"
        with self.assertRaises(worker.Rejected):
            worker.authenticate(self.headers(altered), body)


if __name__ == "__main__":
    unittest.main()
