<?php
/**
 * @author Sandip Mandal
 * @link   https://mrsandipmandal.github.io
 * @repo   https://github.com/mrsandipmandal/google-drive-uploader.git
 */

namespace Open\GoogleDrive;

use Google\Client;
use Google\Http\MediaFileUpload;
use Google\Service\Drive;
use Google\Service\Exception as GoogleServiceException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Exception;

class GoogleDriveService
{
    private $client;
    private $service;
    private $tokenPath;
    private $credentialsPath;
    private $signingSecret;

    /**
     * @param string      $credentialsPath Path to credentials.json
     * @param string      $tokenPath       Path to token.json
     * @param string|null $signingSecret   Optional HMAC signing secret (defaults to GDRIVE_SIGNING_SECRET env)
     */
    public function __construct(string $credentialsPath, string $tokenPath, ?string $signingSecret = null)
    {
        $this->credentialsPath = $credentialsPath;
        $this->tokenPath = $tokenPath;
        $this->signingSecret = $signingSecret ?? (getenv('GDRIVE_SIGNING_SECRET') ?: '');

        $this->client = new Client();
        $this->client->setAuthConfig($credentialsPath);
        $this->client->addScope(Drive::DRIVE_FILE);
        $this->client->setAccessType('offline');
        $this->client->setPrompt('select_account consent'); // Force prompt to ensure refresh token
    }

    /**
     * Get the service instance, handling initialization and auth.
     * 
     * @return Drive
     * @throws Exception If auth fails
     */
    public function getService(): Drive
    {
        if ($this->service) {
            return $this->service;
        }

        $this->refreshAccessToken(); // Ensure valid token before creating service
        
        if (!$this->client->getAccessToken()) {
            throw new Exception("Google Drive Auth Required: Token file missing or invalid. Please authenticate.");
        }

        $this->service = new Drive($this->client);
        return $this->service;
    }

    /**
     * Get the Client instance (useful for raw operations or auth flow).
     */
    public function getClient(): Client
    {
        return $this->client;
    }

    /**
     * Generate the authorization URL for the user to log in.
     * @param string $redirectUri
     * @return string
     */
    public function getAuthUrl(string $redirectUri): string
    {
        $this->client->setRedirectUri($redirectUri);
        return $this->client->createAuthUrl();
    }

    /**
     * Exchange authorization code for a token and save it.
     * @param string $code
     * @param string $redirectUri
     * @return array The token array
     */
    public function authenticate(string $code, string $redirectUri): array
    {
        $this->client->setRedirectUri($redirectUri);
        $token = $this->client->fetchAccessTokenWithAuthCode($code);

        if (isset($token['error'])) {
            throw new Exception("Error fetching access token: " . ($token['error_description'] ?? $token['error']));
        }

        $this->saveToken($token);
        $this->client->setAccessToken($token);
        return $token;
    }

    /**
     * Save token to file, creating directory if needed.
     */
    private function saveToken(array $token): void
    {
        $dir = dirname($this->tokenPath);
        if (!is_dir($dir)) {
            if (!mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new Exception("Unable to create token directory: {$dir}");
            }
        }
        if (file_put_contents($this->tokenPath, json_encode($token)) === false) {
            throw new Exception("Failed to write token file: {$this->tokenPath}. Check directory permissions.");
        }
    }

    /**
     * Upload a file to a specific folder.
     * 
     * @param string $filePath Local path to the file
     * @param string $folderName Name of the folder to upload to (created if not exists)
     * @param bool $makePublic Whether to make the file public
     * @param string|null $fileName Custom file name (optional, defaults to basename of path)
     * @return Drive\DriveFile The uploaded file object
     */
    /**
     * Upload a file to a specific folder.
     * 
     * @param string $filePath Local path to the file
     * @param string $folderName Name of the folder to upload to (created if not exists)
     * @param bool $makePublic Whether to make the file public
     * @param string|null $fileName Custom file name (optional, defaults to basename of path)
     * @return Drive\DriveFile The uploaded file object
     */
    public function uploadFile(string $filePath, string $folderName, bool $makePublic = true, ?string $fileName = null): Drive\DriveFile
    {
        return $this->callWithRetry(function () use ($filePath, $folderName, $makePublic, $fileName) {
            $service = $this->getService();
            
            // Get or create parent folder
            // $folderId = $this->getOrCreateFolder($folderName); // Closed in favor of nested folder support

            // Optimization: Support nested folder paths
            $folderId = $this->getOrCreateFolderPath($folderName);
            
            $fileMetadata = new Drive\DriveFile([
                'name' => $fileName ?? basename($filePath),
                'parents' => [$folderId]
            ]);

            $mimeType = mime_content_type($filePath) ?: 'application/octet-stream';
            $fileSize = filesize($filePath);

            if ($fileSize !== false && $fileSize > 5 * 1024 * 1024) {
                $chunkSizeBytes = 2 * 1024 * 1024;
                $client = $service->getClient();
                $client->setDefer(true);
                try {
                    $request = $service->files->create($fileMetadata, [
                        'supportsAllDrives' => true,
                        'fields' => 'id, name, mimeType, size, parents, webViewLink, webContentLink, thumbnailLink, hasThumbnail, videoMediaMetadata',
                    ]);
                    $media = new MediaFileUpload($client, $request, $mimeType, null, true, $chunkSizeBytes);
                    $media->setFileSize($fileSize);

                    $status = false;
                    $handle = fopen($filePath, 'rb');
                    if ($handle === false) {
                        throw new Exception("Unable to open file for upload: {$filePath}");
                    }
                    try {
                        while (!$status && !feof($handle)) {
                            $chunk = fread($handle, $chunkSizeBytes);
                            if ($chunk === false) {
                                break;
                            }
                            $status = $media->nextChunk($chunk);
                        }
                    } finally {
                        fclose($handle);
                    }
                    $file = $status;
                } finally {
                    $client->setDefer(false);
                }
            } else {
                $content = file_get_contents($filePath);
                $file = $service->files->create($fileMetadata, [
                    'data' => $content,
                    'mimeType' => $mimeType,
                    'uploadType' => 'multipart',
                    'supportsAllDrives' => true,
                    'fields' => 'id, name, mimeType, size, parents, webViewLink, webContentLink, thumbnailLink, hasThumbnail, videoMediaMetadata',
                ]);
            }

            if ($makePublic) {
                $this->setPublicPermissions($file->getId());
            }

            return $file;
        });
    }

    /**
     * Upload multiple files to a specific folder efficiently.
     * This optimizes by only checking/creating the folder once.
     * 
     * @param array $filePaths Array of local file paths
     * @param string $folderName Name of the folder to upload to
     * @param bool $makePublic Whether to make files public
     * @return array Array of uploaded file objects (keys are original paths)
     */
    public function uploadFiles(array $filePaths, string $folderName, bool $makePublic = true): array
    {
        return $this->callWithRetry(function () use ($filePaths, $folderName, $makePublic) {
            $service = $this->getService();
            
            // Optimization: Get folder ID once for all files
            $folderId = $this->getOrCreateFolder($folderName);
            
            $results = [];

            foreach ($filePaths as $key => $value) {
                // Support ['filename.jpg' => '/path/to/tmp'] or ['/path/to/file']
                $filePath = $value;
                $fileName = is_string($key) ? $key : basename($filePath);

                if (!file_exists($filePath)) {
                    continue;
                }

                $fileMetadata = new Drive\DriveFile([
                    'name' => $fileName,
                    'parents' => [$folderId]
                ]);

                $content = file_get_contents($filePath);
                $mimeType = mime_content_type($filePath);

                $file = $service->files->create($fileMetadata, [
                    'data' => $content,
                    'mimeType' => $mimeType,
                    'uploadType' => 'multipart',
                    'supportsAllDrives' => true,
                    'fields' => 'id, name, parents, webViewLink, webContentLink, thumbnailLink'
                ]);

                if ($makePublic) {
                    $this->setPublicPermissions($file->getId());
                }

                $results[$fileName] = $file;
            }

            return $results;
        });
    }

    /**
     * Find or create a folder by name.
     */
    public function getOrCreateFolder(string $folderName, ?string $parentId = null): string
    {
        return $this->callWithRetry(function () use ($folderName, $parentId) {
            $service = $this->getService();
            $escapedName = str_replace("'", "\\'", $folderName);
            $query = "mimeType='application/vnd.google-apps.folder' and name='{$escapedName}' and trashed=false";
            
            if ($parentId) {
                $query .= " and '{$parentId}' in parents";
            }

            $response = $service->files->listFiles([
                'q' => $query,
                'fields' => 'files(id, name)',
                'includeItemsFromAllDrives' => true,
                'supportsAllDrives' => true,
            ]);

            $folders = $response->getFiles();
            if (count($folders) > 0) {
                return $folders[0]->getId();
            }

            // Create if not exists
            $folderMetadata = new Drive\DriveFile([
                'name' => $folderName,
                'mimeType' => 'application/vnd.google-apps.folder'
            ]);
            if ($parentId) {
                $folderMetadata->setParents([$parentId]);
            }

            $folder = $service->files->create($folderMetadata, ['fields' => 'id']);
            return $folder->getId();
        });
    }

    public function getOrCreateFolderPath(string $folderPath): string
    {
        $parentId = null;

        $folders = explode('/', trim($folderPath, '/'));

        foreach ($folders as $folderName) {

            $folderName = trim($folderName);

            if ($folderName === '') {
                continue;
            }

            $parentId = $this->getOrCreateFolder(
                $folderName,
                $parentId
            );
        }

        if (!$parentId) {
            throw new Exception("Invalid Google Drive folder path.");
        }

        return $parentId;
    }

    /**
     * Delete a file permanently from Google Drive.
     * 
     * @param string $fileId The ID of the file to delete
     * @return void
     * @throws Exception If deletion fails
     */
    public function deleteFile(string $fileId): void
    {
        $this->callWithRetry(function () use ($fileId) {
            $this->getService()->files->delete($fileId);
        });
    }

    /**
     * Rename a file in Google Drive.
     * 
     * @param string $fileId The ID of the file to rename
     * @param string $newName The new name for the file
     * @return Drive\DriveFile The updated file object
     * @throws Exception If rename fails
     */
    public function renameFile(string $fileId, string $newName): Drive\DriveFile
    {
        return $this->callWithRetry(function () use ($fileId, $newName) {
            $fileMetadata = new Drive\DriveFile([
                'name' => $newName
            ]);
            
            return $this->getService()->files->update($fileId, $fileMetadata, [
                'fields' => 'id, name, parents, webViewLink, webContentLink'
            ]);
        });
    }

    /**
     * Make a file public (anyone with link can read).
     */
    public function setPublicPermissions(string $fileId): void
    {
        $this->callWithRetry(function () use ($fileId) {
            $permission = new Drive\Permission([
                'type' => 'anyone',
                'role' => 'reader'
            ]);
            $this->getService()->permissions->create($fileId, $permission);
        });
    }

    /**
     * Get a direct embeddable link (e.g., for <img src>).
     * Note: If this fails, ensure the file is 'Public'.
     *
     * @param string $fileId
     * @return string
     */
    public function getEmbedLink(string $fileId): string
    {
        return "https://drive.google.com/uc?export=view&id=" . $fileId;
    }

    /**
     * Get a preview link (e.g., for <iframe src>).
     * Suitable for Videos and PDFs.
     * 
     * @param string $fileId
     * @return string
     */
    public function getPreviewLink(string $fileId): string
    {
        return "https://drive.google.com/file/d/" . $fileId . "/preview";
    }

    /**
     * Get a thumbnail link (useful for previews/lists).
     * 
     * @param string $fileId
     * @param int $width Warning: anything > 200 may require auth cookies in some cases
     * @return string
     */
    public function getThumbnailLink(string $fileId, int $width = 200): string
    {
        return "https://drive.google.com/thumbnail?sz=w{$width}&id=" . $fileId;
    }

    /**
     * Fetch file metadata from Google Drive.
     *
     * @param string $fileId The ID of the file
     * @return Drive\DriveFile
     * @throws Exception
     */
    public function getFileMetadata(string $fileId): Drive\DriveFile
    {
        return $this->callWithRetry(function () use ($fileId) {
            return $this->getService()->files->get($fileId, [
                'fields' => 'id, name, mimeType, size, md5Checksum, hasThumbnail, thumbnailLink, videoMediaMetadata, imageMediaMetadata',
                'supportsAllDrives' => true,
            ]);
        });
    }

    /**
     * Fetch raw file content response from Google Drive using alt=media.
     * Supports optional HTTP Range header for video/audio 206 Partial Content streaming.
     *
     * @param string      $fileId      The ID of the file
     * @param string|null $rangeHeader Optional HTTP Range header (e.g. "bytes=0-1048575")
     * @return ResponseInterface
     * @throws Exception
     */
    public function getFileContent(string $fileId, ?string $rangeHeader = null): ResponseInterface
    {
        return $this->callWithRetry(function () use ($fileId, $rangeHeader) {
            if ($rangeHeader !== null && $rangeHeader !== '') {
                $http = $this->getService()->getClient()->authorize();
                $url = 'https://www.googleapis.com/drive/v3/files/' . rawurlencode($fileId) . '?alt=media&supportsAllDrives=true';
                return $http->request('GET', $url, [
                    'headers' => ['Range' => $rangeHeader],
                    'stream' => true,
                    'http_errors' => false,
                ]);
            }

            return $this->getService()->files->get($fileId, [
                'alt' => 'media',
                'supportsAllDrives' => true,
            ]);
        });
    }

    /**
     * Get a PSR-7 readable stream for the file content.
     *
     * @param string      $fileId      The ID of the file
     * @param string|null $rangeHeader Optional HTTP Range header
     * @return StreamInterface
     * @throws Exception
     */
    public function getFileStream(string $fileId, ?string $rangeHeader = null): StreamInterface
    {
        return $this->getFileContent($fileId, $rangeHeader)->getBody();
    }

    /**
     * Download a file from Google Drive to a local path.
     * Streams the file content reliably using alt=media.
     *
     * @param string $fileId   The ID of the file to download
     * @param string $destPath Local path where the file will be saved
     * @return void
     * @throws Exception If download fails
     */
    public function downloadFile(string $fileId, string $destPath): void
    {
        $response = $this->getFileContent($fileId);

        if ($response->getStatusCode() >= 400) {
            throw new Exception("Download failed with HTTP {$response->getStatusCode()} for file ID: {$fileId}");
        }

        $stream = $response->getBody();
        $handle = fopen($destPath, 'wb');
        if ($handle === false) {
            throw new Exception("Unable to open destination path for writing: {$destPath}");
        }

        try {
            while (!$stream->eof()) {
                fwrite($handle, $stream->read(8192));
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Stream a Google Drive file directly to the HTTP client (browser).
     * Supports HTTP 206 Partial Content (Range requests) for video/audio playback & seeking.
     *
     * @param string $fileId           Google Drive file ID
     * @param bool   $download         True for attachment download, false for inline display
     * @param bool   $blockDirectVisit Return 0 bytes if not requested as an <img> (Sec-Fetch-Dest)
     * @return void
     * @throws Exception
     */
    public function serveFile(string $fileId, bool $download = false, bool $blockDirectVisit = false): void
    {
        if ($blockDirectVisit && ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '') !== 'image') {
            if (!headers_sent()) {
                header('Content-Type: application/octet-stream');
                header('Content-Length: 0');
            }
            return;
        }

        $meta = $this->getFileMetadata($fileId);
        $etag = $meta->getMd5Checksum() ? '"' . $meta->getMd5Checksum() . '"' : null;

        if ($etag && isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim($_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
            if (!headers_sent()) {
                http_response_code(304);
            }
            return;
        }

        $rangeHeader = (!$download && !empty($_SERVER['HTTP_RANGE'])) ? $_SERVER['HTTP_RANGE'] : null;
        $response = $this->getFileContent($fileId, $rangeHeader);
        $statusCode = $response->getStatusCode();
        $stream = $response->getBody();

        $mimeType = $meta->getMimeType() ?: 'application/octet-stream';
        $fileName = $meta->getName() ?: ($fileId . '.bin');
        $disposition = $download ? 'attachment' : 'inline';

        if (!headers_sent()) {
            http_response_code($statusCode === 206 ? 206 : ($statusCode >= 400 ? $statusCode : 200));
            header('Content-Type: ' . $mimeType);
            header('Accept-Ranges: bytes');
            if ($statusCode === 206 && $response->hasHeader('Content-Range')) {
                header('Content-Range: ' . $response->getHeaderLine('Content-Range'));
            }
            if ($response->hasHeader('Content-Length')) {
                header('Content-Length: ' . $response->getHeaderLine('Content-Length'));
            } elseif ($meta->getSize() && $statusCode !== 206) {
                header('Content-Length: ' . $meta->getSize());
            }
            if ($etag) {
                header('ETag: ' . $etag);
            }
            $isSigned = isset($_GET['token']) || isset($_GET['sig']) || isset($_GET['expires']);
            header('Cache-Control: ' . ($isSigned ? 'private, max-age=60' : 'public, max-age=86400'));
            header('Content-Disposition: ' . $disposition . '; filename="' . addslashes(basename($fileName)) . '"');
        }

        while (!$stream->eof()) {
            if (function_exists('set_time_limit')) {
                @set_time_limit(0);
            }
            echo $stream->read(8192);
            flush();
        }
    }

    /**
     * Proxy Google Drive's auto-generated thumbnail (for videos, PDFs, images)
     * through your own domain without exposing any Google URL.
     *
     * @param string $fileId Google Drive file ID
     * @param int    $width  Desired thumbnail width in pixels
     * @return void
     * @throws Exception
     */
    public function serveThumbnail(string $fileId, int $width = 400): void
    {
        $meta = $this->getFileMetadata($fileId);
        $thumbUrl = $meta->getThumbnailLink();
        if (!$thumbUrl) {
            if (!headers_sent()) {
                header('Cache-Control: no-store');
                http_response_code(404);
            }
            return;
        }

        $thumbUrl = preg_replace('/=s\d+/', '=s' . max(64, $width), $thumbUrl);
        $http = $this->getService()->getClient()->authorize();
        $response = $http->request('GET', $thumbUrl, ['http_errors' => false]);

        if ($response->getStatusCode() >= 400) {
            if (!headers_sent()) {
                http_response_code($response->getStatusCode());
            }
            return;
        }

        $contentType = $response->getHeaderLine('Content-Type') ?: 'image/jpeg';
        if (!headers_sent()) {
            $isSigned = isset($_GET['token']) || isset($_GET['sig']) || isset($_GET['expires']);
            header('Content-Type: ' . $contentType);
            header('Cache-Control: ' . ($isSigned ? 'private, max-age=60' : 'public, max-age=86400'));
            if ($response->hasHeader('Content-Length')) {
                header('Content-Length: ' . $response->getHeaderLine('Content-Length'));
            }
        }
        echo $response->getBody()->getContents();
    }

    /**
     * List files inside a Google Drive folder (supports nested paths like "App/Videos").
     *
     * @param string $folderName Folder name or path
     * @param int    $pageSize   Maximum number of files to return
     * @return Drive\DriveFile[]
     * @throws Exception
     */
    public function listFiles(string $folderName, int $pageSize = 50): array
    {
        return $this->callWithRetry(function () use ($folderName, $pageSize) {
            $service = $this->getService();
            $folderId = $this->getOrCreateFolderPath($folderName);
            $res = $service->files->listFiles([
                'q' => "'{$folderId}' in parents and trashed = false",
                'pageSize' => $pageSize,
                'fields' => 'files(id, name, mimeType, size, hasThumbnail, thumbnailLink, videoMediaMetadata, createdTime)',
                'orderBy' => 'createdTime desc',
                'supportsAllDrives' => true,
                'includeItemsFromAllDrives' => true,
            ]);
            return $res->getFiles();
        });
    }

    /**
     * Generate an expiring HMAC-SHA256 signature for a public/masked ID.
     *
     * @return array{expires: int, sig: string}
     */
    public static function signUrl(string $publicId, string $secret, int $ttlSeconds = 3600, string $bindKey = ''): array
    {
        $expires = time() + $ttlSeconds;
        $payload = $bindKey !== '' ? ($publicId . '|' . $expires . '|' . $bindKey) : ($publicId . '|' . $expires);
        $sig = hash_hmac('sha256', $payload, $secret);
        return ['expires' => $expires, 'sig' => $sig];
    }

    /**
     * Verify an expiring HMAC-SHA256 signature.
     */
    public static function verifySignature(string $publicId, int $expires, string $sig, string $secret, string $bindKey = ''): bool
    {
        if ($secret === '' || $sig === '' || $expires < time()) {
            return false;
        }
        $payload = $bindKey !== '' ? ($publicId . '|' . $expires . '|' . $bindKey) : ($publicId . '|' . $expires);
        $expected = hash_hmac('sha256', $payload, $secret);
        return hash_equals($expected, $sig);
    }

    /**
     * Encrypt publicId + expiry (+ optional bindKey) into a single opaque AES-256-GCM token.
     */
    public static function encryptToken(
        string $publicId,
        string $secret,
        int $expiresInMinutes = 10,
        string $bindKey = ''
    ): string {
        if ($secret === '') {
            throw new Exception('Signing secret is required to encrypt tokens.');
        }
        $key = hash('sha256', $secret, true);
        $iv = random_bytes(12);
        $payload = ['id' => $publicId, 'exp' => time() + (max(1, $expiresInMinutes) * 60)];
        if ($bindKey !== '') {
            $payload['b'] = $bindKey;
        }
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
        $tag = '';
        $ciphertext = openssl_encrypt($json, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($ciphertext === false) {
            throw new Exception('Token encryption failed.');
        }
        return rtrim(strtr(base64_encode($iv . $tag . $ciphertext), '+/', '-_'), '=');
    }

    /**
     * Decrypt and validate an AES-256-GCM token against expected publicId, expiry, and bindKey.
     */
    public static function decryptToken(
        string $token,
        string $secret,
        string $expectedPublicId = '',
        string $bindKey = ''
    ): ?array {
        if ($secret === '' || $token === '') {
            return null;
        }
        $padded = strtr($token, '-_', '+/') . str_repeat('=', (4 - (strlen($token) % 4)) % 4);
        $raw = base64_decode($padded, true);
        if ($raw === false || strlen($raw) < 29) {
            return null;
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ciphertext = substr($raw, 28);
        $key = hash('sha256', $secret, true);

        $json = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($json === false) {
            return null;
        }
        $data = json_decode($json, true);
        if (!is_array($data) || !isset($data['id'], $data['exp'])) {
            return null;
        }
        if ((int) $data['exp'] < time()) {
            return null;
        }
        if ($expectedPublicId !== '' && !hash_equals((string) $data['id'], $expectedPublicId)) {
            return null;
        }
        if ($bindKey !== '' && !hash_equals((string) ($data['b'] ?? ''), $bindKey)) {
            return null;
        }
        return $data;
    }

    /**
     * Build a signed URL with a single encrypted ?token=... parameter (dynamic expiry in minutes).
     */
    public function createSignedUrl(
        string $baseUrl,
        string $publicId,
        int $expiresInMinutes = 10,
        string $bindKey = '',
        ?string $secret = null
    ): string {
        $key = $secret ?? $this->signingSecret;
        $token = self::encryptToken($publicId, $key, $expiresInMinutes, $bindKey);
        $sep = strpos($baseUrl, '?') === false ? '?' : '&';
        return $baseUrl . $sep . 'token=' . $token;
    }

    /**
     * Multi-layer hotlink + signature verification (Origin/Referer + Sec-Fetch-Site + HMAC + Expiry).
     */
    public static function verifyHotlinkAndSignature(
        string $publicId,
        int $expires,
        string $sig,
        string $secret,
        array $allowedDomains = [],
        string $bindKey = '',
        bool $strictReferer = false,
        ?string $referer = null,
        ?string $origin = null,
        ?string $secFetchSite = null
    ): bool {
        if ($secFetchSite === 'cross-site') {
            return false;
        }

        if (!empty($allowedDomains)) {
            $source = $origin ?: $referer;
            if ($source) {
                $host = strtolower((string) parse_url($source, PHP_URL_HOST));
                $matched = false;
                foreach ($allowedDomains as $domain) {
                    $d = strtolower(trim($domain));
                    if ($d !== '' && ($host === $d || substr($host, -strlen('.' . $d)) === '.' . $d)) {
                        $matched = true;
                        break;
                    }
                }
                if (!$matched) {
                    return false;
                }
            } elseif ($strictReferer) {
                return false;
            }
        }

        return self::verifySignature($publicId, $expires, $sig, $secret, $bindKey);
    }

    /**
     * Verify current HTTP request access using ?token=... (or legacy ?expires=&sig=) and hotlink headers.
     */
    public function verifyRequestAccess(
        string $publicId,
        array $allowedDomains = [],
        string $bindKey = '',
        bool $strictReferer = false,
        ?string $secret = null
    ): bool {
        $key = $secret ?? $this->signingSecret;
        if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? null) === 'cross-site') {
            return false;
        }
        if (!empty($allowedDomains)) {
            $source = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? null);
            if ($source) {
                $host = strtolower((string) parse_url($source, PHP_URL_HOST));
                $matched = false;
                foreach ($allowedDomains as $domain) {
                    $d = strtolower(trim($domain));
                    if ($d !== '' && ($host === $d || substr($host, -strlen('.' . $d)) === '.' . $d)) {
                        $matched = true;
                        break;
                    }
                }
                if (!$matched) {
                    return false;
                }
            } elseif ($strictReferer) {
                return false;
            }
        }

        if (isset($_GET['token']) && $_GET['token'] !== '') {
            return self::decryptToken((string) $_GET['token'], $key, $publicId, $bindKey) !== null;
        }

        $expires = isset($_GET['expires']) ? (int) $_GET['expires'] : 0;
        $sig = isset($_GET['sig']) ? (string) $_GET['sig'] : '';
        return self::verifySignature($publicId, $expires, $sig, $key, $bindKey);
    }

    /**
     * Convert non-browser-compatible video codecs (e.g. HEVC/H.265, MOV, MKV, AVI)
     * to universal H.264/AAC MP4 (+faststart) when ffmpeg/ffprobe are available.
     * Returns the converted temp file path (caller should unlink if !== $filePath).
     */
    public static function ensureWebCompatibleVideo(string $filePath): string
    {
        if (!function_exists('exec')) {
            return $filePath;
        }

        $ffprobe = trim((string) @shell_exec('command -v ffprobe'));
        $ffmpeg = trim((string) @shell_exec('command -v ffmpeg'));
        if ($ffprobe === '' || $ffmpeg === '') {
            return $filePath;
        }

        $codec = trim((string) @shell_exec(
            $ffprobe . ' -v error -select_streams v:0 -show_entries stream=codec_name -of default=noprint_wrappers=1:nokey=1 '
            . escapeshellarg($filePath) . ' 2>/dev/null'
        ));
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $webCodecs = ['vp8', 'vp9', 'av1'];
        $webContainers = ['webm'];

        if (in_array($codec, $webCodecs, true) && in_array($ext, $webContainers, true)) {
            return $filePath;
        }
        if ($codec === '') {
            return $filePath;
        }

        $outPath = sys_get_temp_dir() . '/gdrive_web_' . uniqid('', true) . '.webm';
        $cmd = $ffmpeg . ' -y -i ' . escapeshellarg($filePath)
            . ' -c:v libvpx -b:v 2M -crf 10 -deadline realtime -cpu-used 4 -c:a libopus '
            . escapeshellarg($outPath) . ' 2>/dev/null';
        @exec($cmd, $out, $code);

        if ($code === 0 && file_exists($outPath) && filesize($outPath) > 0) {
            return $outPath;
        }
        if (file_exists($outPath)) {
            @unlink($outPath);
        }
        return $filePath;
    }

    private function callWithRetry(callable $callback)
    {
        try {
            return $callback();
        } catch (GoogleServiceException $e) {
            if ($e->getCode() == 401) {
                $this->refreshAccessToken(true); // Force refresh
                return $callback(); // Retry once
            }
            throw $e;
        }
    }

    /**
     * Load, check, and refresh the access token.
     * @param bool $force Force a refresh even if not strictly expired (for retry logic)
     */
    private function refreshAccessToken(bool $force = false): void
    {
        if (!file_exists($this->tokenPath)) {
            // No token file. Caller must handle auth flow.
             return; 
        }

        $content = file_get_contents($this->tokenPath);
        $token = json_decode($content, true);

        // Check if token file is empty or invalid JSON
        if (!$token || !is_array($token)) {
             // Invalid token file. Treat as not logged in.
             return;
        }

        $this->client->setAccessToken($token);

        if ($force || $this->client->isAccessTokenExpired()) {
            $refreshToken = $this->client->getRefreshToken();
            
            // Fallback to saved refresh token if client doesn't have it
            if (empty($refreshToken) && isset($token['refresh_token'])) {
                $refreshToken = $token['refresh_token'];
            }

            if ($refreshToken) {
                $newToken = $this->client->fetchAccessTokenWithRefreshToken($refreshToken);
                
                if (isset($newToken['error'])) {
                     throw new Exception("Error refreshing token: " . ($newToken['error_description'] ?? $newToken['error']));
                }

                // Preserve refresh token if not returned
                if (!isset($newToken['refresh_token'])) {
                    $newToken['refresh_token'] = $refreshToken;
                }

                $merged = array_merge($token, $newToken);
                $this->saveToken($merged);
                $this->client->setAccessToken($merged);
            }
        }
    }
}
