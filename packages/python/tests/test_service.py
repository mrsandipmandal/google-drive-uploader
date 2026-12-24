import io
import tempfile
from pathlib import Path
from unittest.mock import MagicMock, patch

from open_gdrive import GoogleDriveService


def _make_service() -> GoogleDriveService:
    return GoogleDriveService("credentials.json", "token.json")


def test_drive_links():
    svc = _make_service()
    assert svc.get_embed_link("abc123") == "https://drive.google.com/uc?export=view&id=abc123"
    assert svc.get_preview_link("abc123") == "https://drive.google.com/file/d/abc123/preview"
    assert svc.get_thumbnail_link("abc123", 400) == "https://drive.google.com/thumbnail?sz=w400&id=abc123"


def test_get_file_metadata_and_prepare_serve():
    svc = _make_service()
    mock_drive = MagicMock()
    mock_drive.files().get().execute.return_value = {
        "id": "file123",
        "name": "photo.jpg",
        "mimeType": "image/jpeg",
        "size": "11",
        "md5Checksum": "deadbeef",
    }

    with patch.object(svc, "get_service", return_value=mock_drive), patch.object(
        svc, "get_file_stream", return_value=iter([b"HELLO_IMAGE"])
    ):
        status, headers, body = svc.prepare_serve("file123")
        assert status == 200
        assert headers["Content-Type"] == "image/jpeg"
        assert headers["ETag"] == '"deadbeef"'
        assert b"".join(body) == b"HELLO_IMAGE"


def test_prepare_serve_304_etag():
    svc = _make_service()
    mock_drive = MagicMock()
    mock_drive.files().get().execute.return_value = {
        "id": "file123",
        "name": "photo.jpg",
        "mimeType": "image/jpeg",
        "md5Checksum": "deadbeef",
    }

    with patch.object(svc, "get_service", return_value=mock_drive):
        status, headers, body = svc.prepare_serve(
            "file123", request_headers={"If-None-Match": '"deadbeef"'}
        )
        assert status == 304
        assert headers["ETag"] == '"deadbeef"'
        assert list(body) == []


def test_prepare_serve_block_direct_visit_returns_zero_bytes():
    svc = _make_service()
    status, headers, body = svc.prepare_serve("file123", block_direct_visit=True, request_headers={})
    assert status == 200
    assert headers["Content-Length"] == "0"
    assert list(body) == []


def test_download_file_writes_stream_to_disk():
    svc = _make_service()
    with patch.object(svc, "get_file_stream", return_value=iter([b"PNG_", b"BYTES"])):
        with tempfile.TemporaryDirectory() as tmpdir:
            dest = str(Path(tmpdir) / "out.png")
            svc.download_file("file123", dest)
            assert Path(dest).read_bytes() == b"PNG_BYTES"


def test_sign_url_and_verify_signature():
    signed = GoogleDriveService.sign_url("543255100246635", "my-secret", 60)
    assert GoogleDriveService.verify_signature("543255100246635", signed["expires"], signed["sig"], "my-secret")
    assert not GoogleDriveService.verify_signature("543255100246635", signed["expires"], "wrong", "my-secret")
    assert not GoogleDriveService.verify_signature("543255100246635", 1, signed["sig"], "my-secret")


def test_create_signed_url_and_hotlink_protection():
    svc = GoogleDriveService("credentials.json", "token.json", signing_secret="my-secret")
    url = svc.create_signed_url("/image/543.jpg?thumb=1", "543", expires_in_minutes=5, bind_key="1.2.3.4")
    assert "token=" in url
    assert "expires=" not in url
    assert "sig=" not in url

    from urllib.parse import parse_qs, urlparse
    q = parse_qs(urlparse(url).query)
    tok = q["token"][0]

    assert svc.verify_request_access("543", allowed_domains=["example.com"], bind_key="1.2.3.4", request_headers={"Referer": "https://example.com/home", "Sec-Fetch-Site": "same-origin"}, token=tok)
    assert not svc.verify_request_access("543", allowed_domains=["example.com"], bind_key="1.2.3.4", request_headers={"Referer": "https://evil.com/home"}, token=tok)
    assert not svc.verify_request_access("543", allowed_domains=["example.com"], bind_key="1.2.3.4", request_headers={"Sec-Fetch-Site": "cross-site"}, token=tok)
    assert not svc.verify_request_access("543", allowed_domains=["example.com"], bind_key="9.9.9.9", request_headers={"Referer": "https://example.com/home"}, token=tok)
    assert not svc.verify_request_access("543", allowed_domains=["example.com"], bind_key="1.2.3.4", request_headers={"Referer": "https://example.com/home"}, token=tok + "tamper")
