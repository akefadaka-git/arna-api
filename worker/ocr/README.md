# ARNA isolated OCR worker

This worker is a separate process/container. It accepts only a bounded raw document body plus a signed immutable source reference; it never accepts a path, URL, disk name, or storage credential. The API re-resolves `files.id + tenant_id + version`, applies the document admission policy, reads the source from its configured private disk, and streams the bytes to this worker over HTTPS.

## Build and run

Build `docker build -f worker/ocr/Dockerfile -t arna-ocr:local .`. Supply the same random secret (at least 32 characters) to API `ARNA_AI_OCR_WORKER_SECRET` and worker `ARNA_OCR_SHARED_SECRET`. Configure API `ARNA_AI_OCR_WORKER_ENDPOINT` to the worker base URL and explicitly set `ARNA_AI_OCR_WORKER_ENABLED=true`. The API accepts HTTP only for loopback in local/testing; production must use HTTPS or a private TLS-terminating service mesh.

## Required container isolation

Run one worker process/replica per nonce cache and enforce the following at the deployment layer:

- non-root UID 10001; read-only root filesystem;
- writable `/tmp` only, with `noexec,nosuid,nodev` and a 128 MiB quota;
- memory 512 MiB, CPU 1 core, PID limit 64, and a 60-second request timeout;
- drop all Linux capabilities, enable `no-new-privileges`, apply the default seccomp profile;
- private ingress from the API only; deny general network egress;
- do not mount application storage, secrets other than the HMAC key, Docker socket, or host paths.

Example Docker flags: `--read-only --tmpfs /tmp:rw,noexec,nosuid,nodev,size=128m --memory=512m --cpus=1 --pids-limit=64 --cap-drop=ALL --security-opt=no-new-privileges`. Restrict ingress/egress with the host/container network policy; do not publish the port publicly.

The worker enforces HMAC authentication, 60-second timestamp freshness, one-use nonces within its single-process memory, content digest, media signatures, PDF page count, image dimensions/frame count, DPI, language allowlist, source bytes, and subprocess timeouts. Use a single worker replica unless nonce storage is moved to a shared replay-resistant store. Worker output is bounded by at most 20 page results and should be treated as untrusted text.

## Supported tools

Tesseract OCR with Amharic and English language data, Poppler PDF metadata/rendering, and ImageMagick raster frame normalization. No model provider or paid service is used. OCR stays disabled in the API until explicitly enabled and the worker endpoint/key are provisioned.
