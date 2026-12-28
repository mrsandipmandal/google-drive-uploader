import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import zlib from 'node:zlib';
import { Readable, Writable } from 'node:stream';
import type { IncomingMessage, ServerResponse } from 'node:http';
import { describe, expect, it, vi } from 'vitest';
import { google } from 'googleapis';
import { GoogleDriveService, createExpressMediaHandler, createWebMediaHandler } from '../src/index.js';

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
      const expectedMd5 = crypto.createHash('md5').update('HELLO_DRIVE_WORLD').digest('hex');
      filesList.mockResolvedValueOnce({
        data: { files: [{ id: 'existing-id', name: 'sample.txt', md5Checksum: expectedMd5 }] },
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

  it('setSharedDrive configures driveId and corpora on Drive API calls', async () => {
    const svc = new GoogleDriveService('credentials.json', 'token.json');
    expect(svc.setSharedDrive('drive-99', true)).toBe(svc);

    const listMock = vi.fn().mockResolvedValue({ data: { files: [{ id: 'f1', name: 'doc.txt' }] } });
    const createMock = vi.fn().mockResolvedValue({ data: { id: 'folder-1' } });
    const getMock = vi.fn().mockResolvedValue({ data: { id: 'f1', name: 'doc.txt' } });
    const updateMock = vi.fn().mockResolvedValue({ data: { id: 'f1', name: 'renamed.txt' } });
    const deleteMock = vi.fn().mockResolvedValue({});
    const permMock = vi.fn().mockResolvedValue({});

    vi.spyOn(svc as unknown as { getService: () => Promise<unknown> }, 'getService').mockResolvedValue({
      files: {
        list: listMock,
        create: createMock,
        get: getMock,
        update: updateMock,
        delete: deleteMock,
      },
      permissions: { create: permMock },
    });

    await svc.searchFiles("name='doc.txt'");
    expect(listMock).toHaveBeenCalledWith(expect.objectContaining({
      supportsAllDrives: true,
      includeItemsFromAllDrives: true,
      driveId: 'drive-99',
      corpora: 'drive',
    }));

    await svc.getOrCreateFolder('SubFolder');
    expect(listMock).toHaveBeenCalledWith(expect.objectContaining({
      driveId: 'drive-99',
      corpora: 'drive',
    }));

    await svc.getFileMetadata('f1');
    expect(getMock).toHaveBeenCalledWith(expect.objectContaining({
      fileId: 'f1',
      supportsAllDrives: true,
    }));

    await svc.renameFile('f1', 'renamed.txt');
    expect(updateMock).toHaveBeenCalledWith(expect.objectContaining({
      fileId: 'f1',
      supportsAllDrives: true,
    }));

    await svc.setPublicPermissions('f1');
    expect(permMock).toHaveBeenCalledWith(expect.objectContaining({
      fileId: 'f1',
      supportsAllDrives: true,
    }));

    await svc.deleteFile('f1');
    expect(deleteMock).toHaveBeenCalledWith(expect.objectContaining({
      fileId: 'f1',
      supportsAllDrives: true,
    }));

    svc.setSharedDrive(null, false);
    await svc.searchFiles("name='other.txt'");
    expect(listMock).toHaveBeenLastCalledWith(expect.objectContaining({
      supportsAllDrives: false,
      includeItemsFromAllDrives: false,
    }));
    const lastListArg = listMock.mock.calls.at(-1)?.[0] as Record<string, unknown>;
    expect(lastListArg.driveId).toBeUndefined();
    expect(lastListArg.corpora).toBeUndefined();
  });

  it('serveOptimizedImage supports ETag/304 and memory + disk cache HIT/MISS', async () => {
    const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'gdrive-img-cache-'));
    try {
      const svc = new GoogleDriveService('credentials.json', 'token.json');
      expect(svc.setImageCacheDir(tmpDir)).toBe(svc);

      vi.spyOn(svc, 'getFileMetadata').mockResolvedValue({
        id: 'img-cache-1',
        name: 'photo.png',
        mimeType: 'image/png',
        size: '9',
        md5Checksum: 'hash123',
      });
      const streamSpy = vi
        .spyOn(svc, 'getFileStream')
        .mockResolvedValue(Readable.from([Buffer.from('PNG_BYTES')]));

      const makeRes = () => {
        const chunks: Buffer[] = [];
        const res = new Writable({
          write(chunk, _enc, cb) {
            chunks.push(Buffer.from(chunk));
            cb();
          },
        }) as unknown as ServerResponse & { writeHead: ReturnType<typeof vi.fn> };
        res.writeHead = vi.fn();
        return { res, chunks };
      };

      // 1. First request -> MISS
      const r1 = makeRes();
      await svc.serveOptimizedImage('img-cache-1', r1.res, { width: 300, format: 'webp', quality: 80 });
      expect(r1.res.writeHead).toHaveBeenCalledWith(200, expect.objectContaining({
        'X-Cache': 'MISS',
        ETag: '"hash123"',
      }));
      expect(streamSpy).toHaveBeenCalledTimes(1);

      // 2. Second request -> memory HIT (no extra getFileStream)
      const r2 = makeRes();
      await svc.serveOptimizedImage('img-cache-1', r2.res, { width: 300, format: 'webp', quality: 80 });
      expect(r2.res.writeHead).toHaveBeenCalledWith(200, expect.objectContaining({
        'X-Cache': 'HIT',
        ETag: '"hash123"',
      }));
      expect(Buffer.concat(r2.chunks).toString('utf-8')).toBe('PNG_BYTES');
      expect(streamSpy).toHaveBeenCalledTimes(1);

      // 3. New service instance pointing to same disk cache dir -> disk HIT
      const svc2 = new GoogleDriveService('credentials.json', 'token.json').setImageCacheDir(tmpDir);
      vi.spyOn(svc2, 'getFileMetadata').mockResolvedValue({
        id: 'img-cache-1',
        name: 'photo.png',
        mimeType: 'image/png',
        size: '9',
        md5Checksum: 'hash123',
      });
      const streamSpy2 = vi.spyOn(svc2, 'getFileStream');
      const r3 = makeRes();
      await svc2.serveOptimizedImage('img-cache-1', r3.res, { width: 300, format: 'webp', quality: 80 });
      expect(r3.res.writeHead).toHaveBeenCalledWith(200, expect.objectContaining({
        'X-Cache': 'HIT',
        ETag: '"hash123"',
      }));
      expect(Buffer.concat(r3.chunks).toString('utf-8')).toBe('PNG_BYTES');
      expect(streamSpy2).not.toHaveBeenCalled();

      // 4. If-None-Match -> 304 Not Modified
      const r4 = makeRes();
      await svc2.serveOptimizedImage('img-cache-1', r4.res, {
        width: 300,
        format: 'webp',
        quality: 80,
        req: { headers: { 'if-none-match': '"hash123"' } } as unknown as IncomingMessage,
      });
      expect(r4.res.writeHead).toHaveBeenCalledWith(304, { ETag: '"hash123"' });
      expect(r4.chunks).toHaveLength(0);
    } finally {
      fs.rmSync(tmpDir, { recursive: true, force: true });
    }
  });

  it('createWebMediaHandler handles 404, 403, 304, 206 Range, ?thumb=1, and ?download=1', async () => {
    const svc = new GoogleDriveService('credentials.json', 'token.json', 'web-secret');
    vi.spyOn(svc, 'getFileMetadata').mockResolvedValue({
      id: 'file-w1',
      name: 'clip.mp4',
      mimeType: 'video/mp4',
      size: '10',
      md5Checksum: 'etag-w1',
    });
    vi.spyOn(svc, 'getFileStream').mockImplementation(async () =>
      Readable.from([Buffer.from('0123456789')])
    );
    vi.spyOn(svc, 'getFileRangeResponse').mockResolvedValue({
      status: 206,
      headers: {
        'content-range': 'bytes 0-3/10',
        'content-length': '4',
      },
      stream: Readable.from([Buffer.from('0123')]),
    });
    vi.spyOn(svc, 'getThumbnailStream').mockResolvedValue({
      stream: Readable.from([Buffer.from('THUMB_BYTES')]),
      contentType: 'image/jpeg',
      contentLength: '11',
    });

    const handler = createWebMediaHandler(
      svc,
      async (_req, ctx) => {
        const params = await ctx?.params;
        return params?.id === 'missing' ? null : 'file-w1';
      },
      {
        requireSignedUrl: true,
        allowedDomains: ['app.example.com'],
        strictReferer: true,
      }
    );

    // 404
    const res404 = await handler(new Request('https://app.example.com/media/missing'), {
      params: Promise.resolve({ id: 'missing' }),
    });
    expect(res404.status).toBe(404);

    // 403 without signature
    const res403 = await handler(new Request('https://app.example.com/media/file-w1'), {
      params: { id: 'file-w1' },
    });
    expect(res403.status).toBe(403);

    const signedUrl = svc.createSignedUrl(
      'https://app.example.com/media/file-w1',
      'file-w1',
      300,
      '',
      'web-secret'
    );

    // 304 If-None-Match
    const res304 = await handler(
      new Request(signedUrl, {
        headers: {
          referer: 'https://app.example.com/page',
          'if-none-match': '"etag-w1"',
        },
      }),
      { params: { id: 'file-w1' } }
    );
    expect(res304.status).toBe(304);
    expect(res304.headers.get('etag')).toBe('"etag-w1"');

    // 206 Range
    const res206 = await handler(
      new Request(signedUrl, {
        headers: {
          referer: 'https://app.example.com/page',
          range: 'bytes=0-3',
        },
      }),
      { params: { id: 'file-w1' } }
    );
    expect(res206.status).toBe(206);
    expect(res206.headers.get('content-range')).toBe('bytes 0-3/10');
    expect(await res206.text()).toBe('0123');

    // ?thumb=1
    const resThumb = await handler(
      new Request(`${signedUrl}&thumb=1&w=320`, {
        headers: { referer: 'https://app.example.com/page' },
      }),
      { params: { id: 'file-w1' } }
    );
    expect(resThumb.status).toBe(200);
    expect(resThumb.headers.get('content-type')).toBe('image/jpeg');
    expect(await resThumb.text()).toBe('THUMB_BYTES');

    // ?download=1
    const resDownload = await handler(
      new Request(`${signedUrl}&download=1`, {
        headers: { referer: 'https://app.example.com/page' },
      }),
      { params: { id: 'file-w1' } }
    );
    expect(resDownload.status).toBe(200);
    expect(resDownload.headers.get('content-disposition')).toBe('attachment; filename="clip.mp4"');
    expect(await resDownload.text()).toBe('0123456789');
  });

  it('serveZip streams PKZIP buffer in memory with attachment headers', async () => {
    const svc = new GoogleDriveService('credentials.json', 'token.json');
    vi.spyOn(svc, 'getFileMetadata').mockImplementation(async (id) => ({
      id,
      name: id === 'z1' ? 'hello.txt' : 'world.txt',
    }));
    vi.spyOn(svc, 'getFileStream').mockImplementation(async (id) =>
      Readable.from([Buffer.from(id === 'z1' ? 'HELLO' : 'WORLD')])
    );

    const chunks: Buffer[] = [];
    const res = new Writable({
      write(chunk, _enc, cb) {
        chunks.push(Buffer.from(chunk));
        cb();
      },
    }) as unknown as ServerResponse & { writeHead: ReturnType<typeof vi.fn> };
    res.writeHead = vi.fn();

    await svc.serveZip(['z1', 'z2'], res, 'bundle.zip');

    const zipBuf = Buffer.concat(chunks);
    expect(res.writeHead).toHaveBeenCalledWith(200, {
      'Content-Type': 'application/zip',
      'Content-Disposition': 'attachment; filename="bundle.zip"',
      'Content-Length': String(zipBuf.length),
    });
    expect(zipBuf.subarray(0, 4).toString('binary')).toBe('PK\x03\x04');
    expect(zipBuf.includes(Buffer.from('hello.txt'))).toBe(true);
    expect(zipBuf.includes(Buffer.from('world.txt'))).toBe(true);
  });

  it('supports watchFile, watchChanges, and stopChannel for Drive push webhooks', async () => {
    const svc = new GoogleDriveService('credentials.json', 'token.json');
    const fileWatchMock = vi.fn().mockResolvedValue({
      data: {
        id: 'ch-file-1',
        resourceId: 'res-file-1',
        expiration: '1700000000000',
      },
    });
    const getStartPageTokenMock = vi.fn().mockResolvedValue({
      data: { startPageToken: 'page-100' },
    });
    const changesWatchMock = vi.fn().mockResolvedValue({
      data: {
        id: 'ch-changes-1',
        resourceId: 'res-changes-1',
      },
    });
    const channelsStopMock = vi.fn().mockResolvedValue({});

    vi.spyOn(svc as unknown as { getService: () => Promise<unknown> }, 'getService').mockResolvedValue({
      files: { watch: fileWatchMock },
      changes: { getStartPageToken: getStartPageTokenMock, watch: changesWatchMock },
      channels: { stop: channelsStopMock },
    });

    const ch1 = await svc.watchFile('file-abc', 'https://example.com/webhook', {
      channelId: 'ch-file-1',
      token: 'verify-tok',
      expirationMs: 60_000,
    });
    expect(ch1.id).toBe('ch-file-1');
    expect(fileWatchMock).toHaveBeenCalledWith(expect.objectContaining({
      fileId: 'file-abc',
      supportsAllDrives: true,
      requestBody: expect.objectContaining({
        id: 'ch-file-1',
        type: 'web_hook',
        address: 'https://example.com/webhook',
        token: 'verify-tok',
      }),
    }));

    const ch2 = await svc.watchChanges('https://example.com/changes', {
      channelId: 'ch-changes-1',
      token: 'chg-tok',
    });
    expect(ch2.id).toBe('ch-changes-1');
    expect(getStartPageTokenMock).toHaveBeenCalledWith({ supportsAllDrives: true });
    expect(changesWatchMock).toHaveBeenCalledWith(expect.objectContaining({
      pageToken: 'page-100',
      supportsAllDrives: true,
      includeItemsFromAllDrives: true,
      requestBody: expect.objectContaining({
        id: 'ch-changes-1',
        type: 'web_hook',
        address: 'https://example.com/changes',
        token: 'chg-tok',
      }),
    }));

    await svc.stopChannel('ch-changes-1', 'res-changes-1');
    expect(channelsStopMock).toHaveBeenCalledWith({
      requestBody: {
        id: 'ch-changes-1',
        resourceId: 'res-changes-1',
      },
    });
  });

  it('creates a direct client-to-Drive resumable upload session', async () => {
    const svc = new GoogleDriveService('credentials.json', 'token.json');
    vi.spyOn(svc, 'getOrCreateFolderPath').mockResolvedValue('folder-99');
    vi.spyOn(svc as unknown as { getAccessToken: () => Promise<string> }, 'getAccessToken').mockResolvedValue('access-tok-123');

    const fetchMock = vi.fn().mockResolvedValue({
      ok: true,
      status: 200,
      headers: new Headers({ location: 'https://www.googleapis.com/upload/drive/v3/files?upload_id=abc' }),
    });
    vi.stubGlobal('fetch', fetchMock);

    try {
      const sessionUrl = await svc.createResumableUploadSession(
        'video.mp4',
        'uploads/videos',
        'video/mp4',
        'https://app.example.com'
      );
      expect(sessionUrl).toBe('https://www.googleapis.com/upload/drive/v3/files?upload_id=abc');
      expect(fetchMock).toHaveBeenCalledWith(
        'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&supportsAllDrives=true',
        expect.objectContaining({
          method: 'POST',
          headers: {
            Authorization: 'Bearer access-tok-123',
            'Content-Type': 'application/json',
            'X-Upload-Content-Type': 'video/mp4',
            Origin: 'https://app.example.com',
          },
          body: JSON.stringify({ name: 'video.mp4', parents: ['folder-99'] }),
        })
      );

      fetchMock.mockResolvedValueOnce({
        ok: true,
        status: 200,
        headers: new Headers(),
      });
      await expect(svc.createResumableUploadSession('video.mp4', 'uploads/videos')).rejects.toThrow(
        /Location header/
      );
    } finally {
      vi.unstubAllGlobals();
    }
  });

  it('includes watermarkText in serveOptimizedImage deterministic ETag and cache key', async () => {
    const svc = new GoogleDriveService('credentials.json', 'token.json');
    vi.spyOn(svc, 'getFileMetadata').mockResolvedValue({
      id: 'img-wm-1',
      name: 'photo.png',
      mimeType: 'image/png',
      size: '9',
    });
    vi.spyOn(svc, 'getFileStream').mockImplementation(async () => Readable.from([Buffer.from('PNG_BYTES')]));

    const makeRes = () => {
      const chunks: Buffer[] = [];
      const res = new Writable({
        write(chunk, _enc, cb) {
          chunks.push(Buffer.from(chunk));
          cb();
        },
      }) as unknown as ServerResponse & { writeHead: ReturnType<typeof vi.fn> };
      res.writeHead = vi.fn();
      return { res, chunks };
    };

    const rPlain = makeRes();
    await svc.serveOptimizedImage('img-wm-1', rPlain.res, { width: 300, format: 'webp', quality: 80 });
    const plainEtag = (rPlain.res.writeHead.mock.calls[0]?.[1] as Record<string, string>).ETag;

    const rWm1 = makeRes();
    await svc.serveOptimizedImage('img-wm-1', rWm1.res, {
      width: 300,
      format: 'webp',
      quality: 80,
      watermarkText: '© Acme',
    });
    const wm1Etag = (rWm1.res.writeHead.mock.calls[0]?.[1] as Record<string, string>).ETag;

    const rWm2 = makeRes();
    await svc.serveOptimizedImage('img-wm-1', rWm2.res, {
      width: 300,
      format: 'webp',
      quality: 80,
      watermarkText: '© Other',
    });
    const wm2Etag = (rWm2.res.writeHead.mock.calls[0]?.[1] as Record<string, string>).ETag;

    expect(plainEtag).toMatch(/^"opt-[a-f0-9]{32}"$/);
    expect(wm1Etag).toMatch(/^"opt-[a-f0-9]{32}"$/);
    expect(wm1Etag).not.toBe(plainEtag);
    expect(wm2Etag).not.toBe(wm1Etag);

    const r304 = makeRes();
    await svc.serveOptimizedImage('img-wm-1', r304.res, {
      width: 300,
      format: 'webp',
      quality: 80,
      watermarkText: '© Acme',
      req: { headers: { 'if-none-match': wm1Etag } } as unknown as IncomingMessage,
    });
    expect(r304.res.writeHead).toHaveBeenCalledWith(304, { ETag: wm1Etag });
  });

  it('supports shareWithEmail, listPermissions, and revokePermission', async () => {
    const svc = new GoogleDriveService('credentials.json', 'token.json');
    const permissionsCreate = vi.fn().mockResolvedValue({
      data: { id: 'perm-1', type: 'user', role: 'writer', emailAddress: 'alice@example.com' },
    });
    const permissionsList = vi.fn().mockResolvedValue({
      data: {
        permissions: [
          { id: 'perm-1', type: 'user', role: 'writer', emailAddress: 'alice@example.com' },
        ],
      },
    });
    const permissionsDelete = vi.fn().mockResolvedValue({});

    vi.spyOn(svc, 'getService').mockResolvedValue({
      permissions: {
        create: permissionsCreate,
        list: permissionsList,
        delete: permissionsDelete,
      },
    } as never);

    const created = await svc.shareWithEmail('file-1', 'alice@example.com', 'writer', true);
    expect(created.id).toBe('perm-1');
    expect(permissionsCreate).toHaveBeenCalledWith({
      fileId: 'file-1',
      sendNotificationEmail: true,
      supportsAllDrives: true,
      requestBody: {
        type: 'user',
        role: 'writer',
        emailAddress: 'alice@example.com',
      },
    });

    const perms = await svc.listPermissions('file-1');
    expect(perms).toHaveLength(1);
    expect(permissionsList).toHaveBeenCalledWith({
      fileId: 'file-1',
      supportsAllDrives: true,
      fields: 'permissions(id,type,role,emailAddress,displayName)',
    });

    await svc.revokePermission('file-1', 'perm-1');
    expect(permissionsDelete).toHaveBeenCalledWith({
      fileId: 'file-1',
      permissionId: 'perm-1',
      supportsAllDrives: true,
    });
  });

  it('runs checkHealth diagnostics for oauth2 credentials, token, and Drive connectivity', async () => {
    const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'gdrive-health-'));
    const credsPath = path.join(tmpDir, 'credentials.json');
    const tokenPath = path.join(tmpDir, 'token.json');
    fs.writeFileSync(
      credsPath,
      JSON.stringify({ installed: { client_id: 'cid', client_secret: 'csec' } })
    );
    fs.writeFileSync(tokenPath, JSON.stringify({ access_token: 'tok', refresh_token: 'ref' }));

    try {
      const svc = new GoogleDriveService(credsPath, tokenPath, 'secret-123');
      vi.spyOn(svc, 'getStorageQuota').mockResolvedValue({
        limit: 1000,
        usage: 100,
        usageInDrive: 80,
        freeBytes: 900,
      });

      const health = await svc.checkHealth();
      expect(health.credentialsExists).toBe(true);
      expect(health.authMode).toBe('oauth2');
      expect(health.tokenExists).toBe(true);
      expect(health.driveConnected).toBe(true);
      expect(health.signingSecretConfigured).toBe(true);
      expect(typeof health.ffmpegAvailable).toBe('boolean');
      expect(typeof health.sharpAvailable).toBe('boolean');
      expect(health.errors).toEqual([]);
    } finally {
      fs.rmSync(tmpDir, { recursive: true, force: true });
    }
  });

  it('ensureWebCompatibleVideo skips non-video files and supports mp4 targetFormat', () => {
    expect(GoogleDriveService.ensureWebCompatibleVideo('/tmp/photo.png', 'mp4')).toBe('/tmp/photo.png');
    expect(GoogleDriveService.ensureWebCompatibleVideo('/tmp/nonexistent-video.mp4', 'mp4')).toBe(
      '/tmp/nonexistent-video.mp4'
    );
  });
});
