# Google Drive Uploader (PHP · Python · Node.js)

[![Latest Version on Packagist](https://img.shields.io/packagist/v/open-php/google-drive-uploader.svg?style=flat-square)](https://packagist.org/packages/open-php/google-drive-uploader)
[![Total Downloads](https://img.shields.io/packagist/dt/open-php/google-drive-uploader.svg?style=flat-square)](https://packagist.org/packages/open-php/google-drive-uploader)
[![License](https://img.shields.io/packagist/l/open-php/google-drive-uploader.svg?style=flat-square)](https://packagist.org/packages/open-php/google-drive-uploader)
[![CI](https://github.com/mrsandipmandal/google-drive-uploader/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/mrsandipmandal/google-drive-uploader/actions/workflows/ci.yml)

A production-ready, self-healing Google Drive Uploader, Cloud Sync & Media Proxy library available for **PHP**, **Python**, and **Node.js / TypeScript**.

Upload images, videos, audio, PDFs, and documents **privately** to Google Drive, sync entire local server directories with zero downtime, and serve, optimize, or download files through your own clean domain URLs (e.g. `https://example.com/media/543255100246635.jpg?token=...`) **without exposing `drive.google.com` links**, without `.htaccess`, and with **0 bytes** of media stored on your web server.

---

## Multi-Language Packages

| Language | Package | Install Command | Documentation |
| :--- | :--- | :--- | :--- |
| **PHP (7.4+ / 8.x)** | `open-php/google-drive-uploader` | `composer require open-php/google-drive-uploader` | [Below](#php-usage) · [`src/GoogleDriveService.php`](src/GoogleDriveService.php) |
| **Python (3.9+)** | `open-google-drive-uploader` | `pip install open-google-drive-uploader` | [`packages/python/README.md`](packages/python/README.md) |
| **Node.js / TS (18+)** | `open-google-drive-uploader` | `npm install open-google-drive-uploader` | [`packages/node/README.md`](packages/node/README.md) |

---

## Latest Updates (v1.4.0)

- **Direct Client-to-Drive Upload (`createResumableUploadSession`)**: Generate a one-time Google Drive resumable upload session URI from your backend so browsers/mobile apps upload multi-GB files straight to Drive with **0 server bandwidth**.
- **On-the-Fly Image Watermarking (`watermarkText`)**: Add dynamic bottom-right text watermarks on `serveOptimizedImage()` / `prepare_optimized_image()` (GD, Imagick, Pillow, Sharp) with deterministic `ETag` caching.
- **Role-Based Sharing (`shareWithEmail` / `listPermissions` / `revokePermission`)**: Share files with specific users as `reader`, `commenter`, or `writer` and manage permissions.
- **Health Diagnostics (`checkHealth` & `open-gdrive doctor`)**: One-call check for credentials, OAuth2/Service Account status, Drive connectivity, `ffmpeg`, image drivers, and signing secret.
- **Universal MP4 Option (`ensureWebCompatibleVideo($path, 'mp4')`)**: Transcode videos to `H.264 + AAC +faststart` MP4 for iOS Safari alongside the default WebM (`VP8 + Opus`).

<details>
<summary>Previous Updates (v1.3.0)</summary>

- **Google Shared Drives (`setSharedDrive`)**: Full `supportsAllDrives` & `includeItemsFromAllDrives` support.
- **Optimized Image Caching (`setImageCacheDir`)**: Deterministic `ETag` (`304`), disk cache, and `X-Cache: HIT|MISS`.
- **Streaming HTTP ZIP Download (`serveZip` / `prepare_zip_download`)**: Stream multi-file `.zip` archives directly over HTTP.
- **Web-Standard Handler (`createWebMediaHandler`)**: Drop-in Next.js App Router / Hono / Bun handler.
- **Built-in CLI (`open-gdrive`)** & **Drive Push Webhooks (`watchFile` / `watchChanges` / `stopChannel`)**.

</details>

---

## Features

### Authentication & Reliability
- **Self-Healing OAuth2 Auth**: Automatically catches `401` errors, refreshes expired access tokens using `refresh_token`, and retries the operation. Shared `token.json` format works across PHP, Python, and Node.js.
- **Service Account Support (`"type": "service_account"`)**: Automatically detects Google Service Account JSON keys—no `token.json` or 7-day Testing-mode expiry, ideal for background workers, cron jobs, and production backends.
- **Metadata Caching**: Caches `getFileMetadata()` responses in memory (default 5 minutes, configurable via `setMetadataCacheTtl()`) so `<video>` seeking drops from ~300 ms API calls to `< 2 ms`.

### Upload, Sync & Migration
- **Auto-Create Nested Folders**: Automatically resolves or creates slash-separated paths such as `App/Media/2026`.
- **Resumable Large File Uploads + Progress Callback (`onProgress`)**: Automatically switches to chunked resumable uploads (`MediaFileUpload`) for files > 5 MB with real-time percentage callbacks.
- **MD5 Deduplication (`findByMd5`)**: Skip re-uploading identical files already stored in the target folder.
- **Upload from URL (`uploadFromUrl`)**: Stream remote HTTP/HTTPS URLs directly to Google Drive via a temporary file without manual download scripts.
- **Recursive Directory Sync (`syncDirectory`)**: Recursively upload a local directory tree (preserving subfolder structure) to Google Drive, with MD5 deduplication and optional `pruneVerified` to delete local files only after verifying remote MD5 matches.

### Media Proxy, Optimization & Delivery
- **Clean-URL Media Proxy (`serveFile`)**: Stream private or public Drive files from your own domain with `ETag` (`304 Not Modified`), `Cache-Control`, `inline` display, `?download=1` (`attachment`), and optional `blockDirectVisit` (`Sec-Fetch-Dest`) protection.
- **Hybrid Serving (`serveHybrid`)**: Serve from a local file path (with full `206 Range` and `ETag`) if it still exists on disk, and transparently fall back to streaming from Google Drive once pruned—enabling zero-downtime server-to-Drive migration.
- **Video & Audio Seeking (`HTTP 206 Partial Content`)**: Relays `Range` requests to Google Drive so `<video>` and `<audio>` play and seek smoothly across browsers.
- **Private Thumbnail Proxy (`serveThumbnail`)**: Proxies Drive's auto-generated thumbnails for videos, PDFs, and images via `?thumb=1` without exposing Google URLs.
- **On-the-Fly Image Optimization (`serveOptimizedImage`)**: Resize and transcode images to `webp`, `jpeg`, or `png` with custom width and quality (uses GD/Imagick in PHP, Pillow in Python, Sharp in Node.js) with graceful fallback to `serveFile()`.
- **Universal Web Video Conversion (`ensureWebCompatibleVideo`)**: Optional `ffmpeg` helper that converts HEVC/H.265, `.mov`, `.mkv`, or `.avi` uploads into browser-universal WebM (`VP8 + Opus`).

### Drive Management, Export & Security
- **Google Workspace Export (`exportFile`)**: Export Google Docs, Sheets, and Slides to PDF, DOCX, XLSX, CSV, or plain text.
- **Multi-File ZIP Download (`createZipFromDriveFiles`)**: Bundle multiple Drive files into a single local `.zip` archive with automatic duplicate-filename handling.
- **Soft Delete, Move, Search & Quota**: `trashFile()`, `restoreFile()`, `moveFile()`, `renameFile()`, `deleteFile()`, `listFilesPaginated()`, `searchFiles()`, and `getStorageQuota()`.
- **Defense-in-Depth (`AES-256-GCM` Hotlink Protection)**: 3-layer security with encrypted single-token URLs (`?token=...`), dynamic minute-based expiry, `Origin`/`Referer`/`Sec-Fetch-Site` validation, and optional IP/session binding.
- **1-Line Framework Auto-Wiring**: Built-in **Laravel** `GoogleDriveServiceProvider`, **Express** `createExpressMediaHandler()`, and **FastAPI** `create_fastapi_router()`.

---

## Live Demo Screenshots & Full Walkthrough

All three packages include an interactive demo showcasing **Doctor Health Check**, **Quota**, **Chunked & Direct Drive Upload**, **Drive Search**, **Video 206 Streaming**, **WebP + Watermark Optimization**, **Streaming ZIP Download**, **Role-Based Email Share**, and **403 AES-256-GCM Hotlink Protection**:

### PHP Demo (`examples/simple_upload.php`) — [Watch MP4](docs/screenshots/php-demo.mp4)

| Live Walkthrough (GIF) | UI Screenshot |
| :---: | :---: |
| ![PHP Live Demo Walkthrough](docs/screenshots/php-demo.gif) | ![PHP Google Drive Uploader Demo](docs/screenshots/php-demo.png) |

### Node.js Demo (`packages/node/demo_server.mjs`) — [Watch MP4](docs/screenshots/node-demo.mp4)

| Live Walkthrough (GIF) | UI Screenshot |
| :---: | :---: |
| ![Node.js Live Demo Walkthrough](docs/screenshots/node-demo.gif) | ![Node.js Google Drive Uploader Demo](docs/screenshots/node-demo.png) |

### Python Demo (`packages/python/demo_server.py`) — [Watch MP4](docs/screenshots/python-demo.mp4)

| Live Walkthrough (GIF) | UI Screenshot |
| :---: | :---: |
| ![Python Live Demo Walkthrough](docs/screenshots/python-demo.gif) | ![Python Google Drive Uploader Demo](docs/screenshots/python-demo.png) |

---

## Google Cloud Setup

1. Go to [Google Cloud Console](https://console.cloud.google.com/) and create a project.
2. Enable **Google Drive API**.
3. Choose an authentication mode:
   - **OAuth2 (User Drive)**: Go to **Credentials** → **Create Credentials** → **OAuth Client ID** (**Web Application**), add your callback URL (e.g. `http://localhost/callback.php`), and download `credentials.json`.
   - **Service Account (Server-to-Server / Production)**: Go to **Credentials** → **Create Credentials** → **Service Account**, create a JSON key, save it as `credentials.json`, and share your target Google Drive folder with the service account email.

> **Security:** Keep `credentials.json` and `token.json` outside your public web root and never commit them to Git. While an OAuth2 consent screen is in **Testing** mode, refresh tokens expire after 7 days; publish the app to **In Production** or use a **Service Account** for long-lived tokens.

---

## PHP Usage

### 1. Initialization (OAuth2 or Service Account)

```php
use Open\GoogleDrive\GoogleDriveService;

// OAuth2 mode
$drive = new GoogleDriveService(
    'path/to/credentials.json',
    'path/to/token.json',
    getenv('GDRIVE_SIGNING_SECRET')
);

if (!$drive->isServiceAccount() && !file_exists('path/to/token.json')) {
    $authUrl = $drive->getAuthUrl('http://localhost/callback.php');
    // Redirect user to $authUrl, then in callback:
    // $drive->authenticate($_GET['code'], 'http://localhost/callback.php');
}

// Service Account mode (auto-detected when credentials.json has "type": "service_account")
$saDrive = new GoogleDriveService('path/to/service-account.json');
```

### 2. Upload, Progress Callback, MD5 Deduplication & URL Upload

```php
// Upload privately ($makePublic = false) with real-time progress & MD5 deduplication
$file = $drive->uploadFile(
    '/path/to/video.mp4',
    'App/Videos',
    false,
    null,
    function (int $uploadedBytes, int $totalBytes, float $percent) {
        error_log("Upload progress: {$percent}%");
    },
    true // deduplicate by MD5
);
$fileId = $file->getId();

// Batch upload multiple files (creates folder only once)
$uploaded = $drive->uploadFiles(['/path/to/a.jpg', '/path/to/b.png'], 'App/Photos', false);

// Upload directly from a remote URL
$remoteFile = $drive->uploadFromUrl('https://example.com/report.pdf', 'App/Reports', false);
```

### 3. Recursive Directory Sync (Zero-Downtime Server Migration)

```php
// Sync an entire local directory tree to Drive, verify remote MD5, and optionally prune local copies
$result = $drive->syncDirectory(
    '/var/www/app/storage/uploads',
    'App/Backups/Uploads',
    true, // pruneVerified: delete local file only after remote MD5 matches
    function (string $localPath, $uploadedFile) {
        // Update your DB row with $uploadedFile->getId()
    }
);
// Returns: ['synced' => 42, 'pruned' => 42, 'failed' => []]
```

### 4. Hybrid Serving, Clean URLs & On-the-Fly Image Optimization

```php
// Hybrid serving: serves local file if present on disk, falls back to Google Drive if pruned
$drive->serveHybrid($driveFileId, '/var/www/app/storage/uploads/photo.jpg');

// Standard Drive proxy (supports HTTP 206 Range for video/audio seeking & ETag 304)
$drive->serveFile($fileId);

// Force download (Content-Disposition: attachment)
$drive->serveFile($fileId, true);

// Serve Drive's auto-generated thumbnail (for videos, PDFs, images)
$drive->serveThumbnail($fileId, 400);

// On-the-fly resize & WebP/JPEG/PNG transcoding (requires GD or Imagick; falls back to serveFile)
$drive->serveOptimizedImage($fileId, width: 800, quality: 80, format: 'webp');
```

### 5. Search, Pagination, Trash/Restore, Export, ZIP & Quota

```php
// Paginated folder listing
$page = $drive->listFilesPaginated('App/Videos', 20, $nextPageToken);

// Search files across Drive
$results = $drive->searchFiles("name contains 'invoice' and trashed = false", 20);

// Soft delete (move to Trash), restore, move, rename, or permanently delete
$drive->trashFile($fileId);
$drive->restoreFile($fileId);
$drive->moveFile($fileId, 'App/Archive/2026');
$drive->renameFile($fileId, 'intro-video.mp4');
$drive->deleteFile($fileId);

// Export Google Docs/Sheets/Slides (e.g., Google Doc -> PDF)
$pdfBytes = $drive->exportFile($googleDocId, 'application/pdf', '/tmp/doc.pdf');

// Bundle multiple Drive files into a single ZIP archive
$zipPath = $drive->createZipFromDriveFiles([$fileId1, $fileId2], '/tmp/bundle.zip');

// Check Drive storage quota
$quota = $drive->getStorageQuota(); // ['limit' => ..., 'usage' => ..., 'usageInDrive' => ...]
```

### 6. PHP API Reference

| Method | Description |
| :--- | :--- |
| `isServiceAccount(): bool` | Check whether loaded credentials use a Google Service Account |
| `getAuthUrl(string $redirectUri): string` | Generate Google OAuth2 login URL |
| `authenticate(string $code, string $redirectUri): array` | Exchange OAuth code and save `token.json` |
| `uploadFile($filePath, $folderName, $makePublic = true, $fileName = null, ?callable $onProgress = null, bool $deduplicate = false)` | Upload file (auto-resumable > 5 MB, optional progress & MD5 dedup) |
| `uploadFiles(array $filePaths, string $folderName, bool $makePublic = true): array` | Batch upload to a folder |
| `uploadFromUrl(string $url, string $folderName, bool $makePublic = true, ?string $fileName = null)` | Download remote URL and upload to Drive |
| `createResumableUploadSession(string $fileName, string $folderName, string $mimeType = 'application/octet-stream', ?string $origin = null): string` | Create a direct browser-to-Drive resumable upload URL |
| `syncDirectory(string $localDir, string $remoteFolder, bool $pruneVerified = false, ?callable $onFileSynced = null): array` | Recursively sync local directory to Drive with optional MD5-verified pruning |
| `findByMd5(string $filePath, ?string $folderName = null)` | Find existing non-trashed file matching local MD5 |
| `listFiles(string $folderName, int $pageSize = 50): array` | List files in a folder with metadata |
| `listFilesPaginated(string $folderName, int $pageSize = 50, ?string $pageToken = null): array` | Paginated listing returning `['files' => ..., 'nextPageToken' => ...]` |
| `searchFiles(string $query, int $pageSize = 20, ?string $pageToken = null): array` | Search files using Drive query syntax |
| `getStorageQuota(): array` | Return Drive storage `limit`, `usage`, `usageInDrive`, `usageInDriveTrash` |
| `renameFile(string $fileId, string $newName)` | Rename a file on Drive |
| `moveFile(string $fileId, string $targetFolderPath)` | Move a file to another Drive folder path |
| `trashFile(string $fileId)` / `restoreFile(string $fileId)` | Soft-delete to Trash or restore from Trash |
| `deleteFile(string $fileId): void` | Permanently delete a file |
| `setPublicPermissions(string $fileId): void` | Grant `anyone` read access |
| `shareWithEmail($fileId, $email, $role = 'reader', $sendNotificationEmail = false)` | Share file with a specific user (`reader` / `commenter` / `writer`) |
| `listPermissions(string $fileId): array` / `revokePermission(string $fileId, string $permissionId): void` | List or revoke file permissions |
| `checkHealth(): array` | Run diagnostics for auth, Drive connection, `ffmpeg`, and image drivers |
| `setSharedDrive(?string $driveId = null, bool $supportsAllDrives = true)` | Enable Shared Drives (Team Drives) & optionally scope to a `driveId` |
| `setMetadataCacheTtl(int $seconds): void` / `clearMetadataCache(?string $fileId = null): void` | Configure or clear in-memory metadata cache |
| `setImageCacheDir(?string $dir)` | Configure disk cache directory for `serveOptimizedImage()` |
| `getFileMetadata(string $fileId)` | Fetch `id, name, mimeType, size, md5Checksum, thumbnailLink, videoMediaMetadata` |
| `getFileStream(string $fileId, ?string $rangeHeader = null)` | Get PSR-7 stream via `alt=media` |
| `downloadFile(string $fileId, string $destPath): void` | Stream Drive file to local disk |
| `exportFile(string $fileId, string $exportMimeType, ?string $destPath = null): string` | Export Google Workspace Docs/Sheets/Slides to target MIME type |
| `createZipFromDriveFiles(array $fileIds, string $destZipPath): string` | Bundle multiple Drive files into a local ZIP archive |
| `serveZip(array $fileIds, string $zipFilename = 'archive.zip'): void` | Stream multiple Drive files directly as an HTTP ZIP download |
| `watchFile($fileId, $webhookUrl, ...)` / `watchChanges($webhookUrl, ...)` / `stopChannel($channelId, $resourceId)` | Subscribe to or stop Google Drive push webhook channels |
| `serveFile(string $fileId, bool $download = false, bool $blockDirectVisit = false): void` | Stream to HTTP client with `206 Range` & `ETag` |
| `serveHybrid(string $driveFileId, ?string $localPath = null, bool $download = false): void` | Serve from local disk if present, else stream from Drive |
| `serveThumbnail(string $fileId, int $width = 400): void` | Proxy Drive thumbnail to HTTP client |
| `serveOptimizedImage(string $fileId, int $width = 0, int $quality = 85, string $format = 'webp', ?string $watermarkText = null): void` | Resize/transcode image on-the-fly with optional watermark & `ETag` cache |
| `createSignedUrl($baseUrl, $publicId, $expiresInMinutes = 10, $bindKey = '')` | Build an `AES-256-GCM` encrypted `?token=...` URL |
| `verifyRequestAccess($publicId, $allowedDomains = [], $bindKey = '', $strictReferer = false)` | Enforce 3-layer hotlink + token verification |
| `ensureWebCompatibleVideo(string $filePath, string $targetFormat = 'webm'): string` | Convert non-web videos to WebM (`VP8+Opus`) or MP4 (`H.264+AAC +faststart`) |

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

1. **Layer 1 — Origin / Referer & `Sec-Fetch-Site` Guard:** Blocks `Sec-Fetch-Site: cross-site` and validates `Origin` / `Referer` against your `allowedDomains` allowlist (including subdomains). Optional `strictReferer = true` also blocks direct address-bar visits with an empty `Referer`.
2. **Layer 2 — Encrypted Single-Token (`AES-256-GCM`) with Dynamic Minute Expiry:** `createSignedUrl()` encrypts `{id, exp, b?}` using **AES-256-GCM** (random 12-byte IV + 16-byte auth tag) into a single opaque `?token=...` parameter—hiding the expiry timestamp and rejecting any tampering.
3. **Layer 3 — Optional Client Binding (`bindKey`) & Private Cache Headers:** Bind tokens to a client IP or session ID (`bindKey`) and automatically emit `Cache-Control: private, max-age=60`.

```php
// Generate URLs with dynamic expiry in minutes
$videoUrl = $drive->createSignedUrl('https://example.com/media/123.mp4', '123', 5);
$thumbUrl = $drive->createSignedUrl('https://example.com/media/123.mp4?thumb=1', '123', 5);

// In your serving route:
if (!$drive->verifyRequestAccess('123', ['example.com'])) {
    http_response_code(403);
    exit('403 Forbidden: Link expired or hotlink blocked.');
}
$drive->serveFile($fileId);
```

---

## Laravel Integration

This package includes auto-discovered `Open\GoogleDrive\Laravel\GoogleDriveServiceProvider`. Publish config or set `GDRIVE_CREDENTIALS_PATH`, `GDRIVE_TOKEN_PATH`, and `GDRIVE_SIGNING_SECRET` in `.env`, then inject `GoogleDriveService`:

```php
// routes/web.php
Route::get('/media/{publicId}.{ext}', [DriveController::class, 'serve'])->name('google.serve');

// app/Http/Controllers/DriveController.php
public function serve(Request $request, string $publicId, GoogleDriveService $drive)
{
    $record = MediaFile::where('public_id', $publicId)->firstOrFail();

    if ($request->boolean('thumb')) {
        $drive->serveThumbnail($record->drive_file_id, 400);
        return response('', 200);
    }

    $drive->serveHybrid($record->drive_file_id, $record->local_path, $request->boolean('download'));
    return response('', 200);
}
```

---

## CLI Usage (`open-gdrive`)

Run diagnostics, check quota, upload files, or sync folders from the terminal or cron jobs:

```bash
export GDRIVE_CREDENTIALS_PATH=/path/to/credentials.json
export GDRIVE_TOKEN_PATH=/path/to/token.json

./vendor/bin/open-gdrive doctor
./vendor/bin/open-gdrive quota
./vendor/bin/open-gdrive upload ./video.mp4 App/Videos
./vendor/bin/open-gdrive sync ./storage/uploads App/Backups --prune
./vendor/bin/open-gdrive search "name contains 'report' and trashed = false"
```

---

## Running Tests

```bash
# PHP
composer validate --strict && ./vendor/bin/phpunit

# Python
cd packages/python && pytest

# Node.js
cd packages/node && npm run typecheck && npm test && npm run build
```

## License

This project is licensed under the MIT License. See [LICENSE](LICENSE) for details.

## Author

- **Sandip Mandal** — [GitHub](https://github.com/mrsandipmandal)
