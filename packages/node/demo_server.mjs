import crypto from 'node:crypto';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { pipeline } from 'node:stream/promises';
import { fileURLToPath } from 'node:url';
import { GoogleDriveService } from './dist/index.js';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const rootDir = path.resolve(__dirname, '..', '..');
const credsPath = path.join(rootDir, 'examples', 'credentials.json');
const tokenPath = path.join(rootDir, 'examples', 'token.json');
const mapPath = path.join(rootDir, 'examples', 'image_map.json');

const SIGNING_SECRET = process.env.GDRIVE_SIGNING_SECRET
  || crypto.createHash('sha256').update(fs.readFileSync(credsPath)).digest('hex');
const ALLOWED_DOMAINS = ['127.0.0.1', 'localhost'];

const drive = new GoogleDriveService(credsPath, tokenPath, SIGNING_SECRET);

function esc(str) {
  return String(str)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

function loadMap() {
  if (!fs.existsSync(mapPath)) return {};
  try {
    const data = JSON.parse(fs.readFileSync(mapPath, 'utf-8'));
    return data && typeof data === 'object' ? data : {};
  } catch {
    return {};
  }
}

function saveMap(data) {
  fs.writeFileSync(mapPath, JSON.stringify(data, null, 2), 'utf-8');
}

function redirectHome(res, { msg, err } = {}) {
  const q = msg ? `?msg=${encodeURIComponent(msg)}` : err ? `?err=${encodeURIComponent(err)}` : '';
  res.writeHead(303, { Location: '/' + q });
  res.end();
}

const server = http.createServer(async (req, res) => {
  try {
    const url = new URL(req.url ?? '/', 'http://127.0.0.1:3030');

    if (req.method === 'GET' && url.pathname === '/') {
      const msg = url.searchParams.get('msg');
      let err = url.searchParams.get('err');
      const searchQ = (url.searchParams.get('q') ?? '').trim();
      const expMin = Math.max(1, Number.parseInt(url.searchParams.get('exp') ?? '10', 10) || 10);

      let quotaHtml = '';
      let healthHtml = '';
      let searchHtml = '';
      const showDoctor = url.searchParams.get('doctor') === '1';
      try {
        const quota = await drive.getStorageQuota();
        const usedGb = (quota.usage / (1024 ** 3)).toFixed(2);
        const limitGb = quota.limit > 0 ? `${(quota.limit / (1024 ** 3)).toFixed(2)} GB` : 'Unlimited';
        const freeGb = (quota.freeBytes / (1024 ** 3)).toFixed(2);
        quotaHtml = `<span style="font-size:13px;color:#4b5563">Drive Storage: <strong>${usedGb} GB</strong> / ${limitGb} (Free: <strong>${freeGb} GB</strong>)</span>`;
        if (showDoctor) {
          const h = await drive.checkHealth();
          healthHtml = `<div style="margin-top:10px;padding:10px 12px;border-radius:6px;background:#eff6ff;color:#1e40af;font-size:12px">
            <strong>Doctor Health Check:</strong>
            Auth: <code>${esc(h.authMode)}</code> |
            Drive Connected: <strong>${h.driveConnected ? 'Yes' : 'No'}</strong> |
            FFmpeg: <strong>${h.ffmpegAvailable ? 'Yes' : 'No'}</strong> |
            Sharp: <strong>${h.sharpAvailable ? 'Yes' : 'No'}</strong> |
            Signing Secret: <strong>${h.signingSecretConfigured ? 'Yes' : 'No'}</strong>
          </div>`;
        }

        if (searchQ) {
          const searchRes = await drive.searchFiles(searchQ, 15);
          if (!searchRes.files.length) {
            searchHtml = `<div style="margin-top:10px;font-size:13px"><em>No files matched "${esc(searchQ)}".</em></div>`;
          } else {
            searchHtml = `<div style="margin-top:10px;font-size:13px">${searchRes.files.map((f) =>
              `<div style="padding:6px 0;border-top:1px solid #f3f4f6"><strong>${esc(f.name ?? '')}</strong> (<code>${esc(f.id ?? '')}</code>, ${esc(f.mimeType ?? 'unknown')})</div>`
            ).join('')}</div>`;
          }
        }
      } catch (e) {
        if (!err) err = e instanceof Error ? e.message : String(e);
      }

      const banner = [
        msg ? `<div class="alert alert-success">${esc(msg)}</div>` : '',
        err ? `<div class="alert alert-error">${esc(err)}</div>` : '',
      ].join('');

      const items = loadMap();
      const cards = Object.entries(items)
        .reverse()
        .map(([pid, entry]) => {
          const fid = typeof entry === 'object' ? entry.file_id : entry;
          const isPublic = typeof entry === 'object' ? Boolean(entry.public) : false;
          const isTrashed = typeof entry === 'object' ? Boolean(entry.trashed) : false;
          const mime = (typeof entry === 'object' && entry.mime) ? entry.mime : 'image/jpeg';
          const ext = (typeof entry === 'object' && entry.ext) ? entry.ext : 'jpg';
          const rawUrl = `/image/${esc(pid)}.${esc(ext)}`;
          const imgUrl = esc(drive.createSignedUrl(rawUrl, pid, expMin));
          const thumbUrl = esc(drive.createSignedUrl(`${rawUrl}?thumb=1`, pid, expMin));
          const dlUrl = esc(drive.createSignedUrl(`${rawUrl}?download=1`, pid, expMin));

          const linksHtml = isPublic
            ? ` | <a href="${esc(drive.getEmbedLink(fid))}" target="_blank">Embed Link</a>`
              + ` | <a href="${esc(drive.getPreviewLink(fid))}" target="_blank">Preview Link</a>`
              + ` | <a href="${esc(drive.getThumbnailLink(fid, 300))}" target="_blank">Thumbnail Link</a>`
            : ` | <em>(Click "Make Public" to enable Google Drive links)</em>`;

          const makePublicBtn = isPublic
            ? ''
            : `<form method="post" action="/action" style="margin:0">
                 <input type="hidden" name="action" value="make_public">
                 <input type="hidden" name="file_id" value="${esc(fid)}">
                 <input type="hidden" name="public_id" value="${esc(pid)}">
                 <button class="btn" type="submit">Make Public</button>
               </form>`;

          const trashBtn = isTrashed
            ? `<form method="post" action="/action" style="margin:0"><input type="hidden" name="action" value="restore"><input type="hidden" name="file_id" value="${esc(fid)}"><input type="hidden" name="public_id" value="${esc(pid)}"><button class="btn" type="submit">Restore</button></form>`
            : `<form method="post" action="/action" style="margin:0"><input type="hidden" name="action" value="trash"><input type="hidden" name="file_id" value="${esc(fid)}"><input type="hidden" name="public_id" value="${esc(pid)}"><button class="btn btn-secondary" type="submit">Trash</button></form>`;

          let mediaHtml = '';
          if (mime.startsWith('video/')) {
            mediaHtml = `<div style="margin-top:8px">
              <video controls preload="metadata" poster="${thumbUrl}" src="${imgUrl}" style="max-width:420px;max-height:480px;border-radius:8px;margin-top:8px;background:#000"></video>
            </div>`;
          } else if (mime.startsWith('audio/')) {
            mediaHtml = `<audio controls preload="metadata" style="margin-top:8px;width:320px"><source src="${imgUrl}" type="${esc(mime)}"></audio>`;
          } else if (mime === 'application/pdf') {
            mediaHtml = `<div style="margin-top:8px"><img class="preview" src="${thumbUrl}" onerror="this.style.display='none'" alt="PDF Thumbnail">
              <button class="btn" type="button" style="margin-top:6px" onclick="const f=document.getElementById('pdf-${esc(pid)}');f.style.display=f.style.display==='none'?'block':'none'">Toggle PDF Viewer</button>
              <iframe id="pdf-${esc(pid)}" src="${imgUrl}" style="display:none;width:100%;height:420px;border:1px solid #e5e7eb;border-radius:8px;margin-top:8px"></iframe></div>`;
          } else if (mime.startsWith('image/')) {
            const optUrl = esc(drive.createSignedUrl(`${rawUrl}?opt=1&w=600&fmt=webp&wm=Protected`, pid, expMin));
            mediaHtml = `<img class="preview" src="${imgUrl}" alt="Masked Image">
              <div style="margin-top:4px;font-size:12px"><a href="${optUrl}" target="_blank">Optimized WebP + Watermark (?opt=1)</a></div>`;
          } else {
            mediaHtml = `<p style="font-size:13px;color:#4b5563;margin-top:8px"><a href="${dlUrl}">Download File</a></p>`;
          }

          return `<div class="item">
            <div><strong>Masked URL:</strong> <a href="${imgUrl}" target="_blank">${rawUrl}</a> |
            <a href="${dlUrl}">Download (?download=1)</a> |
            <a href="${thumbUrl}" target="_blank">Thumbnail (?thumb=1)</a></div>
            <div class="meta">Drive ID: <code>${esc(fid)}</code> | Type: <code>${esc(mime)}</code> | Status:
              <strong>${isPublic ? 'Public on Drive' : 'Private on Drive'}</strong>${linksHtml}</div>
            ${mediaHtml}
            <div class="row">
              <form method="post" action="/action" class="row" style="margin:0">
                <input type="hidden" name="action" value="rename">
                <input type="hidden" name="file_id" value="${esc(fid)}">
                <input type="text" name="new_name" placeholder="New filename" required>
                <button class="btn btn-secondary" type="submit">Rename</button>
              </form>
              ${makePublicBtn}
              <form method="post" action="/action" class="row" style="margin:0">
                <input type="hidden" name="action" value="move">
                <input type="hidden" name="file_id" value="${esc(fid)}">
                <input type="text" name="target_folder" placeholder="Move to folder" style="width:130px" required>
                <button class="btn btn-secondary" type="submit">Move</button>
              </form>
              ${trashBtn}
              <form method="post" action="/action" class="row" style="margin:0">
                <input type="hidden" name="action" value="share_email">
                <input type="hidden" name="file_id" value="${esc(fid)}">
                <input type="text" name="share_email" placeholder="Share email" style="width:140px" required>
                <select name="share_role" style="padding:5px;border:1px solid #d1d5db;border-radius:6px;font-size:12px">
                  <option value="reader">reader</option>
                  <option value="commenter">commenter</option>
                  <option value="writer">writer</option>
                </select>
                <button class="btn btn-secondary" type="submit">Share</button>
              </form>
              <form method="post" action="/action" style="margin:0" onsubmit="return confirm('Delete permanently from Google Drive?')">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="file_id" value="${esc(fid)}">
                <input type="hidden" name="public_id" value="${esc(pid)}">
                <button class="btn btn-danger" type="submit">Delete</button>
              </form>
            </div>
          </div>`;
        })
        .join('');

      res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
      res.end(`<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>Node.js Google Drive Demo</title>
<style>
body{font-family:system-ui,sans-serif;max-width:860px;margin:32px auto;padding:0 16px;background:#f9fafb;color:#1f2937}
.card{border:1px solid #e5e7eb;border-radius:10px;padding:20px;margin-bottom:20px;background:#fff}
.btn{padding:8px 14px;background:#2563eb;color:#fff;border:0;border-radius:6px;cursor:pointer;font-size:13px;text-decoration:none}
.btn-secondary{background:#4b5563}.btn-danger{background:#dc2626}
.row{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-top:10px}
.item{border-top:1px solid #e5e7eb;padding:14px 0}.item:first-child{border-top:0}
.meta{margin-top:4px;font-size:12px;color:#4b5563}
img.preview{max-width:240px;max-height:180px;border-radius:8px;border:1px solid #e5e7eb;display:block;margin-top:8px}
input[type=text],input[type=file]{padding:6px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:13px}
.alert{padding:12px 16px;border-radius:6px;margin-bottom:16px}
.alert-success{background:#f0fdf4;color:#166534;border:1px solid #bbf7d0}
.alert-error{background:#fef2f2;color:#991b1b;border:1px solid #fecaca}
code{background:#f3f4f6;padding:2px 6px;border-radius:4px;font-size:12px}
</style></head><body>
<h2>Node.js Package Demo (<code>open-google-drive-uploader</code>)</h2>
${banner}
<div class="card">
  <div class="row" style="justify-content:space-between;margin-top:0">
    ${quotaHtml}
    <div class="row" style="margin:0">
      <a class="btn btn-secondary" href="/?doctor=1&exp=${expMin}">Doctor Check</a>
      <form method="post" action="/action" style="margin:0">
        <input type="hidden" name="action" value="clear_cache">
        <button class="btn btn-secondary" type="submit">Clear Metadata Cache</button>
      </form>
    </div>
  </div>
  ${healthHtml}
</div>
<div class="card">
  <h3>Upload Image / Video / PDF</h3>
  <div class="row">
    <input id="fileInput" type="file" required>
    <input id="folderInput" type="text" value="MaskedImages" placeholder="Folder (e.g. App/Images)">
    <label style="font-size:13px"><input id="publicInput" type="checkbox"> Make Public</label>
    <label style="font-size:13px"><input id="dedupInput" type="checkbox" checked> MD5 Dedup</label>
    <select id="videoFormatInput" style="padding:6px 8px;border:1px solid #d1d5db;border-radius:6px;font-size:13px">
      <option value="webm">Video: WebM (VP8)</option>
      <option value="mp4">Video: MP4 (H.264)</option>
    </select>
    <button class="btn" onclick="upload()">Upload &amp; Mask (Node.js)</button>
    <button class="btn btn-secondary" type="button" onclick="directUpload()">Direct Drive Upload (0 Server BW)</button>
  </div>
  <p id="status" style="margin-top:10px;font-size:13px;color:#4b5563"></p>
</div>
<div class="card">
  <h3>Search Files on Google Drive</h3>
  <form method="get" class="row" style="margin-top:0">
    <input type="text" name="q" value="${esc(searchQ)}" placeholder="Search filename on Drive..." style="flex:1;min-width:220px">
    <input type="hidden" name="exp" value="${expMin}">
    <button class="btn" type="submit">Search</button>
    ${searchQ ? `<a class="btn btn-secondary" href="/?exp=${expMin}">Reset</a>` : ''}
  </form>
  ${searchHtml}
</div>
<div class="card">
  <div class="row" style="justify-content:space-between;margin-top:0">
    <h3 style="margin:0">Uploaded Files — Hotlink Protected (Expires in ${expMin} min)</h3>
    <div class="row" style="margin:0">
      ${Object.keys(items).length ? '<a class="btn" href="/zip">Download All as ZIP</a>' : ''}
      <form method="get" class="row" style="margin:0">
        <label style="font-size:13px">Expiry (min):</label>
        <input type="number" name="exp" min="1" max="1440" value="${expMin}" style="width:70px;padding:5px 8px;border:1px solid #d1d5db;border-radius:6px">
        <button class="btn btn-secondary" type="submit">Apply</button>
      </form>
    </div>
  </div>
  ${cards || '<p style="font-size:13px;color:#6b7280">No files uploaded yet.</p>'}
</div>
<script>
async function upload() {
  const f = document.getElementById('fileInput').files[0];
  if (!f) return alert('Select a file first');
  const folder = document.getElementById('folderInput').value || 'MaskedImages';
  const pub = document.getElementById('publicInput').checked ? '1' : '0';
  const dedup = document.getElementById('dedupInput').checked ? '1' : '0';
  const vfmt = document.getElementById('videoFormatInput').value;
  document.getElementById('status').textContent = 'Uploading...';
  const res = await fetch('/upload?name=' + encodeURIComponent(f.name) + '&folder=' + encodeURIComponent(folder) + '&public=' + pub + '&dedup=' + dedup + '&vfmt=' + encodeURIComponent(vfmt), { method: 'POST', body: f });
  const data = await res.json();
  if (data.error) { document.getElementById('status').textContent = 'Error: ' + data.error; return; }
  location.href = '/?msg=' + encodeURIComponent('Uploaded via Node.js!');
}
async function directUpload() {
  const f = document.getElementById('fileInput').files[0];
  if (!f) return alert('Select a file first');
  const folder = document.getElementById('folderInput').value || 'MaskedImages';
  document.getElementById('status').textContent = 'Requesting direct Google Drive session...';
  const res = await fetch('/direct-session?name=' + encodeURIComponent(f.name) + '&folder=' + encodeURIComponent(folder) + '&mime=' + encodeURIComponent(f.type || 'application/octet-stream'), { method: 'POST' });
  const data = await res.json();
  if (data.error || !data.session_url) { document.getElementById('status').textContent = 'Error: ' + (data.error || 'No session URL'); return; }
  document.getElementById('status').textContent = 'Uploading directly to Google Drive...';
  const putRes = await fetch(data.session_url, { method: 'PUT', headers: { 'Content-Type': f.type || 'application/octet-stream' }, body: f });
  if (!putRes.ok) { document.getElementById('status').textContent = 'Error: HTTP ' + putRes.status; return; }
  const driveFile = await putRes.json();
  document.getElementById('status').textContent = 'Direct upload complete! Drive ID: ' + (driveFile.id || 'ok');
}
</script>
</body></html>`);
      return;
    }

    if (req.method === 'GET' && url.pathname.startsWith('/image/')) {
      const pid = url.pathname.slice('/image/'.length).split('.')[0];
      if (!drive.verifyRequestAccess(pid, req, { allowedDomains: ALLOWED_DOMAINS })) {
        res.writeHead(403, { 'Content-Type': 'text/html; charset=utf-8' });
        res.end(`<!DOCTYPE html>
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
</div></body></html>`);
        return;
      }
      const items = loadMap();
      if (!items[pid]) {
        res.writeHead(404);
        res.end('Image not found');
        return;
      }
      const entry = items[pid];
      const fid = typeof entry === 'object' ? entry.file_id : entry;
      if (url.searchParams.get('thumb') === '1') {
        await drive.serveThumbnail(fid, res, 400);
        return;
      }
      if (url.searchParams.get('opt') === '1') {
        const w = Number.parseInt(url.searchParams.get('w') ?? '600', 10) || 600;
        const q = Number.parseInt(url.searchParams.get('q') ?? '85', 10) || 85;
        const fmt = ['webp', 'jpeg', 'png'].includes(url.searchParams.get('fmt') ?? '') ? url.searchParams.get('fmt') : 'webp';
        const wm = url.searchParams.get('wm') || undefined;
        await drive.serveOptimizedImage(fid, res, { width: w, quality: q, format: fmt, watermarkText: wm, req });
        return;
      }
      await drive.serveFile(fid, req, res, {
        download: url.searchParams.get('download') === '1',
      });
      return;
    }

    if (req.method === 'GET' && url.pathname === '/zip') {
      const items = loadMap();
      const fids = Object.values(items).map((e) => (typeof e === 'object' ? e.file_id : e)).filter(Boolean);
      if (!fids.length) {
        res.writeHead(400);
        res.end('No files to zip');
        return;
      }
      await drive.serveZip(fids, res, 'gdrive-bundle.zip');
      return;
    }

    if (req.method === 'POST' && url.pathname === '/action') {
      const chunks = [];
      for await (const c of req) chunks.push(c);
      const form = new URLSearchParams(Buffer.concat(chunks).toString('utf-8'));
      const action = form.get('action') ?? '';
      const fileId = (form.get('file_id') ?? '').trim();
      const publicId = (form.get('public_id') ?? '').trim();

      try {
        if (action === 'rename' && fileId && (form.get('new_name') ?? '').trim()) {
          const newName = form.get('new_name').trim();
          await drive.renameFile(fileId, newName);
          redirectHome(res, { msg: `Renamed ${fileId} to '${newName}'` });
        } else if (action === 'make_public' && fileId) {
          await drive.setPublicPermissions(fileId);
          const items = loadMap();
          if (publicId && items[publicId]) {
            const existing = typeof items[publicId] === 'object' ? items[publicId] : {};
            items[publicId] = { ...existing, file_id: fileId, public: true };
            saveMap(items);
          }
          redirectHome(res, { msg: `File ${fileId} is now public on Google Drive.` });
        } else if (action === 'move' && fileId && (form.get('target_folder') ?? '').trim()) {
          const target = form.get('target_folder').trim();
          await drive.moveFile(fileId, target);
          redirectHome(res, { msg: `Moved ${fileId} to '${target}'.` });
        } else if (action === 'trash' && fileId) {
          await drive.trashFile(fileId);
          const items = loadMap();
          if (publicId && typeof items[publicId] === 'object') {
            items[publicId].trashed = true;
            saveMap(items);
          }
          redirectHome(res, { msg: `Moved ${fileId} to Trash.` });
        } else if (action === 'restore' && fileId) {
          await drive.restoreFile(fileId);
          const items = loadMap();
          if (publicId && typeof items[publicId] === 'object') {
            delete items[publicId].trashed;
            saveMap(items);
          }
          redirectHome(res, { msg: `Restored ${fileId} from Trash.` });
        } else if (action === 'clear_cache') {
          drive.clearMetadataCache();
          redirectHome(res, { msg: 'Metadata cache cleared.' });
        } else if (action === 'share_email' && fileId && (form.get('share_email') ?? '').trim()) {
          const email = form.get('share_email').trim();
          const role = ['reader', 'commenter', 'writer'].includes(form.get('share_role') ?? '') ? form.get('share_role') : 'reader';
          await drive.shareWithEmail(fileId, email, role);
          redirectHome(res, { msg: `Shared ${fileId} with ${email} as ${role}.` });
        } else if (action === 'delete' && fileId) {
          let alreadyGone = false;
          try {
            await drive.deleteFile(fileId);
          } catch (err) {
            const msg = err instanceof Error ? err.message : String(err);
            const code = err && typeof err === 'object' ? err.code : undefined;
            if (code === 404 || msg.includes('File not found') || msg.includes('notFound')) {
              alreadyGone = true;
            } else {
              throw err;
            }
          }
          const items = loadMap();
          if (publicId && items[publicId]) {
            delete items[publicId];
            saveMap(items);
          }
          redirectHome(res, {
            msg: alreadyGone
              ? `File ${fileId} was already missing on Drive; removed locally.`
              : `Deleted ${fileId} from Google Drive.`,
          });
        } else {
          redirectHome(res, { err: 'Invalid action parameters.' });
        }
      } catch (err) {
        redirectHome(res, { err: err instanceof Error ? err.message : String(err) });
      }
      return;
    }

    if (req.method === 'POST' && url.pathname === '/direct-session') {
      const fileName = path.basename(url.searchParams.get('name') ?? 'upload.bin');
      const folder = (url.searchParams.get('folder') ?? 'MaskedImages').trim() || 'MaskedImages';
      const mimeType = url.searchParams.get('mime') || 'application/octet-stream';
      const sessionUrl = await drive.createResumableUploadSession(fileName, folder, mimeType, 'http://127.0.0.1:3030');
      res.writeHead(200, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify({ session_url: sessionUrl }));
      return;
    }

    if (req.method === 'POST' && url.pathname === '/upload') {
      const origName = path.basename(url.searchParams.get('name') ?? 'upload.jpg');
      const folder = (url.searchParams.get('folder') ?? 'MaskedImages').trim() || 'MaskedImages';
      const makePublic = url.searchParams.get('public') === '1';
      const dedup = url.searchParams.get('dedup') === '1';
      const vfmt = url.searchParams.get('vfmt') === 'mp4' ? 'mp4' : 'webm';
      const ext = path.extname(origName) || '.jpg';
      const tmpPath = path.join(os.tmpdir(), `gdrive_node_${Date.now()}${ext}`);
      await pipeline(req, fs.createWriteStream(tmpPath));

      let uploadPath = tmpPath;
      let finalName = origName;
      let finalExt = ext;
      try {
        uploadPath = GoogleDriveService.ensureWebCompatibleVideo(tmpPath, vfmt);
        if (uploadPath !== tmpPath) {
          finalExt = `.${vfmt}`;
          finalName = `${path.parse(origName).name}.${vfmt}`;
        }
        const uploaded = await drive.uploadFile(uploadPath, folder, makePublic, finalName, { deduplicate: dedup });
        const pid = String(Math.floor(100000000000000 + Math.random() * 899999999999999));
        const items = loadMap();
        items[pid] = {
          file_id: uploaded.id,
          public: makePublic,
          mime: uploaded.mimeType ?? 'application/octet-stream',
          ext: finalExt.replace(/^\./, '') || 'bin',
        };
        saveMap(items);
        res.writeHead(200, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ id: pid, url: `/image/${pid}${finalExt}` }));
      } finally {
        if (uploadPath !== tmpPath && fs.existsSync(uploadPath)) fs.unlinkSync(uploadPath);
        if (fs.existsSync(tmpPath)) fs.unlinkSync(tmpPath);
      }
      return;
    }

    res.writeHead(404);
    res.end('Not found');
  } catch (err) {
    if (!res.headersSent) {
      res.writeHead(500, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify({ error: err instanceof Error ? err.message : String(err) }));
    } else if (!res.writableEnded) {
      res.end();
    }
  }
});

server.listen(3030, '127.0.0.1', () => {
  console.log('Node.js demo running at http://127.0.0.1:3030');
});
