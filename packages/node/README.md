# open-gdrive-uploader (Node.js / TypeScript)

A robust, self-healing Google Drive Uploader & Media Proxy for Node.js (18+) and TypeScript with OAuth2 auto-refresh, nested folder creation, `alt=media` streaming, `HTTP 206 Range` video/audio playback, proxied thumbnails, and `serveFile()` for **Express**, **Fastify**, and **Next.js**.

## Installation

```bash
npm install open-gdrive-uploader
```

## Features

- Self-healing OAuth2 (`getAuthUrl`, `authenticate`, auto-refresh + 401 retry) — compatible with PHP/Python `token.json`
- Full TypeScript types (`ESM` + `CJS` + `.d.ts`)
- Nested folder auto-creation (`getOrCreateFolderPath`)
- Upload, batch upload, list, rename, make public, delete, and download
- `serveFile()` with `HTTP 206 Range` seeking, `ETag` (`304`), `inline`/`attachment`, and `blockDirectVisit`
- `serveThumbnail()` to proxy Drive thumbnails for private videos, PDFs, and images
- `signUrl()` / `verifySignature()` (HMAC-SHA256) and `ensureWebCompatibleVideo()` (`ffmpeg` WebM conversion)

## Quick Start (Express)

```ts
import express from 'express';
import { GoogleDriveService } from 'open-gdrive-uploader';

const app = express();
const drive = new GoogleDriveService('credentials.json', 'token.json');

app.get('/media/:id.:ext', async (req, res) => {
  const fileId = lookupDriveId(req.params.id); // from your DB
  if (req.query.thumb === '1') {
    await drive.serveThumbnail(fileId, res, 400);
    return;
  }
  await drive.serveFile(fileId, req, res, {
    download: req.query.download === '1',
  });
});
```

## Demo & Tests

```bash
npm test
npm run build
node demo_server.mjs   # http://127.0.0.1:3030
```

## Publishing to npm

```bash
npm publish --access public
```
