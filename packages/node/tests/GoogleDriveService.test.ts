import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import zlib from 'node:zlib';
import { Readable, Writable } from 'node:stream';
import type { IncomingMessage, ServerResponse } from 'node:http';
import { describe, expect, it, vi } from 'vitest';
import { google } from 'googleapis';
import { GoogleDriveService, createExpressMediaHandler } from '../src/index.js';

describe('GoogleDriveService', () => {
  it('generates embed, preview, and thumbnail links', () => {
    const svc = new GoogleDriveService('credentials.json', 'token.json');
    expect(svc.getEmbedLink('abc123')).toBe('https://drive.google.com/uc?export=view&id=abc123');
    expect(svc.getPreviewLink('abc123')).toBe('https://drive.google.com/file/d/abc123/preview');
    expect(svc.getThumbnailLink('abc123', 400)).toBe('https://drive.google.com/thumbnail?sz=w400&id=abc123');
  });

  it('downloads non-zero bytes via getFileStream', async () => {
    const svc = new GoogleDriveService('credentials.json', 'token.json');
    vi.spyOn(svc, 'getFileStream').mockResolvedValue(Readable.from([Buffer.from('PNG_DATA')]));

    const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'gdrive-node-'));
    const dest = path.join(tmpDir, 'out.png');
    try {
      await svc.downloadFile('file123', dest);
      expect(fs.readFileSync(dest, 'utf-8')).toBe('PNG_DATA');
    } finally {
      fs.rmSync(tmpDir, { recursive: true, force: true });
    }
  });

  it('serveFile returns 0 bytes when blockDirectVisit is enabled and sec-fetch-dest is not image', async () => {
    const svc = new GoogleDriveService('credentials.json', 'token.json');
    const req = { headers: {} } as IncomingMessage;
    const writeHead = vi.fn();
    const end = vi.fn();
    const res = { writeHead, end } as unknown as ServerResponse;

    await svc.serveFile('file123', req, res, { blockDirectVisit: true });

    expect(writeHead).toHaveBeenCalledWith(200, {
      'Content-Type': 'application/octet-stream',
      'Content-Length': '0',
    });
    expect(end).toHaveBeenCalled();
  });

  it('serveFile streams image bytes and sets ETag / Content-Type headers', async () => {
    const svc = new GoogleDriveService('credentials.json', 'token.json');
    vi.spyOn(svc, 'getFileMetadata').mockResolvedValue({
      id: 'file123',
      name: 'photo.jpg',
      mimeType: 'image/jpeg',
      size: '12',
      md5Checksum: 'deadbeef',
    });
    vi.spyOn(svc, 'getFileStream').mockResolvedValue(Readable.from([Buffer.from('JPEG_CONTENT')]));

    const req = { headers: {} } as IncomingMessage;
    const chunks: Buffer[] = [];
    const res = new Writable({
      write(chunk, _enc, cb) {
        chunks.push(Buffer.from(chunk));
        cb();
      },
    }) as unknown as ServerResponse & { writeHead: ReturnType<typeof vi.fn> };
    res.writeHead = vi.fn();

    await svc.serveFile('file123', req, res);

    expect(res.writeHead).toHaveBeenCalledWith(200, expect.objectContaining({
      'Content-Type': 'image/jpeg',
      'Content-Length': '12',
      ETag: '"deadbeef"',
    }));
    expect(Buffer.concat(chunks).toString('utf-8')).toBe('JPEG_CONTENT');
  });

  it('signs and verifies expiring URLs with HMAC-SHA256', () => {
    const signed = GoogleDriveService.signUrl('543255100246635', 'my-secret', 60);
    expect(GoogleDriveService.verifySignature('543255100246635', signed.expires, signed.sig, 'my-secret')).toBe(true);
    expect(GoogleDriveService.verifySignature('543255100246635', signed.expires, 'bad-sig', 'my-secret')).toBe(false);
    expect(GoogleDriveService.verifySignature('543255100246635', 1, signed.sig, 'my-secret')).toBe(false);
  });

  it('creates encrypted ?token= URLs and blocks cross-site hotlinks', () => {
    const svc = new GoogleDriveService('credentials.json', 'token.json', 'my-secret');
    const signedUrl = svc.createSignedUrl('/image/543.jpg?thumb=1', '543', 5, '1.2.3.4');
    expect(signedUrl).toContain('token=');
    expect(signedUrl).not.toContain('expires=');
    expect(signedUrl).not.toContain('sig=');

    const parsed = new URL('http://localhost' + signedUrl);
    const token = parsed.searchParams.get('token') ?? '';
    expect(GoogleDriveService.decryptToken(token, 'my-secret', '543', '1.2.3.4')?.id).toBe('543');
    expect(GoogleDriveService.decryptToken(token + 'x', 'my-secret', '543', '1.2.3.4')).toBeNull();
    expect(GoogleDriveService.decryptToken(token, 'my-secret', '999', '1.2.3.4')).toBeNull();

    expect(svc.verifyRequestAccess('543', { url: signedUrl, headers: { referer: 'https://example.com/app', 'sec-fetch-site': 'same-origin' } } as IncomingMessage, {
      allowedDomains: ['example.com'],
      bindKey: '1.2.3.4',
    })).toBe(true);

    expect(svc.verifyRequestAccess('543', { url: signedUrl, headers: { referer: 'https://evil.com/steal' } } as IncomingMessage, {
      allowedDomains: ['example.com'],
      bindKey: '1.2.3.4',
    })).toBe(false);

    expect(svc.verifyRequestAccess('543', { url: signedUrl, headers: { 'sec-fetch-site': 'cross-site' } } as IncomingMessage, {
      allowedDomains: ['example.com'],
      bindKey: '1.2.3.4',
    })).toBe(false);
  });

  it('auto-detects service_account credentials without requiring tokenPath', async () => {
    const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'gdrive-sa-'));
    const saPath = path.join(tmpDir, 'sa.json');
    fs.writeFileSync(
      saPath,
      JSON.stringify({
        type: 'service_account',
        project_id: 'demo-proj',
        private_key_id: 'key1',
        private_key: '-----BEGIN PRIVATE KEY-----\nMIIE\n-----END PRIVATE KEY-----\n',
        client_email: 'bot@demo-proj.iam.gserviceaccount.com',
      })
    );

    const driveSpy = vi.spyOn(google, 'drive').mockReturnValue({ files: {} } as never);

    try {
      const svc = new GoogleDriveService(saPath);
      const drive = await svc.getService();
      expect(drive).toBeDefined();
      expect(driveSpy).toHaveBeenCalledWith({
        version: 'v3',
        auth: expect.any(google.auth.GoogleAuth),
      });
    } finally {
      driveSpy.mockRestore();
      fs.rmSync(tmpDir, { recursive: true, force: true });
    }
  });

  it('caches getFileMetadata and invalidates on mutations and clearMetadataCache', async () => {
    const svc = new GoogleDriveService('credentials.json', 'token.json');
    const filesGet = vi.fn().mockResolvedValue({
      data: { id: 'f1', name: 'doc.txt', mimeType: 'text/plain', size: '10' },
    });
    const filesUpdate = vi.fn().mockResolvedValue({ data: { id: 'f1', name: 'doc2.txt', trashed: true } });
    const filesDelete = vi.fn().mockResolvedValue({});
    const permissionsCreate = vi.fn().mockResolvedValue({});
    const filesList = vi.fn().mockResolvedValue({ data: { files: [{ id: 'folder1', name: 'dest' }] } });

    vi.spyOn(svc, 'getService').mockResolvedValue({
      files: { get: filesGet, update: filesUpdate, delete: filesDelete, list: filesList },
      permissions: { create: permissionsCreate },
    } as never);

    // Cache hit
    await svc.getFileMetadata('f1');
    await svc.getFileMetadata('f1');
    expect(filesGet).toHaveBeenCalledTimes(1);

    // Invalidate via renameFile
    await svc.renameFile('f1', 'doc2.txt');
    await svc.getFileMetadata('f1');
    expect(filesGet).toHaveBeenCalledTimes(2);

    // Invalidate via trashFile
    await svc.trashFile('f1');
    await svc.getFileMetadata('f1');
    expect(filesGet).toHaveBeenCalledTimes(3);

    // Invalidate via restoreFile
    await svc.restoreFile('f1');
    await svc.getFileMetadata('f1');
    expect(filesGet).toHaveBeenCalledTimes(4);

    // Invalidate via setPublicPermissions
    await svc.setPublicPermissions('f1');
    await svc.getFileMetadata('f1');
    expect(filesGet).toHaveBeenCalledTimes(5);

    // Invalidate via clearMetadataCache
    svc.clearMetadataCache('f1');
    await svc.getFileMetadata('f1');
    expect(filesGet).toHaveBeenCalledTimes(6);

    // Disable cache with TTL = 0
    svc.setMetadataCacheTtl(0);
    await svc.getFileMetadata('f1');
    await svc.getFileMetadata('f1');
    expect(filesGet).toHaveBeenCalledTimes(8);
  });

  it('supports trashFile, restoreFile, and moveFile', async () => {
    const svc = new GoogleDriveService('credentials.json', 'token.json');
    const filesUpdate = vi.fn().mockResolvedValue({ data: { id: 'f1', parents: ['dest-id'] } });
    const filesGet = vi.fn().mockResolvedValue({ data: { parents: ['old-id'] } });
    const filesList = vi.fn().mockResolvedValue({ data: { files: [{ id: 'dest-id', name: 'archive' }] } });

    vi.spyOn(svc, 'getService').mockResolvedValue({
      files: { update: filesUpdate, get: filesGet, list: filesList },
    } as never);

    await svc.trashFile('f1');
    expect(filesUpdate).toHaveBeenCalledWith(expect.objectContaining({
      fileId: 'f1',
      requestBody: { trashed: true },
    }));

    await svc.restoreFile('f1');
    expect(filesUpdate).toHaveBeenCalledWith(expect.objectContaining({
      fileId: 'f1',
      requestBody: { trashed: false },
    }));

    const moved = await svc.moveFile('f1', 'archive');
    expect(moved.parents).toEqual(['dest-id']);
    expect(filesUpdate).toHaveBeenCalledWith(expect.objectContaining({
      fileId: 'f1',
      addParents: 'dest-id',
      removeParents: 'old-id',
    }));
  });

  it('finds files by MD5 and deduplicates or reports progress on uploadFile', async () => {
    const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'gdrive-up-'));
    const filePath = path.join(tmpDir, 'sample.txt');
    fs.writeFileSync(filePath, 'HELLO_DRIVE_WORLD');

    try {
      const svc = new GoogleDriveService('credentials.json', 'token.json');
      const filesList = vi.fn().mockResolvedValue({
        data: { files: [{ id: 'folder1', name: 'uploads' }] },
      });
      const filesCreate = vi.fn().mockImplementation(async (params: { media: { body: Readable } }) => {
        for await (const _chunk of params.media.body) {
          // drain stream so 'data' events fire
        }
        return { data: { id: 'new-file-id', name: 'sample.txt' } };
      });
      const permissionsCreate = vi.fn().mockResolvedValue({});

      vi.spyOn(svc, 'getService').mockResolvedValue({
        files: { list: filesList, create: filesCreate },
        permissions: { create: permissionsCreate },
      } as never);

      // Upload with progress
      const progressCalls: Array<[number, number]> = [];
      const uploaded = await svc.uploadFile(filePath, 'uploads', true, undefined, {
        onProgress: (u, t) => progressCalls.push([u, t]),
      });
      expect(uploaded.id).toBe('new-file-id');
      expect(progressCalls.length).toBeGreaterThan(0);
      expect(progressCalls[progressCalls.length - 1]).toEqual([17, 17]);

      // findByMd5 + deduplicate hit
      filesList.mockResolvedValueOnce({ data: { files: [{ id: 'folder1', name: 'uploads' }] } });
      filesList.mockResolvedValueOnce({
        data: { files: [{ id: 'existing-id', name: 'sample.txt', md5Checksum: 'abc' }] },
      });
      const deduped = await svc.uploadFile(filePath, 'uploads', true, undefined, { deduplicate: true });
      expect(deduped.id).toBe('existing-id');
      expect(filesCreate).toHaveBeenCalledTimes(1);
    } finally {
      fs.rmSync(tmpDir, { recursive: true, force: true });
    }
  });

  it('supports listFilesPaginated, searchFiles, and getStorageQuota', async () => {
    const svc = new GoogleDriveService('credentials.json', 'token.json');
    const filesList = vi.fn()
      .mockResolvedValueOnce({ data: { files: [{ id: 'folder1', name: 'docs' }] } })
      .mockResolvedValueOnce({ data: { files: [{ id: 'f1', name: 'a.pdf' }], nextPageToken: 'tok2' } })
      .mockResolvedValueOnce({ data: { files: [{ id: 'f2', name: 'report.pdf' }], nextPageToken: undefined } });
    const aboutGet = vi.fn().mockResolvedValue({
      data: { storageQuota: { limit: '1000', usage: '250', usageInDrive: '200' } },
    });

    vi.spyOn(svc, 'getService').mockResolvedValue({
      files: { list: filesList },
      about: { get: aboutGet },
    } as never);

    const page1 = await svc.listFilesPaginated('docs', 10);
    expect(page1.files).toHaveLength(1);
    expect(page1.nextPageToken).toBe('tok2');

    const searchRes = await svc.searchFiles("name contains 'report'", 20);
    expect(searchRes.files[0]?.id).toBe('f2');
    expect(searchRes.nextPageToken).toBeUndefined();

    const quota = await svc.getStorageQuota();
    expect(quota).toEqual({
      limit: 1000,
      usage: 250,
      usageInDrive: 200,
      freeBytes: 750,
    });
  });

  it('createExpressMediaHandler handles 404, 403 signed URL check, and streaming', async () => {
    const svc = new GoogleDriveService('credentials.json', 'token.json', 'sec');
    vi.spyOn(svc, 'serveFile').mockResolvedValue();

    const handler404 = createExpressMediaHandler(svc, () => null);
    const res404 = { writeHead: vi.fn(), end: vi.fn(), headersSent: false } as unknown as ServerResponse;
    await handler404({ headers: {} } as IncomingMessage, res404);
    expect(res404.writeHead).toHaveBeenCalledWith(404, expect.any(Object));

    const handlerAuth = createExpressMediaHandler(svc, () => 'file123', { requireSignedUrl: true });
    const res403 = { writeHead: vi.fn(), end: vi.fn(), headersSent: false } as unknown as ServerResponse;
    await handlerAuth({ url: '/media/file123', headers: {} } as IncomingMessage, res403);
    expect(res403.writeHead).toHaveBeenCalledWith(403, expect.any(Object));

    const signedUrl = svc.createSignedUrl('/media/file123', 'file123', 5);
    const res200 = { writeHead: vi.fn(), end: vi.fn(), headersSent: false } as unknown as ServerResponse;
    await handlerAuth({ url: signedUrl, headers: {} } as IncomingMessage, res200);
    expect(svc.serveFile).toHaveBeenCalledWith('file123', expect.any(Object), res200, {
      download: false,
      blockDirectVisit: undefined,
    });
  });

  it('serveHybrid serves local file with 206 Range and falls back to serveFile when missing', async () => {
    const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'gdrive-hybrid-'));
    const localFile = path.join(tmpDir, 'video.mp4');
    fs.writeFileSync(localFile, '0123456789ABCDEF');

    try {
      const svc = new GoogleDriveService('credentials.json', 'token.json');
      const serveFileSpy = vi.spyOn(svc, 'serveFile').mockResolvedValue();

      // Local hit - full file
      const chunksFull: Buffer[] = [];
      const resFull = new Writable({
        write(chunk, _enc, cb) {
          chunksFull.push(Buffer.from(chunk));
          cb();
        },
      }) as unknown as ServerResponse & { writeHead: ReturnType<typeof vi.fn> };
      resFull.writeHead = vi.fn();

      await svc.serveHybrid('drive-id-1', localFile, { headers: {} } as IncomingMessage, resFull);
      expect(serveFileSpy).not.toHaveBeenCalled();
      expect(resFull.writeHead).toHaveBeenCalledWith(200, expect.objectContaining({
        'Content-Type': 'video/mp4',
        'Content-Length': '16',
        'Accept-Ranges': 'bytes',
        'Content-Disposition': 'inline; filename="video.mp4"',
      }));
      expect(Buffer.concat(chunksFull).toString('utf-8')).toBe('0123456789ABCDEF');

      // Local hit - 206 Range
      const chunksRange: Buffer[] = [];
      const resRange = new Writable({
        write(chunk, _enc, cb) {
          chunksRange.push(Buffer.from(chunk));
          cb();
        },
      }) as unknown as ServerResponse & { writeHead: ReturnType<typeof vi.fn> };
      resRange.writeHead = vi.fn();

      await svc.serveHybrid(
        'drive-id-1',
        localFile,
        { headers: { range: 'bytes=4-9' } } as IncomingMessage,
        resRange
      );
      expect(resRange.writeHead).toHaveBeenCalledWith(206, expect.objectContaining({
        'Content-Range': 'bytes 4-9/16',
        'Content-Length': '6',
      }));
      expect(Buffer.concat(chunksRange).toString('utf-8')).toBe('456789');

      // Fallback when local file does not exist
      const resFallback = { writeHead: vi.fn(), end: vi.fn() } as unknown as ServerResponse;
      await svc.serveHybrid(
        'drive-id-1',
        path.join(tmpDir, 'missing.mp4'),
        { headers: {} } as IncomingMessage,
        resFallback,
        { download: true }
      );
      expect(serveFileSpy).toHaveBeenCalledWith(
        'drive-id-1',
        expect.any(Object),
        resFallback,
        { download: true }
      );
    } finally {
      fs.rmSync(tmpDir, { recursive: true, force: true });
    }
  });

  it('syncDirectory walks recursively, mirrors folders, and prunes MD5-verified files', async () => {
    const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'gdrive-sync-'));
    const subDir = path.join(tmpDir, 'nested', 'images');
    fs.mkdirSync(subDir, { recursive: true });
    const fileA = path.join(tmpDir, 'root.txt');
    const fileB = path.join(subDir, 'pic.png');
    fs.writeFileSync(fileA, 'ROOT_CONTENT');
    fs.writeFileSync(fileB, 'PNG_CONTENT');

    const md5A = crypto.createHash('md5').update('ROOT_CONTENT').digest('hex');
    const md5B = crypto.createHash('md5').update('PNG_CONTENT').digest('hex');

    try {
      const svc = new GoogleDriveService('credentials.json', 'token.json');
      const uploadSpy = vi.spyOn(svc, 'uploadFile').mockImplementation(async (fp) => {
        if (fp === fileA) {
          return { id: 'id-a', name: 'root.txt', md5Checksum: md5A };
        }
        return { id: 'id-b', name: 'pic.png' };
      });
      vi.spyOn(svc, 'getFileMetadata').mockResolvedValue({
        id: 'id-b',
        name: 'pic.png',
        md5Checksum: md5B,
      });

      const syncedFiles: string[] = [];
      const summary = await svc.syncDirectory(tmpDir, 'backups/app', {
        pruneVerified: true,
        onFileSynced: (lp) => syncedFiles.push(lp),
      });

      expect(summary).toEqual({ synced: 2, pruned: 2, failed: [] });
      expect(syncedFiles).toHaveLength(2);
      expect(uploadSpy).toHaveBeenCalledWith(fileA, 'backups/app', true, 'root.txt', { deduplicate: true });
      expect(uploadSpy).toHaveBeenCalledWith(fileB, 'backups/app/nested/images', true, 'pic.png', { deduplicate: true });
      expect(fs.existsSync(fileA)).toBe(false);
      expect(fs.existsSync(fileB)).toBe(false);
    } finally {
      fs.rmSync(tmpDir, { recursive: true, force: true });
    }
  });

  it('uploadFromUrl fetches remote content, uploads it, and cleans up temp files', async () => {
    const svc = new GoogleDriveService('credentials.json', 'token.json');
    let capturedTempPath = '';
    vi.spyOn(svc, 'uploadFile').mockImplementation(async (tmpPath, folder, makePublic, name) => {
      capturedTempPath = tmpPath;
      expect(fs.readFileSync(tmpPath, 'utf-8')).toBe('REMOTE_BYTES');
      expect(folder).toBe('remote-imports');
      expect(makePublic).toBe(false);
      expect(name).toBe('asset.txt');
      return { id: 'url-file-1', name: 'asset.txt' };
    });

    const fetchMock = vi.fn().mockResolvedValue({
      ok: true,
      status: 200,
      statusText: 'OK',
      arrayBuffer: async () => new TextEncoder().encode('REMOTE_BYTES').buffer,
    });
    vi.stubGlobal('fetch', fetchMock);

    try {
      const res = await svc.uploadFromUrl('https://example.com/files/asset.txt', 'remote-imports', false);
      expect(res.id).toBe('url-file-1');
      expect(capturedTempPath).not.toBe('');
      expect(fs.existsSync(capturedTempPath)).toBe(false);
    } finally {
      vi.unstubAllGlobals();
    }
  });

  it('exportFile exports Google Docs/Sheets as Buffer and optionally writes to disk', async () => {
    const svc = new GoogleDriveService('credentials.json', 'token.json');
    const filesExport = vi.fn().mockResolvedValue({
      data: Buffer.from('%PDF-1.4 MOCK'),
    });
    vi.spyOn(svc, 'getService').mockResolvedValue({
      files: { export: filesExport },
    } as never);

    const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'gdrive-export-'));
    const dest = path.join(tmpDir, 'out.pdf');
    try {
      const buf = await svc.exportFile('doc-123', 'application/pdf', dest);
      expect(filesExport).toHaveBeenCalledWith(
        { fileId: 'doc-123', mimeType: 'application/pdf' },
        { responseType: 'arraybuffer' }
      );
      expect(buf.toString('utf-8')).toBe('%PDF-1.4 MOCK');
      expect(fs.readFileSync(dest, 'utf-8')).toBe('%PDF-1.4 MOCK');
    } finally {
      fs.rmSync(tmpDir, { recursive: true, force: true });
    }
  });

  it('createZipFromDriveFiles creates a valid, decompressible PKZIP archive', async () => {
    const svc = new GoogleDriveService('credentials.json', 'token.json');
    vi.spyOn(svc, 'getFileMetadata')
      .mockResolvedValueOnce({ id: 'f1', name: 'hello.txt' })
      .mockResolvedValueOnce({ id: 'f2', name: 'data.json' });
    vi.spyOn(svc, 'getFileStream')
      .mockResolvedValueOnce(Readable.from([Buffer.from('Hello Zip World!')]))
      .mockResolvedValueOnce(Readable.from([Buffer.from('{"ok":true}')]));

    const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'gdrive-zip-'));
    const zipPath = path.join(tmpDir, 'bundle.zip');
    try {
      const out = await svc.createZipFromDriveFiles(['f1', 'f2'], zipPath);
      expect(out).toBe(zipPath);
      const zipBuf = fs.readFileSync(zipPath);

      // Verify PK\x03\x04 local file header signature
      expect(zipBuf.subarray(0, 4)).toEqual(Buffer.from([0x50, 0x4b, 0x03, 0x04]));

      // Parse and inflate both entries from the ZIP local headers to verify contents
      const entries: Record<string, string> = {};
      let offset = 0;
      while (offset + 4 <= zipBuf.length && zipBuf.readUInt32LE(offset) === 0x04034b50) {
        const compressedSize = zipBuf.readUInt32LE(offset + 18);
        const nameLen = zipBuf.readUInt16LE(offset + 26);
        const extraLen = zipBuf.readUInt16LE(offset + 28);
        const nameStart = offset + 30;
        const name = zipBuf.subarray(nameStart, nameStart + nameLen).toString('utf-8');
        const dataStart = nameStart + nameLen + extraLen;
        const compressedData = zipBuf.subarray(dataStart, dataStart + compressedSize);
        entries[name] = zlib.inflateRawSync(compressedData).toString('utf-8');
        offset = dataStart + compressedSize;
      }

      expect(entries).toEqual({
        'hello.txt': 'Hello Zip World!',
        'data.json': '{"ok":true}',
      });
    } finally {
      fs.rmSync(tmpDir, { recursive: true, force: true });
    }
  });

  it('serveOptimizedImage falls back cleanly to original stream when sharp is unavailable', async () => {
    const svc = new GoogleDriveService('credentials.json', 'token.json');
    vi.spyOn(svc, 'getFileMetadata').mockResolvedValue({
      id: 'img-1',
      name: 'avatar.png',
      mimeType: 'image/png',
      size: '9',
      md5Checksum: 'abc123',
    });
    vi.spyOn(svc, 'getFileStream').mockResolvedValue(Readable.from([Buffer.from('PNG_BYTES')]));

    const chunks: Buffer[] = [];
    const res = new Writable({
      write(chunk, _enc, cb) {
        chunks.push(Buffer.from(chunk));
        cb();
      },
    }) as unknown as ServerResponse & { writeHead: ReturnType<typeof vi.fn> };
    res.writeHead = vi.fn();

    await svc.serveOptimizedImage('img-1', res, { width: 300, format: 'webp', quality: 80 });

    expect(res.writeHead).toHaveBeenCalledWith(200, expect.objectContaining({
      'Content-Type': 'image/png',
      'Content-Length': '9',
      ETag: '"abc123"',
    }));
    expect(Buffer.concat(chunks).toString('utf-8')).toBe('PNG_BYTES');
  });
});
