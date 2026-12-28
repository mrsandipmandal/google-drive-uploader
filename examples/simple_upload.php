<?php
/**
 * All-in-One Browser Demo for Open\GoogleDrive\GoogleDriveService
 *
 * Features included:
 *  - OAuth2 Connect & Disconnect (token.json)
 *  - Chunked File/Image Upload (bypasses 2M PHP limit) with Folder & Public/Private options
 *  - Clean Masked URL (/image/{id}.{ext}) & Download (?download=1)
 *  - Google Drive Embed, Preview & Thumbnail Links
 *  - Rename File, Make Public, and Delete File
 *
 * Open: http://localhost/google-drive-uploader/examples/web_demo.php
 */

if (file_exists(__DIR__ . '/../vendor/autoload.php')) {
    require __DIR__ . '/../vendor/autoload.php';
} else {
    require __DIR__ . '/../../../vendor/autoload.php';
}

use Open\GoogleDrive\GoogleDriveService;

$credentialsPath = file_exists(__DIR__ . '/../credentials.json')
    ? __DIR__ . '/../credentials.json'
    : __DIR__ . '/credentials.json';

$tokenPath = file_exists(__DIR__ . '/../token.json')
    ? __DIR__ . '/../token.json'
    : __DIR__ . '/token.json';

$mapPath = __DIR__ . '/image_map.json';

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$scriptName = $_SERVER['SCRIPT_NAME'] ?? '/google-drive-uploader/examples/simple_upload.php';
$redirectUri = "{$scheme}://{$host}{$scriptName}";
$pathInfo = $_SERVER['PATH_INFO'] ?? '';

function loadMap(string $mapPath): array
{
    if (!file_exists($mapPath)) {
        return [];
    }
    $data = json_decode(file_get_contents($mapPath), true);
    return is_array($data) ? $data : [];
}

function saveMap(string $mapPath, array $map): void
{
    if (file_put_contents($mapPath, json_encode($map, JSON_PRETTY_PRINT)) === false) {
        throw new Exception('Could not write image_map.json. Check folder permissions.');
    }
}

$error = null;
$success = null;

if (!file_exists($credentialsPath)) {
    $error = 'credentials.json not found in project root or examples/.';
}

$drive = null;
if (!$error) {
    try {
        $signingSecret = getenv('GDRIVE_SIGNING_SECRET') ?: hash('sha256', (string) file_get_contents($credentialsPath));
        $drive = new GoogleDriveService($credentialsPath, $tokenPath, $signingSecret);
        $allowedDomains = [$host, 'localhost', '127.0.0.1'];
        $expiryMinutes = max(1, (int) ($_GET['exp'] ?? 10));

        // Serve masked media via PATH_INFO with Hotlink Protection + Minute-Based Expiry
        if (preg_match('#^/image/([a-zA-Z0-9_-]+)\.[a-zA-Z0-9]+$#', $pathInfo, $matches)) {
            $publicId = $matches[1];
            if (!$drive->verifyRequestAccess($publicId, $allowedDomains)) {
                http_response_code(403);
                header('Content-Type: text/html; charset=utf-8');
                echo <<<'HTML'
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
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
  .btn:hover{background:#1d4ed8}
  .sig{margin-top:28px;padding-top:18px;border-top:1px solid rgba(148,163,184,.15);font-size:12px;color:#64748b}
  .sig strong{color:#cbd5e1;font-weight:600}
  .sig a{color:#60a5fa;text-decoration:none}
  .sig a:hover{text-decoration:underline}
</style>
</head>
<body>
  <div class="card">
    <div class="badge">&#128274; Hotlink &amp; Signature Protection</div>
    <h1>403</h1>
    <h2>Access Forbidden</h2>
    <p>This media link has expired, has an invalid signature, or cannot be embedded from an unauthorized domain.</p>
    <a class="btn" href="javascript:history.back()">Go Back</a>
    <div class="sig">
      Protected by <a href="https://github.com/mrsandipmandal/google-drive-uploader" target="_blank" rel="noopener"><strong>Google Drive Uploader</strong></a>
    </div>
  </div>
</body>
</html>
HTML;
                exit;
            }
            $map = loadMap($mapPath);
            if (!isset($map[$publicId])) {
                http_response_code(404);
                exit('Image not found');
            }
            $entry = $map[$publicId];
            $fid = is_array($entry) ? ($entry['file_id'] ?? '') : $entry;
            if (!empty($_GET['thumb'])) {
                $drive->serveThumbnail($fid, 400);
            } elseif (!empty($_GET['opt'])) {
                $w = max(0, min(2400, (int) ($_GET['w'] ?? 600)));
                $q = max(10, min(100, (int) ($_GET['q'] ?? 85)));
                $fmt = in_array($_GET['fmt'] ?? 'webp', ['webp', 'jpeg', 'png'], true) ? $_GET['fmt'] : 'webp';
                $wm = isset($_GET['wm']) && $_GET['wm'] !== '' ? (string) $_GET['wm'] : null;
                $drive->serveOptimizedImage($fid, $w, $q, $fmt, $wm);
            } else {
                $drive->serveFile($fid, !empty($_GET['download']));
            }
            exit;
        }

        // Download all mapped files as a single streaming ZIP
        if (isset($_GET['zip']) && $_GET['zip'] === 'all') {
            $map = loadMap($mapPath);
            $fids = [];
            foreach ($map as $entry) {
                $fid = is_array($entry) ? ($entry['file_id'] ?? '') : $entry;
                if ($fid !== '') {
                    $fids[] = $fid;
                }
            }
            if (empty($fids)) {
                http_response_code(400);
                exit('No files available to zip.');
            }
            $drive->serveZip($fids, 'gdrive-bundle.zip');
            exit;
        }

        // OAuth2 callback
        if (isset($_GET['code'])) {
            $drive->authenticate($_GET['code'], $redirectUri);
            header('Location: ' . $redirectUri . '?connected=1');
            exit;
        }

        if (isset($_GET['connected'])) {
            $tokenCheck = file_exists($tokenPath) ? json_decode(file_get_contents($tokenPath), true) : null;
            if (is_array($tokenCheck) && !empty($tokenCheck['access_token'])) {
                $success = 'Google Drive connected successfully! token.json has been saved.';
            } else {
                $error = 'OAuth completed, but token.json was not saved. Check write permissions on ' . dirname($tokenPath);
            }
        }

        // Disconnect
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'disconnect') {
            if (file_exists($tokenPath)) {
                unlink($tokenPath);
            }
            $success = 'Disconnected (token.json removed).';
        }

        // Direct Client-to-Drive Resumable Upload Session endpoint
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['direct_session'])) {
            header('Content-Type: application/json');
            try {
                $fileName = basename($_POST['file_name'] ?? 'upload.bin');
                $folder = trim($_POST['folder'] ?? 'MaskedImages') ?: 'MaskedImages';
                $mimeType = trim($_POST['mime_type'] ?? 'application/octet-stream') ?: 'application/octet-stream';
                $origin = "{$scheme}://{$host}";
                $sessionUrl = $drive->createResumableUploadSession($fileName, $folder, $mimeType, $origin);
                echo json_encode(['session_url' => $sessionUrl]);
            } catch (\Throwable $e) {
                http_response_code(500);
                echo json_encode(['error' => $e->getMessage()]);
            }
            exit;
        }

        // Chunked upload endpoint (bypasses 2M PHP upload_max_filesize)
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['chunk_upload'])) {
            header('Content-Type: application/json');
            if (!isset($_FILES['chunk']) || $_FILES['chunk']['error'] !== UPLOAD_ERR_OK) {
                http_response_code(400);
                echo json_encode(['error' => 'Chunk upload failed: ' . ($_FILES['chunk']['error'] ?? 'missing')]);
                exit;
            }

            $uploadId = preg_replace('/[^a-zA-Z0-9_-]/', '', $_POST['upload_id'] ?? '');
            $chunkIndex = (int) ($_POST['chunk_index'] ?? 0);
            $totalChunks = (int) ($_POST['total_chunks'] ?? 1);
            $origName = basename($_POST['file_name'] ?? 'file.bin');
            $folder = trim($_POST['folder'] ?? 'MaskedImages') ?: 'MaskedImages';
            $makePublic = ($_POST['make_public'] ?? '0') === '1';
            $deduplicate = ($_POST['deduplicate'] ?? '0') === '1';

            if ($uploadId === '' || $totalChunks < 1) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid chunk metadata']);
                exit;
            }

            $tmpFile = sys_get_temp_dir() . '/gdrive_chunk_' . $uploadId;
            $in = fopen($_FILES['chunk']['tmp_name'], 'rb');
            $out = fopen($tmpFile, $chunkIndex === 0 ? 'wb' : 'ab');
            if (!$in || !$out) {
                http_response_code(500);
                echo json_encode(['error' => 'Failed to open temp file for chunking']);
                exit;
            }
            stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);

            if ($chunkIndex < $totalChunks - 1) {
                echo json_encode(['status' => 'chunk_ok', 'chunk' => $chunkIndex]);
                exit;
            }

            try {
                $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION) ?: 'jpg');
                $uploadPath = $tmpFile . '.' . $ext;
                rename($tmpFile, $uploadPath);
                $tmpFile = $uploadPath;
                $videoFormat = (($_POST['video_format'] ?? 'webm') === 'mp4') ? 'mp4' : 'webm';
                $convertedPath = GoogleDriveService::ensureWebCompatibleVideo($tmpFile, $videoFormat);
                if ($convertedPath !== $tmpFile) {
                    $ext = $videoFormat;
                    $origName = pathinfo($origName, PATHINFO_FILENAME) . '.' . $videoFormat;
                }
                $file = $drive->uploadFile($convertedPath, $folder, $makePublic, $origName, null, $deduplicate);

                $publicId = (string) random_int(100000000000000, 999999999999999);
                $map = loadMap($mapPath);
                $map[$publicId] = [
                    'file_id' => $file->getId(),
                    'public' => $makePublic,
                    'mime' => $file->getMimeType() ?: 'application/octet-stream',
                    'ext' => $ext,
                ];
                saveMap($mapPath, $map);

                $maskedUrl = "{$scheme}://{$host}{$scriptName}/image/{$publicId}.{$ext}";
                echo json_encode([
                    'status' => 'done',
                    'public_id' => $publicId,
                    'file_id' => $file->getId(),
                    'url' => $maskedUrl,
                    'download_url' => $maskedUrl . '?download=1',
                    'embed_link' => $drive->getEmbedLink($file->getId()),
                    'preview_link' => $drive->getPreviewLink($file->getId()),
                    'thumbnail_link' => $drive->getThumbnailLink($file->getId(), 300),
                ]);
            } catch (\Throwable $e) {
                http_response_code(500);
                echo json_encode(['error' => $e->getMessage()]);
            } finally {
                if (isset($convertedPath) && $convertedPath !== $tmpFile && file_exists($convertedPath)) {
                    unlink($convertedPath);
                }
                if (file_exists($tmpFile)) {
                    unlink($tmpFile);
                }
            }
            exit;
        }

        // Rename file
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'rename') {
            $fileId = trim($_POST['file_id'] ?? '');
            $newName = trim($_POST['new_name'] ?? '');
            if ($fileId !== '' && $newName !== '') {
                $drive->renameFile($fileId, $newName);
                $success = "Renamed file {$fileId} to '{$newName}'.";
            }
        }

        // Make file public
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'make_public') {
            $fileId = trim($_POST['file_id'] ?? '');
            $publicId = trim($_POST['public_id'] ?? '');
            if ($fileId !== '') {
                $drive->setPublicPermissions($fileId);
                $map = loadMap($mapPath);
                if ($publicId !== '' && isset($map[$publicId])) {
                    $existing = is_array($map[$publicId]) ? $map[$publicId] : [];
                    $map[$publicId] = array_merge($existing, [
                        'file_id' => $fileId,
                        'public' => true,
                    ]);
                    saveMap($mapPath, $map);
                }
                $success = "File {$fileId} is now public on Google Drive.";
            }
        }

        // Move file to another folder
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'move') {
            $fileId = trim($_POST['file_id'] ?? '');
            $targetFolder = trim($_POST['target_folder'] ?? '');
            if ($fileId !== '' && $targetFolder !== '') {
                $drive->moveFile($fileId, $targetFolder);
                $success = "Moved file {$fileId} to '{$targetFolder}'.";
            }
        }

        // Trash file (soft delete)
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'trash') {
            $fileId = trim($_POST['file_id'] ?? '');
            $publicId = trim($_POST['public_id'] ?? '');
            if ($fileId !== '') {
                $drive->trashFile($fileId);
                $map = loadMap($mapPath);
                if ($publicId !== '' && is_array($map[$publicId] ?? null)) {
                    $map[$publicId]['trashed'] = true;
                    saveMap($mapPath, $map);
                }
                $success = "Moved {$fileId} to Google Drive Trash.";
            }
        }

        // Restore file from Trash
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'restore') {
            $fileId = trim($_POST['file_id'] ?? '');
            $publicId = trim($_POST['public_id'] ?? '');
            if ($fileId !== '') {
                $drive->restoreFile($fileId);
                $map = loadMap($mapPath);
                if ($publicId !== '' && is_array($map[$publicId] ?? null)) {
                    unset($map[$publicId]['trashed']);
                    saveMap($mapPath, $map);
                }
                $success = "Restored {$fileId} from Google Drive Trash.";
            }
        }

        // Clear metadata cache
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'clear_cache') {
            $drive->clearMetadataCache();
            $success = 'Metadata cache cleared.';
        }

        // Role-based Email Share
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'share_email') {
            $fileId = trim($_POST['file_id'] ?? '');
            $shareEmail = trim($_POST['share_email'] ?? '');
            $shareRole = $_POST['share_role'] ?? 'reader';
            if ($fileId !== '' && $shareEmail !== '') {
                $drive->shareWithEmail($fileId, $shareEmail, $shareRole);
                $success = "Shared {$fileId} with {$shareEmail} as {$shareRole}.";
            }
        }

        // Delete file
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
            $fileId = trim($_POST['file_id'] ?? '');
            $publicId = trim($_POST['public_id'] ?? '');
            if ($fileId !== '') {
                $alreadyGone = false;
                try {
                    $drive->deleteFile($fileId);
                } catch (Exception $e) {
                    if ($e->getCode() == 404 || strpos($e->getMessage(), 'notFound') !== false || strpos($e->getMessage(), 'File not found') !== false) {
                        $alreadyGone = true;
                    } else {
                        throw $e;
                    }
                }
                $map = loadMap($mapPath);
                if ($publicId !== '' && isset($map[$publicId])) {
                    unset($map[$publicId]);
                    saveMap($mapPath, $map);
                }
                $success = $alreadyGone
                    ? "File {$fileId} was already missing on Google Drive; removed from local list."
                    : "Deleted file {$fileId} from Google Drive.";
            }
        }
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

$isConnected = false;
if ($drive && file_exists($tokenPath)) {
    $tokenData = json_decode(file_get_contents($tokenPath), true);
    $isConnected = is_array($tokenData) && !empty($tokenData['access_token']);
}

$authUrl = ($drive && !$isConnected) ? $drive->getAuthUrl($redirectUri) : '';
$savedImages = loadMap($mapPath);
$quota = null;
$healthReport = null;
$searchQuery = trim($_GET['q'] ?? '');
$searchResults = null;
if ($drive && $isConnected) {
    try {
        $quota = $drive->getStorageQuota();
        if (!empty($_GET['doctor'])) {
            $healthReport = $drive->checkHealth();
        }
        if ($searchQuery !== '') {
            $searchResults = $drive->searchFiles($searchQuery, 15);
        }
    } catch (Exception $e) {
        $error = $error ?: $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Google Drive Uploader — All Features Demo</title>
    <style>
        body { font-family: system-ui, sans-serif; max-width: 860px; margin: 32px auto; padding: 0 16px; color: #1f2937; background: #f9fafb; }
        .card { border: 1px solid #e5e7eb; border-radius: 10px; padding: 20px; margin-bottom: 20px; background: #fff; }
        .btn { display: inline-block; padding: 8px 14px; background: #2563eb; color: #fff; text-decoration: none; border-radius: 6px; border: 0; cursor: pointer; font-size: 13px; }
        .btn:hover { background: #1d4ed8; }
        .btn-danger { background: #dc2626; }
        .btn-danger:hover { background: #b91c1c; }
        .btn-secondary { background: #4b5563; }
        .btn-secondary:hover { background: #374151; }
        .alert { padding: 12px 16px; border-radius: 6px; margin-bottom: 16px; }
        .alert-error { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; }
        .alert-success { background: #f0fdf4; color: #166534; border: 1px solid #bbf7d0; }
        .alert-info { background: #eff6ff; color: #1e40af; border: 1px solid #bfdbfe; font-size: 13px; }
        code { background: #f3f4f6; padding: 2px 6px; border-radius: 4px; font-size: 12px; word-break: break-all; }
        input[type="text"], input[type="file"] { padding: 6px 10px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 13px; }
        .row { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; margin-top: 10px; }
        .item { border-top: 1px solid #e5e7eb; padding: 14px 0; }
        .item:first-child { border-top: 0; }
        img.preview { max-width: 240px; max-height: 180px; border-radius: 8px; border: 1px solid #e5e7eb; display: block; margin-top: 8px; }
    </style>
</head>
<body>
    <h2>Google Drive Uploader — All Features Demo</h2>

    <?php if ($error): ?>
        <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="alert alert-success"><?= htmlspecialchars($success) ?></div>
    <?php endif; ?>

    <div class="card">
        <h3>1. OAuth2 / Service Account &amp; Storage Quota</h3>
        <?php if ($isConnected): ?>
            <div class="row">
                <span>Status: <strong>Connected</strong> (<code><?= htmlspecialchars(basename($tokenPath)) ?></code>)</span>
                <?php if ($quota): ?>
                    <span style="font-size:13px;color:#4b5563;">
                        Drive Storage: <strong><?= round($quota['usage'] / (1024 ** 3), 2) ?> GB</strong>
                        / <?= $quota['limit'] > 0 ? round($quota['limit'] / (1024 ** 3), 2) . ' GB' : 'Unlimited' ?>
                        (Free: <strong><?= round($quota['freeBytes'] / (1024 ** 3), 2) ?> GB</strong>)
                    </span>
                <?php endif; ?>
                <form method="post" style="margin:0;">
                    <input type="hidden" name="action" value="clear_cache">
                    <button class="btn btn-secondary" type="submit">Clear Cache</button>
                </form>
                <a class="btn btn-secondary" href="?doctor=1&exp=<?= (int) ($expiryMinutes ?? 10) ?>">Doctor Check</a>
                <form method="post" style="margin:0;">
                    <input type="hidden" name="action" value="disconnect">
                    <button class="btn btn-secondary" type="submit">Disconnect</button>
                </form>
            </div>
            <?php if ($healthReport !== null): ?>
                <div class="alert alert-info" style="margin-top:12px;margin-bottom:0;">
                    <strong>Doctor Health Check:</strong>
                    Auth: <code><?= htmlspecialchars($healthReport['auth_mode']) ?></code> |
                    Drive Connected: <strong><?= $healthReport['drive_connected'] ? 'Yes' : 'No' ?></strong> |
                    FFmpeg: <strong><?= $healthReport['ffmpeg_available'] ? 'Yes' : 'No' ?></strong> |
                    Image Driver: <code><?= htmlspecialchars($healthReport['image_driver']) ?></code> |
                    Signing Secret: <strong><?= $healthReport['signing_secret_configured'] ? 'Yes' : 'No' ?></strong>
                </div>
            <?php endif; ?>
        <?php else: ?>
            <p>Status: <strong>Not Connected</strong></p>
            <div class="alert alert-info">
                Authorized redirect URI in Google Cloud Console:<br>
                <code><?= htmlspecialchars($redirectUri) ?></code>
            </div>
            <?php if ($authUrl): ?>
                <a class="btn" href="<?= htmlspecialchars($authUrl) ?>">Connect Google Drive</a>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <?php if ($isConnected): ?>
    <div class="card">
        <h3>2. Upload File / Image (Chunked — Any Size)</h3>
        <form id="uploadForm" method="post" enctype="multipart/form-data">
            <div class="row">
                <input id="imageInput" type="file" name="image" required>
                <input id="folderInput" type="text" name="folder" value="MaskedImages" placeholder="Folder (e.g. App/Images)">
                <label style="font-size:13px;">
                    <input id="publicInput" type="checkbox" value="1"> Make Public on Drive
                </label>
                <label style="font-size:13px;">
                    <input id="dedupInput" type="checkbox" value="1" checked> MD5 Dedup (Skip Duplicate)
                </label>
                <select id="videoFormatInput" style="padding:6px 8px;border:1px solid #d1d5db;border-radius:6px;font-size:13px;">
                    <option value="webm">Video: WebM (VP8)</option>
                    <option value="mp4">Video: MP4 (H.264)</option>
                </select>
                <button id="uploadBtn" class="btn" type="submit">Upload &amp; Mask</button>
                <button id="directUploadBtn" class="btn btn-secondary" type="button">Direct Drive Upload (0 Server BW)</button>
            </div>
        </form>
        <p id="uploadStatus" style="margin-top:10px;font-size:13px;color:#4b5563;"></p>
        <div id="jsResult"></div>

        <script>
        document.getElementById('uploadForm').addEventListener('submit', async function (e) {
            const file = document.getElementById('imageInput').files[0];
            if (!file) return;
            e.preventDefault();

            const btn = document.getElementById('uploadBtn');
            const status = document.getElementById('uploadStatus');
            const resultDiv = document.getElementById('jsResult');
            btn.disabled = true;
            resultDiv.innerHTML = '';

            const chunkSize = 1024 * 1024;
            const totalChunks = Math.max(1, Math.ceil(file.size / chunkSize));
            const uploadId = Date.now() + '_' + Math.random().toString(36).slice(2, 8);
            const folder = document.getElementById('folderInput').value || 'MaskedImages';
            const makePublic = document.getElementById('publicInput').checked ? '1' : '0';
            const dedup = document.getElementById('dedupInput').checked ? '1' : '0';

            try {
                let finalData = null;
                for (let i = 0; i < totalChunks; i++) {
                    status.textContent = `Uploading chunk ${i + 1} / ${totalChunks}...`;
                    const blob = file.slice(i * chunkSize, (i + 1) * chunkSize);
                    const fd = new FormData();
                    fd.append('chunk_upload', '1');
                    fd.append('upload_id', uploadId);
                    fd.append('chunk_index', String(i));
                    fd.append('total_chunks', String(totalChunks));
                    fd.append('file_name', file.name);
                    fd.append('folder', folder);
                    fd.append('make_public', makePublic);
                    fd.append('deduplicate', dedup);
                    fd.append('video_format', document.getElementById('videoFormatInput').value);
                    fd.append('chunk', blob, file.name);

                    const res = await fetch(window.location.href, { method: 'POST', body: fd });
                    const data = await res.json();
                    if (!res.ok || data.error) {
                        throw new Error(data.error || 'Upload failed');
                    }
                    finalData = data;
                }

                status.textContent = 'Uploaded & masked successfully! Refreshing list...';
                setTimeout(() => window.location.reload(), 600);
            } catch (err) {
                status.textContent = 'Error: ' + err.message;
                btn.disabled = false;
            }
        });

        document.getElementById('directUploadBtn').addEventListener('click', async function () {
            const file = document.getElementById('imageInput').files[0];
            if (!file) { alert('Select a file first.'); return; }
            const status = document.getElementById('uploadStatus');
            const folder = document.getElementById('folderInput').value || 'MaskedImages';
            status.textContent = 'Requesting direct Google Drive resumable session...';
            try {
                const fd = new FormData();
                fd.append('direct_session', '1');
                fd.append('file_name', file.name);
                fd.append('folder', folder);
                fd.append('mime_type', file.type || 'application/octet-stream');
                const res = await fetch(window.location.href, { method: 'POST', body: fd });
                const data = await res.json();
                if (!res.ok || !data.session_url) {
                    throw new Error(data.error || 'Failed to create resumable session');
                }
                status.textContent = 'Uploading directly from browser to Google Drive...';
                const putRes = await fetch(data.session_url, {
                    method: 'PUT',
                    headers: { 'Content-Type': file.type || 'application/octet-stream' },
                    body: file,
                });
                if (!putRes.ok) {
                    throw new Error('Direct Drive PUT failed: HTTP ' + putRes.status);
                }
                const driveFile = await putRes.json();
                status.textContent = 'Direct upload complete! Drive ID: ' + (driveFile.id || 'ok');
            } catch (err) {
                status.textContent = 'Error: ' + err.message;
            }
        });
        </script>
    </div>

    <div class="card">
        <h3>Search Files on Google Drive</h3>
        <form method="get" class="row" style="margin-top:0;">
            <input type="text" name="q" value="<?= htmlspecialchars($searchQuery) ?>" placeholder="Search filename on Drive..." style="flex:1;min-width:220px;">
            <input type="hidden" name="exp" value="<?= (int) ($expiryMinutes ?? 10) ?>">
            <button class="btn" type="submit">Search</button>
            <?php if ($searchQuery !== ''): ?>
                <a class="btn btn-secondary" href="?exp=<?= (int) ($expiryMinutes ?? 10) ?>">Reset</a>
            <?php endif; ?>
        </form>
        <?php if ($searchResults !== null): ?>
            <div style="margin-top:12px;font-size:13px;">
                <?php if (empty($searchResults['files'])): ?>
                    <em>No files matched "<?= htmlspecialchars($searchQuery) ?>".</em>
                <?php else: ?>
                    <?php foreach ($searchResults['files'] as $sf): ?>
                        <div style="padding:6px 0;border-top:1px solid #f3f4f6;">
                            <strong><?= htmlspecialchars($sf->getName()) ?></strong>
                            (<code><?= htmlspecialchars($sf->getId()) ?></code>, <?= htmlspecialchars($sf->getMimeType() ?: 'unknown') ?>)
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>

    <div class="card">
        <div class="row" style="justify-content:space-between;margin-top:0;">
            <h3 style="margin:0;">3. Uploaded Files — Hotlink Protected (Expires in <?= (int) ($expiryMinutes ?? 10) ?> min)</h3>
            <div class="row" style="margin:0;">
                <?php if (!empty($savedImages)): ?>
                    <a class="btn" href="?zip=all">Download All as ZIP</a>
                <?php endif; ?>
                <form method="get" class="row" style="margin:0;">
                    <label style="font-size:13px;">Expiry (min):</label>
                    <input type="number" name="exp" min="1" max="1440" value="<?= (int) ($expiryMinutes ?? 10) ?>" style="width:70px;padding:5px 8px;border:1px solid #d1d5db;border-radius:6px;">
                    <button class="btn btn-secondary" type="submit">Apply</button>
                </form>
            </div>
        </div>
        <?php if (empty($savedImages)): ?>
            <p style="font-size:13px;color:#6b7280;">No masked files uploaded yet.</p>
        <?php else: ?>
            <?php foreach (array_reverse($savedImages, true) as $pid => $entry): ?>
                <?php
                    $fid = is_array($entry) ? ($entry['file_id'] ?? '') : $entry;
                    $isPublic = is_array($entry) ? !empty($entry['public']) : false;
                    $mime = is_array($entry) ? ($entry['mime'] ?? 'image/jpeg') : 'image/jpeg';
                    $ext = is_array($entry) ? ($entry['ext'] ?? 'jpg') : 'jpg';
                    $rawUrl = "{$scheme}://{$host}{$scriptName}/image/{$pid}.{$ext}";
                    $maskedUrl = $drive->createSignedUrl($rawUrl, (string) $pid, $expiryMinutes ?? 10);
                    $thumbUrl = $drive->createSignedUrl("{$rawUrl}?thumb=1", (string) $pid, $expiryMinutes ?? 10);
                    $dlUrl = $drive->createSignedUrl("{$rawUrl}?download=1", (string) $pid, $expiryMinutes ?? 10);
                ?>
                <div class="item">
                    <div>
                        <strong>Masked URL:</strong> <a href="<?= htmlspecialchars($maskedUrl) ?>" target="_blank"><?= htmlspecialchars($maskedUrl) ?></a>
                        &nbsp;|&nbsp; <a href="<?= htmlspecialchars($dlUrl) ?>">Download (?download=1)</a>
                        &nbsp;|&nbsp; <a href="<?= htmlspecialchars($thumbUrl) ?>" target="_blank">Thumbnail (?thumb=1)</a>
                    </div>
                    <div style="margin-top:4px;font-size:12px;color:#4b5563;">
                        Drive ID: <code><?= htmlspecialchars($fid) ?></code>
                        &nbsp;|&nbsp; Type: <code><?= htmlspecialchars($mime) ?></code>
                        &nbsp;|&nbsp; Status: <strong><?= $isPublic ? 'Public on Drive' : 'Private on Drive' ?></strong>
                        <?php if ($isPublic): ?>
                            &nbsp;|&nbsp; <a href="<?= htmlspecialchars($drive->getEmbedLink($fid)) ?>" target="_blank">Embed Link</a>
                            &nbsp;|&nbsp; <a href="<?= htmlspecialchars($drive->getPreviewLink($fid)) ?>" target="_blank">Preview Link</a>
                            &nbsp;|&nbsp; <a href="<?= htmlspecialchars($drive->getThumbnailLink($fid, 300)) ?>" target="_blank">Thumbnail Link</a>
                        <?php else: ?>
                            &nbsp;|&nbsp; <em>(Click "Make Public" to enable Google Drive links)</em>
                        <?php endif; ?>
                    </div>
                    <?php if (strpos($mime, 'video/') === 0): ?>
                        <div style="margin-top:8px;">
                            <video controls preload="metadata" poster="<?= htmlspecialchars($thumbUrl) ?>" src="<?= htmlspecialchars($maskedUrl) ?>" style="max-width:420px;max-height:480px;border-radius:8px;margin-top:8px;background:#000;"></video>
                        </div>
                    <?php elseif (strpos($mime, 'audio/') === 0): ?>
                        <audio controls preload="metadata" style="margin-top:8px;width:320px;">
                            <source src="<?= htmlspecialchars($maskedUrl) ?>" type="<?= htmlspecialchars($mime) ?>">
                        </audio>
                    <?php elseif ($mime === 'application/pdf'): ?>
                        <div style="margin-top:8px;">
                            <img class="preview" src="<?= htmlspecialchars($thumbUrl) ?>" alt="PDF Thumbnail" onerror="this.style.display='none'">
                            <button class="btn" type="button" style="margin-top:6px;" onclick="const f=document.getElementById('pdf-<?= htmlspecialchars($pid) ?>');f.style.display=f.style.display==='none'?'block':'none';">Toggle PDF Viewer</button>
                            <iframe id="pdf-<?= htmlspecialchars($pid) ?>" src="<?= htmlspecialchars($maskedUrl) ?>" style="display:none;width:100%;height:420px;border:1px solid #e5e7eb;border-radius:8px;margin-top:8px;"></iframe>
                        </div>
                    <?php elseif (strpos($mime, 'image/') === 0): ?>
                        <?php $optUrl = $drive->createSignedUrl("{$rawUrl}?opt=1&w=600&fmt=webp&wm=Protected", (string) $pid, $expiryMinutes ?? 10); ?>
                        <img class="preview" src="<?= htmlspecialchars($maskedUrl) ?>" alt="Masked Image">
                        <div style="margin-top:4px;font-size:12px;">
                            <a href="<?= htmlspecialchars($optUrl) ?>" target="_blank">Optimized WebP + Watermark (?opt=1)</a>
                        </div>
                    <?php else: ?>
                        <p style="font-size:13px;color:#4b5563;margin-top:8px;">File ready for download: <a href="<?= htmlspecialchars($dlUrl) ?>">Download</a></p>
                    <?php endif; ?>
                    <div class="row">
                        <form method="post" class="row" style="margin:0;">
                            <input type="hidden" name="action" value="rename">
                            <input type="hidden" name="file_id" value="<?= htmlspecialchars($fid) ?>">
                            <input type="text" name="new_name" placeholder="New filename" required>
                            <button class="btn btn-secondary" type="submit">Rename</button>
                        </form>
                        <?php if (!$isPublic): ?>
                        <form method="post" style="margin:0;">
                            <input type="hidden" name="action" value="make_public">
                            <input type="hidden" name="file_id" value="<?= htmlspecialchars($fid) ?>">
                            <input type="hidden" name="public_id" value="<?= htmlspecialchars($pid) ?>">
                            <button class="btn" type="submit">Make Public</button>
                        </form>
                        <?php endif; ?>
                        <form method="post" class="row" style="margin:0;">
                            <input type="hidden" name="action" value="move">
                            <input type="hidden" name="file_id" value="<?= htmlspecialchars($fid) ?>">
                            <input type="text" name="target_folder" placeholder="Move to folder" style="width:130px;" required>
                            <button class="btn btn-secondary" type="submit">Move</button>
                        </form>
                        <?php if (!empty($entry['trashed'])): ?>
                        <form method="post" style="margin:0;">
                            <input type="hidden" name="action" value="restore">
                            <input type="hidden" name="file_id" value="<?= htmlspecialchars($fid) ?>">
                            <input type="hidden" name="public_id" value="<?= htmlspecialchars($pid) ?>">
                            <button class="btn" type="submit">Restore</button>
                        </form>
                        <?php else: ?>
                        <form method="post" style="margin:0;">
                            <input type="hidden" name="action" value="trash">
                            <input type="hidden" name="file_id" value="<?= htmlspecialchars($fid) ?>">
                            <input type="hidden" name="public_id" value="<?= htmlspecialchars($pid) ?>">
                            <button class="btn btn-secondary" type="submit">Trash</button>
                        </form>
                        <?php endif; ?>
                        <form method="post" class="row" style="margin:0;">
                            <input type="hidden" name="action" value="share_email">
                            <input type="hidden" name="file_id" value="<?= htmlspecialchars($fid) ?>">
                            <input type="text" name="share_email" placeholder="Share email" style="width:140px;" required>
                            <select name="share_role" style="padding:5px;border:1px solid #d1d5db;border-radius:6px;font-size:12px;">
                                <option value="reader">reader</option>
                                <option value="commenter">commenter</option>
                                <option value="writer">writer</option>
                            </select>
                            <button class="btn btn-secondary" type="submit">Share</button>
                        </form>
                        <form method="post" style="margin:0;" onsubmit="return confirm('Delete this file from Google Drive?');">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="file_id" value="<?= htmlspecialchars($fid) ?>">
                            <input type="hidden" name="public_id" value="<?= htmlspecialchars($pid) ?>">
                            <button class="btn btn-danger" type="submit">Delete</button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</body>
</html>
