# Google Drive Uploader (PHP · Python · Node.js)

[![Latest Version on Packagist](https://img.shields.io/packagist/v/open-php/google-drive-uploader.svg?style=flat-square)](https://packagist.org/packages/open-php/google-drive-uploader)
[![Total Downloads](https://img.shields.io/packagist/dt/open-php/google-drive-uploader.svg?style=flat-square)](https://packagist.org/packages/open-php/google-drive-uploader)
[![License](https://img.shields.io/packagist/l/open-php/google-drive-uploader.svg?style=flat-square)](https://packagist.org/packages/open-php/google-drive-uploader)
[![CI](https://github.com/mrsandipmandal/google-drive-uploader/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/mrsandipmandal/google-drive-uploader/actions/workflows/ci.yml)

A production-ready, self-healing Google Drive Uploader & Media Proxy library available for **PHP**, **Python**, and **Node.js / TypeScript**.

Upload images, videos, audio, PDFs, and documents **privately** to Google Drive, and serve or download them through your own clean domain URLs (e.g. `https://example.com/image/543255100246635.jpg`) **without exposing `drive.google.com` links**, without `.htaccess`, and with **0 bytes** of media stored on your web server.

---

## Multi-Language Packages

| Language | Package | Install Command | Source |
| :--- | :--- | :--- | :--- |
| **PHP (7.4+ / 8.x)** | `open-php/google-drive-uploader` | `composer require open-php/google-drive-uploader` | [`src/GoogleDriveService.php`](src/GoogleDriveService.php) |
| **Python (3.9+)** | `open-google-drive-uploader` | `pip install open-google-drive-uploader` | [`packages/python`](packages/python) |
| **Node.js / TS (18+)** | `open-gdrive-uploader` | `npm install open-gdrive-uploader` | [`packages/node`](packages/node) |

---

## Features

- **Self-Healing OAuth2 Auth**: Automatically catches `401` errors, refreshes expired access tokens using `refresh_token`, and retries the operation.
- **Auto-Create Nested Folders**: Automatically resolves or creates slash-separated paths such as `App/Media/2026`.
- **Resumable Large File Uploads**: Automatically switches to chunked resumable uploads (`MediaFileUpload`) for files > 5 MB so large videos never exhaust server memory.
- **Clean-URL Media Proxy (`serveFile`)**: Stream private or public Drive files from your own domain with `ETag` (`304 Not Modified`), `Cache-Control`, `inline` display, or `?download=1` (`attachment`), plus optional `blockDirectVisit` (`Sec-Fetch-Dest`) protection.
- **Video & Audio Seeking (`HTTP 206 Partial Content`)**: Relays `Range` requests to Google Drive so `<video>` and `<audio>` play and seek smoothly across browsers.
- **Private Thumbnail Proxy (`serveThumbnail`)**: Proxies Drive's auto-generated thumbnails for videos, PDFs, and images via `?thumb=1` without exposing Google URLs.
- **Universal Web Video Conversion (`ensureWebCompatibleVideo`)**: Optional `ffmpeg` helper that converts HEVC/H.265, `.mov`, `.mkv`, or `.avi` uploads into browser-universal WebM (`VP8 + Opus`).
- **Signed Expiring URLs (`HMAC-SHA256`)**: `signUrl()` and `verifySignature()` helpers to prevent hotlinking.
- **Folder Listing & File Management**: `listFiles()`, `renameFile()`, `deleteFile()`, `setPublicPermissions()`, `downloadFile()`.

---

## Live Demo Screenshots

All three packages include an interactive demo showcasing chunked uploads, masked URLs, video playback with thumbnails, audio players, PDF thumbnail/viewer, rename, make public, and delete:

### PHP Demo (`examples/simple_upload.php`)
![PHP Google Drive Uploader Demo](docs/screenshots/php-demo.png)

### Node.js Demo (`packages/node/demo_server.mjs`)
![Node.js Google Drive Uploader Demo](docs/screenshots/node-demo.png)

### Python Demo (`packages/python/demo_server.py`)
![Python Google Drive Uploader Demo](docs/screenshots/python-demo.png)

---

## Google Cloud Setup

1. Go to [Google Cloud Console](https://console.cloud.google.com/) and create a project.
2. Enable **Google Drive API**.
3. Go to **Credentials** → **Create Credentials** → **OAuth Client ID** (**Web Application**).
4. Add your exact callback URL to **Authorized redirect URIs** (e.g. `http://localhost/callback.php`).
5. Download the JSON and save it as `credentials.json`.

> **Security:** Keep `credentials.json` and `token.json` outside your public web root and never commit them to Git. While your OAuth consent screen is in **Testing** mode, refresh tokens expire after 7 days; publish the app to **In Production** for long-lived tokens.

---

## PHP Usage

### 1. Initialization & First-Time Auth

```php
use Open\GoogleDrive\GoogleDriveService;

$drive = new GoogleDriveService('path/to/credentials.json', 'path/to/token.json');

if (!file_exists('path/to/token.json')) {
    $authUrl = $drive->getAuthUrl('http://localhost/callback.php');
    // Redirect user to $authUrl, then in callback:
    // $drive->authenticate($_GET['code'], 'http://localhost/callback.php');
}
```

### 2. Upload, Manage & Download

```php
// Upload privately ($makePublic = false) — only your server can read it
$file = $drive->uploadFile('/path/to/video.mp4', 'App/Videos', false);
$fileId = $file->getId();

// Batch upload multiple files (creates folder only once)
$uploaded = $drive->uploadFiles(['/path/to/a.jpg', '/path/to/b.png'], 'App/Photos', false);

// List files in a folder
$files = $drive->listFiles('App/Videos', 20);

// Rename, make public, download, or delete
$drive->renameFile($fileId, 'intro-video.mp4');
$drive->setPublicPermissions($fileId);
$drive->downloadFile($fileId, '/path/to/local/video.mp4');
$drive->deleteFile($fileId);
```

### 3. Serve Clean URLs Without Exposing Drive Links

Works in any PHP file via `PATH_INFO` (zero `.htaccess` needed) or inside a Laravel/framework route:

```php
// Display inline (supports HTTP 206 Range for video/audio seeking & ETag 304)
$drive->serveFile($fileId);

// Force download (Content-Disposition: attachment)
$drive->serveFile($fileId, true);

// Serve Drive's auto-generated thumbnail (for videos, PDFs, images)
$drive->serveThumbnail($fileId, 400);

// Generate & verify expiring signed URLs (HMAC-SHA256)
$signed = GoogleDriveService::signUrl($publicId, 'your-app-secret', 3600);
$isValid = GoogleDriveService::verifySignature($publicId, $signed['expires'], $signed['sig'], 'your-app-secret');
```

### 4. PHP API Reference

| Method | Description |
| :--- | :--- |
| `getAuthUrl(string $redirectUri): string` | Generate Google OAuth2 login URL |
| `authenticate(string $code, string $redirectUri): array` | Exchange OAuth code and save `token.json` |
| `uploadFile(string $filePath, string $folderName, bool $makePublic = true, ?string $fileName = null)` | Upload file (auto-resumable for > 5 MB) |
| `uploadFiles(array $filePaths, string $folderName, bool $makePublic = true): array` | Batch upload to a folder |
| `listFiles(string $folderName, int $pageSize = 50): array` | List files in a folder with metadata |
| `renameFile(string $fileId, string $newName)` | Rename a file on Drive |
| `deleteFile(string $fileId): void` | Permanently delete a file |
| `setPublicPermissions(string $fileId): void` | Grant `anyone` read access |
| `getFileMetadata(string $fileId)` | Fetch `id, name, mimeType, size, md5Checksum, thumbnailLink, videoMediaMetadata` |
| `getFileStream(string $fileId, ?string $rangeHeader = null)` | Get PSR-7 stream via `alt=media` |
| `downloadFile(string $fileId, string $destPath): void` | Stream Drive file to local disk |
| `serveFile(string $fileId, bool $download = false, bool $blockDirectVisit = false): void` | Stream to HTTP client with `206 Range` & `ETag` |
| `serveThumbnail(string $fileId, int $width = 400): void` | Proxy Drive thumbnail to HTTP client |
| `getEmbedLink / getPreviewLink / getThumbnailLink` | Generate direct Google Drive URLs (public files) |
| `signUrl()` / `verifySignature()` | Create & verify HMAC-SHA256 expiring signatures (with optional `bindKey`) |
| `createSignedUrl($baseUrl, $publicId, $expiresInMinutes = 10, $bindKey = '')` | Build a signed URL with dynamic expiry in minutes |
| `verifyHotlinkAndSignature(...)` / `verifyRequestAccess(...)` | Enforce 3-layer hotlink protection (`Sec-Fetch-Site`, `Origin`/`Referer`, HMAC + expiry) |
| `ensureWebCompatibleVideo(string $filePath): string` | Convert HEVC/MOV/MKV to WebM (`VP8+Opus`) if `ffmpeg` is installed |

---

## Defense-in-Depth (3 Security Layers) & Hotlink Protection

To prevent third-party websites from embedding your media URLs, stop link sharing, and ensure private files stay protected, all three packages (**PHP**, **Python**, **Node.js**) implement a 3-layer security model with **dynamic minute-based expiration**:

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

### How Each Layer Works

1. **Layer 1 — Origin / Referer & `Sec-Fetch-Site` Guard:**
   - Blocks requests where `Sec-Fetch-Site` is `cross-site` (for example, `<img src="https://yoursite.com/image/123.jpg">` embedded on an external site).
   - Validates `Origin` / `Referer` against your `allowedDomains` allowlist (including subdomains).
   - Supports optional `strictReferer = true` to also block direct address-bar requests with an empty `Referer`.

2. **Layer 2 — Encrypted Single-Token (`AES-256-GCM`) with Dynamic Minute Expiry:**
   - Configure your `signingSecret` once via constructor or `GDRIVE_SIGNING_SECRET` environment variable.
   - `createSignedUrl()` encrypts `{id, exp, b?}` using **AES-256-GCM** (random 12-byte IV + 16-byte auth tag) into a single opaque `?token=...` parameter—so the expiry timestamp is hidden and any tampering fails decryption.
   - Pass `$expiresInMinutes` dynamically per asset (e.g., `5` min for private videos, `15` min for dashboard images, `60` min for PDFs).

3. **Layer 3 — Optional Client Binding (`bindKey`) & Private Cache Headers:**
   - Optionally bind signatures to the user's IP address or session ID (`$bindKey`) so a copied link cannot be used from another device or server.
   - Signed responses automatically send `Cache-Control: private, max-age=60` so shared CDNs/proxies never cache private signed media for unauthorized users.

### Example (PHP)

```php
$drive = new GoogleDriveService(
    'path/to/credentials.json',
    'path/to/token.json',
    getenv('GDRIVE_SIGNING_SECRET')
);

// Generate URLs with dynamic expiry in minutes (e.g., 5 minutes for video, 15 for image)
$videoUrl = $drive->createSignedUrl('https://example.com/image/123.mp4', '123', 5);
$thumbUrl = $drive->createSignedUrl('https://example.com/image/123.mp4?thumb=1', '123', 5);

// In your serving route:
if (!$drive->verifyRequestAccess('123', ['example.com'])) {
    http_response_code(403);
    exit('403 Forbidden: Link expired or hotlink blocked.');
}
$drive->serveFile($fileId);
```

---

## Laravel Integration

```php
// routes/web.php
Route::post('/upload', [DriveController::class, 'upload'])->name('google.upload');
Route::get('/google/callback', [DriveController::class, 'callback'])->name('google.callback');
Route::get('/media/{publicId}.{ext}', [DriveController::class, 'serve'])->name('google.serve');
```

```php
// app/Http/Controllers/DriveController.php
public function serve(Request $request, string $publicId)
{
    $fileId = MediaFile::where('public_id', $publicId)->valueOrFail('drive_file_id');
    $drive = $this->getDriveService();

    if ($request->boolean('thumb')) {
        $drive->serveThumbnail($fileId, 400);
        return response('', 200);
    }

    $drive->serveFile($fileId, $request->boolean('download'));
    return response('', 200);
}
```

---

## Python & Node.js Quick Start

- **Python (`open-google-drive-uploader`):** See [`packages/python/README.md`](packages/python/README.md) for FastAPI / Flask `prepare_serve()` & `prepare_thumbnail()` examples.
- **Node.js / TypeScript (`open-gdrive-uploader`):** See [`packages/node/README.md`](packages/node/README.md) for Express / Next.js `serveFile()` & `serveThumbnail()` examples.

---

## Running Tests

```bash
# PHP
./vendor/bin/phpunit

# Python
cd packages/python && pytest

# Node.js
cd packages/node && npm test && npm run build
```

## License

This project is licensed under the MIT License. See [LICENSE](LICENSE) for details.

## Author

- **Sandip Mandal** — [GitHub](https://github.com/mrsandipmandal)
