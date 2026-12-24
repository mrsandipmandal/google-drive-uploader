import hashlib
import html
import json
import os
import random
import tempfile
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import parse_qs, urlparse

from open_gdrive import GoogleDriveService

ROOT = Path(__file__).resolve().parents[2]
CREDS_PATH = ROOT / "examples" / "credentials.json"
TOKEN_PATH = ROOT / "examples" / "token.json"
MAP_PATH = ROOT / "examples" / "image_map.json"

SIGNING_SECRET = os.environ.get("GDRIVE_SIGNING_SECRET") or hashlib.sha256(CREDS_PATH.read_bytes()).hexdigest()
ALLOWED_DOMAINS = ["127.0.0.1", "localhost"]

drive = GoogleDriveService(str(CREDS_PATH), str(TOKEN_PATH), signing_secret=SIGNING_SECRET)


def load_map() -> dict:
    if not MAP_PATH.exists():
        return {}
    try:
        data = json.loads(MAP_PATH.read_text(encoding="utf-8"))
        return data if isinstance(data, dict) else {}
    except Exception:
        return {}


def save_map(data: dict) -> None:
    MAP_PATH.write_text(json.dumps(data, indent=2), encoding="utf-8")


class DemoHandler(BaseHTTPRequestHandler):
    def _send_html(self, status: int, content: str) -> None:
        body = content.encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "text/html; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def _redirect_home(self, msg: str = "", err: str = "") -> None:
        q = ""
        if msg:
            from urllib.parse import quote
            q = "?msg=" + quote(msg)
        elif err:
            from urllib.parse import quote
            q = "?err=" + quote(err)
        self.send_response(303)
        self.send_header("Location", "/" + q)
        self.end_headers()

    def do_GET(self) -> None:
        parsed = urlparse(self.path)
        qs = parse_qs(parsed.query)

        if parsed.path == "/":
            msg = html.escape(qs.get("msg", [""])[0])
            err = html.escape(qs.get("err", [""])[0])
            try:
                exp_min = max(1, int(qs.get("exp", ["10"])[0]))
            except ValueError:
                exp_min = 10
            banner = ""
            if msg:
                banner += f'<div class="alert alert-success">{msg}</div>'
            if err:
                banner += f'<div class="alert alert-error">{err}</div>'

            items = load_map()
            cards = []
            for pid, entry in reversed(list(items.items())):
                fid = entry.get("file_id", "") if isinstance(entry, dict) else str(entry)
                is_public = bool(entry.get("public")) if isinstance(entry, dict) else False
                mime = entry.get("mime", "image/jpeg") if isinstance(entry, dict) else "image/jpeg"
                ext = entry.get("ext", "jpg") if isinstance(entry, dict) else "jpg"
                raw_url = f"/image/{html.escape(pid)}.{html.escape(ext)}"
                img_url = html.escape(drive.create_signed_url(raw_url, pid, exp_min))
                thumb_url = html.escape(drive.create_signed_url(f"{raw_url}?thumb=1", pid, exp_min))
                dl_url = html.escape(drive.create_signed_url(f"{raw_url}?download=1", pid, exp_min))

                links_html = (
                    f' | <a href="{html.escape(drive.get_embed_link(fid))}" target="_blank">Embed Link</a>'
                    f' | <a href="{html.escape(drive.get_preview_link(fid))}" target="_blank">Preview Link</a>'
                    f' | <a href="{html.escape(drive.get_thumbnail_link(fid, 300))}" target="_blank">Thumbnail Link</a>'
                    if is_public
                    else ' | <em>(Click "Make Public" to enable Google Drive links)</em>'
                )

                make_public_btn = (
                    ""
                    if is_public
                    else f'<form method="post" action="/action" style="margin:0">'
                    f'<input type="hidden" name="action" value="make_public">'
                    f'<input type="hidden" name="file_id" value="{html.escape(fid)}">'
                    f'<input type="hidden" name="public_id" value="{html.escape(pid)}">'
                    f'<button class="btn" type="submit">Make Public</button></form>'
                )

                if mime.startswith("video/"):
                    media_html = (
                        f'<div style="margin-top:8px">'
                        f'<video controls preload="metadata" poster="{thumb_url}" src="{img_url}" style="max-width:420px;max-height:480px;border-radius:8px;margin-top:8px;background:#000"></video>'
                        f'</div>'
                    )
                elif mime.startswith("audio/"):
                    media_html = f'<audio controls preload="metadata" style="margin-top:8px;width:320px"><source src="{img_url}" type="{html.escape(mime)}"></audio>'
                elif mime == "application/pdf":
                    media_html = (
                        f'<div style="margin-top:8px"><img class="preview" src="{thumb_url}" onerror="this.style.display=\'none\'" alt="PDF Thumbnail">'
                        f'<button class="btn" type="button" style="margin-top:6px" onclick="const f=document.getElementById(\'pdf-{pid}\');f.style.display=f.style.display===\'none\'?\'block\':\'none\'">Toggle PDF Viewer</button>'
                        f'<iframe id="pdf-{pid}" src="{img_url}" style="display:none;width:100%;height:420px;border:1px solid #e5e7eb;border-radius:8px;margin-top:8px"></iframe></div>'
                    )
                elif mime.startswith("image/"):
                    media_html = f'<img class="preview" src="{img_url}" alt="Masked Image">'
                else:
                    media_html = f'<p style="font-size:13px;color:#4b5563;margin-top:8px"><a href="{dl_url}">Download File</a></p>'

                cards.append(
                    f'<div class="item">'
                    f'<div><strong>Masked URL:</strong> <a href="{img_url}" target="_blank">{raw_url}</a> | '
                    f'<a href="{dl_url}">Download (?download=1)</a> | '
                    f'<a href="{thumb_url}" target="_blank">Thumbnail (?thumb=1)</a></div>'
                    f'<div class="meta">Drive ID: <code>{html.escape(fid)}</code> | Type: <code>{html.escape(mime)}</code> | Status: '
                    f'<strong>{"Public on Drive" if is_public else "Private on Drive"}</strong>{links_html}</div>'
                    f'{media_html}'
                    f'<div class="row">'
                    f'<form method="post" action="/action" class="row" style="margin:0">'
                    f'<input type="hidden" name="action" value="rename">'
                    f'<input type="hidden" name="file_id" value="{html.escape(fid)}">'
                    f'<input type="text" name="new_name" placeholder="New filename" required>'
                    f'<button class="btn btn-secondary" type="submit">Rename</button></form>'
                    f'{make_public_btn}'
                    f'<form method="post" action="/action" style="margin:0" onsubmit="return confirm(\'Delete from Google Drive?\')">'
                    f'<input type="hidden" name="action" value="delete">'
                    f'<input type="hidden" name="file_id" value="{html.escape(fid)}">'
                    f'<input type="hidden" name="public_id" value="{html.escape(pid)}">'
                    f'<button class="btn btn-danger" type="submit">Delete</button></form>'
                    f"</div></div>"
                )

            page = f"""<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>Python Google Drive Demo</title>
<style>
body{{font-family:system-ui,sans-serif;max-width:860px;margin:32px auto;padding:0 16px;background:#f9fafb;color:#1f2937}}
.card{{border:1px solid #e5e7eb;border-radius:10px;padding:20px;margin-bottom:20px;background:#fff}}
.btn{{padding:8px 14px;background:#2563eb;color:#fff;border:0;border-radius:6px;cursor:pointer;font-size:13px}}
.btn-secondary{{background:#4b5563}}.btn-danger{{background:#dc2626}}
.row{{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-top:10px}}
.item{{border-top:1px solid #e5e7eb;padding:14px 0}}.item:first-child{{border-top:0}}
.meta{{margin-top:4px;font-size:12px;color:#4b5563}}
img.preview{{max-width:240px;max-height:180px;border-radius:8px;border:1px solid #e5e7eb;display:block;margin-top:8px}}
input[type=text],input[type=file]{{padding:6px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:13px}}
.alert{{padding:12px 16px;border-radius:6px;margin-bottom:16px}}
.alert-success{{background:#f0fdf4;color:#166534;border:1px solid #bbf7d0}}
.alert-error{{background:#fef2f2;color:#991b1b;border:1px solid #fecaca}}
code{{background:#f3f4f6;padding:2px 6px;border-radius:4px;font-size:12px}}
</style></head><body>
<h2>Python Package Demo (<code>open-google-drive-uploader</code>)</h2>
{banner}
<div class="card">
  <h3>Upload Image / File</h3>
  <div class="row">
    <input id="fileInput" type="file" required>
    <input id="folderInput" type="text" value="MaskedImages" placeholder="Folder (e.g. App/Images)">
    <label style="font-size:13px"><input id="publicInput" type="checkbox"> Make Public on Drive</label>
    <button class="btn" onclick="upload()">Upload &amp; Mask (Python)</button>
  </div>
  <p id="status" style="margin-top:10px;font-size:13px;color:#4b5563"></p>
</div>
<div class="card">
  <div class="row" style="justify-content:space-between;margin-top:0">
    <h3 style="margin:0">Uploaded Files — Hotlink Protected (Expires in {exp_min} min)</h3>
    <form method="get" class="row" style="margin:0">
      <label style="font-size:13px">Expiry (min):</label>
      <input type="number" name="exp" min="1" max="1440" value="{exp_min}" style="width:70px;padding:5px 8px;border:1px solid #d1d5db;border-radius:6px">
      <button class="btn btn-secondary" type="submit">Apply</button>
    </form>
  </div>
  {''.join(cards) or '<p style="font-size:13px;color:#6b7280">No files uploaded yet.</p>'}
</div>
<script>
async function upload() {{
  const f = document.getElementById('fileInput').files[0];
  if (!f) return alert('Select a file first');
  const folder = document.getElementById('folderInput').value || 'MaskedImages';
  const pub = document.getElementById('publicInput').checked ? '1' : '0';
  document.getElementById('status').textContent = 'Uploading...';
  const res = await fetch('/upload?name=' + encodeURIComponent(f.name) + '&folder=' + encodeURIComponent(folder) + '&public=' + pub, {{ method: 'POST', body: f }});
  const data = await res.json();
  if (data.error) {{ document.getElementById('status').textContent = 'Error: ' + data.error; return; }}
  location.href = '/?msg=' + encodeURIComponent('Uploaded via Python!');
}}
</script>
</body></html>"""
            self._send_html(200, page)
            return

        if parsed.path.startswith("/image/"):
            name_part = parsed.path[len("/image/") :]
            public_id = name_part.split(".")[0]
            token = qs.get("token", [""])[0]
            try:
                expires = int(qs.get("expires", ["0"])[0])
            except ValueError:
                expires = 0
            sig = qs.get("sig", [""])[0]
            if not drive.verify_request_access(
                public_id, expires, sig, ALLOWED_DOMAINS, request_headers=dict(self.headers), token=token
            ):
                forbidden_html = """<!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>403 Forbidden — Protected Media</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{min-height:100vh;display:flex;align-items:center;justify-content:center;font-family:system-ui,-apple-system,sans-serif;background:radial-gradient(circle at top,#1e293b,#0f172a 70%);color:#e2e8f0;padding:24px}
.card{max-width:480px;width:100%;background:rgba(15,23,42,.85);border:1px solid rgba(148,163,184,.2);border-radius:16px;padding:36px 32px;text-align:center;box-shadow:0 25px 50px -12px rgba(0,0,0,.6);backdrop-filter:blur(12px)}
.badge{display:inline-flex;align-items:center;gap:6px;padding:6px 14px;border-radius:999px;background:rgba(239,68,68,.15);border:1px solid rgba(239,68,68,.35);color:#fca5a5;font-size:12px;font-weight:600;letter-spacing:.04em;text-transform:uppercase;margin-bottom:18px}
h1{font-size:56px;font-weight:800;line-height:1;background:linear-gradient(135deg,#f87171,#fb923c);-webkit-background-clip:text;-webkit-text-fill-color:transparent;margin-bottom:10px}
h2{font-size:20px;font-weight:600;color:#f8fafc;margin-bottom:12px}
p{font-size:14px;line-height:1.6;color:#94a3b8;margin-bottom:24px}
.btn{display:inline-block;padding:10px 20px;border-radius:8px;background:#2563eb;color:#fff;text-decoration:none;font-size:14px;font-weight:500}
.sig{margin-top:28px;padding-top:18px;border-top:1px solid rgba(148,163,184,.15);font-size:12px;color:#64748b}
.sig strong{color:#cbd5e1;font-weight:600}.sig a{color:#60a5fa;text-decoration:none}
</style></head><body>
<div class="card">
  <div class="badge">&#128274; Hotlink &amp; Signature Protection</div>
  <h1>403</h1><h2>Access Forbidden</h2>
  <p>This media link has expired, has an invalid signature, or cannot be embedded from an unauthorized domain.</p>
  <a class="btn" href="/">Go to Demo</a>
  <div class="sig">Protected by <a href="https://github.com/mrsandipmandal/google-drive-uploader" target="_blank" rel="noopener"><strong>Google Drive Uploader</strong></a></div>
</div></body></html>"""
                self._send_html(403, forbidden_html)
                return

            items = load_map()
            if public_id not in items:
                self.send_error(404, "Image not found")
                return
            entry = items[public_id]
            file_id = entry.get("file_id") if isinstance(entry, dict) else entry
            download = qs.get("download", ["0"])[0] == "1"
            is_thumb = qs.get("thumb", ["0"])[0] == "1"

            try:
                if is_thumb:
                    status, headers, body_bytes = drive.prepare_thumbnail(file_id, 400)
                    self.send_response(status)
                    for k, v in headers.items():
                        self.send_header(k, v)
                    self.end_headers()
                    self.wfile.write(body_bytes)
                    return

                status, headers, stream = drive.prepare_serve(
                    file_id,
                    download=download,
                    request_headers=dict(self.headers),
                )
                self.send_response(status)
                for k, v in headers.items():
                    self.send_header(k, v)
                self.end_headers()
                for chunk in stream:
                    self.wfile.write(chunk)
            except BrokenPipeError:
                pass
            except Exception as exc:
                try:
                    self.send_error(500, str(exc))
                except BrokenPipeError:
                    pass
            return

        self.send_error(404, "Not found")

    def do_POST(self) -> None:
        parsed = urlparse(self.path)
        length = int(self.headers.get("Content-Length", "0"))

        if parsed.path == "/action":
            body = self.rfile.read(length).decode("utf-8")
            form = {k: v[0] for k, v in parse_qs(body).items()}
            action = form.get("action", "")
            file_id = form.get("file_id", "").strip()
            public_id = form.get("public_id", "").strip()
            try:
                if action == "rename" and file_id and form.get("new_name", "").strip():
                    new_name = form["new_name"].strip()
                    drive.rename_file(file_id, new_name)
                    self._redirect_home(msg=f"Renamed {file_id} to '{new_name}'")
                elif action == "make_public" and file_id:
                    drive.set_public_permissions(file_id)
                    items = load_map()
                    if public_id in items:
                        items[public_id] = {"file_id": file_id, "public": True}
                        save_map(items)
                    self._redirect_home(msg=f"File {file_id} is now public on Google Drive.")
                elif action == "delete" and file_id:
                    already_gone = False
                    try:
                        drive.delete_file(file_id)
                    except Exception as exc:
                        if "404" in str(exc) or "notFound" in str(exc) or "File not found" in str(exc):
                            already_gone = True
                        else:
                            raise
                    items = load_map()
                    if public_id in items:
                        del items[public_id]
                        save_map(items)
                    msg = f"File {file_id} was already missing on Drive; removed locally." if already_gone else f"Deleted {file_id} from Google Drive."
                    self._redirect_home(msg=msg)
                else:
                    self._redirect_home(err="Invalid action parameters.")
            except Exception as exc:
                self._redirect_home(err=str(exc))
            return

        if parsed.path != "/upload":
            self.send_error(404, "Not found")
            return

        try:
            qs = parse_qs(parsed.query)
            orig_name = os.path.basename(qs.get("name", ["upload.jpg"])[0])
            folder = qs.get("folder", ["MaskedImages"])[0].strip() or "MaskedImages"
            make_public = qs.get("public", ["0"])[0] == "1"
            ext = Path(orig_name).suffix or ".jpg"

            with tempfile.NamedTemporaryFile(delete=False, suffix=ext) as tmp:
                remaining = length
                while remaining > 0:
                    chunk = self.rfile.read(min(65536, remaining))
                    if not chunk:
                        break
                    tmp.write(chunk)
                    remaining -= len(chunk)
                tmp_path = tmp.name

            converted_path = tmp_path
            try:
                converted_path = GoogleDriveService.ensure_web_compatible_video(tmp_path)
                if converted_path != tmp_path:
                    ext = ".webm"
                    orig_name = Path(orig_name).stem + ".webm"
                uploaded = drive.upload_file(converted_path, folder, make_public=make_public, file_name=orig_name)
                pid = str(random.randint(100000000000000, 999999999999999))
                items = load_map()
                items[pid] = {
                    "file_id": uploaded["id"],
                    "public": make_public,
                    "mime": uploaded.get("mimeType") or "application/octet-stream",
                    "ext": ext.lstrip(".") or "bin",
                }
                save_map(items)
                resp = json.dumps({"id": pid, "url": f"/image/{pid}{ext}"}).encode("utf-8")
                self.send_response(200)
            finally:
                if converted_path != tmp_path and os.path.exists(converted_path):
                    os.unlink(converted_path)
                if os.path.exists(tmp_path):
                    os.unlink(tmp_path)
        except Exception as exc:
            resp = json.dumps({"error": str(exc)}).encode("utf-8")
            self.send_response(500)

        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(resp)))
        self.end_headers()
        self.wfile.write(resp)


if __name__ == "__main__":
    server = ThreadingHTTPServer(("127.0.0.1", 5050), DemoHandler)
    print("Python demo running at http://127.0.0.1:5050", flush=True)
    server.serve_forever()
