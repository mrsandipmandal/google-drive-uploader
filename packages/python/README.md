# open-google-drive-uploader (Python)

A robust, self-healing Google Drive Uploader & Media Proxy for Python (3.9+) with OAuth2 auto-refresh, nested folder creation, `alt=media` streaming, `HTTP 206 Range` video/audio playback, proxied thumbnails, and clean-URL helpers for **FastAPI**, **Flask**, and **Django**.

## Installation

```bash
pip install open-google-drive-uploader
```

## Features

- Self-healing OAuth2 (`get_auth_url`, `authenticate`, auto-refresh + 401 retry) — compatible with PHP/Node `token.json`
- Nested folder auto-creation (`get_or_create_folder_path`)
- Upload, batch upload, list, rename, make public, delete, and download
- `prepare_serve()` returning `(status_code, headers, body_iterator)` with `HTTP 206 Range`, `ETag`, `?download=1`, and optional `block_direct_visit`
- `prepare_thumbnail()` to proxy Drive thumbnails for private videos, PDFs, and images
- `sign_url()` / `verify_signature()` (HMAC-SHA256) and `ensure_web_compatible_video()` (`ffmpeg` WebM conversion)

## Quick Start (FastAPI)

```python
from fastapi import FastAPI, Request
from fastapi.responses import Response, StreamingResponse
from open_gdrive import GoogleDriveService

app = FastAPI()
drive = GoogleDriveService("credentials.json", "token.json")

@app.get("/media/{public_id}.{ext}")
def serve_media(public_id: str, request: Request, download: int = 0, thumb: int = 0):
    file_id = lookup_drive_id(public_id)  # from your DB
    if thumb:
        status, headers, body = drive.prepare_thumbnail(file_id, width=400)
        return Response(content=body, status_code=status, headers=headers)

    status, headers, stream = drive.prepare_serve(
        file_id,
        download=bool(download),
        request_headers=dict(request.headers),
    )
    if status == 304:
        return Response(status_code=304, headers=headers)
    return StreamingResponse(stream, status_code=status, headers=headers)
```

## Demo & Tests

```bash
pytest
python demo_server.py   # http://127.0.0.1:5050
```

## Publishing to PyPI

```bash
python -m pip install --upgrade build twine
python -m build
twine check dist/*
twine upload dist/*
```
