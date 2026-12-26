import inspect
from typing import Any, Awaitable, Callable, List, Optional, Union

from .service import GoogleDriveService


def create_fastapi_router(
    drive: GoogleDriveService,
    lookup_file_id: Callable[[str], Union[Optional[str], Awaitable[Optional[str]]]],
    allowed_domains: Optional[List[str]] = None,
    require_signed_token: bool = True,
) -> Any:
    """Create a FastAPI APIRouter for serving Google Drive files with signed URLs and Range streaming."""
    from fastapi import APIRouter, HTTPException, Query, Request
    from fastapi.responses import Response, StreamingResponse

    router = APIRouter()

    @router.get("/{public_id}")
    async def serve_drive_file(
        public_id: str,
        request: Request,
        token: str = Query(default=""),
        expires: int = Query(default=0),
        sig: str = Query(default=""),
        download: bool = Query(default=False),
        thumb: bool = Query(default=False),
        w: int = Query(default=400),
    ) -> Response:
        headers_dict = dict(request.headers)
        if require_signed_token or token or sig:
            if not drive.verify_request_access(
                public_id=public_id,
                expires=expires,
                sig=sig,
                allowed_domains=allowed_domains,
                request_headers=headers_dict,
                token=token,
            ):
                raise HTTPException(status_code=403, detail="Forbidden")
        elif allowed_domains:
            headers_lower = {k.lower(): v for k, v in headers_dict.items()}
            if headers_lower.get("sec-fetch-site") == "cross-site":
                raise HTTPException(status_code=403, detail="Forbidden")

        file_id = lookup_file_id(public_id)
        if inspect.isawaitable(file_id):
            file_id = await file_id
        if not file_id:
            raise HTTPException(status_code=404, detail="Not found")

        if thumb:
            status_code, resp_headers, content = drive.prepare_thumbnail(file_id, width=w)
            return Response(content=content, status_code=status_code, headers=resp_headers)

        status_code, resp_headers, body_iter = drive.prepare_serve(
            file_id,
            download=download,
            request_headers=headers_dict,
        )
        if status_code == 304:
            return Response(status_code=304, headers=resp_headers)

        return StreamingResponse(body_iter, status_code=status_code, headers=resp_headers)

    return router
