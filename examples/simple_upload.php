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
        $drive = new GoogleDriveService($credentialsPath, $tokenPath);

        // Serve masked image via PATH_INFO (e.g. simple_upload.php/image/543255100246635.jpg)
        // Works on any server (Apache, Nginx, Caddy, PHP built-in) without .htaccess or image_proxy.php
        if (preg_match('#^/image/([a-zA-Z0-9_-]+)\.[a-zA-Z0-9]+$#', $pathInfo, $matches)) {
            $publicId = $matches[1];
            $map = loadMap($mapPath);
            if (!isset($map[$publicId])) {
                http_response_code(404);
                exit('Image not found');
            }
            $entry = $map[$publicId];
            $fid = is_array($entry) ? ($entry['file_id'] ?? '') : $entry;
            $drive->serveFile($fid, !empty($_GET['download']));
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
                $file = $drive->uploadFile($tmpFile, $folder, $makePublic, $origName);

                $publicId = (string) random_int(100000000000000, 999999999999999);
                $map = loadMap($mapPath);
                $map[$publicId] = [
                    'file_id' => $file->getId(),
                    'public' => $makePublic,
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
            } finally {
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
                    $map[$publicId] = [
                        'file_id' => $fileId,
                        'public' => true,
                    ];
                    saveMap($mapPath, $map);
                }
                $success = "File {$fileId} is now public on Google Drive.";
            }
        }

        // Delete file
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
            $fileId = trim($_POST['file_id'] ?? '');
            $publicId = trim($_POST['public_id'] ?? '');
            if ($fileId !== '') {
                $drive->deleteFile($fileId);
                $map = loadMap($mapPath);
                if ($publicId !== '' && isset($map[$publicId])) {
                    unset($map[$publicId]);
                    saveMap($mapPath, $map);
                }
                $success = "Deleted file {$fileId} from Google Drive.";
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
        <h3>1. OAuth2 Connection</h3>
        <?php if ($isConnected): ?>
            <div class="row">
                <span>Status: <strong>Connected</strong> (<code><?= htmlspecialchars(basename($tokenPath)) ?></code>)</span>
                <form method="post" style="margin:0;">
                    <input type="hidden" name="action" value="disconnect">
                    <button class="btn btn-secondary" type="submit">Disconnect</button>
                </form>
            </div>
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
                <button id="uploadBtn" class="btn" type="submit">Upload &amp; Mask</button>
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
        </script>
    </div>

    <div class="card">
        <h3>3. Uploaded Files — Clean URL, Download, Links, Rename, Make Public &amp; Delete</h3>
        <?php if (empty($savedImages)): ?>
            <p style="font-size:13px;color:#6b7280;">No masked files uploaded yet.</p>
        <?php else: ?>
            <?php foreach (array_reverse($savedImages, true) as $pid => $entry): ?>
                <?php
                    $fid = is_array($entry) ? ($entry['file_id'] ?? '') : $entry;
                    $isPublic = is_array($entry) ? !empty($entry['public']) : false;
                    $maskedUrl = "{$scheme}://{$host}{$scriptName}/image/{$pid}.jpg";
                    $dlUrl = "{$maskedUrl}?download=1";
                ?>
                <div class="item">
                    <div>
                        <strong>Masked URL:</strong> <a href="<?= htmlspecialchars($maskedUrl) ?>" target="_blank"><?= htmlspecialchars($maskedUrl) ?></a>
                        &nbsp;|&nbsp; <a href="<?= htmlspecialchars($dlUrl) ?>">Download (?download=1)</a>
                    </div>
                    <div style="margin-top:4px;font-size:12px;color:#4b5563;">
                        Drive ID: <code><?= htmlspecialchars($fid) ?></code>
                        &nbsp;|&nbsp; Status: <strong><?= $isPublic ? 'Public on Drive' : 'Private on Drive' ?></strong>
                        <?php if ($isPublic): ?>
                            &nbsp;|&nbsp; <a href="<?= htmlspecialchars($drive->getEmbedLink($fid)) ?>" target="_blank">Embed Link</a>
                            &nbsp;|&nbsp; <a href="<?= htmlspecialchars($drive->getPreviewLink($fid)) ?>" target="_blank">Preview Link</a>
                            &nbsp;|&nbsp; <a href="<?= htmlspecialchars($drive->getThumbnailLink($fid, 300)) ?>" target="_blank">Thumbnail Link</a>
                        <?php else: ?>
                            &nbsp;|&nbsp; <em>(Click "Make Public" to enable Google Drive links)</em>
                        <?php endif; ?>
                    </div>
                    <img class="preview" src="<?= htmlspecialchars($maskedUrl) ?>" alt="Masked Image">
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
