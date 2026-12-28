# open-google-drive-uploader (Node.js / TypeScript)

[![npm version](https://img.shields.io/npm/v/open-google-drive-uploader.svg?style=flat-square)](https://www.npmjs.com/package/open-google-drive-uploader)
[![npm downloads](https://img.shields.io/npm/dw/open-google-drive-uploader.svg?style=flat-square)](https://www.npmjs.com/package/open-google-drive-uploader)
[![CI](https://github.com/mrsandipmandal/google-drive-uploader/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/mrsandipmandal/google-drive-uploader/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg?style=flat-square)](https://github.com/mrsandipmandal/google-drive-uploader/blob/master/LICENSE)

A production-ready, self-healing Google Drive Uploader, Cloud Sync & Media Proxy for **Node.js (18+)** and **TypeScript** — part of the multi-language [Google Drive Uploader](https://github.com/mrsandipmandal/google-drive-uploader) suite (**PHP**, **Python**, **Node.js** with shared `token.json` compatibility).

Upload images, videos, audio, PDFs, and documents **privately** to Google Drive, sync entire local server directories with zero downtime, and serve, optimize, or download files through your own clean domain URLs (e.g. `https://example.com/media/543255100246635.jpg?token=...`) **without exposing `drive.google.com` links** and with **0 bytes** of media stored on your server.

---

## Installation

```bash
npm install open-google-drive-uploader

# Optional peer dependency for on-the-fly WebP/JPEG/PNG resizing:
npm install sharp
```

---

## Latest Updates (v1.4.0)

- **Direct Client-to-Drive Upload (`createResumableUploadSession`)**: Generate a one-time Google Drive resumable upload URL so browsers/mobile apps upload multi-GB files straight to Drive with **0 server bandwidth**.
- **On-the-Fly Image Watermarking (`watermarkText`)**: Composite SVG text watermarks in `serveOptimizedImage()` (with `sharp`) plus deterministic `ETag` caching.
- **Role-Based Sharing (`shareWithEmail` / `listPermissions` / `revokePermission`)**: Share files with specific users as `reader`, `commenter`, or `writer` and manage permissions.
- **Health Diagnostics (`checkHealth` & `npx open-gdrive doctor`)**: Verify credentials, auth mode, Drive connectivity, `ffmpeg`, `sharp`, and signing secret.
- **Universal MP4 Option (`ensureWebCompatibleVideo(filePath, 'mp4')`)**: Transcode videos to `H.264 + AAC +faststart` MP4 for iOS Safari alongside the default WebM (`VP8 + Opus`).

<details>
<summary>Previous Updates (v1.3.0)</summary>

- **Google Shared Drives (`setSharedDrive`)**: Full `supportsAllDrives` & `includeItemsFromAllDrives` support.
- **Optimized Image Caching (`setImageCacheDir`)**: Deterministic `ETag` (`304`), memory/disk cache, and `X-Cache: HIT|MISS`.
- **Web-Standard Handler (`createWebMediaHandler`)**: Drop-in Web `Request`/`Response` handler for **Next.js App Router**, **Hono**, and **Bun**.
- **Streaming HTTP ZIP Download (`serveZip`)**: In-memory PKZIP streaming over HTTP.
- **Built-in CLI (`open-gdrive`)** & **Drive Push Webhooks (`watchFile` / `watchChanges` / `stopChannel`)**.

</details>

---

## Features

### Authentication & Performance
- **Self-Healing OAuth2 Auth**: Automatically catches `401` errors, refreshes expired access tokens using `refresh_token`, and retries — compatible with PHP & Python `token.json`.
- **Service Account Support (`"type": "service_account"`)**: Automatically detects Google Service Account JSON keys—no `token.json` or 7-day Testing-mode expiry.
- **Full TypeScript Support**: Ships with `ESM`, `CJS`, and `.d.ts` type definitions.
- **Metadata Caching**: In-memory TTL cache (default 5 minutes, `setMetadataCacheTtl()`) speeds up `<video>` Range seeks from ~300 ms to `< 2 ms`.

### Upload, Sync & Migration
- **Auto-Create Nested Folders**: Automatically resolves or creates slash-separated paths such as `App/Media/2026`.
- **Progress Callback (`onProgress`) & MD5 Deduplication (`findByMd5`)**: Stream uploads with real-time progress reporting and skip duplicate files by MD5 checksum.
- **Upload from URL (`uploadFromUrl`)**: Fetch any remote HTTP/HTTPS URL and upload it straight to Google Drive.
- **Recursive Directory Sync (`syncDirectory`)**: Recursively sync local directories (preserving folder hierarchy) with MD5 deduplication and optional `pruneVerified` local cleanup.

### Media Proxy, Optimization & Delivery
- **Clean-URL Media Proxy (`serveFile`)**: Stream private or public Drive files from your own domain with `ETag` (`304 Not Modified`), `Cache-Control`, `inline` display, `?download=1` (`attachment`), and optional `blockDirectVisit` (`Sec-Fetch-Dest`) protection.
- **Hybrid Serving (`serveHybrid`)**: Serve from a local file path (with `206 Range` and `ETag`) if present on disk, and transparently fall back to `serveFile()` on Google Drive once pruned.
- **Video & Audio Seeking (`HTTP 206 Partial Content`)**: Relays `Range` requests to Google Drive so `<video>` and `<audio>` play and seek smoothly across browsers.
- **Private Thumbnail Proxy (`serveThumbnail`)**: Proxies Drive's auto-generated thumbnails for videos, PDFs, and images via `?thumb=1`.
- **On-the-Fly Image Optimization (`serveOptimizedImage`)**: Resize and transcode images to `webp`, `jpeg`, or `png` using optional `sharp` (with graceful fallback to `serveFile()`).
- **Universal Web Video Conversion (`ensureWebCompatibleVideo`)**: Optional `ffmpeg` helper that converts HEVC/H.265, `.mov`, `.mkv`, or `.avi` uploads into browser-universal WebM (`VP8 + Opus`).

### Drive Management, Export & Security
- **Google Workspace Export (`exportFile`)**: Export Google Docs, Sheets, and Slides to PDF, DOCX, XLSX, CSV, or plain text as a `Buffer` (and optionally save to disk).
- **Multi-File ZIP Download (`createZipFromDriveFiles`)**: Bundle multiple Drive files into a local `.zip` archive using built-in `node:zlib` (zero extra dependencies).
- **Soft Delete, Move, Search & Quota**: `trashFile()`, `restoreFile()`, `moveFile()`, `renameFile()`, `deleteFile()`, `listFilesPaginated()`, `searchFiles()`, and `getStorageQuota()`.
- **AES-256-GCM Encrypted Single-Token URLs & Hotlink Protection**: `createSignedUrl()` and `verifyRequestAccess()` with dynamic minute-based expiry.
- **1-Line Express Auto-Wiring**: `createExpressMediaHandler()` mounts a complete signed media & thumbnail proxy endpoint in one line.

---

## Live Demo & Full Feature Walkthrough — [Watch MP4](https://raw.githubusercontent.com/mrsandipmandal/google-drive-uploader/master/docs/screenshots/node-demo.mp4)

| Live Walkthrough (GIF) | UI Screenshot |
| :---: | :---: |
| ![Node.js Live Demo Walkthrough](https://raw.githubusercontent.com/mrsandipmandal/google-drive-uploader/master/docs/screenshots/node-demo.gif) | ![Node.js Google Drive Uploader Demo](https://raw.githubusercontent.com/mrsandipmandal/google-drive-uploader/master/docs/screenshots/node-demo.png) |

---

## Google Cloud Setup

1. Go to [Google Cloud Console](https://console.cloud.google.com/) and create a project.
2. Enable **Google Drive API**.
3. Choose an auth method:
   - **OAuth2**: **Credentials** → **Create Credentials** → **OAuth Client ID** (**Web Application**), add your callback URL (e.g. `http://localhost:3000/callback`), and save `credentials.json`.
   - **Service Account**: **Credentials** → **Create Credentials** → **Service Account**, download the JSON key as `credentials.json`, and share your Drive folder with the service account email.

> **Security:** Keep `credentials.json` and `token.json` outside your public directory and never commit them to Git. While an OAuth2 consent screen is in **Testing** mode, refresh tokens expire after 7 days; publish the app to **In Production** or use a **Service Account** for long-lived tokens.

---

## Quick Start

### 1. Initialization (OAuth2 or Service Account)

```ts
import { GoogleDriveService } from 'open-google-drive-uploader';

const drive = new GoogleDriveService(
  'path/to/credentials.json',
  'path/to/token.json',
  process.env.GDRIVE_SIGNING_SECRET
);

// First-time OAuth2 auth (not needed for Service Account JSON):
const authUrl = drive.getAuthUrl('http://localhost:3000/callback');
// In callback:
await drive.authenticate(code, 'http://localhost:3000/callback');
```

### 2. Upload, Progress, Sync & URL Upload

```ts
// Upload privately with progress callback & MD5 deduplication
const file = await drive.uploadFile('/path/to/video.mp4', 'App/Videos', false, undefined, {
  deduplicate: true,
  onProgress: (uploaded, total, percent) => console.log(`Upload: ${percent.toFixed(1)}%`),
});
const fileId = file.id!;

// Batch upload multiple files
const uploaded = await drive.uploadFiles(['/path/to/a.jpg', '/path/to/b.png'], 'App/Photos', false);

// Upload directly from a remote URL
const remoteFile = await drive.uploadFromUrl('https://example.com/report.pdf', 'App/Reports', false);

// Recursively sync a local directory to Drive & prune verified files
const syncReport = await drive.syncDirectory('/var/app/uploads', 'App/Backups/Uploads', {
  pruneVerified: true,
  onFileSynced: (localPath, driveFile) => console.log('Synced:', localPath, driveFile.id),
});
```

### 3. Manage, Search, Export, ZIP & Quota

```ts
// Paginated listing & search
const page = await drive.listFilesPaginated('App/Videos', 20);
const matches = await drive.searchFiles("name contains 'invoice' and trashed = false", 20);

// Trash, restore, move, rename, or permanently delete
await drive.trashFile(fileId);
await drive.restoreFile(fileId);
await drive.moveFile(fileId, 'App/Archive/2026');
await drive.renameFile(fileId, 'intro-video.mp4');
await drive.deleteFile(fileId);

// Export Google Workspace file (Doc -> PDF)
const pdfBuffer = await drive.exportFile(googleDocId, 'application/pdf', '/tmp/doc.pdf');

// Bundle multiple Drive files into a local ZIP archive
const zipPath = await drive.createZipFromDriveFiles([fileId1, fileId2], '/tmp/bundle.zip');

// Check storage quota
const quota = await drive.getStorageQuota();
```

### 4. 1-Line Express Handler & Custom Media Proxy

```ts
import express from 'express';
import { GoogleDriveService, createExpressMediaHandler } from 'open-google-drive-uploader';

const app = express();
const drive = new GoogleDriveService(
  'credentials.json',
  'token.json',
  process.env.GDRIVE_SIGNING_SECRET
);

// Option A: 1-Line Express media proxy with signed URL & hotlink protection
app.get(
  '/media/:id.:ext',
  createExpressMediaHandler(drive, (req) => lookupDriveId(req.params.id), {
    requireSignedUrl: true,
    allowedDomains: ['example.com', 'localhost'],
  })
);

// Option B: Custom route with hybrid serving & on-the-fly image optimization
app.get('/cdn/:id.:ext', async (req, res) => {
  if (!drive.verifyRequestAccess(req.params.id, req, { allowedDomains: ['example.com', 'localhost'] })) {
    res.status(403).send('403 Forbidden: Link expired or hotlink blocked.');
    return;
  }

  const { fileId, localPath } = lookupRecord(req.params.id);
  if (req.query.thumb === '1') {
    await drive.serveThumbnail(fileId, res, 400);
    return;
  }
  if (req.query.w) {
    await drive.serveOptimizedImage(fileId, res, {
      width: Number(req.query.w),
      quality: 80,
      format: 'webp',
    });
    return;
  }

  await drive.serveHybrid(fileId, localPath, req, res, {
    download: req.query.download === '1',
  });
});
```

### 5. Next.js App Router / Hono / Bun (`createWebMediaHandler`)

```ts
// app/api/media/[id]/route.ts
import { GoogleDriveService, createWebMediaHandler } from 'open-google-drive-uploader';

const drive = new GoogleDriveService('credentials.json', 'token.json', process.env.GDRIVE_SIGNING_SECRET);

export const GET = createWebMediaHandler(drive, async (req, ctx) => {
  const params = await ctx?.params;
  return lookupDriveId(params?.id ?? '');
}, {
  requireSignedUrl: true,
  allowedDomains: ['example.com', 'localhost'],
});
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
   Blocks `Sec-Fetch-Site: cross-site` and any `Origin` / `Referer` not matching your `allowedDomains` allowlist (including subdomains). Optional `strictReferer: true` also blocks empty `Referer` requests.
2. **Layer 2 — Encrypted Single-Token (`AES-256-GCM`) with Dynamic Minute Expiry**:
   `createSignedUrl(baseUrl, publicId, expiresInMinutes, bindKey)` encrypts `{ id, exp, b? }` with a random 12-byte IV and 16-byte GCM auth tag into a single opaque `?token=...` parameter.
3. **Layer 3 — Optional Client Binding (`bindKey`) & Private Cache Headers**:
   Bind tokens to a client IP or session ID (`bindKey`) to prevent link sharing across devices. Signed responses automatically send `Cache-Control: private, max-age=60`.

```ts
const signedUrl = drive.createSignedUrl('https://example.com/media/123.mp4', '123', 10);
const isAllowed = drive.verifyRequestAccess('123', req, { allowedDomains: ['example.com'] });
```

---

## API Reference

| Method | Description |
| :--- | :--- |
| `getAuthUrl(redirectUri)` | Generate Google OAuth2 login URL |
| `authenticate(code, redirectUri)` | Exchange OAuth code and save `token.json` |
| `uploadFile(filePath, folderName, makePublic?, fileName?, options?)` | Upload file with optional `onProgress` & `deduplicate` |
| `uploadFiles(filePaths, folderName, makePublic?)` | Batch upload to a folder |
| `uploadFromUrl(url, folderName, makePublic?, fileName?)` | Download remote URL and upload to Drive |
| `createResumableUploadSession(fileName, folderName, mimeType?, origin?)` | Create a direct browser-to-Drive resumable upload URL |
| `syncDirectory(localDir, remoteFolder, options?)` | Recursively sync local directory to Drive with optional `pruneVerified` |
| `findByMd5(filePath, folderName?)` | Find existing file matching local MD5 |
| `listFiles(folderName, pageSize?)` | List files in a folder with metadata |
| `listFilesPaginated(folderName, pageSize?, pageToken?)` | Paginated listing with `nextPageToken` |
| `searchFiles(query, pageSize?, pageToken?)` | Search Drive files using Drive query syntax |
| `getStorageQuota()` | Return Drive storage `limit`, `usage`, `usageInDrive`, `usageInDriveTrash` |
| `renameFile(fileId, newName)` | Rename a file on Drive |
| `moveFile(fileId, targetFolderPath)` | Move file to another Drive folder path |
| `trashFile(fileId)` / `restoreFile(fileId)` | Soft-delete to Trash or restore from Trash |
| `deleteFile(fileId)` | Permanently delete a file |
| `setPublicPermissions(fileId)` | Grant `anyone` read access |
| `shareWithEmail(fileId, email, role?, sendNotificationEmail?)` | Share file with a specific user (`reader` / `commenter` / `writer`) |
| `listPermissions(fileId)` / `revokePermission(fileId, permissionId)` | List or revoke file permissions |
| `checkHealth()` | Run diagnostics for auth, Drive connection, `ffmpeg`, and `sharp` |
| `setSharedDrive(driveId?, supportsAllDrives?)` | Enable Shared Drives (Team Drives) & optionally scope to a `driveId` |
| `setMetadataCacheTtl(seconds)` / `clearMetadataCache(fileId?)` | Configure or clear in-memory metadata cache |
| `setImageCacheDir(dir)` | Configure disk cache directory for `serveOptimizedImage()` |
| `getFileMetadata(fileId)` | Fetch `id, name, mimeType, size, md5Checksum, thumbnailLink, videoMediaMetadata` |
| `getFileStream(fileId, rangeHeader?)` | Get Node `Readable` stream via `alt=media` |
| `downloadFile(fileId, destPath)` | Stream Drive file to local disk |
| `exportFile(fileId, exportMimeType, destPath?)` | Export Google Workspace Docs/Sheets/Slides to target MIME type |
| `createZipFromDriveFiles(fileIds, destZipPath)` | Bundle multiple Drive files into a local ZIP archive |
| `serveZip(fileIds, res, zipFilename?)` | Stream multiple Drive files directly as an HTTP ZIP download |
| `watchFile(fileId, webhookUrl, ...)` / `watchChanges(webhookUrl, ...)` / `stopChannel(channelId, resourceId)` | Subscribe to or stop Google Drive push webhook channels |
| `createWebMediaHandler(drive, lookupFileId, options?)` | Web `Request`/`Response` handler for Next.js App Router / Hono / Bun |
| `serveFile(fileId, req, res, options?)` | Stream to HTTP client with `206 Range` & `ETag` |
| `serveHybrid(driveFileId, localPath, req, res, options?)` | Serve from local disk if present, else fall back to Drive |
| `serveThumbnail(fileId, res, width?)` | Proxy Drive thumbnail to HTTP client |
| `serveOptimizedImage(fileId, res, options?)` | Resize/transcode image via `sharp` (`webp`/`jpeg`/`png`) with optional `watermarkText` & `ETag` cache |
| `createSignedUrl(baseUrl, publicId, expiresInMinutes?, bindKey?)` | Build an `AES-256-GCM` encrypted `?token=...` URL |
| `verifyRequestAccess(publicId, req, options?)` | Enforce 3-layer hotlink + token verification |
| `ensureWebCompatibleVideo(filePath, targetFormat?)` | Convert non-web videos to WebM (`VP8+Opus`) or MP4 (`H.264+AAC +faststart`) |
| `createExpressMediaHandler(drive, lookupFileId, options?)` | 1-line Express middleware factory |

---

## CLI Usage (`open-gdrive`)

```bash
export GDRIVE_CREDENTIALS_PATH=/path/to/credentials.json
export GDRIVE_TOKEN_PATH=/path/to/token.json

npx open-gdrive doctor
npx open-gdrive quota
npx open-gdrive upload ./video.mp4 App/Videos
npx open-gdrive sync ./uploads App/Backups --prune
npx open-gdrive search "name contains 'report' and trashed = false"
```

---

## Demo & Tests

```bash
npm run typecheck
npm test
npm run build
node demo_server.mjs   # http://127.0.0.1:3030
```

## License

MIT License — see [LICENSE](https://github.com/mrsandipmandal/google-drive-uploader/blob/master/LICENSE).

## Author

- **Sandip Mandal** — [GitHub](https://github.com/mrsandipmandal)
