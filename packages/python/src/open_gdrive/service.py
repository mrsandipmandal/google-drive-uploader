import base64
import hashlib
import hmac
import io
import json
import mimetypes
import os
import re
import shutil
import subprocess
import tempfile
import threading
import time
import uuid
import zipfile
from pathlib import Path
from typing import Any, Callable, Dict, Iterator, List, Optional, Tuple, TypeVar
from urllib.parse import quote, urlparse
from urllib.request import urlopen

from cryptography.hazmat.primitives.ciphers.aead import AESGCM
from google.auth.transport.requests import AuthorizedSession, Request
from google.oauth2 import service_account
from google.oauth2.credentials import Credentials
from google_auth_oauthlib.flow import Flow
from googleapiclient.discovery import build
from googleapiclient.errors import HttpError
from googleapiclient.http import MediaFileUpload, MediaIoBaseDownload

T = TypeVar("T")

SCOPES = ["https://www.googleapis.com/auth/drive.file"]


class GoogleDriveService:
    """Self-healing Google Drive service with OAuth2 auto-refresh, nested folders, and alt=media streaming."""

    def __init__(
        self,
        credentials_path: str,
        token_path: Optional[str] = None,
        signing_secret: Optional[str] = None,
    ) -> None:
        self.credentials_path = credentials_path
        self.token_path = token_path
        self.signing_secret = signing_secret if signing_secret is not None else os.environ.get("GDRIVE_SIGNING_SECRET", "")
        self._creds: Optional[Any] = None
        self._local = threading.local()
        self._lock = threading.Lock()
        self._metadata_cache: Dict[str, Tuple[float, Dict[str, Any]]] = {}
        self._metadata_cache_ttl: int = 300
        self._cache_lock = threading.Lock()
        self.supports_all_drives: bool = True
        self.shared_drive_id: Optional[str] = None
        self._image_cache_dir: Optional[str] = None
        self._optimized_image_cache: Dict[str, Tuple[str, bytes]] = {}

    def set_shared_drive(
        self,
        drive_id: Optional[str] = None,
        supports_all_drives: bool = True,
    ) -> "GoogleDriveService":
        """Configure Shared Drive (Team Drive) support for API requests."""
        self.shared_drive_id = drive_id
        self.supports_all_drives = bool(supports_all_drives)
        return self

    def set_image_cache_dir(self, cache_dir: Optional[str]) -> "GoogleDriveService":
        """Configure an optional disk directory for caching optimized images."""
        if cache_dir is not None:
            Path(cache_dir).mkdir(parents=True, exist_ok=True)
        self._image_cache_dir = cache_dir
        return self

    def _list_drive_kwargs(self) -> Dict[str, Any]:
        kwargs: Dict[str, Any] = {
            "supportsAllDrives": self.supports_all_drives,
            "includeItemsFromAllDrives": self.supports_all_drives,
        }
        if self.shared_drive_id:
            kwargs["driveId"] = self.shared_drive_id
            kwargs["corpora"] = "drive"
        return kwargs

    def get_auth_url(self, redirect_uri: str) -> str:
        """Generate the OAuth2 authorization URL."""
        flow = Flow.from_client_secrets_file(
            self.credentials_path,
            scopes=SCOPES,
            redirect_uri=redirect_uri,
        )
        auth_url, _ = flow.authorization_url(
            access_type="offline",
            prompt="select_account consent",
        )
        return auth_url

    def authenticate(self, code: str, redirect_uri: str) -> Dict[str, Any]:
        """Exchange authorization code for tokens and persist token.json."""
        flow = Flow.from_client_secrets_file(
            self.credentials_path,
            scopes=SCOPES,
            redirect_uri=redirect_uri,
        )
        flow.fetch_token(code=code)
        creds = flow.credentials
        self._creds = creds
        data = json.loads(creds.to_json())
        self._save_token(data)
        self._local = threading.local()
        return data

    def get_service(self) -> Any:
        """Return a thread-local authenticated Drive v3 service, refreshing tokens if needed."""
        svc = getattr(self._local, "service", None)
        if svc is not None:
            return svc

        with self._lock:
            self._refresh_access_token()
            if self._creds is None or not self._creds.valid:
                raise RuntimeError(
                    "Google Drive Auth Required: Token file missing or invalid. Please authenticate."
                )
            creds = self._creds

        svc = build("drive", "v3", credentials=creds, cache_discovery=False)
        self._local.service = svc
        return svc

    def _save_token(self, token_data: Dict[str, Any]) -> None:
        if not self.token_path:
            raise ValueError("token_path is required to persist OAuth2 tokens.")
        if "token" in token_data and "access_token" not in token_data:
            token_data["access_token"] = token_data["token"]
        parent = Path(self.token_path).parent
        parent.mkdir(parents=True, exist_ok=True)
        Path(self.token_path).write_text(json.dumps(token_data), encoding="utf-8")

    def _is_service_account(self) -> bool:
        if not self.credentials_path or not os.path.exists(self.credentials_path):
            return False
        try:
            raw = json.loads(Path(self.credentials_path).read_text(encoding="utf-8"))
        except (OSError, json.JSONDecodeError):
            return False
        return isinstance(raw, dict) and raw.get("type") == "service_account"

    def _load_client_config(self) -> Dict[str, Any]:
        raw = json.loads(Path(self.credentials_path).read_text(encoding="utf-8"))
        return raw.get("web") or raw.get("installed") or raw

    def _refresh_access_token(self, force: bool = False) -> None:
        if self._is_service_account():
            creds = service_account.Credentials.from_service_account_file(
                self.credentials_path,
                scopes=SCOPES,
            )
            if force or not creds.valid:
                creds.refresh(Request())
            self._creds = creds
            return

        if not self.token_path or not os.path.exists(self.token_path):
            return

        token_data = json.loads(Path(self.token_path).read_text(encoding="utf-8"))
        if not isinstance(token_data, dict):
            return

        # Support tokens generated by PHP/Node (which omit client_id/client_secret/token_uri)
        if "client_id" not in token_data or "client_secret" not in token_data:
            cfg = self._load_client_config()
            token_data.setdefault("client_id", cfg.get("client_id"))
            token_data.setdefault("client_secret", cfg.get("client_secret"))
            token_data.setdefault("token_uri", cfg.get("token_uri", "https://oauth2.googleapis.com/token"))

        if "token" not in token_data and "access_token" in token_data:
            token_data["token"] = token_data["access_token"]

        creds = Credentials.from_authorized_user_info(token_data, SCOPES)
        if (force or creds.expired) and creds.refresh_token:
            creds.refresh(Request())
            self._save_token(json.loads(creds.to_json()))

        self._creds = creds

    def _call_with_retry(self, fn: Callable[[], T]) -> T:
        try:
            return fn()
        except HttpError as exc:
            if getattr(exc.resp, "status", None) == 401:
                self._local.service = None
                with self._lock:
                    self._refresh_access_token(force=True)
                return fn()
            raise

    def get_or_create_folder(self, folder_name: str, parent_id: Optional[str] = None) -> str:
        """Find or create a single folder inside an optional parent folder."""
        def _op() -> str:
            service = self.get_service()
            escaped = folder_name.replace("'", "\\'")
            query = (
                f"mimeType='application/vnd.google-apps.folder' "
                f"and name='{escaped}' and trashed=false"
            )
            if parent_id:
                query += f" and '{parent_id}' in parents"
            elif self.shared_drive_id:
                query += f" and '{self.shared_drive_id}' in parents"

            res = service.files().list(
                q=query,
                fields="files(id, name)",
                spaces="drive",
                **self._list_drive_kwargs(),
            ).execute()
            files = res.get("files", [])
            if files:
                return files[0]["id"]

            metadata: Dict[str, Any] = {
                "name": folder_name,
                "mimeType": "application/vnd.google-apps.folder",
            }
            if parent_id:
                metadata["parents"] = [parent_id]
            elif self.shared_drive_id:
                metadata["parents"] = [self.shared_drive_id]

            folder = service.files().create(
                body=metadata,
                fields="id",
                supportsAllDrives=self.supports_all_drives,
            ).execute()
            return folder["id"]

        return self._call_with_retry(_op)

    def get_or_create_folder_path(self, folder_path: str) -> str:
        """Resolve or create nested slash-separated folder paths (e.g. 'App/Images')."""
        parts = [p.strip() for p in folder_path.strip("/").split("/") if p.strip()]
        parent_id: Optional[str] = None
        for part in parts:
            parent_id = self.get_or_create_folder(part, parent_id)
        if parent_id is None:
            raise ValueError("Folder path must not be empty.")
        return parent_id

    def upload_file(
        self,
        file_path: str,
        folder_name: str,
        make_public: bool = True,
        file_name: Optional[str] = None,
        on_progress: Optional[Callable[[int, int], None]] = None,
        deduplicate: bool = False,
    ) -> Dict[str, Any]:
        """Upload a local file to Google Drive inside folder_name."""
        if deduplicate:
            existing = self.find_by_md5(file_path, folder_name=folder_name)
            if existing is not None:
                return existing

        def _op() -> Dict[str, Any]:
            service = self.get_service()
            folder_id = self.get_or_create_folder_path(folder_name)
            name = file_name or os.path.basename(file_path)
            mime_type, _ = mimetypes.guess_type(file_path)
            mime_type = mime_type or "application/octet-stream"

            metadata = {"name": name, "parents": [folder_id]}
            media = MediaFileUpload(file_path, mimetype=mime_type, resumable=True)
            request = service.files().create(
                body=metadata,
                media_body=media,
                fields="id, name, webViewLink, webContentLink, mimeType, size",
                supportsAllDrives=self.supports_all_drives,
            )

            if on_progress is not None:
                total_size = os.path.getsize(file_path)
                response = None
                while response is None:
                    status, response = request.next_chunk()
                    if status:
                        on_progress(
                            int(status.resumable_progress),
                            int(status.total_size or total_size),
                        )
                on_progress(total_size, total_size)
                uploaded = response
            else:
                uploaded = request.execute()

            if make_public:
                self.set_public_permissions(uploaded["id"])
            return uploaded

        return self._call_with_retry(_op)

    def upload_files(
        self,
        file_paths: List[str],
        folder_name: str,
        make_public: bool = True,
    ) -> Dict[str, Dict[str, Any]]:
        """Upload multiple local files to the same folder."""
        results: Dict[str, Dict[str, Any]] = {}
        for path in file_paths:
            results[path] = self.upload_file(path, folder_name, make_public=make_public)
        return results

    def delete_file(self, file_id: str) -> None:
        """Permanently delete a file from Google Drive."""
        def _op() -> None:
            self.get_service().files().delete(
                fileId=file_id,
                supportsAllDrives=self.supports_all_drives,
            ).execute()

        self._call_with_retry(_op)
        self.clear_metadata_cache(file_id)

    def trash_file(self, file_id: str) -> Dict[str, Any]:
        """Move a file to the Google Drive trash (soft delete)."""
        def _op() -> Dict[str, Any]:
            return self.get_service().files().update(
                fileId=file_id,
                body={"trashed": True},
                fields="id, name, trashed",
                supportsAllDrives=self.supports_all_drives,
            ).execute()

        res = self._call_with_retry(_op)
        self.clear_metadata_cache(file_id)
        return res

    def restore_file(self, file_id: str) -> Dict[str, Any]:
        """Restore a trashed file from Google Drive trash."""
        def _op() -> Dict[str, Any]:
            return self.get_service().files().update(
                fileId=file_id,
                body={"trashed": False},
                fields="id, name, trashed",
                supportsAllDrives=self.supports_all_drives,
            ).execute()

        res = self._call_with_retry(_op)
        self.clear_metadata_cache(file_id)
        return res

    def move_file(self, file_id: str, target_folder_path: str) -> Dict[str, Any]:
        """Move a file to a different Drive folder path."""
        def _op() -> Dict[str, Any]:
            service = self.get_service()
            target_folder_id = self.get_or_create_folder_path(target_folder_path)
            meta = service.files().get(
                fileId=file_id,
                fields="parents",
                supportsAllDrives=self.supports_all_drives,
            ).execute()
            previous_parents = ",".join(meta.get("parents", []))
            update_kwargs: Dict[str, Any] = {
                "fileId": file_id,
                "addParents": target_folder_id,
                "fields": "id, name, parents",
                "supportsAllDrives": self.supports_all_drives,
            }
            if previous_parents:
                update_kwargs["removeParents"] = previous_parents
            return service.files().update(**update_kwargs).execute()

        res = self._call_with_retry(_op)
        self.clear_metadata_cache(file_id)
        return res

    @staticmethod
    def _file_md5(file_path: str) -> str:
        digest = hashlib.md5()
        with open(file_path, "rb") as fh:
            for chunk in iter(lambda: fh.read(65536), b""):
                digest.update(chunk)
        return digest.hexdigest()

    def find_by_md5(self, file_path: str, folder_name: Optional[str] = None) -> Optional[Dict[str, Any]]:
        """Find an existing non-trashed Drive file matching the local file's MD5 checksum."""
        md5_hex = self._file_md5(file_path)

        def _op() -> Optional[Dict[str, Any]]:
            service = self.get_service()
            query = "trashed=false and mimeType!='application/vnd.google-apps.folder'"
            if folder_name:
                folder_id = self.get_or_create_folder_path(folder_name)
                query += f" and '{folder_id}' in parents"

            page_token: Optional[str] = None
            while True:
                list_kwargs: Dict[str, Any] = {
                    "q": query,
                    "pageSize": 100,
                    "fields": "nextPageToken, files(id, name, webViewLink, webContentLink, mimeType, size, md5Checksum)",
                    "spaces": "drive",
                    **self._list_drive_kwargs(),
                }
                if page_token:
                    list_kwargs["pageToken"] = page_token
                res = service.files().list(**list_kwargs).execute()
                for item in res.get("files", []):
                    if (item.get("md5Checksum") or "").lower() == md5_hex.lower():
                        return item
                page_token = res.get("nextPageToken")
                if not page_token:
                    break
            return None

        return self._call_with_retry(_op)

    def rename_file(self, file_id: str, new_name: str) -> Dict[str, Any]:
        """Rename a file on Google Drive."""
        def _op() -> Dict[str, Any]:
            return self.get_service().files().update(
                fileId=file_id,
                body={"name": new_name},
                fields="id, name",
                supportsAllDrives=self.supports_all_drives,
            ).execute()

        res = self._call_with_retry(_op)
        self.clear_metadata_cache(file_id)
        return res

    def set_public_permissions(self, file_id: str) -> None:
        """Make a file publicly readable (anyone with link)."""
        def _op() -> None:
            self.get_service().permissions().create(
                fileId=file_id,
                body={"type": "anyone", "role": "reader"},
                supportsAllDrives=self.supports_all_drives,
            ).execute()

        self._call_with_retry(_op)
        self.clear_metadata_cache(file_id)

    def share_with_email(
        self,
        file_id: str,
        email: str,
        role: str = "reader",
        send_notification_email: bool = False,
    ) -> Dict[str, Any]:
        """Grant a specific user email reader, commenter, or writer access to a file."""
        if role not in {"reader", "commenter", "writer"}:
            raise ValueError(f"Invalid role {role!r}. Must be one of: reader, commenter, writer.")

        def _op() -> Dict[str, Any]:
            return self.get_service().permissions().create(
                fileId=file_id,
                body={"type": "user", "role": role, "emailAddress": email},
                sendNotificationEmail=send_notification_email,
                fields="id, type, role, emailAddress",
                supportsAllDrives=self.supports_all_drives,
            ).execute()

        res = self._call_with_retry(_op)
        self.clear_metadata_cache(file_id)
        return res

    def list_permissions(self, file_id: str) -> List[Dict[str, Any]]:
        """List all permissions configured on a Drive file."""
        def _op() -> List[Dict[str, Any]]:
            res = self.get_service().permissions().list(
                fileId=file_id,
                fields="permissions(id, type, role, emailAddress, displayName)",
                supportsAllDrives=self.supports_all_drives,
            ).execute()
            return res.get("permissions", [])

        return self._call_with_retry(_op)

    def revoke_permission(self, file_id: str, permission_id: str) -> None:
        """Revoke a specific permission from a Drive file."""
        def _op() -> None:
            self.get_service().permissions().delete(
                fileId=file_id,
                permissionId=permission_id,
                supportsAllDrives=self.supports_all_drives,
            ).execute()

        self._call_with_retry(_op)
        self.clear_metadata_cache(file_id)

    def create_resumable_upload_session(
        self,
        file_name: str,
        folder_name: str,
        mime_type: str = "application/octet-stream",
        origin: Optional[str] = None,
    ) -> str:
        """Initiate a Google Drive resumable upload session and return the upload session URI."""
        folder_id = self.get_or_create_folder_path(folder_name)
        supports = "true" if self.supports_all_drives else "false"
        url = f"https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&supportsAllDrives={supports}"
        body = json.dumps({"name": file_name, "parents": [folder_id], "mimeType": mime_type})
        headers: Dict[str, str] = {
            "Content-Type": "application/json; charset=UTF-8",
            "X-Upload-Content-Type": mime_type,
        }
        if origin:
            headers["Origin"] = origin

        def _op() -> str:
            resp, _ = self.get_service()._http.request(
                url,
                method="POST",
                body=body,
                headers=headers,
            )
            status = int(getattr(resp, "status", None) or resp.get("status", 0))
            if status >= 400:
                raise RuntimeError(f"Failed to create resumable upload session: HTTP {status}")
            location = resp.get("location") or resp.get("Location")
            if not location:
                raise RuntimeError("Resumable upload session response missing 'location' header.")
            return location

        return self._call_with_retry(_op)

    @staticmethod
    def get_embed_link(file_id: str) -> str:
        return f"https://drive.google.com/uc?export=view&id={file_id}"

    @staticmethod
    def get_preview_link(file_id: str) -> str:
        return f"https://drive.google.com/file/d/{file_id}/preview"

    @staticmethod
    def get_thumbnail_link(file_id: str, width: int = 200) -> str:
        return f"https://drive.google.com/thumbnail?sz=w{width}&id={file_id}"

    def set_metadata_cache_ttl(self, seconds: int) -> None:
        """Set the TTL (in seconds) for cached file metadata. Set to 0 to disable caching."""
        with self._cache_lock:
            self._metadata_cache_ttl = max(0, int(seconds))

    def clear_metadata_cache(self, file_id: Optional[str] = None) -> None:
        """Clear cached metadata for a specific file_id, or all entries if file_id is None."""
        with self._cache_lock:
            if file_id is None:
                self._metadata_cache.clear()
            else:
                self._metadata_cache.pop(file_id, None)

    def get_file_metadata(self, file_id: str) -> Dict[str, Any]:
        """Fetch file metadata from Google Drive (with thread-safe TTL caching)."""
        with self._cache_lock:
            ttl = self._metadata_cache_ttl
            if ttl > 0:
                entry = self._metadata_cache.get(file_id)
                if entry is not None:
                    cached_at, cached_data = entry
                    if (time.monotonic() - cached_at) < ttl:
                        return dict(cached_data)
                    del self._metadata_cache[file_id]

        def _op() -> Dict[str, Any]:
            return self.get_service().files().get(
                fileId=file_id,
                fields="id, name, mimeType, size, md5Checksum, hasThumbnail, thumbnailLink, videoMediaMetadata, imageMediaMetadata",
                supportsAllDrives=self.supports_all_drives,
            ).execute()

        result = self._call_with_retry(_op)
        with self._cache_lock:
            if self._metadata_cache_ttl > 0:
                self._metadata_cache[file_id] = (time.monotonic(), dict(result))
        return result

    def get_file_stream(self, file_id: str, chunk_size: int = 1048576) -> Iterator[bytes]:
        """Yield raw file bytes from Google Drive using alt=media."""
        def _create_request() -> Any:
            return self.get_service().files().get_media(
                fileId=file_id,
                supportsAllDrives=self.supports_all_drives,
            )

        request = self._call_with_retry(_create_request)
        buffer = io.BytesIO()
        downloader = MediaIoBaseDownload(buffer, request, chunksize=chunk_size)
        done = False
        while not done:
            _, done = downloader.next_chunk()
            data = buffer.getvalue()
            if data:
                yield data
                buffer.seek(0)
                buffer.truncate(0)

    def download_file(self, file_id: str, dest_path: str) -> None:
        """Download a Google Drive file reliably to dest_path using alt=media."""
        with open(dest_path, "wb") as fh:
            for chunk in self.get_file_stream(file_id):
                fh.write(chunk)

    def prepare_serve(
        self,
        file_id: str,
        download: bool = False,
        block_direct_visit: bool = False,
        request_headers: Optional[Dict[str, str]] = None,
    ) -> Tuple[int, Dict[str, str], Iterator[bytes]]:
        """
        Framework-agnostic HTTP response tuple (status_code, headers, body_iterator)
        supporting HTTP 206 Partial Content (Range requests) for video/audio playback.
        """
        headers_lower = {k.lower(): v for k, v in (request_headers or {}).items()}

        if block_direct_visit and headers_lower.get("sec-fetch-dest") != "image":
            return 200, {"Content-Type": "application/octet-stream", "Content-Length": "0"}, iter(())

        meta = self.get_file_metadata(file_id)
        md5 = meta.get("md5Checksum")
        etag = f'"{md5}"' if md5 else None

        if etag and headers_lower.get("if-none-match", "").strip() == etag:
            return 304, {"ETag": etag}, iter(())

        mime_type = meta.get("mimeType") or "application/octet-stream"
        file_name = os.path.basename(meta.get("name") or f"{file_id}.bin")
        disposition = "attachment" if download else "inline"
        range_header = None if download else headers_lower.get("range")

        if range_header:
            self.get_service()
            session = AuthorizedSession(self._creds)
            url = f"https://www.googleapis.com/drive/v3/files/{quote(file_id)}?alt=media&supportsAllDrives=true"
            resp = session.get(url, headers={"Range": range_header}, stream=True)
            status_code = 206 if resp.status_code == 206 else resp.status_code
            resp_headers: Dict[str, str] = {
                "Content-Type": mime_type,
                "Accept-Ranges": "bytes",
                "Cache-Control": "public, max-age=86400",
                "Content-Disposition": f'{disposition}; filename="{file_name}"',
            }
            if "Content-Range" in resp.headers:
                resp_headers["Content-Range"] = resp.headers["Content-Range"]
            if "Content-Length" in resp.headers:
                resp_headers["Content-Length"] = resp.headers["Content-Length"]
            if etag:
                resp_headers["ETag"] = etag

            def _iter_range() -> Iterator[bytes]:
                try:
                    for chunk in resp.iter_content(chunk_size=65536):
                        if chunk:
                            yield chunk
                finally:
                    resp.close()

            return status_code, resp_headers, _iter_range()

        resp_headers = {
            "Content-Type": mime_type,
            "Accept-Ranges": "bytes",
            "Cache-Control": "public, max-age=86400",
            "Content-Disposition": f'{disposition}; filename="{file_name}"',
        }
        if meta.get("size"):
            resp_headers["Content-Length"] = str(meta["size"])
        if etag:
            resp_headers["ETag"] = etag

        return 200, resp_headers, self.get_file_stream(file_id)

    def prepare_thumbnail(self, file_id: str, width: int = 400) -> Tuple[int, Dict[str, str], bytes]:
        """Proxy Google Drive's auto-generated thumbnail for videos, PDFs, or images."""
        meta = self.get_file_metadata(file_id)
        thumb_url = meta.get("thumbnailLink")
        if not thumb_url:
            return 404, {"Content-Type": "text/plain"}, b"Thumbnail not available"

        thumb_url = re.sub(r"=s\d+", f"=s{max(64, width)}", thumb_url)
        self.get_service()
        session = AuthorizedSession(self._creds)
        resp = session.get(thumb_url)
        if resp.status_code >= 400:
            return resp.status_code, {"Content-Type": "text/plain"}, b"Thumbnail fetch failed"

        headers = {
            "Content-Type": resp.headers.get("Content-Type", "image/jpeg"),
            "Content-Length": str(len(resp.content)),
            "Cache-Control": "public, max-age=86400",
        }
        return 200, headers, resp.content

    def list_files(self, folder_name: str, page_size: int = 50) -> List[Dict[str, Any]]:
        """List files inside a Drive folder (supports nested paths)."""
        return self.list_files_paginated(folder_name, page_size=page_size)["files"]

    def list_files_paginated(
        self,
        folder_name: str,
        page_size: int = 50,
        page_token: Optional[str] = None,
    ) -> Dict[str, Any]:
        """List files inside a Drive folder with pagination support."""
        def _op() -> Dict[str, Any]:
            service = self.get_service()
            folder_id = self.get_or_create_folder_path(folder_name)
            kwargs: Dict[str, Any] = {
                "q": f"'{folder_id}' in parents and trashed = false",
                "pageSize": page_size,
                "fields": "nextPageToken, files(id, name, mimeType, size, hasThumbnail, thumbnailLink, videoMediaMetadata, createdTime)",
                "orderBy": "createdTime desc",
                **self._list_drive_kwargs(),
            }
            if page_token:
                kwargs["pageToken"] = page_token
            res = service.files().list(**kwargs).execute()
            return {
                "files": res.get("files", []),
                "nextPageToken": res.get("nextPageToken"),
            }

        return self._call_with_retry(_op)

    def search_files(
        self,
        query: str,
        page_size: int = 20,
        page_token: Optional[str] = None,
    ) -> Dict[str, Any]:
        """Search files on Google Drive using a filename substring or Drive query string."""
        def _op() -> Dict[str, Any]:
            service = self.get_service()
            if any(op in query for op in ("=", " contains ", " in ", "has ")):
                drive_query = query
            else:
                escaped = query.replace("'", "\\'")
                drive_query = f"name contains '{escaped}' and trashed = false"
            kwargs: Dict[str, Any] = {
                "q": drive_query,
                "pageSize": page_size,
                "fields": "nextPageToken, files(id, name, mimeType, size, hasThumbnail, thumbnailLink, videoMediaMetadata, createdTime)",
                "orderBy": "createdTime desc",
                **self._list_drive_kwargs(),
            }
            if page_token:
                kwargs["pageToken"] = page_token
            res = service.files().list(**kwargs).execute()
            return {
                "files": res.get("files", []),
                "nextPageToken": res.get("nextPageToken"),
            }

        return self._call_with_retry(_op)

    def get_storage_quota(self) -> Dict[str, int]:
        """Return Google Drive storage quota metrics in bytes."""
        def _op() -> Dict[str, int]:
            res = self.get_service().about().get(fields="storageQuota").execute()
            quota = res.get("storageQuota", {})
            limit = int(quota.get("limit", 0) or 0)
            usage = int(quota.get("usage", 0) or 0)
            usage_in_drive = int(quota.get("usageInDrive", 0) or 0)
            free_bytes = max(0, limit - usage) if limit > 0 else 0
            return {
                "limit": limit,
                "usage": usage,
                "usageInDrive": usage_in_drive,
                "freeBytes": free_bytes,
            }

        return self._call_with_retry(_op)

    @staticmethod
    def sign_url(public_id: str, secret: str, ttl_seconds: int = 3600, bind_key: str = "") -> Dict[str, Any]:
        expires = int(time.time()) + ttl_seconds
        payload = f"{public_id}|{expires}|{bind_key}" if bind_key else f"{public_id}|{expires}"
        sig = hmac.new(secret.encode("utf-8"), payload.encode("utf-8"), hashlib.sha256).hexdigest()
        return {"expires": expires, "sig": sig}

    @staticmethod
    def verify_signature(public_id: str, expires: int, sig: str, secret: str, bind_key: str = "") -> bool:
        if not secret or not sig or expires < int(time.time()):
            return False
        payload = f"{public_id}|{expires}|{bind_key}" if bind_key else f"{public_id}|{expires}"
        expected = hmac.new(secret.encode("utf-8"), payload.encode("utf-8"), hashlib.sha256).hexdigest()
        return hmac.compare_digest(expected, sig)

    @staticmethod
    def encrypt_token(
        public_id: str,
        secret: str,
        expires_in_minutes: int = 10,
        bind_key: str = "",
    ) -> str:
        if not secret:
            raise ValueError("Signing secret is required to encrypt tokens.")
        key = hashlib.sha256(secret.encode("utf-8")).digest()
        iv = os.urandom(12)
        payload: Dict[str, Any] = {"id": public_id, "exp": int(time.time()) + (max(1, expires_in_minutes) * 60)}
        if bind_key:
            payload["b"] = bind_key
        plaintext = json.dumps(payload, separators=(",", ":")).encode("utf-8")
        enc = AESGCM(key).encrypt(iv, plaintext, None)
        ct, tag = enc[:-16], enc[-16:]
        return base64.urlsafe_b64encode(iv + tag + ct).rstrip(b"=").decode("ascii")

    @staticmethod
    def decrypt_token(
        token: str,
        secret: str,
        expected_public_id: str = "",
        bind_key: str = "",
    ) -> Optional[Dict[str, Any]]:
        if not secret or not token:
            return None
        try:
            padded = token + ("=" * ((4 - (len(token) % 4)) % 4))
            raw = base64.urlsafe_b64decode(padded.encode("ascii"))
            if len(raw) < 29:
                return None
            iv, tag, ct = raw[:12], raw[12:28], raw[28:]
            key = hashlib.sha256(secret.encode("utf-8")).digest()
            plaintext = AESGCM(key).decrypt(iv, ct + tag, None)
            data = json.loads(plaintext.decode("utf-8"))
        except Exception:
            return None

        if not isinstance(data, dict) or "id" not in data or "exp" not in data:
            return None
        if int(data["exp"]) < int(time.time()):
            return None
        if expected_public_id and not hmac.compare_digest(str(data["id"]), expected_public_id):
            return None
        if bind_key and not hmac.compare_digest(str(data.get("b", "")), bind_key):
            return None
        return data

    def create_signed_url(
        self,
        base_url: str,
        public_id: str,
        expires_in_minutes: int = 10,
        bind_key: str = "",
        secret: Optional[str] = None,
    ) -> str:
        key = secret if secret is not None else self.signing_secret
        token = self.encrypt_token(public_id, key, expires_in_minutes, bind_key)
        sep = "&" if "?" in base_url else "?"
        return f"{base_url}{sep}token={token}"

    @staticmethod
    def verify_hotlink_and_signature(
        public_id: str,
        expires: int,
        sig: str,
        secret: str,
        allowed_domains: Optional[List[str]] = None,
        bind_key: str = "",
        strict_referer: bool = False,
        request_headers: Optional[Dict[str, str]] = None,
    ) -> bool:
        headers_lower = {k.lower(): v for k, v in (request_headers or {}).items()}
        if headers_lower.get("sec-fetch-site") == "cross-site":
            return False

        if allowed_domains:
            source = headers_lower.get("origin") or headers_lower.get("referer")
            if source:
                host = (urlparse(source).hostname or "").lower()
                matched = any(
                    d.strip().lower() and (host == d.strip().lower() or host.endswith("." + d.strip().lower()))
                    for d in allowed_domains
                )
                if not matched:
                    return False
            elif strict_referer:
                return False

        return GoogleDriveService.verify_signature(public_id, expires, sig, secret, bind_key)

    def verify_request_access(
        self,
        public_id: str,
        expires: int = 0,
        sig: str = "",
        allowed_domains: Optional[List[str]] = None,
        bind_key: str = "",
        strict_referer: bool = False,
        request_headers: Optional[Dict[str, str]] = None,
        secret: Optional[str] = None,
        token: str = "",
    ) -> bool:
        key = secret if secret is not None else self.signing_secret
        headers_lower = {k.lower(): v for k, v in (request_headers or {}).items()}
        if headers_lower.get("sec-fetch-site") == "cross-site":
            return False
        if allowed_domains:
            source = headers_lower.get("origin") or headers_lower.get("referer")
            if source:
                host = (urlparse(source).hostname or "").lower()
                matched = any(
                    d.strip().lower() and (host == d.strip().lower() or host.endswith("." + d.strip().lower()))
                    for d in allowed_domains
                )
                if not matched:
                    return False
            elif strict_referer:
                return False

        if token:
            return self.decrypt_token(token, key, public_id, bind_key) is not None

        return self.verify_signature(public_id, expires, sig, key, bind_key)

    @staticmethod
    def ensure_web_compatible_video(file_path: str, target_format: str = "webm") -> str:
        """Convert videos to web-compatible WebM (VP8/Opus) or universal MP4 (H.264/AAC +faststart) if ffmpeg is installed."""
        ext = Path(file_path).suffix.lower().lstrip(".")
        video_exts = {"mp4", "mov", "mkv", "avi", "webm", "m4v", "flv", "wmv", "3gp", "ts", "mts", "m2ts", "ogv", "mpeg", "mpg"}
        if ext not in video_exts:
            return file_path

        ffprobe = shutil.which("ffprobe")
        ffmpeg = shutil.which("ffmpeg")
        if not ffprobe or not ffmpeg:
            return file_path

        probe = subprocess.run(
            [ffprobe, "-v", "error", "-select_streams", "v:0", "-show_entries", "stream=codec_name", "-of", "default=noprint_wrappers=1:nokey=1", file_path],
            capture_output=True,
            text=True,
        )
        codec = probe.stdout.strip().lower()
        image_codecs = {"mjpeg", "png", "webp", "bmp", "tiff", "gif", "avif"}
        fmt = (target_format or "webm").lower().strip()
        if not codec or codec in image_codecs:
            return file_path
        if fmt == "mp4":
            if codec == "h264" and ext == "mp4":
                return file_path
            fd, out_path = tempfile.mkstemp(suffix=".mp4", prefix="gdrive_web_")
            os.close(fd)
            cmd = [
                ffmpeg,
                "-y",
                "-i",
                file_path,
                "-c:v",
                "libx264",
                "-preset",
                "veryfast",
                "-crf",
                "23",
                "-c:a",
                "aac",
                "-movflags",
                "+faststart",
                out_path,
            ]
        else:
            if codec in {"vp8", "vp9", "av1"} and ext == "webm":
                return file_path
            fd, out_path = tempfile.mkstemp(suffix=".webm", prefix="gdrive_web_")
            os.close(fd)
            cmd = [
                ffmpeg,
                "-y",
                "-i",
                file_path,
                "-c:v",
                "libvpx",
                "-b:v",
                "2M",
                "-crf",
                "10",
                "-deadline",
                "realtime",
                "-cpu-used",
                "4",
                "-c:a",
                "libopus",
                out_path,
            ]

        res = subprocess.run(cmd, capture_output=True)
        if res.returncode == 0 and os.path.exists(out_path) and os.path.getsize(out_path) > 0:
            return out_path
        if os.path.exists(out_path):
            os.unlink(out_path)
        return file_path

    def prepare_hybrid_serve(
        self,
        drive_file_id: str,
        local_path: Optional[str] = None,
        download: bool = False,
        block_direct_visit: bool = False,
        request_headers: Optional[Dict[str, str]] = None,
    ) -> Tuple[int, Dict[str, str], Iterator[bytes]]:
        """Serve from local_path (with Range/ETag support) if present, else fall back to Drive."""
        headers_lower = {k.lower(): v for k, v in (request_headers or {}).items()}
        if block_direct_visit and headers_lower.get("sec-fetch-dest") != "image":
            return 200, {"Content-Type": "application/octet-stream", "Content-Length": "0"}, iter(())

        if not local_path or not os.path.isfile(local_path):
            return self.prepare_serve(
                drive_file_id,
                download=download,
                block_direct_visit=block_direct_visit,
                request_headers=request_headers,
            )

        etag = f'"{self._file_md5(local_path)}"'
        if headers_lower.get("if-none-match", "").strip() == etag:
            return 304, {"ETag": etag}, iter(())

        mime_type, _ = mimetypes.guess_type(local_path)
        mime_type = mime_type or "application/octet-stream"
        file_name = os.path.basename(local_path)
        disposition = "attachment" if download else "inline"
        total_size = os.path.getsize(local_path)
        range_header = None if download else headers_lower.get("range")

        if range_header and range_header.lower().startswith("bytes="):
            spec = range_header[6:].strip().split(",")[0].strip()
            start_str, sep, end_str = spec.partition("-")
            if sep:
                try:
                    if start_str == "" and end_str != "":
                        suffix_len = int(end_str)
                        start = max(0, total_size - suffix_len)
                        end = total_size - 1
                    else:
                        start = int(start_str) if start_str else 0
                        end = int(end_str) if end_str else total_size - 1
                except ValueError:
                    start, end = -1, -1

                end = min(end, total_size - 1)
                if start < 0 or start >= total_size or start > end:
                    return 416, {"Content-Range": f"bytes */{total_size}", "Accept-Ranges": "bytes"}, iter(())

                length = end - start + 1
                resp_headers: Dict[str, str] = {
                    "Content-Type": mime_type,
                    "Accept-Ranges": "bytes",
                    "Cache-Control": "public, max-age=86400",
                    "Content-Disposition": f'{disposition}; filename="{file_name}"',
                    "Content-Range": f"bytes {start}-{end}/{total_size}",
                    "Content-Length": str(length),
                    "ETag": etag,
                }

                def _iter_local_range() -> Iterator[bytes]:
                    remaining = length
                    with open(local_path, "rb") as fh:
                        fh.seek(start)
                        while remaining > 0:
                            chunk = fh.read(min(65536, remaining))
                            if not chunk:
                                break
                            remaining -= len(chunk)
                            yield chunk

                return 206, resp_headers, _iter_local_range()

        resp_headers = {
            "Content-Type": mime_type,
            "Accept-Ranges": "bytes",
            "Cache-Control": "public, max-age=86400",
            "Content-Disposition": f'{disposition}; filename="{file_name}"',
            "Content-Length": str(total_size),
            "ETag": etag,
        }

        def _iter_local_full() -> Iterator[bytes]:
            with open(local_path, "rb") as fh:
                while True:
                    chunk = fh.read(65536)
                    if not chunk:
                        break
                    yield chunk

        return 200, resp_headers, _iter_local_full()

    def sync_directory(
        self,
        local_dir: str,
        remote_folder: str,
        prune_verified: bool = False,
        on_file_synced: Optional[Callable[[str, Dict[str, Any]], None]] = None,
    ) -> Dict[str, Any]:
        """Recursively sync a local directory to Google Drive with optional MD5-verified pruning."""
        synced = 0
        pruned = 0
        failed: List[Dict[str, str]] = []

        for root, _, files in os.walk(local_dir):
            rel_dir = os.path.relpath(root, local_dir)
            if rel_dir == ".":
                target_folder = remote_folder
            else:
                target_folder = f"{remote_folder.rstrip('/')}/{Path(rel_dir).as_posix()}"

            for fname in sorted(files):
                local_file = os.path.join(root, fname)
                try:
                    local_md5 = self._file_md5(local_file)
                    uploaded = self.upload_file(local_file, target_folder, deduplicate=True)
                    remote_md5 = uploaded.get("md5Checksum")
                    if not remote_md5 and uploaded.get("id"):
                        meta = self.get_file_metadata(uploaded["id"])
                        remote_md5 = meta.get("md5Checksum")

                    synced += 1
                    if prune_verified and remote_md5 and remote_md5.lower() == local_md5.lower():
                        os.unlink(local_file)
                        pruned += 1

                    if on_file_synced is not None:
                        on_file_synced(local_file, uploaded)
                except Exception as exc:
                    failed.append({"path": local_file, "error": str(exc)})

        return {"synced": synced, "pruned": pruned, "failed": failed}

    def upload_from_url(
        self,
        url: str,
        folder_name: str,
        make_public: bool = True,
        file_name: Optional[str] = None,
    ) -> Dict[str, Any]:
        """Download a remote URL to a temporary file, upload it to Drive, and clean up."""
        resolved_name = file_name or os.path.basename(urlparse(url).path) or "download.bin"
        fd, tmp_path = tempfile.mkstemp(suffix=Path(resolved_name).suffix, prefix="gdrive_url_")
        os.close(fd)
        try:
            with urlopen(url) as resp, open(tmp_path, "wb") as fh:
                shutil.copyfileobj(resp, fh)
            return self.upload_file(
                tmp_path,
                folder_name,
                make_public=make_public,
                file_name=resolved_name,
            )
        finally:
            if os.path.exists(tmp_path):
                os.unlink(tmp_path)

    def export_file(
        self,
        file_id: str,
        export_mime_type: str,
        dest_path: Optional[str] = None,
    ) -> bytes:
        """Export a Google Workspace file to the specified MIME type and optionally save to disk."""
        def _op() -> bytes:
            data = self.get_service().files().export_media(
                fileId=file_id,
                mimeType=export_mime_type,
            ).execute()
            if isinstance(data, str):
                return data.encode("utf-8")
            return bytes(data)

        content = self._call_with_retry(_op)
        if dest_path is not None:
            Path(dest_path).write_bytes(content)
        return content

    def create_zip_from_drive_files(self, file_ids: List[str], dest_zip_path: str) -> str:
        """Download multiple Drive files and write them into a local ZIP archive."""
        seen: Dict[str, int] = {}
        with zipfile.ZipFile(dest_zip_path, "w", compression=zipfile.ZIP_DEFLATED) as zf:
            for fid in file_ids:
                meta = self.get_file_metadata(fid)
                raw_name = os.path.basename(meta.get("name") or f"{fid}.bin")
                count = seen.get(raw_name, 0)
                seen[raw_name] = count + 1
                if count > 0:
                    arcname = f"{Path(raw_name).stem}_{count}{Path(raw_name).suffix}"
                else:
                    arcname = raw_name

                with zf.open(arcname, "w") as entry:
                    for chunk in self.get_file_stream(fid):
                        entry.write(chunk)
        return dest_zip_path

    def prepare_zip_download(
        self,
        file_ids: List[str],
        zip_filename: str = "archive.zip",
    ) -> Tuple[int, Dict[str, str], Iterator[bytes]]:
        """Create a temporary ZIP of Drive files and return a streaming HTTP response tuple."""
        safe_name = os.path.basename(zip_filename) or "archive.zip"
        if not safe_name.lower().endswith(".zip"):
            safe_name += ".zip"

        fd, tmp_zip = tempfile.mkstemp(suffix=".zip", prefix="gdrive_zip_")
        os.close(fd)
        try:
            self.create_zip_from_drive_files(file_ids, tmp_zip)
            total_size = os.path.getsize(tmp_zip)
        except Exception:
            if os.path.exists(tmp_zip):
                os.unlink(tmp_zip)
            raise

        headers = {
            "Content-Type": "application/zip",
            "Content-Disposition": f'attachment; filename="{safe_name}"',
            "Content-Length": str(total_size),
        }

        def _iter_zip() -> Iterator[bytes]:
            try:
                with open(tmp_zip, "rb") as fh:
                    while True:
                        chunk = fh.read(65536)
                        if not chunk:
                            break
                        yield chunk
            finally:
                if os.path.exists(tmp_zip):
                    os.unlink(tmp_zip)

        return 200, headers, _iter_zip()

    def prepare_optimized_image(
        self,
        file_id: str,
        width: int = 0,
        quality: int = 85,
        fmt: str = "webp",
        watermark_text: Optional[str] = None,
        request_headers: Optional[Dict[str, str]] = None,
    ) -> Tuple[int, Dict[str, str], bytes]:
        """Resize/transcode/watermark an image via Pillow with ETag and memory/disk caching, else fall back to prepare_serve()."""
        try:
            from PIL import Image  # type: ignore[import-not-found]
        except ImportError:
            Image = None  # type: ignore[assignment]

        meta = self.get_file_metadata(file_id)
        mime_type = meta.get("mimeType") or ""
        if Image is not None and mime_type.startswith("image/"):
            fmt_norm = fmt.lower().strip()
            if fmt_norm == "jpg":
                fmt_norm = "jpeg"
            if fmt_norm not in {"webp", "jpeg", "png"}:
                fmt_norm = "webp"
            pil_format = fmt_norm.upper()
            out_mime = f"image/{fmt_norm}"

            wm_value = watermark_text or ""
            etag_seed = f"{file_id}:{meta.get('md5Checksum', '')}:{width}:{quality}:{fmt_norm}:{wm_value}".encode("utf-8")
            cache_key = hashlib.md5(etag_seed).hexdigest()
            etag = f'"{cache_key}"'

            headers_lower = {k.lower(): v for k, v in (request_headers or {}).items()}
            if headers_lower.get("if-none-match", "").strip() == etag:
                return 304, {"ETag": etag}, b""

            with self._cache_lock:
                cached = self._optimized_image_cache.get(cache_key)
            if cached is not None and cached[0] == etag:
                out_bytes = cached[1]
                headers = {
                    "Content-Type": out_mime,
                    "Content-Length": str(len(out_bytes)),
                    "Cache-Control": "public, max-age=86400",
                    "ETag": etag,
                    "X-Cache": "HIT",
                }
                return 200, headers, out_bytes

            if self._image_cache_dir:
                disk_path = Path(self._image_cache_dir) / f"{cache_key}.{fmt_norm}"
                if disk_path.is_file():
                    out_bytes = disk_path.read_bytes()
                    with self._cache_lock:
                        self._optimized_image_cache[cache_key] = (etag, out_bytes)
                    headers = {
                        "Content-Type": out_mime,
                        "Content-Length": str(len(out_bytes)),
                        "Cache-Control": "public, max-age=86400",
                        "ETag": etag,
                        "X-Cache": "HIT",
                    }
                    return 200, headers, out_bytes

            raw_bytes = b"".join(self.get_file_stream(file_id))
            with Image.open(io.BytesIO(raw_bytes)) as img:
                if width > 0 and getattr(img, "width", 0) > 0:
                    new_height = max(1, int(round(img.height * (width / img.width))))
                    img = img.resize((width, new_height))
                if wm_value:
                    try:
                        from PIL import ImageDraw, ImageFont  # type: ignore[import-not-found]
                    except ImportError:
                        ImageDraw = None  # type: ignore[assignment]
                        ImageFont = None  # type: ignore[assignment]
                    if ImageDraw is not None and ImageFont is not None:
                        if getattr(img, "mode", "RGB") == "P":
                            img = img.convert("RGBA")
                        draw = ImageDraw.Draw(img)
                        font = ImageFont.load_default()
                        if hasattr(draw, "textbbox"):
                            bbox = draw.textbbox((0, 0), wm_value, font=font)
                            text_w = bbox[2] - bbox[0]
                            text_h = bbox[3] - bbox[1]
                        else:
                            text_w = len(wm_value) * 6
                            text_h = 11
                        margin = max(8, int(min(img.width, img.height) * 0.02))
                        x = max(0, img.width - text_w - margin)
                        y = max(0, img.height - text_h - margin)
                        draw.text((x + 1, y + 1), wm_value, fill=(0, 0, 0), font=font)
                        draw.text((x, y), wm_value, fill=(255, 255, 255), font=font)
                if pil_format == "JPEG" and getattr(img, "mode", "RGB") in ("RGBA", "LA", "P"):
                    img = img.convert("RGB")
                out_buf = io.BytesIO()
                save_kwargs: Dict[str, Any] = {"format": pil_format}
                if pil_format in ("WEBP", "JPEG"):
                    save_kwargs["quality"] = quality
                img.save(out_buf, **save_kwargs)
                out_bytes = out_buf.getvalue()

            with self._cache_lock:
                self._optimized_image_cache[cache_key] = (etag, out_bytes)
            if self._image_cache_dir:
                Path(self._image_cache_dir).mkdir(parents=True, exist_ok=True)
                (Path(self._image_cache_dir) / f"{cache_key}.{fmt_norm}").write_bytes(out_bytes)

            headers = {
                "Content-Type": out_mime,
                "Content-Length": str(len(out_bytes)),
                "Cache-Control": "public, max-age=86400",
                "ETag": etag,
                "X-Cache": "MISS",
            }
            return 200, headers, out_bytes

        if request_headers is not None:
            status, headers, body_iter = self.prepare_serve(file_id, request_headers=request_headers)
        else:
            status, headers, body_iter = self.prepare_serve(file_id)
        return status, headers, b"".join(body_iter)

    def watch_file(
        self,
        file_id: str,
        webhook_url: str,
        channel_id: Optional[str] = None,
        token: Optional[str] = None,
        expiration_ms: Optional[int] = None,
    ) -> Dict[str, Any]:
        """Subscribe to push notifications for changes to a specific file."""
        cid = channel_id or str(uuid.uuid4())
        body: Dict[str, Any] = {
            "id": cid,
            "type": "web_hook",
            "address": webhook_url,
        }
        if token is not None:
            body["token"] = token
        if expiration_ms is not None:
            body["expiration"] = str(expiration_ms)

        def _op() -> Dict[str, Any]:
            return self.get_service().files().watch(
                fileId=file_id,
                body=body,
                supportsAllDrives=self.supports_all_drives,
            ).execute()

        return self._call_with_retry(_op)

    def watch_changes(
        self,
        webhook_url: str,
        page_token: Optional[str] = None,
        channel_id: Optional[str] = None,
        token: Optional[str] = None,
        expiration_ms: Optional[int] = None,
    ) -> Dict[str, Any]:
        """Subscribe to push notifications for all Drive changes starting at page_token."""
        cid = channel_id or str(uuid.uuid4())
        body: Dict[str, Any] = {
            "id": cid,
            "type": "web_hook",
            "address": webhook_url,
        }
        if token is not None:
            body["token"] = token
        if expiration_ms is not None:
            body["expiration"] = str(expiration_ms)

        def _op() -> Dict[str, Any]:
            service = self.get_service()
            resolved_token = page_token
            if not resolved_token:
                start_kwargs: Dict[str, Any] = {"supportsAllDrives": self.supports_all_drives}
                if self.shared_drive_id:
                    start_kwargs["driveId"] = self.shared_drive_id
                resolved_token = service.changes().getStartPageToken(**start_kwargs).execute().get("startPageToken")

            watch_kwargs: Dict[str, Any] = {
                "pageToken": resolved_token,
                "body": body,
                "supportsAllDrives": self.supports_all_drives,
                "includeItemsFromAllDrives": self.supports_all_drives,
            }
            if self.shared_drive_id:
                watch_kwargs["driveId"] = self.shared_drive_id
            return service.changes().watch(**watch_kwargs).execute()

        return self._call_with_retry(_op)

    def stop_channel(self, channel_id: str, resource_id: str) -> None:
        """Stop an active push notification webhook channel."""
        def _op() -> None:
            self.get_service().channels().stop(
                body={"id": channel_id, "resourceId": resource_id}
            ).execute()

        self._call_with_retry(_op)

    def check_health(self) -> Dict[str, Any]:
        """Run non-throwing diagnostics for credentials, Drive connectivity, signing secret, ffmpeg, and Pillow."""
        errors: List[str] = []
        credentials_exists = bool(self.credentials_path and os.path.exists(self.credentials_path))
        if not credentials_exists:
            auth_mode = "missing"
        elif self._is_service_account():
            auth_mode = "service_account"
        else:
            auth_mode = "oauth2"

        token_exists = bool(self.token_path and os.path.exists(self.token_path))
        signing_secret_configured = bool(self.signing_secret)
        ffmpeg_available = bool(shutil.which("ffmpeg") and shutil.which("ffprobe"))

        try:
            from PIL import Image as _pil_image  # type: ignore[import-not-found]
            pillow_available = _pil_image is not None
        except ImportError:
            pillow_available = False

        drive_connected = False
        try:
            self.get_service().about().get(fields="user").execute()
            drive_connected = True
        except Exception as exc:
            errors.append(str(exc))

        return {
            "credentials_exists": credentials_exists,
            "auth_mode": auth_mode,
            "token_exists": token_exists,
            "drive_connected": drive_connected,
            "signing_secret_configured": signing_secret_configured,
            "ffmpeg_available": ffmpeg_available,
            "pillow_available": pillow_available,
            "errors": errors,
        }
