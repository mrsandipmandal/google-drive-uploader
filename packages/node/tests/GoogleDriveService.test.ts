import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { Readable, Writable } from 'node:stream';
import type { IncomingMessage, ServerResponse } from 'node:http';
import { describe, expect, it, vi } from 'vitest';
import { GoogleDriveService } from '../src/GoogleDriveService.js';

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
});
