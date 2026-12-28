import { execFileSync } from 'node:child_process';
import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import zlib from 'node:zlib';
import type { IncomingMessage, ServerResponse } from 'node:http';
import type { Readable } from 'node:stream';
import { pipeline } from 'node:stream/promises';
import { google, type drive_v3 } from 'googleapis';
import type { Credentials, GoogleAuth, OAuth2Client } from 'google-auth-library';

export interface ServeFileOptions {
  download?: boolean;
  blockDirectVisit?: boolean;
}

export interface UploadFileOptions {
  onProgress?: (uploaded: number, total: number) => void;
  deduplicate?: boolean;
}

export interface PaginatedFilesResult {
  files: drive_v3.Schema$File[];
  nextPageToken?: string;
}

export interface StorageQuota {
  limit: number;
  usage: number;
  usageInDrive: number;
  freeBytes: number;
}

export interface HealthCheckResult {
  credentialsExists: boolean;
  authMode: 'oauth2' | 'service_account' | 'unknown';
  tokenExists: boolean;
  driveConnected: boolean;
  signingSecretConfigured: boolean;
  ffmpegAvailable: boolean;
  sharpAvailable: boolean;
  errors: string[];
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

async function computeFileMd5(filePath: string): Promise<string> {
  return new Promise((resolve, reject) => {
    const hash = crypto.createHash('md5');
    const stream = fs.createReadStream(filePath);
    stream.on('data', (chunk) => hash.update(chunk));
    stream.on('end', () => resolve(hash.digest('hex')));
    stream.on('error', reject);
  });
}

async function streamToBuffer(stream: Readable): Promise<Buffer> {
  const chunks: Buffer[] = [];
  for await (const chunk of stream) {
    chunks.push(Buffer.isBuffer(chunk) ? chunk : Buffer.from(chunk));
  }
  return Buffer.concat(chunks);
}

const CRC32_TABLE = (() => {
  const table = new Uint32Array(256);
  for (let i = 0; i < 256; i++) {
    let c = i;
    for (let j = 0; j < 8; j++) {
      c = (c & 1) !== 0 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
    }
    table[i] = c >>> 0;
  }
  return table;
})();

function crc32(buf: Buffer): number {
  let crc = 0xffffffff;
  for (let i = 0; i < buf.length; i++) {
    crc = CRC32_TABLE[(crc ^ buf[i]!) & 0xff]! ^ (crc >>> 8);
  }
  return (crc ^ 0xffffffff) >>> 0;
}

function buildZipArchive(entries: Array<{ name: string; data: Buffer }>): Buffer {
  const localParts: Buffer[] = [];
  const centralParts: Buffer[] = [];
  let offset = 0;

  for (const entry of entries) {
    const nameBuf = Buffer.from(entry.name, 'utf-8');
    const crc = crc32(entry.data);
    const compressed = zlib.deflateRawSync(entry.data);

    const localHeader = Buffer.alloc(30);
    localHeader.writeUInt32LE(0x04034b50, 0);
    localHeader.writeUInt16LE(20, 4);
    localHeader.writeUInt16LE(0x0800, 6);
    localHeader.writeUInt16LE(8, 8);
    localHeader.writeUInt16LE(0, 10);
    localHeader.writeUInt16LE(0x21, 12);
    localHeader.writeUInt32LE(crc, 14);
    localHeader.writeUInt32LE(compressed.length, 18);
    localHeader.writeUInt32LE(entry.data.length, 22);
    localHeader.writeUInt16LE(nameBuf.length, 26);
    localHeader.writeUInt16LE(0, 28);

    localParts.push(localHeader, nameBuf, compressed);

    const centralHeader = Buffer.alloc(46);
    centralHeader.writeUInt32LE(0x02014b50, 0);
    centralHeader.writeUInt16LE(20, 4);
    centralHeader.writeUInt16LE(20, 6);
    centralHeader.writeUInt16LE(0x0800, 8);
    centralHeader.writeUInt16LE(8, 10);
    centralHeader.writeUInt16LE(0, 12);
    centralHeader.writeUInt16LE(0x21, 14);
    centralHeader.writeUInt32LE(crc, 16);
    centralHeader.writeUInt32LE(compressed.length, 20);
    centralHeader.writeUInt32LE(entry.data.length, 24);
    centralHeader.writeUInt16LE(nameBuf.length, 28);
    centralHeader.writeUInt16LE(0, 30);
    centralHeader.writeUInt16LE(0, 32);
    centralHeader.writeUInt16LE(0, 34);
    centralHeader.writeUInt16LE(0, 36);
    centralHeader.writeUInt32LE(0, 38);
    centralHeader.writeUInt32LE(offset, 42);

    centralParts.push(centralHeader, nameBuf);
    offset += localHeader.length + nameBuf.length + compressed.length;
  }

  const centralDir = Buffer.concat(centralParts);
  const eocd = Buffer.alloc(22);
  eocd.writeUInt32LE(0x06054b50, 0);
  eocd.writeUInt16LE(0, 4);
  eocd.writeUInt16LE(0, 6);
  eocd.writeUInt16LE(entries.length, 8);
  eocd.writeUInt16LE(entries.length, 10);
  eocd.writeUInt32LE(centralDir.length, 12);
  eocd.writeUInt32LE(offset, 16);
  eocd.writeUInt16LE(0, 20);

  return Buffer.concat([...localParts, centralDir, eocd]);
}

export class GoogleDriveService {
  private readonly credentialsPath: string;
  private readonly tokenPath?: string;
  private readonly signingSecret: string;
  private oauth2Client: OAuth2Client | null = null;
  private googleAuth: GoogleAuth | null = null;
  private driveService: drive_v3.Drive | null = null;
  private metadataCache = new Map<string, { data: drive_v3.Schema$File; expiresAt: number }>();
  private metadataCacheTtlMs = 300_000;
  private supportsAllDrives = true;
  private sharedDriveId: string | null = null;
  private imageCacheDir: string | null = null;
  private optimizedImageCache = new Map<string, { mimeType: string; data: Buffer }>();

  constructor(credentialsPath: string, tokenPath?: string, signingSecret?: string) {
    this.credentialsPath = credentialsPath;
    this.tokenPath = tokenPath;
    this.signingSecret = signingSecret ?? process.env.GDRIVE_SIGNING_SECRET ?? '';
  }

  setSharedDrive(driveId: string | null = null, supportsAllDrives = true): this {
    this.sharedDriveId = driveId;
    this.supportsAllDrives = supportsAllDrives;
    return this;
  }

  setImageCacheDir(dir: string | null): this {
    this.imageCacheDir = dir;
    return this;
  }

  private getDriveListParams(): {
    supportsAllDrives: boolean;
    includeItemsFromAllDrives: boolean;
    driveId?: string;
    corpora?: string;
  } {
    return {
      supportsAllDrives: this.supportsAllDrives,
      includeItemsFromAllDrives: this.supportsAllDrives,
      ...(this.sharedDriveId ? { driveId: this.sharedDriveId, corpora: 'drive' } : {}),
    };
  }

  private isServiceAccount(): boolean {
    if (!fs.existsSync(this.credentialsPath)) {
      return false;
    }
    try {
      const raw = JSON.parse(fs.readFileSync(this.credentialsPath, 'utf-8')) as { type?: string };
      return raw?.type === 'service_account';
    } catch {
      return false;
    }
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
    if (!this.tokenPath) {
      throw new Error('tokenPath is required to save OAuth2 tokens.');
    }
    fs.mkdirSync(path.dirname(this.tokenPath), { recursive: true });
    fs.writeFileSync(this.tokenPath, JSON.stringify(tokens, null, 2), 'utf-8');
  }

  private async refreshAccessToken(force = false): Promise<void> {
    if (!this.tokenPath || !fs.existsSync(this.tokenPath)) {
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
    if (this.isServiceAccount()) {
      const auth = new google.auth.GoogleAuth({
        keyFile: this.credentialsPath,
        scopes: SCOPES,
      });
      this.googleAuth = auth;
      this.driveService = google.drive({ version: 'v3', auth });
      return this.driveService;
    }
    await this.refreshAccessToken(false);
    if (!this.oauth2Client?.credentials?.access_token) {
      throw new Error('Google Drive Auth Required: Token file missing or invalid. Please authenticate.');
    }
    this.driveService = google.drive({ version: 'v3', auth: this.oauth2Client });
    return this.driveService;
  }

  private async getAccessToken(): Promise<string> {
    await this.getService();
    if (this.googleAuth) {
      const token = await this.googleAuth.getAccessToken();
      if (token) return token;
    }
    if (this.oauth2Client) {
      const res = await this.oauth2Client.getAccessToken();
      if (res.token) return res.token;
      if (this.oauth2Client.credentials?.access_token) {
        return this.oauth2Client.credentials.access_token;
      }
    }
    throw new Error('Unable to obtain Google Drive access token.');
  }

  async createResumableUploadSession(
    fileName: string,
    folderName: string,
    mimeType = 'application/octet-stream',
    origin?: string
  ): Promise<string> {
    const folderId = await this.getOrCreateFolderPath(folderName);
    return this.callWithRetry(async () => {
      const accessToken = await this.getAccessToken();
      const headers: Record<string, string> = {
        Authorization: `Bearer ${accessToken}`,
        'Content-Type': 'application/json',
        'X-Upload-Content-Type': mimeType,
      };
      if (origin) {
        headers.Origin = origin;
      }

      const url = `https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&supportsAllDrives=${this.supportsAllDrives}`;
      const res = await fetch(url, {
        method: 'POST',
        headers,
        body: JSON.stringify({
          name: fileName,
          parents: [folderId],
        }),
      });

      if (!res.ok) {
        const bodyText = await res.text().catch(() => '');
        const err = new Error(
          `Failed to create resumable upload session (${res.status}): ${bodyText || res.statusText}`
        ) as Error & { code?: number };
        err.code = res.status;
        throw err;
      }

      const location = res.headers.get('location');
      if (!location) {
        throw new Error('Google Drive did not return a resumable upload Location header.');
      }
      return location;
    });
  }

  private async callWithRetry<T>(fn: () => Promise<T>): Promise<T> {
    try {
      return await fn();
    } catch (err: unknown) {
      const status = (err as { code?: number; response?: { status?: number } })?.code
        ?? (err as { response?: { status?: number } })?.response?.status;
      if (status === 401) {
        this.driveService = null;
        if (!this.isServiceAccount()) {
          await this.refreshAccessToken(true);
        }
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
        ...this.getDriveListParams(),
      });

      const existing = listRes.data.files?.[0]?.id;
      if (existing) {
        return existing;
      }

      const rootParent = parentId ?? this.sharedDriveId ?? undefined;
      const createRes = await drive.files.create({
        requestBody: {
          name: folderName,
          mimeType: 'application/vnd.google-apps.folder',
          ...(rootParent ? { parents: [rootParent] } : {}),
        },
        fields: 'id',
        supportsAllDrives: this.supportsAllDrives,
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

  async findByMd5(filePath: string, folderName?: string): Promise<drive_v3.Schema$File | null> {
    const md5 = await computeFileMd5(filePath);
    return this.callWithRetry(async () => {
      const drive = await this.getService();
      let q = "trashed = false and mimeType != 'application/vnd.google-apps.folder'";
      if (folderName) {
        const folderId = await this.getOrCreateFolderPath(folderName);
        q += ` and '${folderId}' in parents`;
      }
      let pageToken: string | undefined;
      do {
        const res = await drive.files.list({
          q,
          pageSize: 100,
          pageToken,
          fields: 'nextPageToken, files(id, name, webViewLink, webContentLink, mimeType, size, md5Checksum)',
          spaces: 'drive',
          ...this.getDriveListParams(),
        });
        const match = (res.data.files ?? []).find(
          (f) => (f.md5Checksum ?? '').toLowerCase() === md5.toLowerCase()
        );
        if (match) {
          return match;
        }
        pageToken = res.data.nextPageToken ?? undefined;
      } while (pageToken);
      return null;
    });
  }

  async uploadFile(
    filePath: string,
    folderName: string,
    makePublic = true,
    fileName?: string,
    options?: UploadFileOptions
  ): Promise<drive_v3.Schema$File> {
    if (options?.deduplicate) {
      const existing = await this.findByMd5(filePath, folderName);
      if (existing) {
        return existing;
      }
    }

    return this.callWithRetry(async () => {
      const drive = await this.getService();
      const folderId = await this.getOrCreateFolderPath(folderName);
      const name = fileName ?? path.basename(filePath);
      const mimeType = guessMimeType(filePath);

      const total = options?.onProgress ? fs.statSync(filePath).size : 0;
      const bodyStream = fs.createReadStream(filePath);
      if (options?.onProgress) {
        let uploaded = 0;
        const onProgress = options.onProgress;
        bodyStream.on('data', (chunk: Buffer | string) => {
          uploaded += Buffer.byteLength(chunk);
          onProgress(uploaded, total);
        });
      }

      const res = await drive.files.create({
        requestBody: { name, parents: [folderId] },
        media: { mimeType, body: bodyStream },
        fields: 'id, name, webViewLink, webContentLink, mimeType, size, md5Checksum',
        supportsAllDrives: this.supportsAllDrives,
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
      await drive.files.delete({ fileId, supportsAllDrives: this.supportsAllDrives });
    });
    this.clearMetadataCache(fileId);
  }

  async trashFile(fileId: string): Promise<drive_v3.Schema$File> {
    const data = await this.callWithRetry(async () => {
      const drive = await this.getService();
      const res = await drive.files.update({
        fileId,
        requestBody: { trashed: true },
        fields: 'id, name, trashed',
        supportsAllDrives: this.supportsAllDrives,
      });
      return res.data;
    });
    this.clearMetadataCache(fileId);
    return data;
  }

  async restoreFile(fileId: string): Promise<drive_v3.Schema$File> {
    const data = await this.callWithRetry(async () => {
      const drive = await this.getService();
      const res = await drive.files.update({
        fileId,
        requestBody: { trashed: false },
        fields: 'id, name, trashed',
        supportsAllDrives: this.supportsAllDrives,
      });
      return res.data;
    });
    this.clearMetadataCache(fileId);
    return data;
  }

  async moveFile(fileId: string, targetFolderPath: string): Promise<drive_v3.Schema$File> {
    const data = await this.callWithRetry(async () => {
      const drive = await this.getService();
      const targetFolderId = await this.getOrCreateFolderPath(targetFolderPath);
      const current = await drive.files.get({
        fileId,
        fields: 'parents',
        supportsAllDrives: this.supportsAllDrives,
      });
      const previousParents = (current.data.parents ?? []).join(',');
      const res = await drive.files.update({
        fileId,
        addParents: targetFolderId,
        ...(previousParents ? { removeParents: previousParents } : {}),
        fields: 'id, name, parents',
        supportsAllDrives: this.supportsAllDrives,
      });
      return res.data;
    });
    this.clearMetadataCache(fileId);
    return data;
  }

  async renameFile(fileId: string, newName: string): Promise<drive_v3.Schema$File> {
    const data = await this.callWithRetry(async () => {
      const drive = await this.getService();
      const res = await drive.files.update({
        fileId,
        requestBody: { name: newName },
        fields: 'id, name',
        supportsAllDrives: this.supportsAllDrives,
      });
      return res.data;
    });
    this.clearMetadataCache(fileId);
    return data;
  }

  async setPublicPermissions(fileId: string): Promise<void> {
    await this.callWithRetry(async () => {
      const drive = await this.getService();
      await drive.permissions.create({
        fileId,
        requestBody: { type: 'anyone', role: 'reader' },
        supportsAllDrives: this.supportsAllDrives,
      });
    });
    this.clearMetadataCache(fileId);
  }

  async shareWithEmail(
    fileId: string,
    email: string,
    role: 'reader' | 'commenter' | 'writer' = 'reader',
    sendNotificationEmail = false
  ): Promise<drive_v3.Schema$Permission> {
    const data = await this.callWithRetry(async () => {
      const drive = await this.getService();
      const res = await drive.permissions.create({
        fileId,
        sendNotificationEmail,
        supportsAllDrives: this.supportsAllDrives,
        requestBody: {
          type: 'user',
          role,
          emailAddress: email,
        },
      });
      return res.data;
    });
    this.clearMetadataCache(fileId);
    return data;
  }

  async listPermissions(fileId: string): Promise<drive_v3.Schema$Permission[]> {
    return this.callWithRetry(async () => {
      const drive = await this.getService();
      const res = await drive.permissions.list({
        fileId,
        supportsAllDrives: this.supportsAllDrives,
        fields: 'permissions(id,type,role,emailAddress,displayName)',
      });
      return res.data.permissions ?? [];
    });
  }

  async revokePermission(fileId: string, permissionId: string): Promise<void> {
    await this.callWithRetry(async () => {
      const drive = await this.getService();
      await drive.permissions.delete({
        fileId,
        permissionId,
        supportsAllDrives: this.supportsAllDrives,
      });
    });
    this.clearMetadataCache(fileId);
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

  setMetadataCacheTtl(seconds: number): void {
    this.metadataCacheTtlMs = Math.max(0, seconds) * 1000;
  }

  clearMetadataCache(fileId?: string): void {
    if (fileId !== undefined) {
      this.metadataCache.delete(fileId);
    } else {
      this.metadataCache.clear();
    }
  }

  async getFileMetadata(fileId: string): Promise<drive_v3.Schema$File> {
    if (this.metadataCacheTtlMs > 0) {
      const cached = this.metadataCache.get(fileId);
      if (cached && cached.expiresAt > Date.now()) {
        return cached.data;
      }
    }

    const data = await this.callWithRetry(async () => {
      const drive = await this.getService();
      const res = await drive.files.get({
        fileId,
        fields: 'id, name, mimeType, size, md5Checksum, hasThumbnail, thumbnailLink, videoMediaMetadata, imageMediaMetadata',
        supportsAllDrives: this.supportsAllDrives,
      });
      return res.data;
    });

    if (this.metadataCacheTtlMs > 0) {
      this.metadataCache.set(fileId, {
        data,
        expiresAt: Date.now() + this.metadataCacheTtlMs,
      });
    }
    return data;
  }

  async getFileStream(fileId: string, rangeHeader?: string): Promise<Readable> {
    return this.callWithRetry(async () => {
      const drive = await this.getService();
      const res = await drive.files.get(
        { fileId, alt: 'media', supportsAllDrives: this.supportsAllDrives },
        {
          responseType: 'stream',
          ...(rangeHeader ? { headers: { Range: rangeHeader } } : {}),
        }
      );
      return res.data as unknown as Readable;
    });
  }

  async getFileRangeResponse(
    fileId: string,
    rangeHeader: string
  ): Promise<{ status: number; headers: Record<string, string>; stream: Readable }> {
    return this.callWithRetry(async () => {
      const drive = await this.getService();
      const res = await drive.files.get(
        { fileId, alt: 'media', supportsAllDrives: this.supportsAllDrives },
        { responseType: 'stream', headers: { Range: rangeHeader } }
      );
      const headers: Record<string, string> = {};
      if (res.headers['content-range']) {
        headers['content-range'] = String(res.headers['content-range']);
      }
      if (res.headers['content-length']) {
        headers['content-length'] = String(res.headers['content-length']);
      }
      return {
        status: res.status === 206 ? 206 : 200,
        headers,
        stream: res.data as unknown as Readable,
      };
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
      const rangeRes = await this.getFileRangeResponse(fileId, rangeHeader);
      const statusCode = rangeRes.status;
      const isSigned = (req.url ?? '').includes('token=') || (req.url ?? '').includes('sig=');
      const headers: Record<string, string> = {
        'Content-Type': mimeType,
        'Accept-Ranges': 'bytes',
        'Cache-Control': isSigned ? 'private, max-age=60' : 'public, max-age=86400',
        'Content-Disposition': `${disposition}; filename="${fileName}"`,
      };
      const contentRange = rangeRes.headers['content-range'];
      const contentLength = rangeRes.headers['content-length'];
      if (contentRange) headers['Content-Range'] = contentRange;
      if (contentLength) headers['Content-Length'] = contentLength;
      if (etag) headers['ETag'] = etag;

      res.writeHead(statusCode, headers);
      await pipeline(rangeRes.stream, res);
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

  async serveHybrid(
    driveFileId: string,
    localPath: string | null | undefined,
    req: IncomingMessage,
    res: ServerResponse,
    options: ServeFileOptions = {}
  ): Promise<void> {
    if (!localPath || !fs.existsSync(localPath) || !fs.statSync(localPath).isFile()) {
      await this.serveFile(driveFileId, req, res, options);
      return;
    }

    const { download = false, blockDirectVisit = false } = options;
    if (blockDirectVisit && req.headers['sec-fetch-dest'] !== 'image') {
      res.writeHead(200, {
        'Content-Type': 'application/octet-stream',
        'Content-Length': '0',
      });
      res.end();
      return;
    }

    const md5 = await computeFileMd5(localPath);
    const etag = `"${md5}"`;
    if (req.headers['if-none-match'] === etag) {
      res.writeHead(304, { ETag: etag });
      res.end();
      return;
    }

    const stat = fs.statSync(localPath);
    const totalSize = stat.size;
    const mimeType = guessMimeType(localPath);
    const fileName = path.basename(localPath);
    const disposition = download ? 'attachment' : 'inline';
    const isSigned = (req.url ?? '').includes('token=') || (req.url ?? '').includes('sig=');
    const cacheControl = isSigned ? 'private, max-age=60' : 'public, max-age=86400';
    const rangeHeader = !download && typeof req.headers.range === 'string' ? req.headers.range : undefined;

    if (rangeHeader) {
      const match = /^bytes=(\d*)-(\d*)$/.exec(rangeHeader.trim());
      if (!match) {
        res.writeHead(416, { 'Content-Range': `bytes */${totalSize}` });
        res.end();
        return;
      }

      let start: number;
      let end: number;
      if (match[1] === '' && match[2] !== '') {
        const suffixLen = Number(match[2]);
        start = Math.max(0, totalSize - suffixLen);
        end = totalSize - 1;
      } else {
        start = match[1] ? Number(match[1]) : 0;
        end = match[2] ? Math.min(Number(match[2]), totalSize - 1) : totalSize - 1;
      }

      if (totalSize === 0 || start < 0 || start > end || start >= totalSize) {
        res.writeHead(416, { 'Content-Range': `bytes */${totalSize}` });
        res.end();
        return;
      }

      const chunkLength = end - start + 1;
      res.writeHead(206, {
        'Content-Type': mimeType,
        'Accept-Ranges': 'bytes',
        'Content-Range': `bytes ${start}-${end}/${totalSize}`,
        'Content-Length': String(chunkLength),
        'Cache-Control': cacheControl,
        'Content-Disposition': `${disposition}; filename="${fileName}"`,
        ETag: etag,
      });
      await pipeline(fs.createReadStream(localPath, { start, end }), res);
      return;
    }

    res.writeHead(200, {
      'Content-Type': mimeType,
      'Accept-Ranges': 'bytes',
      'Content-Length': String(totalSize),
      'Cache-Control': cacheControl,
      'Content-Disposition': `${disposition}; filename="${fileName}"`,
      ETag: etag,
    });
    await pipeline(fs.createReadStream(localPath), res);
  }

  async syncDirectory(
    localDir: string,
    remoteFolder: string,
    options?: {
      pruneVerified?: boolean;
      onFileSynced?: (localPath: string, driveFile: drive_v3.Schema$File) => void;
    }
  ): Promise<{ synced: number; pruned: number; failed: string[] }> {
    if (!fs.existsSync(localDir) || !fs.statSync(localDir).isDirectory()) {
      throw new Error(`Directory not found: ${localDir}`);
    }

    const filesToSync: string[] = [];
    const walk = (dir: string): void => {
      for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
        const fullPath = path.join(dir, entry.name);
        if (entry.isDirectory()) {
          walk(fullPath);
        } else if (entry.isFile()) {
          filesToSync.push(fullPath);
        }
      }
    };
    walk(localDir);

    let synced = 0;
    let pruned = 0;
    const failed: string[] = [];
    const baseRemote = remoteFolder.replace(/\/+$/, '');

    for (const filePath of filesToSync) {
      try {
        const relDir = path.relative(localDir, path.dirname(filePath));
        const subParts = relDir && relDir !== '.' ? relDir.split(path.sep).filter(Boolean) : [];
        const targetFolder = [baseRemote, ...subParts].filter(Boolean).join('/');

        const driveFile = await this.uploadFile(
          filePath,
          targetFolder,
          true,
          path.basename(filePath),
          { deduplicate: true }
        );
        synced += 1;

        if (options?.pruneVerified) {
          const localMd5 = await computeFileMd5(filePath);
          let remoteMd5 = driveFile.md5Checksum;
          if (!remoteMd5 && driveFile.id) {
            const meta = await this.getFileMetadata(driveFile.id);
            remoteMd5 = meta.md5Checksum;
          }
          if (remoteMd5 && remoteMd5.toLowerCase() === localMd5.toLowerCase()) {
            fs.unlinkSync(filePath);
            pruned += 1;
          }
        }

        options?.onFileSynced?.(filePath, driveFile);
      } catch {
        failed.push(filePath);
      }
    }

    return { synced, pruned, failed };
  }

  async uploadFromUrl(
    url: string,
    folderName: string,
    makePublic = true,
    fileName?: string
  ): Promise<drive_v3.Schema$File> {
    const response = await fetch(url);
    if (!response.ok) {
      throw new Error(`Failed to fetch URL (${response.status} ${response.statusText}): ${url}`);
    }

    let resolvedName = fileName;
    if (!resolvedName) {
      try {
        const urlPath = new URL(url).pathname;
        resolvedName = path.basename(urlPath) || 'download.bin';
      } catch {
        resolvedName = 'download.bin';
      }
    }

    const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'gdrive-url-'));
    const tmpFile = path.join(tmpDir, path.basename(resolvedName) || 'download.bin');
    try {
      const arrayBuf = await response.arrayBuffer();
      fs.writeFileSync(tmpFile, Buffer.from(arrayBuf));
      return await this.uploadFile(tmpFile, folderName, makePublic, resolvedName);
    } finally {
      fs.rmSync(tmpDir, { recursive: true, force: true });
    }
  }

  async exportFile(fileId: string, exportMimeType: string, destPath?: string): Promise<Buffer> {
    const buf = await this.callWithRetry(async () => {
      const drive = await this.getService();
      const res = await drive.files.export(
        { fileId, mimeType: exportMimeType },
        { responseType: 'arraybuffer' }
      );
      const data = res.data as unknown;
      if (Buffer.isBuffer(data)) return data;
      if (data instanceof ArrayBuffer) return Buffer.from(data);
      if (ArrayBuffer.isView(data)) return Buffer.from(data.buffer, data.byteOffset, data.byteLength);
      if (typeof data === 'string') return Buffer.from(data, 'utf-8');
      return Buffer.from(data as ArrayBuffer);
    });

    if (destPath) {
      fs.mkdirSync(path.dirname(destPath), { recursive: true });
      fs.writeFileSync(destPath, buf);
    }
    return buf;
  }

  private async collectZipBuffer(fileIds: string[]): Promise<Buffer> {
    const usedNames = new Set<string>();
    const entries: Array<{ name: string; data: Buffer }> = [];

    for (const fileId of fileIds) {
      const meta = await this.getFileMetadata(fileId);
      const rawName = path.basename(meta.name ?? `${fileId}.bin`) || `${fileId}.bin`;
      let entryName = rawName;
      let counter = 1;
      while (usedNames.has(entryName)) {
        const ext = path.extname(rawName);
        const base = path.basename(rawName, ext);
        entryName = `${base}_${counter}${ext}`;
        counter += 1;
      }
      usedNames.add(entryName);

      const stream = await this.getFileStream(fileId);
      const data = await streamToBuffer(stream);
      entries.push({ name: entryName, data });
    }

    return buildZipArchive(entries);
  }

  async createZipFromDriveFiles(fileIds: string[], destZipPath: string): Promise<string> {
    const zipBuffer = await this.collectZipBuffer(fileIds);
    fs.mkdirSync(path.dirname(destZipPath), { recursive: true });
    fs.writeFileSync(destZipPath, zipBuffer);
    return destZipPath;
  }

  async serveZip(fileIds: string[], res: ServerResponse, zipFilename = 'archive.zip'): Promise<void> {
    const zipBuffer = await this.collectZipBuffer(fileIds);
    const safeName = path.basename(zipFilename) || 'archive.zip';
    res.writeHead(200, {
      'Content-Type': 'application/zip',
      'Content-Disposition': `attachment; filename="${safeName}"`,
      'Content-Length': String(zipBuffer.length),
    });
    res.end(zipBuffer);
  }

  async serveOptimizedImage(
    fileId: string,
    res: ServerResponse,
    options?: { width?: number; quality?: number; format?: 'webp' | 'jpeg' | 'png'; watermarkText?: string; req?: IncomingMessage }
  ): Promise<void> {
    const meta = await this.getFileMetadata(fileId);
    const mimeType = meta.mimeType ?? 'application/octet-stream';
    const isImage = mimeType.startsWith('image/') && mimeType !== 'image/svg+xml';
    const format = options?.format ?? 'webp';
    const quality = options?.quality ?? 80;
    const width = options?.width;
    const watermarkText = options?.watermarkText?.trim() ?? '';

    const cacheKeyRaw = `${fileId}:${meta.md5Checksum ?? ''}:w=${width ?? 'orig'}:q=${quality}:f=${isImage ? format : 'raw'}:wm=${watermarkText}`;
    const cacheHash = crypto.createHash('sha256').update(cacheKeyRaw).digest('hex').slice(0, 32);
    const deterministicEtag = `"opt-${cacheHash}"`;
    const fallbackEtag = meta.md5Checksum ? `"${meta.md5Checksum}"` : deterministicEtag;

    const ifNoneMatch = options?.req?.headers['if-none-match'];
    if (ifNoneMatch && (ifNoneMatch === deterministicEtag || ifNoneMatch === fallbackEtag)) {
      res.writeHead(304, { ETag: ifNoneMatch });
      res.end();
      return;
    }

    const memCached = this.optimizedImageCache.get(cacheHash);
    if (memCached) {
      res.writeHead(200, {
        'Content-Type': memCached.mimeType,
        'Content-Length': String(memCached.data.length),
        'Cache-Control': 'public, max-age=86400',
        ETag: memCached.mimeType === mimeType ? fallbackEtag : deterministicEtag,
        'X-Cache': 'HIT',
      });
      res.end(memCached.data);
      return;
    }

    if (this.imageCacheDir) {
      const metaPath = path.join(this.imageCacheDir, `${cacheHash}.json`);
      const binPath = path.join(this.imageCacheDir, `${cacheHash}.bin`);
      if (fs.existsSync(metaPath) && fs.existsSync(binPath)) {
        try {
          const cachedMeta = JSON.parse(fs.readFileSync(metaPath, 'utf-8')) as { mimeType: string; etag: string };
          const cachedData = fs.readFileSync(binPath);
          this.optimizedImageCache.set(cacheHash, { mimeType: cachedMeta.mimeType, data: cachedData });
          res.writeHead(200, {
            'Content-Type': cachedMeta.mimeType,
            'Content-Length': String(cachedData.length),
            'Cache-Control': 'public, max-age=86400',
            ETag: cachedMeta.etag,
            'X-Cache': 'HIT',
          });
          res.end(cachedData);
          return;
        } catch {
          // Ignore corrupt cache entry and regenerate
        }
      }
    }

    const storeCache = (outMime: string, outBuf: Buffer, etag: string): void => {
      if (this.optimizedImageCache.size >= 200) {
        const firstKey = this.optimizedImageCache.keys().next().value;
        if (firstKey) this.optimizedImageCache.delete(firstKey);
      }
      this.optimizedImageCache.set(cacheHash, { mimeType: outMime, data: outBuf });
      if (this.imageCacheDir) {
        fs.mkdirSync(this.imageCacheDir, { recursive: true });
        fs.writeFileSync(path.join(this.imageCacheDir, `${cacheHash}.json`), JSON.stringify({ mimeType: outMime, etag }));
        fs.writeFileSync(path.join(this.imageCacheDir, `${cacheHash}.bin`), outBuf);
      }
    };

    if (isImage) {
      try {
        const sharpModuleName = 'sharp';
        const sharpMod = (await import(sharpModuleName)) as {
          default?: (input: Buffer) => {
            resize: (width: number) => unknown;
            composite: (overlays: Array<{ input: Buffer; gravity?: string }>) => unknown;
            webp: (opts: { quality: number }) => unknown;
            jpeg: (opts: { quality: number }) => unknown;
            png: (opts: { quality: number }) => unknown;
            toBuffer: () => Promise<Buffer>;
          };
        };
        const sharpFn = sharpMod.default ?? (sharpMod as unknown as typeof sharpMod.default);
        if (typeof sharpFn === 'function') {
          const stream = await this.getFileStream(fileId);
          const inputBuf = await streamToBuffer(stream);
          let img = sharpFn(inputBuf) as unknown as {
            resize: (width: number) => typeof img;
            composite: (overlays: Array<{ input: Buffer; gravity?: string }>) => typeof img;
            webp: (opts: { quality: number }) => typeof img;
            jpeg: (opts: { quality: number }) => typeof img;
            png: (opts: { quality: number }) => typeof img;
            toBuffer: () => Promise<Buffer>;
          };
          if (width) {
            img = img.resize(width);
          }
          if (watermarkText) {
            const escapedText = watermarkText
              .replace(/&/g, '&amp;')
              .replace(/</g, '&lt;')
              .replace(/>/g, '&gt;')
              .replace(/"/g, '&quot;')
              .replace(/'/g, '&#39;');
            const svgWidth = Math.max(240, Math.min(800, watermarkText.length * 16 + 48));
            const svgHeight = 64;
            const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="${svgWidth}" height="${svgHeight}"><text x="${svgWidth - 16}" y="${svgHeight - 20}" text-anchor="end" font-family="sans-serif" font-size="24" font-weight="bold" fill="rgba(255,255,255,0.75)" stroke="rgba(0,0,0,0.45)" stroke-width="1">${escapedText}</text></svg>`;
            img = img.composite([{ input: Buffer.from(svg, 'utf-8'), gravity: 'southeast' }]);
          }
          img = img[format]({ quality });
          const outBuf = await img.toBuffer();
          const outMime = `image/${format}`;
          storeCache(outMime, outBuf, deterministicEtag);

          res.writeHead(200, {
            'Content-Type': outMime,
            'Content-Length': String(outBuf.length),
            'Cache-Control': 'public, max-age=86400',
            ETag: deterministicEtag,
            'X-Cache': 'MISS',
          });
          res.end(outBuf);
          return;
        }
      } catch {
        // sharp not installed or image processing failed; fall back to original bytes
      }
    }

    const stream = await this.getFileStream(fileId);
    const rawBuf = await streamToBuffer(stream);
    storeCache(mimeType, rawBuf, fallbackEtag);
    const headers: Record<string, string> = {
      'Content-Type': mimeType,
      'Content-Length': String(rawBuf.length),
      'Cache-Control': 'public, max-age=86400',
      ETag: fallbackEtag,
      'X-Cache': 'MISS',
    };
    res.writeHead(200, headers);
    res.end(rawBuf);
  }

  async getThumbnailStream(
    fileId: string,
    width = 400
  ): Promise<{ stream: Readable; contentType: string; contentLength?: string } | null> {
    const meta = await this.getFileMetadata(fileId);
    if (!meta.thumbnailLink) {
      return null;
    }
    await this.getService();
    const thumbUrl = meta.thumbnailLink.replace(/=s\d+/, `=s${Math.max(64, width)}`);
    const requester = this.oauth2Client ?? (await this.googleAuth?.getClient());
    if (!requester) {
      throw new Error('Google Drive Auth Required: No active auth client.');
    }
    const resp = await requester.request<Readable>({
      url: thumbUrl,
      responseType: 'stream',
    });
    return {
      stream: resp.data,
      contentType: String(resp.headers['content-type'] ?? 'image/jpeg'),
      contentLength: resp.headers['content-length'] ? String(resp.headers['content-length']) : undefined,
    };
  }

  async serveThumbnail(fileId: string, res: ServerResponse, width = 400): Promise<void> {
    const thumb = await this.getThumbnailStream(fileId, width);
    if (!thumb) {
      res.writeHead(404);
      res.end('Thumbnail not available');
      return;
    }

    const headers: Record<string, string> = {
      'Content-Type': thumb.contentType,
      'Cache-Control': 'public, max-age=86400',
    };
    if (thumb.contentLength) {
      headers['Content-Length'] = thumb.contentLength;
    }
    res.writeHead(200, headers);
    await pipeline(thumb.stream, res);
  }

  async listFiles(folderName: string, pageSize = 50): Promise<drive_v3.Schema$File[]> {
    const { files } = await this.listFilesPaginated(folderName, pageSize);
    return files;
  }

  async listFilesPaginated(
    folderName: string,
    pageSize = 50,
    pageToken?: string
  ): Promise<PaginatedFilesResult> {
    return this.callWithRetry(async () => {
      const drive = await this.getService();
      const folderId = await this.getOrCreateFolderPath(folderName);
      const res = await drive.files.list({
        q: `'${folderId}' in parents and trashed = false`,
        pageSize,
        ...(pageToken ? { pageToken } : {}),
        fields: 'nextPageToken, files(id, name, mimeType, size, hasThumbnail, thumbnailLink, videoMediaMetadata, createdTime)',
        orderBy: 'createdTime desc',
        ...this.getDriveListParams(),
      });
      return {
        files: res.data.files ?? [],
        nextPageToken: res.data.nextPageToken ?? undefined,
      };
    });
  }

  async searchFiles(
    query: string,
    pageSize = 20,
    pageToken?: string
  ): Promise<PaginatedFilesResult> {
    return this.callWithRetry(async () => {
      const drive = await this.getService();
      const res = await drive.files.list({
        q: query,
        pageSize,
        ...(pageToken ? { pageToken } : {}),
        fields: 'nextPageToken, files(id, name, mimeType, size, md5Checksum, hasThumbnail, thumbnailLink, videoMediaMetadata, createdTime, parents)',
        ...this.getDriveListParams(),
      });
      return {
        files: res.data.files ?? [],
        nextPageToken: res.data.nextPageToken ?? undefined,
      };
    });
  }

  async watchFile(
    fileId: string,
    webhookUrl: string,
    options?: { channelId?: string; token?: string; expirationMs?: number }
  ): Promise<drive_v3.Schema$Channel> {
    return this.callWithRetry(async () => {
      const drive = await this.getService();
      const channelId = options?.channelId ?? crypto.randomUUID();
      const res = await drive.files.watch({
        fileId,
        supportsAllDrives: this.supportsAllDrives,
        requestBody: {
          id: channelId,
          type: 'web_hook',
          address: webhookUrl,
          ...(options?.token ? { token: options.token } : {}),
          ...(options?.expirationMs ? { expiration: String(Date.now() + options.expirationMs) } : {}),
        },
      });
      return res.data;
    });
  }

  async watchChanges(
    webhookUrl: string,
    options?: { pageToken?: string; channelId?: string; token?: string; expirationMs?: number }
  ): Promise<drive_v3.Schema$Channel> {
    return this.callWithRetry(async () => {
      const drive = await this.getService();
      let pageToken = options?.pageToken;
      if (!pageToken) {
        const startRes = await drive.changes.getStartPageToken({
          supportsAllDrives: this.supportsAllDrives,
          ...(this.sharedDriveId ? { driveId: this.sharedDriveId } : {}),
        });
        pageToken = startRes.data.startPageToken ?? undefined;
      }
      if (!pageToken) {
        throw new Error('Failed to obtain startPageToken for Drive changes watch.');
      }
      const channelId = options?.channelId ?? crypto.randomUUID();
      const res = await drive.changes.watch({
        pageToken,
        supportsAllDrives: this.supportsAllDrives,
        includeItemsFromAllDrives: this.supportsAllDrives,
        ...(this.sharedDriveId ? { driveId: this.sharedDriveId } : {}),
        requestBody: {
          id: channelId,
          type: 'web_hook',
          address: webhookUrl,
          ...(options?.token ? { token: options.token } : {}),
          ...(options?.expirationMs ? { expiration: String(Date.now() + options.expirationMs) } : {}),
        },
      });
      return res.data;
    });
  }

  async stopChannel(channelId: string, resourceId: string): Promise<void> {
    await this.callWithRetry(async () => {
      const drive = await this.getService();
      await drive.channels.stop({
        requestBody: {
          id: channelId,
          resourceId,
        },
      });
    });
  }

  async getStorageQuota(): Promise<StorageQuota> {
    return this.callWithRetry(async () => {
      const drive = await this.getService();
      const res = await drive.about.get({ fields: 'storageQuota' });
      const quota = res.data.storageQuota ?? {};
      const limit = Number(quota.limit ?? 0);
      const usage = Number(quota.usage ?? 0);
      const usageInDrive = Number(quota.usageInDrive ?? 0);
      const freeBytes = limit > 0 ? Math.max(0, limit - usage) : 0;
      return { limit, usage, usageInDrive, freeBytes };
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

  async checkHealth(): Promise<HealthCheckResult> {
    const errors: string[] = [];
    const credentialsExists = fs.existsSync(this.credentialsPath);
    let authMode: HealthCheckResult['authMode'] = 'unknown';

    if (!credentialsExists) {
      errors.push(`Credentials file not found: ${this.credentialsPath}`);
    } else if (this.isServiceAccount()) {
      authMode = 'service_account';
    } else {
      try {
        const raw = JSON.parse(fs.readFileSync(this.credentialsPath, 'utf-8')) as {
          web?: unknown;
          installed?: unknown;
        };
        if (raw.web || raw.installed) {
          authMode = 'oauth2';
        } else {
          errors.push('Invalid credentials.json: missing web or installed OAuth2 client configuration.');
        }
      } catch (err) {
        errors.push(`Failed to parse credentials file: ${err instanceof Error ? err.message : String(err)}`);
      }
    }

    const tokenExists = Boolean(this.tokenPath && fs.existsSync(this.tokenPath));
    if (authMode === 'oauth2' && !tokenExists) {
      errors.push(`Token file not found: ${this.tokenPath ?? '(unset)'}`);
    }

    let driveConnected = false;
    try {
      await this.getStorageQuota();
      driveConnected = true;
    } catch (err) {
      errors.push(`Drive connection failed: ${err instanceof Error ? err.message : String(err)}`);
    }

    let ffmpegAvailable = false;
    try {
      execFileSync('ffmpeg', ['-version'], { stdio: 'ignore' });
      ffmpegAvailable = true;
    } catch {
      ffmpegAvailable = false;
    }

    let sharpAvailable = false;
    try {
      const sharpModuleName = 'sharp';
      await import(sharpModuleName);
      sharpAvailable = true;
    } catch {
      sharpAvailable = false;
    }

    return {
      credentialsExists,
      authMode,
      tokenExists,
      driveConnected,
      signingSecretConfigured: this.signingSecret.length > 0,
      ffmpegAvailable,
      sharpAvailable,
      errors,
    };
  }

  static ensureWebCompatibleVideo(filePath: string, targetFormat: 'webm' | 'mp4' = 'webm'): string {
    const ext = path.extname(filePath).toLowerCase().replace(/^\./, '');
    const videoExts = new Set(['mp4', 'mov', 'mkv', 'avi', 'webm', 'm4v', 'flv', 'wmv', '3gp', 'ts', 'mts', 'm2ts', 'ogv', 'mpeg', 'mpg']);
    if (!videoExts.has(ext)) {
      return filePath;
    }

    try {
      const codec = execFileSync(
        'ffprobe',
        ['-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=codec_name', '-of', 'default=noprint_wrappers=1:nokey=1', filePath],
        { encoding: 'utf-8', stdio: ['ignore', 'pipe', 'ignore'] }
      ).trim().toLowerCase();
      const imageCodecs = new Set(['mjpeg', 'png', 'webp', 'bmp', 'tiff', 'gif', 'avif']);
      if (!codec || imageCodecs.has(codec)) {
        return filePath;
      }
      if (targetFormat === 'mp4') {
        if (codec === 'h264' && ext === 'mp4') {
          return filePath;
        }
        const outPath = path.join(os.tmpdir(), `gdrive_web_${Date.now()}.mp4`);
        execFileSync(
          'ffmpeg',
          ['-y', '-i', filePath, '-c:v', 'libx264', '-preset', 'fast', '-crf', '23', '-c:a', 'aac', '-movflags', '+faststart', outPath],
          { stdio: 'ignore' }
        );
        if (fs.existsSync(outPath) && fs.statSync(outPath).size > 0) {
          return outPath;
        }
        if (fs.existsSync(outPath)) fs.unlinkSync(outPath);
      } else {
        if (['vp8', 'vp9', 'av1'].includes(codec) && ext === 'webm') {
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
      }
    } catch {
      // ffmpeg/ffprobe unavailable or non-video file
    }
    return filePath;
  }
}
