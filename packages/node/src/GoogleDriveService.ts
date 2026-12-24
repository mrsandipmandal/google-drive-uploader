import { execFileSync } from 'node:child_process';
import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import type { IncomingMessage, ServerResponse } from 'node:http';
import type { Readable } from 'node:stream';
import { pipeline } from 'node:stream/promises';
import { google, type drive_v3 } from 'googleapis';
import type { Credentials, OAuth2Client } from 'google-auth-library';

export interface ServeFileOptions {
  download?: boolean;
  blockDirectVisit?: boolean;
}

const SCOPES = ['https://www.googleapis.com/auth/drive.file'];

function guessMimeType(filePath: string): string {
  const ext = path.extname(filePath).toLowerCase();
  const map: Record<string, string> = {
    '.jpg': 'image/jpeg',
    '.jpeg': 'image/jpeg',
    '.png': 'image/png',
    '.gif': 'image/gif',
    '.webp': 'image/webp',
    '.svg': 'image/svg+xml',
    '.pdf': 'application/pdf',
    '.mp4': 'video/mp4',
    '.txt': 'text/plain',
    '.json': 'application/json',
  };
  return map[ext] ?? 'application/octet-stream';
}

export class GoogleDriveService {
  private readonly credentialsPath: string;
  private readonly tokenPath: string;
  private readonly signingSecret: string;
  private oauth2Client: OAuth2Client | null = null;
  private driveService: drive_v3.Drive | null = null;

  constructor(credentialsPath: string, tokenPath: string, signingSecret?: string) {
    this.credentialsPath = credentialsPath;
    this.tokenPath = tokenPath;
    this.signingSecret = signingSecret ?? process.env.GDRIVE_SIGNING_SECRET ?? '';
  }

  private createOAuthClient(redirectUri?: string): OAuth2Client {
    const raw = JSON.parse(fs.readFileSync(this.credentialsPath, 'utf-8'));
    const cfg = raw.web ?? raw.installed;
    if (!cfg?.client_id || !cfg?.client_secret) {
      throw new Error('Invalid credentials.json: missing client_id or client_secret.');
    }
    return new google.auth.OAuth2(
      cfg.client_id,
      cfg.client_secret,
      redirectUri ?? cfg.redirect_uris?.[0]
    );
  }

  getAuthUrl(redirectUri: string): string {
    const client = this.createOAuthClient(redirectUri);
    return client.generateAuthUrl({
      access_type: 'offline',
      prompt: 'select_account consent',
      scope: SCOPES,
    });
  }

  async authenticate(code: string, redirectUri: string): Promise<Credentials> {
    const client = this.createOAuthClient(redirectUri);
    const { tokens } = await client.getToken(code);
    client.setCredentials(tokens);
    this.oauth2Client = client;
    this.driveService = null;
    this.saveToken(tokens);
    return tokens;
  }

  private saveToken(tokens: Credentials): void {
    fs.mkdirSync(path.dirname(this.tokenPath), { recursive: true });
    fs.writeFileSync(this.tokenPath, JSON.stringify(tokens, null, 2), 'utf-8');
  }

  private async refreshAccessToken(force = false): Promise<void> {
    if (!fs.existsSync(this.tokenPath)) {
      return;
    }
    const raw = JSON.parse(fs.readFileSync(this.tokenPath, 'utf-8')) as Credentials & { token?: string };
    const tokens: Credentials = {
      ...raw,
      access_token: raw.access_token ?? raw.token,
    };
    const client = this.oauth2Client ?? this.createOAuthClient();
    client.setCredentials(tokens);

    const isExpired =
      typeof tokens.expiry_date === 'number' && tokens.expiry_date <= Date.now() + 60_000;

    if ((force || isExpired) && tokens.refresh_token) {
      const { credentials } = await client.refreshAccessToken();
      const merged: Credentials = {
        ...tokens,
        ...credentials,
        refresh_token: credentials.refresh_token ?? tokens.refresh_token,
      };
      this.saveToken(merged);
      client.setCredentials(merged);
    }

    this.oauth2Client = client;
  }

  async getService(): Promise<drive_v3.Drive> {
    if (this.driveService) {
      return this.driveService;
    }
    await this.refreshAccessToken(false);
    if (!this.oauth2Client?.credentials?.access_token) {
      throw new Error('Google Drive Auth Required: Token file missing or invalid. Please authenticate.');
    }
    this.driveService = google.drive({ version: 'v3', auth: this.oauth2Client });
    return this.driveService;
  }

  private async callWithRetry<T>(fn: () => Promise<T>): Promise<T> {
    try {
      return await fn();
    } catch (err: unknown) {
      const status = (err as { code?: number; response?: { status?: number } })?.code
        ?? (err as { response?: { status?: number } })?.response?.status;
      if (status === 401) {
        this.driveService = null;
        await this.refreshAccessToken(true);
        return await fn();
      }
      throw err;
    }
  }

  async getOrCreateFolder(folderName: string, parentId?: string): Promise<string> {
    return this.callWithRetry(async () => {
      const drive = await this.getService();
      const escaped = folderName.replace(/'/g, "\\'");
      let q = `mimeType='application/vnd.google-apps.folder' and name='${escaped}' and trashed=false`;
      if (parentId) {
        q += ` and '${parentId}' in parents`;
      }

      const listRes = await drive.files.list({
        q,
        fields: 'files(id, name)',
        spaces: 'drive',
        supportsAllDrives: true,
        includeItemsFromAllDrives: true,
      });

      const existing = listRes.data.files?.[0]?.id;
      if (existing) {
        return existing;
      }

      const createRes = await drive.files.create({
        requestBody: {
          name: folderName,
          mimeType: 'application/vnd.google-apps.folder',
          ...(parentId ? { parents: [parentId] } : {}),
        },
        fields: 'id',
        supportsAllDrives: true,
      });

      if (!createRes.data.id) {
        throw new Error(`Failed to create folder: ${folderName}`);
      }
      return createRes.data.id;
    });
  }

  async getOrCreateFolderPath(folderPath: string): Promise<string> {
    const parts = folderPath
      .split('/')
      .map((p) => p.trim())
      .filter(Boolean);
    if (parts.length === 0) {
      throw new Error('Folder path must not be empty.');
    }
    let parentId: string | undefined;
    for (const part of parts) {
      parentId = await this.getOrCreateFolder(part, parentId);
    }
    return parentId!;
  }

  async uploadFile(
    filePath: string,
    folderName: string,
    makePublic = true,
    fileName?: string
  ): Promise<drive_v3.Schema$File> {
    return this.callWithRetry(async () => {
      const drive = await this.getService();
      const folderId = await this.getOrCreateFolderPath(folderName);
      const name = fileName ?? path.basename(filePath);
      const mimeType = guessMimeType(filePath);

      const res = await drive.files.create({
        requestBody: { name, parents: [folderId] },
        media: { mimeType, body: fs.createReadStream(filePath) },
        fields: 'id, name, webViewLink, webContentLink, mimeType, size',
        supportsAllDrives: true,
      });

      if (makePublic && res.data.id) {
        await this.setPublicPermissions(res.data.id);
      }
      return res.data;
    });
  }

  async uploadFiles(
    filePaths: string[],
    folderName: string,
    makePublic = true
  ): Promise<Record<string, drive_v3.Schema$File>> {
    const results: Record<string, drive_v3.Schema$File> = {};
    for (const filePath of filePaths) {
      results[filePath] = await this.uploadFile(filePath, folderName, makePublic);
    }
    return results;
  }

  async deleteFile(fileId: string): Promise<void> {
    await this.callWithRetry(async () => {
      const drive = await this.getService();
      await drive.files.delete({ fileId, supportsAllDrives: true });
    });
  }

  async renameFile(fileId: string, newName: string): Promise<drive_v3.Schema$File> {
    return this.callWithRetry(async () => {
      const drive = await this.getService();
      const res = await drive.files.update({
        fileId,
        requestBody: { name: newName },
        fields: 'id, name',
        supportsAllDrives: true,
      });
      return res.data;
    });
  }

  async setPublicPermissions(fileId: string): Promise<void> {
    await this.callWithRetry(async () => {
      const drive = await this.getService();
      await drive.permissions.create({
        fileId,
        requestBody: { type: 'anyone', role: 'reader' },
        supportsAllDrives: true,
      });
    });
  }

  getEmbedLink(fileId: string): string {
    return `https://drive.google.com/uc?export=view&id=${fileId}`;
  }

  getPreviewLink(fileId: string): string {
    return `https://drive.google.com/file/d/${fileId}/preview`;
  }

  getThumbnailLink(fileId: string, width = 200): string {
    return `https://drive.google.com/thumbnail?sz=w${width}&id=${fileId}`;
  }

  async getFileMetadata(fileId: string): Promise<drive_v3.Schema$File> {
    return this.callWithRetry(async () => {
      const drive = await this.getService();
      const res = await drive.files.get({
        fileId,
        fields: 'id, name, mimeType, size, md5Checksum, hasThumbnail, thumbnailLink, videoMediaMetadata, imageMediaMetadata',
        supportsAllDrives: true,
      });
      return res.data;
    });
  }

  async getFileStream(fileId: string, rangeHeader?: string): Promise<Readable> {
    return this.callWithRetry(async () => {
      const drive = await this.getService();
      const res = await drive.files.get(
        { fileId, alt: 'media', supportsAllDrives: true },
        {
          responseType: 'stream',
          ...(rangeHeader ? { headers: { Range: rangeHeader } } : {}),
        }
      );
      return res.data as unknown as Readable;
    });
  }

  async downloadFile(fileId: string, destPath: string): Promise<void> {
    const stream = await this.getFileStream(fileId);
    await pipeline(stream, fs.createWriteStream(destPath));
  }

  async serveFile(
    fileId: string,
    req: IncomingMessage,
    res: ServerResponse,
    options: ServeFileOptions = {}
  ): Promise<void> {
    const { download = false, blockDirectVisit = false } = options;

    if (blockDirectVisit && req.headers['sec-fetch-dest'] !== 'image') {
      res.writeHead(200, {
        'Content-Type': 'application/octet-stream',
        'Content-Length': '0',
      });
      res.end();
      return;
    }

    const meta = await this.getFileMetadata(fileId);
    const etag = meta.md5Checksum ? `"${meta.md5Checksum}"` : undefined;

    if (etag && req.headers['if-none-match'] === etag) {
      res.writeHead(304, { ETag: etag });
      res.end();
      return;
    }

    const mimeType = meta.mimeType ?? 'application/octet-stream';
    const fileName = path.basename(meta.name ?? `${fileId}.bin`);
    const disposition = download ? 'attachment' : 'inline';
    const rangeHeader = !download && typeof req.headers.range === 'string' ? req.headers.range : undefined;

    if (rangeHeader) {
      const drive = await this.getService();
      const rangeRes = await drive.files.get(
        { fileId, alt: 'media', supportsAllDrives: true },
        { responseType: 'stream', headers: { Range: rangeHeader } }
      );
      const statusCode = rangeRes.status === 206 ? 206 : 200;
      const isSigned = (req.url ?? '').includes('token=') || (req.url ?? '').includes('sig=');
      const headers: Record<string, string> = {
        'Content-Type': mimeType,
        'Accept-Ranges': 'bytes',
        'Cache-Control': isSigned ? 'private, max-age=60' : 'public, max-age=86400',
        'Content-Disposition': `${disposition}; filename="${fileName}"`,
      };
      const contentRange = rangeRes.headers['content-range'];
      const contentLength = rangeRes.headers['content-length'];
      if (contentRange) headers['Content-Range'] = String(contentRange);
      if (contentLength) headers['Content-Length'] = String(contentLength);
      if (etag) headers['ETag'] = etag;

      res.writeHead(statusCode, headers);
      await pipeline(rangeRes.data as unknown as Readable, res);
      return;
    }

    const stream = await this.getFileStream(fileId);
    const headers: Record<string, string> = {
      'Content-Type': mimeType,
      'Accept-Ranges': 'bytes',
      'Cache-Control': 'public, max-age=86400',
      'Content-Disposition': `${disposition}; filename="${fileName}"`,
    };
    if (meta.size) {
      headers['Content-Length'] = String(meta.size);
    }
    if (etag) {
      headers['ETag'] = etag;
    }

    res.writeHead(200, headers);
    await pipeline(stream, res);
  }

  async serveThumbnail(fileId: string, res: ServerResponse, width = 400): Promise<void> {
    const meta = await this.getFileMetadata(fileId);
    if (!meta.thumbnailLink) {
      res.writeHead(404);
      res.end('Thumbnail not available');
      return;
    }
    await this.getService();
    const thumbUrl = meta.thumbnailLink.replace(/=s\d+/, `=s${Math.max(64, width)}`);
    const resp = await this.oauth2Client!.request<Readable>({
      url: thumbUrl,
      responseType: 'stream',
    });

    const headers: Record<string, string> = {
      'Content-Type': String(resp.headers['content-type'] ?? 'image/jpeg'),
      'Cache-Control': 'public, max-age=86400',
    };
    if (resp.headers['content-length']) {
      headers['Content-Length'] = String(resp.headers['content-length']);
    }
    res.writeHead(200, headers);
    await pipeline(resp.data, res);
  }

  async listFiles(folderName: string, pageSize = 50): Promise<drive_v3.Schema$File[]> {
    return this.callWithRetry(async () => {
      const drive = await this.getService();
      const folderId = await this.getOrCreateFolderPath(folderName);
      const res = await drive.files.list({
        q: `'${folderId}' in parents and trashed = false`,
        pageSize,
        fields: 'files(id, name, mimeType, size, hasThumbnail, thumbnailLink, videoMediaMetadata, createdTime)',
        orderBy: 'createdTime desc',
        supportsAllDrives: true,
        includeItemsFromAllDrives: true,
      });
      return res.data.files ?? [];
    });
  }

  static signUrl(publicId: string, secret: string, ttlSeconds = 3600, bindKey = ''): { expires: number; sig: string } {
    const expires = Math.floor(Date.now() / 1000) + ttlSeconds;
    const payload = bindKey ? `${publicId}|${expires}|${bindKey}` : `${publicId}|${expires}`;
    const sig = crypto.createHmac('sha256', secret).update(payload).digest('hex');
    return { expires, sig };
  }

  static verifySignature(publicId: string, expires: number, sig: string, secret: string, bindKey = ''): boolean {
    if (!secret || !sig || expires < Math.floor(Date.now() / 1000)) {
      return false;
    }
    const payload = bindKey ? `${publicId}|${expires}|${bindKey}` : `${publicId}|${expires}`;
    const expected = crypto.createHmac('sha256', secret).update(payload).digest('hex');
    if (expected.length !== sig.length) return false;
    return crypto.timingSafeEqual(Buffer.from(expected), Buffer.from(sig));
  }

  static encryptToken(
    publicId: string,
    secret: string,
    expiresInMinutes = 10,
    bindKey = ''
  ): string {
    if (!secret) {
      throw new Error('Signing secret is required to encrypt tokens.');
    }
    const key = crypto.createHash('sha256').update(secret).digest();
    const iv = crypto.randomBytes(12);
    const payload: Record<string, unknown> = {
      id: publicId,
      exp: Math.floor(Date.now() / 1000) + Math.max(1, expiresInMinutes) * 60,
    };
    if (bindKey) payload.b = bindKey;
    const cipher = crypto.createCipheriv('aes-256-gcm', key, iv);
    const ct = Buffer.concat([cipher.update(JSON.stringify(payload), 'utf8'), cipher.final()]);
    const tag = cipher.getAuthTag();
    return Buffer.concat([iv, tag, ct]).toString('base64url');
  }

  static decryptToken(
    token: string,
    secret: string,
    expectedPublicId = '',
    bindKey = ''
  ): { id: string; exp: number; b?: string } | null {
    if (!secret || !token) return null;
    try {
      const raw = Buffer.from(token, 'base64url');
      if (raw.length < 29) return null;
      const iv = raw.subarray(0, 12);
      const tag = raw.subarray(12, 28);
      const ct = raw.subarray(28);
      const key = crypto.createHash('sha256').update(secret).digest();
      const decipher = crypto.createDecipheriv('aes-256-gcm', key, iv);
      decipher.setAuthTag(tag);
      const json = Buffer.concat([decipher.update(ct), decipher.final()]).toString('utf8');
      const data = JSON.parse(json) as { id?: string; exp?: number; b?: string };
      if (!data.id || typeof data.exp !== 'number') return null;
      if (data.exp < Math.floor(Date.now() / 1000)) return null;
      if (expectedPublicId) {
        const a = Buffer.from(String(data.id));
        const b = Buffer.from(expectedPublicId);
        if (a.length !== b.length || !crypto.timingSafeEqual(a, b)) return null;
      }
      if (bindKey) {
        const a = Buffer.from(String(data.b ?? ''));
        const b = Buffer.from(bindKey);
        if (a.length !== b.length || !crypto.timingSafeEqual(a, b)) return null;
      }
      return { id: data.id, exp: data.exp, b: data.b };
    } catch {
      return null;
    }
  }

  createSignedUrl(
    baseUrl: string,
    publicId: string,
    expiresInMinutes = 10,
    bindKey = '',
    secret?: string
  ): string {
    const key = secret ?? this.signingSecret;
    const token = GoogleDriveService.encryptToken(publicId, key, expiresInMinutes, bindKey);
    const sep = baseUrl.includes('?') ? '&' : '?';
    return `${baseUrl}${sep}token=${token}`;
  }

  static verifyHotlinkAndSignature(
    publicId: string,
    expires: number,
    sig: string,
    secret: string,
    options: {
      allowedDomains?: string[];
      bindKey?: string;
      strictReferer?: boolean;
      headers?: IncomingMessage['headers'];
    } = {}
  ): boolean {
    const { allowedDomains = [], bindKey = '', strictReferer = false, headers = {} } = options;
    if (headers['sec-fetch-site'] === 'cross-site') {
      return false;
    }

    if (allowedDomains.length > 0) {
      const source = (headers.origin ?? headers.referer) as string | undefined;
      if (source) {
        let host = '';
        try {
          host = new URL(source).hostname.toLowerCase();
        } catch {
          return false;
        }
        const matched = allowedDomains.some((d) => {
          const dom = d.trim().toLowerCase();
          return dom !== '' && (host === dom || host.endsWith('.' + dom));
        });
        if (!matched) {
          return false;
        }
      } else if (strictReferer) {
        return false;
      }
    }

    return GoogleDriveService.verifySignature(publicId, expires, sig, secret, bindKey);
  }

  verifyRequestAccess(
    publicId: string,
    req: IncomingMessage,
    options: { allowedDomains?: string[]; bindKey?: string; strictReferer?: boolean; secret?: string } = {}
  ): boolean {
    const key = options.secret ?? this.signingSecret;
    const url = new URL(req.url ?? '/', 'http://localhost');
    const token = url.searchParams.get('token') ?? '';
    if (token) {
      const headers = req.headers;
      if (headers['sec-fetch-site'] === 'cross-site') return false;
      const allowedDomains = options.allowedDomains ?? [];
      if (allowedDomains.length > 0) {
        const source = (headers.origin ?? headers.referer) as string | undefined;
        if (source) {
          let host = '';
          try { host = new URL(source).hostname.toLowerCase(); } catch { return false; }
          const matched = allowedDomains.some((d) => {
            const dom = d.trim().toLowerCase();
            return dom !== '' && (host === dom || host.endsWith('.' + dom));
          });
          if (!matched) return false;
        } else if (options.strictReferer) {
          return false;
        }
      }
      return GoogleDriveService.decryptToken(token, key, publicId, options.bindKey ?? '') !== null;
    }

    const expires = Number(url.searchParams.get('expires') ?? '0');
    const sig = url.searchParams.get('sig') ?? '';
    return GoogleDriveService.verifyHotlinkAndSignature(publicId, expires, sig, key, {
      allowedDomains: options.allowedDomains,
      bindKey: options.bindKey,
      strictReferer: options.strictReferer,
      headers: req.headers,
    });
  }

  static ensureWebCompatibleVideo(filePath: string): string {
    try {
      const codec = execFileSync(
        'ffprobe',
        ['-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=codec_name', '-of', 'default=noprint_wrappers=1:nokey=1', filePath],
        { encoding: 'utf-8', stdio: ['ignore', 'pipe', 'ignore'] }
      ).trim().toLowerCase();
      const ext = path.extname(filePath).toLowerCase().replace(/^\./, '');
      if (!codec || (['vp8', 'vp9', 'av1'].includes(codec) && ext === 'webm')) {
        return filePath;
      }
      const outPath = path.join(os.tmpdir(), `gdrive_web_${Date.now()}.webm`);
      execFileSync(
        'ffmpeg',
        ['-y', '-i', filePath, '-c:v', 'libvpx', '-b:v', '2M', '-crf', '10', '-deadline', 'realtime', '-cpu-used', '4', '-c:a', 'libopus', outPath],
        { stdio: 'ignore' }
      );
      if (fs.existsSync(outPath) && fs.statSync(outPath).size > 0) {
        return outPath;
      }
      if (fs.existsSync(outPath)) fs.unlinkSync(outPath);
    } catch {
      // ffmpeg/ffprobe unavailable or non-video file
    }
    return filePath;
  }
}
