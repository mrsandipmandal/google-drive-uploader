import path from 'node:path';
import type { IncomingMessage } from 'node:http';
import { Readable } from 'node:stream';
import type { GoogleDriveService } from './GoogleDriveService.js';

export interface WebMediaHandlerContext {
  params?: Record<string, string> | Promise<Record<string, string>>;
}

export type WebFileIdLookup = (
  req: Request,
  context?: WebMediaHandlerContext
) => string | null | undefined | Promise<string | null | undefined>;

export interface WebMediaHandlerOptions {
  requireSignedUrl?: boolean;
  allowedDomains?: string[];
  strictReferer?: boolean;
  bindIp?: boolean;
  secret?: string;
  getPublicId?: (req: Request, fileId: string, context?: WebMediaHandlerContext) => string;
  download?: boolean;
  blockDirectVisit?: boolean;
  thumbnailWidth?: number;
  onError?: (err: unknown, req: Request) => Response | Promise<Response>;
}

function plainResponse(status: number, message: string): Response {
  return new Response(message, {
    status,
    headers: { 'Content-Type': 'text/plain; charset=utf-8' },
  });
}

export function createWebMediaHandler(
  drive: GoogleDriveService,
  lookupFileId: WebFileIdLookup,
  options: WebMediaHandlerOptions = {}
): (req: Request, context?: WebMediaHandlerContext) => Promise<Response> {
  return async (req: Request, context?: WebMediaHandlerContext): Promise<Response> => {
    try {
      const fileId = await lookupFileId(req, context);
      if (!fileId) {
        return plainResponse(404, 'Not found');
      }

      if (options.requireSignedUrl) {
        const publicId = options.getPublicId ? options.getPublicId(req, fileId, context) : fileId;
        const bindKey = options.bindIp
          ? (req.headers.get('x-forwarded-for')?.split(',')[0]?.trim() ??
            req.headers.get('x-real-ip') ??
            '')
          : '';
        const reqLike = {
          url: req.url,
          headers: Object.fromEntries(req.headers.entries()),
        } as unknown as IncomingMessage;

        const allowed = drive.verifyRequestAccess(publicId, reqLike, {
          allowedDomains: options.allowedDomains,
          bindKey,
          strictReferer: options.strictReferer,
          secret: options.secret,
        });
        if (!allowed) {
          return plainResponse(403, 'Forbidden');
        }
      }

      if (options.blockDirectVisit && req.headers.get('sec-fetch-dest') !== 'image') {
        return new Response(null, {
          status: 200,
          headers: {
            'Content-Type': 'application/octet-stream',
            'Content-Length': '0',
          },
        });
      }

      const parsedUrl = new URL(req.url, 'http://localhost');
      const thumbParam = parsedUrl.searchParams.get('thumb');
      const isThumb = thumbParam === '1' || thumbParam === 'true';

      if (isThumb) {
        const widthParam = Number(parsedUrl.searchParams.get('w') ?? options.thumbnailWidth ?? 400);
        const width = Number.isFinite(widthParam) && widthParam > 0 ? widthParam : 400;
        const thumb = await drive.getThumbnailStream(fileId, width);
        if (!thumb) {
          return plainResponse(404, 'Thumbnail not available');
        }
        const headers: Record<string, string> = {
          'Content-Type': thumb.contentType,
          'Cache-Control': 'public, max-age=86400',
        };
        if (thumb.contentLength) {
          headers['Content-Length'] = thumb.contentLength;
        }
        return new Response(Readable.toWeb(thumb.stream) as unknown as ReadableStream, {
          status: 200,
          headers,
        });
      }

      const meta = await drive.getFileMetadata(fileId);
      const etag = meta.md5Checksum ? `"${meta.md5Checksum}"` : undefined;

      if (etag && req.headers.get('if-none-match') === etag) {
        return new Response(null, {
          status: 304,
          headers: { ETag: etag },
        });
      }

      const mimeType = meta.mimeType ?? 'application/octet-stream';
      const fileName = path.basename(meta.name ?? `${fileId}.bin`);
      const downloadParam = parsedUrl.searchParams.get('download');
      const download = options.download ?? (downloadParam === '1' || downloadParam === 'true');
      const disposition = download ? 'attachment' : 'inline';
      const isSigned =
        parsedUrl.searchParams.has('token') || parsedUrl.searchParams.has('sig');
      const cacheControl = isSigned ? 'private, max-age=60' : 'public, max-age=86400';
      const rangeHeader = !download ? (req.headers.get('range') ?? undefined) : undefined;

      if (rangeHeader) {
        const rangeRes = await drive.getFileRangeResponse(fileId, rangeHeader);
        const headers: Record<string, string> = {
          'Content-Type': mimeType,
          'Accept-Ranges': 'bytes',
          'Cache-Control': cacheControl,
          'Content-Disposition': `${disposition}; filename="${fileName}"`,
        };
        if (rangeRes.headers['content-range']) {
          headers['Content-Range'] = rangeRes.headers['content-range'];
        }
        if (rangeRes.headers['content-length']) {
          headers['Content-Length'] = rangeRes.headers['content-length'];
        }
        if (etag) {
          headers['ETag'] = etag;
        }
        return new Response(Readable.toWeb(rangeRes.stream) as unknown as ReadableStream, {
          status: rangeRes.status,
          headers,
        });
      }

      const stream = await drive.getFileStream(fileId);
      const headers: Record<string, string> = {
        'Content-Type': mimeType,
        'Accept-Ranges': 'bytes',
        'Cache-Control': cacheControl,
        'Content-Disposition': `${disposition}; filename="${fileName}"`,
      };
      if (meta.size) {
        headers['Content-Length'] = String(meta.size);
      }
      if (etag) {
        headers['ETag'] = etag;
      }

      return new Response(Readable.toWeb(stream) as unknown as ReadableStream, {
        status: 200,
        headers,
      });
    } catch (err: unknown) {
      if (options.onError) {
        return await options.onError(err, req);
      }
      return plainResponse(500, 'Internal Server Error');
    }
  };
}
