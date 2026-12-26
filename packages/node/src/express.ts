import type { IncomingMessage, ServerResponse } from 'node:http';
import type { GoogleDriveService } from './GoogleDriveService.js';

export interface ExpressLikeRequest extends IncomingMessage {
  params?: Record<string, string>;
  query?: Record<string, unknown>;
  ip?: string;
  path?: string;
  originalUrl?: string;
}

export interface ExpressLikeResponse extends ServerResponse {
  status?: (code: number) => ExpressLikeResponse;
  send?: (body: unknown) => ExpressLikeResponse;
}

export type FileIdLookup<TReq extends ExpressLikeRequest = ExpressLikeRequest> = (
  req: TReq
) => string | null | undefined | Promise<string | null | undefined>;

export interface ExpressMediaHandlerOptions<
  TReq extends ExpressLikeRequest = ExpressLikeRequest,
  TRes extends ExpressLikeResponse = ExpressLikeResponse,
> {
  requireSignedUrl?: boolean;
  allowedDomains?: string[];
  strictReferer?: boolean;
  bindIp?: boolean;
  secret?: string;
  getPublicId?: (req: TReq, fileId: string) => string;
  download?: boolean;
  blockDirectVisit?: boolean;
  thumbnailWidth?: number;
  onError?: (err: unknown, req: TReq, res: TRes) => void;
}

function sendPlain(res: ExpressLikeResponse, statusCode: number, message: string): void {
  if (res.headersSent) {
    return;
  }
  res.writeHead(statusCode, { 'Content-Type': 'text/plain; charset=utf-8' });
  res.end(message);
}

export function createExpressMediaHandler<
  TReq extends ExpressLikeRequest = ExpressLikeRequest,
  TRes extends ExpressLikeResponse = ExpressLikeResponse,
>(
  drive: GoogleDriveService,
  lookupFileId: FileIdLookup<TReq>,
  options: ExpressMediaHandlerOptions<TReq, TRes> = {}
): (req: TReq, res: TRes, next?: (err?: unknown) => void) => Promise<void> {
  return async (req: TReq, res: TRes, next?: (err?: unknown) => void): Promise<void> => {
    try {
      const fileId = await lookupFileId(req);
      if (!fileId) {
        sendPlain(res, 404, 'Not found');
        return;
      }

      if (options.requireSignedUrl) {
        const publicId = options.getPublicId ? options.getPublicId(req, fileId) : fileId;
        const bindKey = options.bindIp ? (req.ip ?? req.socket?.remoteAddress ?? '') : '';
        const allowed = drive.verifyRequestAccess(publicId, req, {
          allowedDomains: options.allowedDomains,
          bindKey,
          strictReferer: options.strictReferer,
          secret: options.secret,
        });
        if (!allowed) {
          sendPlain(res, 403, 'Forbidden');
          return;
        }
      }

      const rawUrl = req.originalUrl ?? req.url ?? '/';
      const parsedUrl = new URL(rawUrl, 'http://localhost');
      const thumbParam = parsedUrl.searchParams.get('thumb') ?? req.query?.thumb;
      const isThumb = thumbParam === '1' || thumbParam === 'true' || thumbParam === true;

      if (isThumb) {
        const widthParam = Number(parsedUrl.searchParams.get('w') ?? options.thumbnailWidth ?? 400);
        const width = Number.isFinite(widthParam) && widthParam > 0 ? widthParam : 400;
        await drive.serveThumbnail(fileId, res, width);
        return;
      }

      const downloadParam = parsedUrl.searchParams.get('download') ?? req.query?.download;
      const download = options.download ?? (downloadParam === '1' || downloadParam === 'true' || downloadParam === true);

      await drive.serveFile(fileId, req, res, {
        download,
        blockDirectVisit: options.blockDirectVisit,
      });
    } catch (err: unknown) {
      if (options.onError) {
        options.onError(err, req, res);
        return;
      }
      if (next) {
        next(err);
        return;
      }
      sendPlain(res, 500, 'Internal Server Error');
    }
  };
}
