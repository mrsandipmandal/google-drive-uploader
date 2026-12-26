import hashlib
import io
import json
import tempfile
from pathlib import Path
from unittest.mock import MagicMock, patch

from open_gdrive import GoogleDriveService, create_fastapi_router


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


def test_service_account_detection_without_token_path():
    with tempfile.TemporaryDirectory() as tmpdir:
        sa_path = Path(tmpdir) / "sa.json"
        sa_path.write_text(json.dumps({"type": "service_account", "project_id": "demo"}), encoding="utf-8")

        svc = GoogleDriveService(str(sa_path))
        assert svc.token_path is None
        mock_creds = MagicMock(valid=True)

        with patch(
            "open_gdrive.service.service_account.Credentials.from_service_account_file",
            return_value=mock_creds,
        ) as mock_from_file, patch("open_gdrive.service.build", return_value=MagicMock()) as mock_build:
            drive = svc.get_service()
            assert drive is not None
            mock_from_file.assert_called_once()
            mock_build.assert_called_once()


def test_metadata_cache_hit_and_invalidation():
    svc = _make_service()
    mock_drive = MagicMock()
    mock_drive.files().get().execute.return_value = {
        "id": "file123",
        "name": "photo.jpg",
        "mimeType": "image/jpeg",
    }

    with patch.object(svc, "get_service", return_value=mock_drive):
        # First call populates cache; second call hits cache
        meta1 = svc.get_file_metadata("file123")
        meta2 = svc.get_file_metadata("file123")
        assert meta1 == meta2
        assert mock_drive.files().get().execute.call_count == 1

        # Invalidate via rename_file
        svc.rename_file("file123", "renamed.jpg")
        svc.get_file_metadata("file123")
        assert mock_drive.files().get().execute.call_count == 2

        # Invalidate via set_public_permissions
        svc.set_public_permissions("file123")
        svc.get_file_metadata("file123")
        assert mock_drive.files().get().execute.call_count == 3

        # Invalidate via trash_file and restore_file
        svc.trash_file("file123")
        svc.get_file_metadata("file123")
        assert mock_drive.files().get().execute.call_count == 4

        svc.restore_file("file123")
        svc.get_file_metadata("file123")
        assert mock_drive.files().get().execute.call_count == 5

        # Invalidate via delete_file
        svc.delete_file("file123")
        svc.get_file_metadata("file123")
        assert mock_drive.files().get().execute.call_count == 6

        # Disable cache via TTL=0
        svc.set_metadata_cache_ttl(0)
        svc.get_file_metadata("file123")
        svc.get_file_metadata("file123")
        assert mock_drive.files().get().execute.call_count == 8


def test_trash_and_restore_file():
    svc = _make_service()
    mock_drive = MagicMock()
    mock_drive.files().update().execute.side_effect = [
        {"id": "file123", "name": "doc.pdf", "trashed": True},
        {"id": "file123", "name": "doc.pdf", "trashed": False},
    ]

    with patch.object(svc, "get_service", return_value=mock_drive):
        trashed = svc.trash_file("file123")
        assert trashed["trashed"] is True
        restored = svc.restore_file("file123")
        assert restored["trashed"] is False


def test_move_file():
    svc = _make_service()
    mock_drive = MagicMock()
    mock_drive.files().get().execute.return_value = {"parents": ["old_folder"]}
    mock_drive.files().update().execute.return_value = {
        "id": "file123",
        "name": "doc.pdf",
        "parents": ["new_folder"],
    }

    with patch.object(svc, "get_service", return_value=mock_drive), patch.object(
        svc, "get_or_create_folder_path", return_value="new_folder"
    ):
        moved = svc.move_file("file123", "App/Archive")
        assert moved["parents"] == ["new_folder"]
        mock_drive.files().update.assert_called_with(
            fileId="file123",
            addParents="new_folder",
            removeParents="old_folder",
            fields="id, name, parents",
            supportsAllDrives=True,
        )


def test_find_by_md5_and_upload_dedup():
    svc = _make_service()
    mock_drive = MagicMock()
    with tempfile.TemporaryDirectory() as tmpdir:
        local_file = Path(tmpdir) / "sample.bin"
        content = b"dedup-payload-123"
        local_file.write_bytes(content)
        expected_md5 = hashlib.md5(content).hexdigest()

        existing_record = {"id": "existing_id", "name": "sample.bin", "md5Checksum": expected_md5}
        mock_drive.files().list().execute.return_value = {"files": [existing_record]}

        with patch.object(svc, "get_service", return_value=mock_drive), patch.object(
            svc, "get_or_create_folder_path", return_value="folder_1"
        ):
            found = svc.find_by_md5(str(local_file), folder_name="Uploads")
            assert found == existing_record

            uploaded = svc.upload_file(str(local_file), "Uploads", deduplicate=True)
            assert uploaded == existing_record
            mock_drive.files().create.assert_not_called()


def test_search_files_and_list_paginated():
    svc = _make_service()
    mock_drive = MagicMock()
    mock_drive.files().list().execute.side_effect = [
        {"files": [{"id": "f1", "name": "invoice_1.pdf"}], "nextPageToken": "tok2"},
        {"files": [{"id": "f2", "name": "invoice_2.pdf"}], "nextPageToken": None},
    ]

    with patch.object(svc, "get_service", return_value=mock_drive), patch.object(
        svc, "get_or_create_folder_path", return_value="folder_1"
    ):
        page = svc.list_files_paginated("Invoices", page_size=1)
        assert page["files"][0]["id"] == "f1"
        assert page["nextPageToken"] == "tok2"

        search_res = svc.search_files("invoice", page_size=1, page_token="tok2")
        assert search_res["files"][0]["id"] == "f2"
        assert search_res["nextPageToken"] is None


def test_get_storage_quota():
    svc = _make_service()
    mock_drive = MagicMock()
    mock_drive.about().get().execute.return_value = {
        "storageQuota": {
            "limit": "15000000000",
            "usage": "5000000000",
            "usageInDrive": "4000000000",
        }
    }

    with patch.object(svc, "get_service", return_value=mock_drive):
        quota = svc.get_storage_quota()
        assert quota == {
            "limit": 15000000000,
            "usage": 5000000000,
            "usageInDrive": 4000000000,
            "freeBytes": 10000000000,
        }


def test_fastapi_router_is_exported():
    assert callable(create_fastapi_router)


def test_prepare_hybrid_serve_local_hit_and_fallback():
    svc = _make_service()
    with tempfile.TemporaryDirectory() as tmpdir:
        local_file = Path(tmpdir) / "video.mp4"
        payload = b"0123456789ABCDEF"
        local_file.write_bytes(payload)
        expected_etag = f'"{hashlib.md5(payload).hexdigest()}"'

        # Full local hit
        status, headers, body = svc.prepare_hybrid_serve("drive_1", local_path=str(local_file))
        assert status == 200
        assert headers["Content-Length"] == str(len(payload))
        assert headers["ETag"] == expected_etag
        assert "inline" in headers["Content-Disposition"]
        assert b"".join(body) == payload

        # 304 ETag local hit
        status304, headers304, body304 = svc.prepare_hybrid_serve(
            "drive_1",
            local_path=str(local_file),
            request_headers={"If-None-Match": expected_etag},
        )
        assert status304 == 304
        assert headers304["ETag"] == expected_etag
        assert list(body304) == []

        # Range 206 Partial Content local hit
        status206, headers206, body206 = svc.prepare_hybrid_serve(
            "drive_1",
            local_path=str(local_file),
            request_headers={"Range": "bytes=4-9"},
        )
        assert status206 == 206
        assert headers206["Content-Range"] == f"bytes 4-9/{len(payload)}"
        assert headers206["Content-Length"] == "6"
        assert b"".join(body206) == b"456789"

        # Download attachment disposition
        status_dl, headers_dl, body_dl = svc.prepare_hybrid_serve(
            "drive_1",
            local_path=str(local_file),
            download=True,
        )
        assert status_dl == 200
        assert 'attachment; filename="video.mp4"' == headers_dl["Content-Disposition"]
        assert b"".join(body_dl) == payload

        # Fallback to prepare_serve when local_path does not exist
        with patch.object(
            svc,
            "prepare_serve",
            return_value=(200, {"Content-Type": "video/mp4"}, iter([b"REMOTE"])),
        ) as mock_prepare:
            status_fb, headers_fb, body_fb = svc.prepare_hybrid_serve(
                "drive_1",
                local_path=str(Path(tmpdir) / "missing.mp4"),
            )
            assert status_fb == 200
            assert headers_fb["Content-Type"] == "video/mp4"
            assert b"".join(body_fb) == b"REMOTE"
            mock_prepare.assert_called_once()


def test_sync_directory_recursive_and_prune_verified():
    svc = _make_service()
    with tempfile.TemporaryDirectory() as tmpdir:
        root_file = Path(tmpdir) / "root.txt"
        sub_dir = Path(tmpdir) / "nested" / "sub"
        sub_dir.mkdir(parents=True)
        sub_file = sub_dir / "child.txt"

        root_bytes = b"root-content"
        sub_bytes = b"child-content"
        root_file.write_bytes(root_bytes)
        sub_file.write_bytes(sub_bytes)

        root_md5 = hashlib.md5(root_bytes).hexdigest()
        sub_md5 = hashlib.md5(sub_bytes).hexdigest()

        calls = []
        synced_events = []

        def fake_upload(file_path, folder_name, deduplicate=False, **kwargs):
            calls.append((file_path, folder_name, deduplicate))
            if Path(file_path).name == "root.txt":
                return {"id": "id_root", "md5Checksum": root_md5}
            # Omit md5Checksum on upload to exercise get_file_metadata fallback
            return {"id": "id_sub"}

        with patch.object(svc, "upload_file", side_effect=fake_upload), patch.object(
            svc, "get_file_metadata", return_value={"id": "id_sub", "md5Checksum": sub_md5}
        ):
            res = svc.sync_directory(
                tmpdir,
                "Backups",
                prune_verified=True,
                on_file_synced=lambda p, meta: synced_events.append((p, meta["id"])),
            )

        assert res == {"synced": 2, "pruned": 2, "failed": []}
        assert not root_file.exists()
        assert not sub_file.exists()
        assert (str(root_file), "Backups", True) in calls
        assert (str(sub_file), "Backups/nested/sub", True) in calls
        assert len(synced_events) == 2


def test_upload_from_url():
    svc = _make_service()
    fake_resp = io.BytesIO(b"remote-url-bytes")
    fake_resp.__enter__ = lambda self=fake_resp: self
    fake_resp.__exit__ = lambda *args: False

    captured = {}

    def fake_upload(file_path, folder_name, make_public=True, file_name=None):
        captured["exists_during_upload"] = Path(file_path).exists()
        captured["bytes"] = Path(file_path).read_bytes()
        captured["tmp_path"] = file_path
        captured["folder_name"] = folder_name
        captured["file_name"] = file_name
        return {"id": "u1", "name": file_name}

    with patch("open_gdrive.service.urlopen", return_value=fake_resp), patch.object(
        svc, "upload_file", side_effect=fake_upload
    ):
        res = svc.upload_from_url("https://example.com/assets/logo.png", "Uploads")

    assert res == {"id": "u1", "name": "logo.png"}
    assert captured["exists_during_upload"] is True
    assert captured["bytes"] == b"remote-url-bytes"
    assert captured["folder_name"] == "Uploads"
    assert not Path(captured["tmp_path"]).exists()


def test_export_file():
    svc = _make_service()
    mock_drive = MagicMock()
    mock_drive.files().export_media().execute.return_value = b"%PDF-1.4"

    with tempfile.TemporaryDirectory() as tmpdir:
        dest = Path(tmpdir) / "doc.pdf"
        with patch.object(svc, "get_service", return_value=mock_drive):
            data = svc.export_file("doc_1", "application/pdf", dest_path=str(dest))
        assert data == b"%PDF-1.4"
        assert dest.read_bytes() == b"%PDF-1.4"


def test_create_zip_from_drive_files():
    import zipfile

    svc = _make_service()
    metas = {
        "f1": {"id": "f1", "name": "a.txt"},
        "f2": {"id": "f2", "name": "b.txt"},
        "f3": {"id": "f3", "name": "a.txt"},
    }
    streams = {
        "f1": [b"alpha"],
        "f2": [b"beta"],
        "f3": [b"alpha-2"],
    }

    with tempfile.TemporaryDirectory() as tmpdir:
        zip_path = str(Path(tmpdir) / "bundle.zip")
        with patch.object(svc, "get_file_metadata", side_effect=lambda fid: metas[fid]), patch.object(
            svc, "get_file_stream", side_effect=lambda fid: iter(streams[fid])
        ):
            out = svc.create_zip_from_drive_files(["f1", "f2", "f3"], zip_path)

        assert out == zip_path
        with zipfile.ZipFile(zip_path, "r") as zf:
            assert set(zf.namelist()) == {"a.txt", "b.txt", "a_1.txt"}
            assert zf.read("a.txt") == b"alpha"
            assert zf.read("b.txt") == b"beta"
            assert zf.read("a_1.txt") == b"alpha-2"


def test_prepare_optimized_image_fallback_and_pillow():
    import sys
    import types

    svc = _make_service()

    # Fallback when Pillow is not available
    with patch.dict(sys.modules, {"PIL": None, "PIL.Image": None}), patch.object(
        svc, "get_file_metadata", return_value={"id": "img1", "mimeType": "image/png"}
    ), patch.object(
        svc, "prepare_serve", return_value=(200, {"Content-Type": "image/png"}, iter([b"RAW_PNG"]))
    ) as mock_serve:
        status, headers, data = svc.prepare_optimized_image("img1", width=200, fmt="webp")
        assert status == 200
        assert headers["Content-Type"] == "image/png"
        assert data == b"RAW_PNG"
        mock_serve.assert_called_once_with("img1")

    # Pillow available path (mocked PIL.Image)
    fake_img = MagicMock()
    fake_img.width = 400
    fake_img.height = 200
    fake_img.mode = "RGB"
    fake_img.__enter__ = lambda self=fake_img: self
    fake_img.__exit__ = lambda *args: False

    resized_img = MagicMock()
    resized_img.mode = "RGB"
    resized_img.save = lambda buf, **kwargs: buf.write(b"WEBP_BYTES")
    fake_img.resize.return_value = resized_img

    fake_pil_image = types.SimpleNamespace(open=lambda buf: fake_img)
    fake_pil = types.SimpleNamespace(Image=fake_pil_image)

    with patch.dict(sys.modules, {"PIL": fake_pil, "PIL.Image": fake_pil_image}), patch.object(
        svc, "get_file_metadata", return_value={"id": "img1", "mimeType": "image/jpeg"}
    ), patch.object(svc, "get_file_stream", return_value=iter([b"ORIG_JPG"])):
        status2, headers2, data2 = svc.prepare_optimized_image("img1", width=100, quality=80, fmt="webp")
        assert status2 == 200
        assert headers2["Content-Type"] == "image/webp"
        assert headers2["Content-Length"] == str(len(b"WEBP_BYTES"))
        assert data2 == b"WEBP_BYTES"
        fake_img.resize.assert_called_once_with((100, 50))
