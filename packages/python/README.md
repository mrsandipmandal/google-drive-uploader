# open-google-drive-uploader (Python)

[![PyPI version](https://img.shields.io/pypi/v/open-google-drive-uploader.svg?style=flat-square)](https://pypi.org/project/open-google-drive-uploader/)
[![Downloads](https://static.pepy.tech/badge/open-google-drive-uploader)](https://pepy.tech/projects/open-google-drive-uploader)
[![Python versions](https://img.shields.io/pypi/pyversions/open-google-drive-uploader.svg?style=flat-square)](https://pypi.org/project/open-google-drive-uploader/)
[![CI](https://github.com/mrsandipmandal/google-drive-uploader/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/mrsandipmandal/google-drive-uploader/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg?style=flat-square)](https://github.com/mrsandipmandal/google-drive-uploader/blob/master/LICENSE)

A production-ready, self-healing Google Drive Uploader, Cloud Sync & Media Proxy for **Python (3.9+)** — part of the multi-language [Google Drive Uploader](https://github.com/mrsandipmandal/google-drive-uploader) suite (**PHP**, **Python**, **Node.js** with shared `token.json` compatibility).

Upload images, videos, audio, PDFs, and documents **privately** to Google Drive, sync entire local server directories with zero downtime, and serve, optimize, or download files through your own clean domain URLs (e.g. `https://example.com/media/543255100246635.jpg?token=...`) **without exposing `drive.google.com` links** and with **0 bytes** of media stored on your server.

---

## Installation

```bash
pip install open-google-drive-uploader

# Optional extras for on-the-fly image optimization & FastAPI router:
pip install Pillow fastapi
```

---

## Latest Updates (v1.4.0)

- **Direct Client-to-Drive Upload (`create_resumable_upload_session`)**: Generate a one-time Google Drive resumable upload URL so browsers/mobile apps upload multi-GB files straight to Drive with **0 server bandwidth**.
- **On-the-Fly Image Watermarking (`watermark_text`)**: Draw bottom-right text watermarks in `prepare_optimized_image()` (via Pillow) with deterministic `ETag` caching.
- **Role-Based Sharing (`share_with_email` / `list_permissions` / `revoke_permission`)**: Share files with specific users as `reader`, `commenter`, or `writer` and manage permissions.
- **Health Diagnostics (`check_health` & `open-gdrive doctor`)**: Verify credentials, auth mode, Drive connectivity, `ffmpeg`, Pillow, and signing secret.
- **Universal MP4 Option (`ensure_web_compatible_video(file_path, target_format="mp4")`)**: Transcode videos to `H.264 + AAC +faststart` MP4 for iOS Safari alongside the default WebM (`VP8 + Opus`).

<details>
<summary>Previous Updates (v1.3.0)</summary>

- **Google Shared Drives (`set_shared_drive`)**: Full `supportsAllDrives` & `includeItemsFromAllDrives` support.
- **Optimized Image Caching (`set_image_cache_dir`)**: Deterministic `ETag` (`304`), memory/disk cache, and `X-Cache: HIT|MISS`.
- **Streaming HTTP ZIP Download (`prepare_zip_download`)**: `(200, headers, chunk_iterator)` for `application/zip` streaming.
- **Built-in CLI (`open-gdrive`)** & **Drive Push Webhooks (`watch_file` / `watch_changes` / `stop_channel`)**.

</details>

---

## Features

### Authentication & Performance
- **Self-Healing OAuth2 Auth**: Automatically catches `401` errors, refreshes expired access tokens using `refresh_token`, and retries — compatible with PHP & Node.js `token.json`.
- **Service Account Support (`"type": "service_account"`)**: Automatically detects Google Service Account JSON keys—no `token.json` or 7-day Testing-mode expiry.
- **Thread-Safe Drive Client**: Uses `threading.local()` so concurrent FastAPI/Flask/WSGI requests never share SSL sockets.
- **Metadata Caching**: In-memory TTL cache (default 5 minutes, `set_metadata_cache_ttl()`) speeds up `<video>` Range seeks from ~300 ms to `< 2 ms`.

### Upload, Sync & Migration
- **Auto-Create Nested Folders**: Automatically resolves or creates slash-separated paths such as `App/Media/2026`.
- **Resumable Uploads + `on_progress` Callback & MD5 Deduplication**: Chunked resumable uploads with real-time progress callbacks and `find_by_md5()` deduplication.
- **Upload from URL (`upload_from_url`)**: Download a remote HTTP/HTTPS URL to a temporary file and upload straight to Drive.
- **Recursive Directory Sync (`sync_directory`)**: Recursively sync local directories (preserving folder hierarchy) with MD5 deduplication and optional `prune_verified` local cleanup.

### Media Proxy, Optimization & Delivery
- **Clean-URL Media Proxy (`prepare_serve`)**: Framework-agnostic `(status, headers, stream)` tuple for **FastAPI**, **Flask**, and **Django** with `ETag` (`304`), `inline` display, `?download=1` (`attachment`), and optional `block_direct_visit`.
- **Hybrid Serving (`prepare_hybrid_serve`)**: Serves from `local_path` (with `206 Range` and `ETag`) if present on disk, and seamlessly falls back to `prepare_serve()` on Google Drive once pruned.
- **Video & Audio Seeking (`HTTP 206 Partial Content`)**: Relays `Range` requests to Google Drive so `<video>` and `<audio>` play and seek smoothly across browsers.
- **Private Thumbnail Proxy (`prepare_thumbnail`)**: Proxies Drive's auto-generated thumbnails for videos, PDFs, and images via `?thumb=1`.
- **On-the-Fly Image Optimization (`prepare_optimized_image`)**: Resize and transcode images to `webp`, `jpeg`, or `png` using `Pillow` (with graceful fallback to `prepare_serve()`).
- **Universal Web Video Conversion (`ensure_web_compatible_video`)**: Optional `ffmpeg` helper that converts HEVC/H.265, `.mov`, `.mkv`, or `.avi` uploads into browser-universal WebM (`VP8 + Opus`).

### Drive Management, Export & Security
- **Google Workspace Export (`export_file`)**: Export Google Docs, Sheets, and Slides to PDF, DOCX, XLSX, CSV, or plain text.
- **Multi-File ZIP Download (`create_zip_from_drive_files`)**: Download multiple Drive files and bundle them into a local `.zip` archive with automatic duplicate-name resolution.
- **Soft Delete, Move, Search & Quota**: `trash_file()`, `restore_file()`, `move_file()`, `rename_file()`, `delete_file()`, `list_files_paginated()`, `search_files()`, and `get_storage_quota()`.
- **AES-256-GCM Encrypted Single-Token URLs & Hotlink Protection**: `create_signed_url()` and `verify_request_access()` with dynamic minute-based expiry.
- **1-Line FastAPI Auto-Wiring**: `create_fastapi_router()` mounts a complete signed media & thumbnail proxy router in one line.

---

## Live Demo & Full Feature Walkthrough — [Watch MP4](https://raw.githubusercontent.com/mrsandipmandal/google-drive-uploader/master/docs/screenshots/python-demo.mp4)

| Live Walkthrough (GIF) | UI Screenshot |
| :---: | :---: |
| ![Python Live Demo Walkthrough](https://raw.githubusercontent.com/mrsandipmandal/google-drive-uploader/master/docs/screenshots/python-demo.gif) | ![Python Google Drive Uploader Demo](https://raw.githubusercontent.com/mrsandipmandal/google-drive-uploader/master/docs/screenshots/python-demo.png) |

---

## Google Cloud Setup

1. Go to [Google Cloud Console](https://console.cloud.google.com/) and create a project.
2. Enable **Google Drive API**.
3. Choose an auth method:
   - **OAuth2**: **Credentials** → **Create Credentials** → **OAuth Client ID** (**Web Application**), add your callback URL (e.g. `http://localhost:8000/callback`), and save `credentials.json`.
   - **Service Account**: **Credentials** → **Create Credentials** → **Service Account**, download the JSON key as `credentials.json`, and share your Drive folder with the service account email.

> **Security:** Keep `credentials.json` and `token.json` outside your public directory and never commit them to Git. While an OAuth2 consent screen is in **Testing** mode, refresh tokens expire after 7 days; publish the app to **In Production** or use a **Service Account** for long-lived tokens.

---

## Quick Start

### 1. Initialization (OAuth2 or Service Account)

```python
import os
from open_gdrive import GoogleDriveService

drive = GoogleDriveService(
    "path/to/credentials.json",
    "path/to/token.json",
    signing_secret=os.environ.get("GDRIVE_SIGNING_SECRET"),
)

# First-time OAuth2 auth (not needed for Service Account JSON):
auth_url = drive.get_auth_url("http://localhost:8000/callback")
# In callback:
drive.authenticate(code, "http://localhost:8000/callback")
```

### 2. Upload, Progress, Sync & URL Upload

```python
# Upload privately with progress callback & MD5 deduplication
uploaded = drive.upload_file(
    "video.mp4",
    "App/Videos",
    make_public=False,
    on_progress=lambda sent, total, pct: print(f"Uploaded {pct:.1f}%"),
    deduplicate=True,
)
file_id = uploaded["id"]

# Batch upload multiple files
results = drive.upload_files(["a.jpg", "b.png"], "App/Photos", make_public=False)

# Upload directly from a remote URL
remote_file = drive.upload_from_url("https://example.com/invoice.pdf", "App/Invoices", make_public=False)

# Recursively sync a local directory to Drive & prune verified files
sync_report = drive.sync_directory(
    "/var/app/uploads",
    "App/Backups/Uploads",
    prune_verified=True,
    on_file_synced=lambda local_path, df: print("Synced:", local_path, df["id"]),
)
```

### 3. Manage, Search, Export, ZIP & Quota

```python
# Paginated listing & search
page = drive.list_files_paginated("App/Videos", page_size=20)
matches = drive.search_files("name contains 'invoice' and trashed = false", page_size=20)

# Trash, restore, move, rename, or permanently delete
drive.trash_file(file_id)
drive.restore_file(file_id)
drive.move_file(file_id, "App/Archive/2026")
drive.rename_file(file_id, "intro-video.mp4")
drive.delete_file(file_id)

# Export Google Workspace file (Doc -> PDF)
pdf_bytes = drive.export_file(google_doc_id, "application/pdf", dest_path="/tmp/doc.pdf")

# Bundle multiple Drive files into a ZIP archive
zip_path = drive.create_zip_from_drive_files([file_id_1, file_id_2], "/tmp/archive.zip")

# Storage quota
quota = drive.get_storage_quota()
```

### 4. 1-Line FastAPI Router & Custom Media Proxy

```python
from fastapi import FastAPI, HTTPException, Request
from fastapi.responses import Response, StreamingResponse
from open_gdrive import GoogleDriveService, create_fastapi_router

app = FastAPI()
drive = GoogleDriveService("credentials.json", "token.json", signing_secret="your-secret")

# Option A: 1-Line FastAPI auto-wiring
app.include_router(
    create_fastapi_router(drive, lookup_file_id=lambda pid: lookup_drive_id(pid), allowed_domains=["example.com"]),
    prefix="/media",
)

# Option B: Custom route with hybrid serving & on-the-fly image optimization
@app.get("/cdn/{public_id}.{ext}")
def serve_cdn(public_id: str, request: Request, token: str = "", w: int = 0, thumb: int = 0):
    if not drive.verify_request_access(
        public_id,
        allowed_domains=["example.com", "localhost"],
        request_headers=dict(request.headers),
        token=token,
    ):
        raise HTTPException(status_code=403, detail="Link expired or hotlink blocked.")

    file_id, local_path = lookup_record(public_id)
    if thumb:
        status, headers, body = drive.prepare_thumbnail(file_id, width=400)
        return Response(content=body, status_code=status, headers=headers)

    if w > 0:
        status, headers, body = drive.prepare_optimized_image(file_id, width=w, quality=85, fmt="webp")
        return Response(content=body, status_code=status, headers=headers)

    status, headers, stream = drive.prepare_hybrid_serve(
        file_id,
        local_path=local_path,
        request_headers=dict(request.headers),
    )
    if status == 304:
        return Response(status_code=304, headers=headers)
    return StreamingResponse(stream, status_code=status, headers=headers)
```

---

## Defense-in-Depth (3 Security Layers) & Hotlink Protection

```mermaid
flowchart TD
    Req["Incoming Request: /image/123.jpg?token=..."] --> L1{"Layer 1: Allowed Origin / Referer<br/>& Sec-Fetch-Site?"}
    L1 -- "cross-site or unknown domain" --> Deny403["403 Forbidden (Hotlink Blocked)"]
    L1 -- "same-origin / allowed domain" --> L2{"Layer 2: AES-256-GCM Decrypt<br/>& Minute Expiry Valid?"}
    L2 -- "Expired or tampered" --> Deny403
    L2 -- "Valid" --> L3{"Layer 3 (Optional):<br/>IP / Session Bind Match?"}
    L3 -- "Mismatch" --> Deny403
    L3 -- "Match" --> Stream["Stream from Google Drive (Cache-Control: private)"]
```

1. **Layer 1 — Origin / Referer & `Sec-Fetch-Site` Guard**:
   Blocks `Sec-Fetch-Site: cross-site` and any `Origin` / `Referer` not matching your `allowed_domains` allowlist (including subdomains). Optional `strict_referer=True` also blocks empty `Referer` requests.
2. **Layer 2 — Encrypted Single-Token (`AES-256-GCM`) with Dynamic Minute Expiry**:
   `create_signed_url(base_url, public_id, expires_in_minutes, bind_key)` encrypts `{"id", "exp", "b"?}` with a random 12-byte IV and 16-byte GCM auth tag into a single opaque `?token=...` parameter.
3. **Layer 3 — Optional Client Binding (`bind_key`) & Private Cache Headers**:
   Bind tokens to a client IP or session ID (`bind_key`) to prevent link sharing across devices.

```python
signed_url = drive.create_signed_url("https://example.com/media/123.mp4", "123", expires_in_minutes=10)
allowed = drive.verify_request_access("123", allowed_domains=["example.com"], request_headers=dict(request.headers), token=token)
```

---

## API Reference

| Method | Description |
| :--- | :--- |
| `get_auth_url(redirect_uri)` | Generate Google OAuth2 login URL |
| `authenticate(code, redirect_uri)` | Exchange OAuth code and save `token.json` |
| `upload_file(file_path, folder_name, make_public=True, file_name=None, on_progress=None, deduplicate=False)` | Upload file with optional progress callback & MD5 dedup |
| `upload_files(file_paths, folder_name, make_public=True)` | Batch upload to a folder |
| `upload_from_url(url, folder_name, make_public=True, file_name=None)` | Download remote URL and upload to Drive |
| `create_resumable_upload_session(file_name, folder_name, mime_type=..., origin=None)` | Create a direct browser-to-Drive resumable upload URL |
| `sync_directory(local_dir, remote_folder, prune_verified=False, on_file_synced=None)` | Recursively sync local directory to Drive with optional MD5-verified pruning |
| `find_by_md5(file_path, folder_name=None)` | Find existing file matching local MD5 |
| `list_files(folder_name, page_size=50)` | List files in a folder with metadata |
| `list_files_paginated(folder_name, page_size=50, page_token=None)` | Paginated listing with `nextPageToken` |
| `search_files(query, page_size=20, page_token=None)` | Search Drive files using Drive query syntax |
| `get_storage_quota()` | Return Drive storage `limit`, `usage`, `usageInDrive`, `usageInDriveTrash` |
| `rename_file(file_id, new_name)` | Rename a file on Drive |
| `move_file(file_id, target_folder_path)` | Move file to another Drive folder path |
| `trash_file(file_id)` / `restore_file(file_id)` | Soft-delete to Trash or restore from Trash |
| `delete_file(file_id)` | Permanently delete a file |
| `set_public_permissions(file_id)` | Grant `anyone` read access |
| `share_with_email(file_id, email, role="reader", send_notification_email=False)` | Share file with a specific user (`reader` / `commenter` / `writer`) |
| `list_permissions(file_id)` / `revoke_permission(file_id, permission_id)` | List or revoke file permissions |
| `check_health()` | Run diagnostics for auth, Drive connection, `ffmpeg`, and Pillow |
| `set_shared_drive(drive_id=None, supports_all_drives=True)` | Enable Shared Drives (Team Drives) & optionally scope to a `drive_id` |
| `set_metadata_cache_ttl(seconds)` / `clear_metadata_cache(file_id=None)` | Configure or clear in-memory metadata cache |
| `set_image_cache_dir(cache_dir)` | Configure disk cache directory for `prepare_optimized_image()` |
| `get_file_metadata(file_id)` | Fetch `id, name, mimeType, size, md5Checksum, thumbnailLink, videoMediaMetadata` |
| `get_file_stream(file_id, chunk_size=1048576)` | Yield file bytes via `alt=media` |
| `download_file(file_id, dest_path)` | Stream Drive file to local disk |
| `export_file(file_id, export_mime_type, dest_path=None)` | Export Google Workspace Docs/Sheets/Slides to target MIME type |
| `create_zip_from_drive_files(file_ids, dest_zip_path)` | Download multiple Drive files into a local ZIP archive |
| `prepare_zip_download(file_ids, zip_filename="archive.zip")` | Return `(200, headers, chunk_iterator)` for streaming HTTP ZIP downloads |
| `watch_file(file_id, webhook_url, ...)` / `watch_changes(webhook_url, ...)` / `stop_channel(channel_id, resource_id)` | Subscribe to or stop Google Drive push webhook channels |
| `prepare_serve(file_id, download=False, block_direct_visit=False, request_headers=None)` | Return `(status, headers, iterator)` with `206 Range` & `ETag` |
| `prepare_hybrid_serve(drive_file_id, local_path=None, download=False, ...)` | Serve from local disk if present, else fall back to Drive |
| `prepare_thumbnail(file_id, width=400)` | Proxy Drive thumbnail as `(status, headers, bytes)` |
| `prepare_optimized_image(file_id, width=0, quality=85, fmt="webp", watermark_text=None, request_headers=None)` | Resize/transcode image via Pillow with optional watermark & `ETag` cache |
| `create_signed_url(base_url, public_id, expires_in_minutes=10, bind_key="")` | Build an `AES-256-GCM` encrypted `?token=...` URL |
| `verify_request_access(public_id, ...)` | Enforce 3-layer hotlink + token verification |
| `ensure_web_compatible_video(file_path, target_format="webm")` | Convert non-web videos to WebM (`VP8+Opus`) or MP4 (`H.264+AAC +faststart`) |
| `create_fastapi_router(drive, lookup_file_id, ...)` | 1-line FastAPI `APIRouter` factory |

---

## CLI Usage (`open-gdrive`)

```bash
export GDRIVE_CREDENTIALS_PATH=/path/to/credentials.json
export GDRIVE_TOKEN_PATH=/path/to/token.json

open-gdrive doctor
open-gdrive quota
open-gdrive upload ./video.mp4 App/Videos
open-gdrive sync ./uploads App/Backups --prune
open-gdrive search "name contains 'report' and trashed = false"
```

---

## Demo & Tests

```bash
pytest
python demo_server.py   # http://127.0.0.1:5050
```

## License

MIT License — see [LICENSE](https://github.com/mrsandipmandal/google-drive-uploader/blob/master/LICENSE).

## Author

- **Sandip Mandal** — [GitHub](https://github.com/mrsandipmandal)
