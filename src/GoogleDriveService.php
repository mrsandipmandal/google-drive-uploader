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
    private $isServiceAccount = false;
    private $metadataCache = [];
    private $metadataCacheTtl = 300;
    private bool $supportsAllDrives = true;
    private ?string $sharedDriveId = null;
    private ?string $imageCacheDir = null;

    /**
     * @param string      $credentialsPath Path to credentials.json (OAuth2 or Service Account)
     * @param string|null $tokenPath       Path to token.json (optional for Service Account)
     * @param string|null $signingSecret   Optional HMAC signing secret (defaults to GDRIVE_SIGNING_SECRET env)
     */
    public function __construct(string $credentialsPath, ?string $tokenPath = null, ?string $signingSecret = null)
    {
        $this->credentialsPath = $credentialsPath;
        $this->tokenPath = $tokenPath;
        $this->signingSecret = $signingSecret ?? (getenv('GDRIVE_SIGNING_SECRET') ?: '');

        if (file_exists($credentialsPath)) {
            $creds = json_decode((string) file_get_contents($credentialsPath), true);
            if (is_array($creds) && ($creds['type'] ?? '') === 'service_account') {
                $this->isServiceAccount = true;
            }
        }

        $this->client = new Client();
        $this->client->setAuthConfig($credentialsPath);
        $this->client->addScope(Drive::DRIVE_FILE);

        if (!$this->isServiceAccount) {
            $this->client->setAccessType('offline');
            $this->client->setPrompt('select_account consent'); // Force prompt to ensure refresh token
        }
    }

    /**
     * Whether the configured credentials belong to a Google Service Account.
     */
    public function isServiceAccount(): bool
    {
        return $this->isServiceAccount;
    }

    /**
     * Configure Shared Drive (Team Drive) support and optional drive scoping.
     */
    public function setSharedDrive(?string $driveId = null, bool $supportsAllDrives = true): self
    {
        $this->sharedDriveId = ($driveId !== null && $driveId !== '') ? $driveId : null;
        $this->supportsAllDrives = $supportsAllDrives;
        return $this;
    }

    /**
     * Whether Shared Drives (supportsAllDrives) are enabled.
     */
    public function isSupportsAllDrives(): bool
    {
        return $this->supportsAllDrives;
    }

    /**
     * Get the configured Shared Drive ID, if any.
     */
    public function getSharedDriveId(): ?string
    {
        return $this->sharedDriveId;
    }

    /**
     * Set a custom directory for caching transcoded images in serveOptimizedImage().
     */
    public function setImageCacheDir(?string $dir): self
    {
        $this->imageCacheDir = ($dir !== null && $dir !== '')
            ? rtrim($dir, DIRECTORY_SEPARATOR)
            : null;
        return $this;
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

        if (!$this->isServiceAccount) {
            $this->refreshAccessToken(); // Ensure valid token before creating service

            if (!$this->client->getAccessToken()) {
                throw new Exception("Google Drive Auth Required: Token file missing or invalid. Please authenticate.");
            }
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
        if ($this->tokenPath === null || $this->tokenPath === '') {
            throw new Exception("Token path is required to save OAuth2 token.");
        }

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
     * @param string        $filePath    Local path to the file
     * @param string        $folderName  Name of the folder to upload to (created if not exists)
     * @param bool          $makePublic  Whether to make the file public
     * @param string|null   $fileName    Custom file name (optional, defaults to basename of path)
     * @param callable|null $onProgress  Optional progress callback: function(int $bytesUploaded, int $totalBytes): void
     * @param bool          $deduplicate Skip upload and return existing file if MD5 checksum matches in target folder
     * @return Drive\DriveFile The uploaded (or existing) file object
     */
    public function uploadFile(
        string $filePath,
        string $folderName,
        bool $makePublic = true,
        ?string $fileName = null,
        ?callable $onProgress = null,
        bool $deduplicate = false
    ): Drive\DriveFile {
        if ($deduplicate) {
            $existing = $this->findByMd5($filePath, $folderName);
            if ($existing !== null) {
                return $existing;
            }
        }

        return $this->callWithRetry(function () use ($filePath, $folderName, $makePublic, $fileName, $onProgress) {
            $service = $this->getService();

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
                        'supportsAllDrives' => $this->supportsAllDrives,
                        'fields' => 'id, name, mimeType, size, md5Checksum, parents, webViewLink, webContentLink, thumbnailLink, hasThumbnail, videoMediaMetadata',
                    ]);
                    $media = new MediaFileUpload($client, $request, $mimeType, null, true, $chunkSizeBytes);
                    $media->setFileSize($fileSize);

                    $status = false;
                    $uploadedBytes = 0;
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
                            $uploadedBytes += strlen($chunk);
                            if ($onProgress !== null) {
                                $onProgress($uploadedBytes, (int) $fileSize);
                            }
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
                    'supportsAllDrives' => $this->supportsAllDrives,
                    'fields' => 'id, name, mimeType, size, md5Checksum, parents, webViewLink, webContentLink, thumbnailLink, hasThumbnail, videoMediaMetadata',
                ]);
                if ($onProgress !== null) {
                    $total = $fileSize !== false ? (int) $fileSize : strlen((string) $content);
                    $onProgress($total, $total);
                }
            }

            if ($makePublic) {
                $this->setPublicPermissions($file->getId());
            }

            return $file;
        });
    }

    /**
     * Initiate a resumable upload session for direct client-to-Drive uploads.
     *
     * @param string      $fileName   Target file name in Drive
     * @param string      $folderName Target folder name or path
     * @param string      $mimeType   MIME type of the file being uploaded
     * @param string|null $origin     Optional Origin header for browser CORS
     * @return string Resumable upload session URI (Location header)
     * @throws Exception
     */
    public function createResumableUploadSession(string $fileName, string $folderName, string $mimeType = 'application/octet-stream', ?string $origin = null): string
    {
        $folderId = $this->getOrCreateFolderPath($folderName);

        return $this->callWithRetry(function () use ($fileName, $folderId, $mimeType, $origin) {
            $http = $this->getService()->getClient()->authorize();
            $url = 'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&supportsAllDrives='
                . ($this->supportsAllDrives ? 'true' : 'false');

            $headers = [
                'Content-Type' => 'application/json; charset=UTF-8',
                'X-Upload-Content-Type' => $mimeType,
            ];
            if ($origin !== null && $origin !== '') {
                $headers['Origin'] = $origin;
            }

            $response = $http->request('POST', $url, [
                'headers' => $headers,
                'body' => json_encode([
                    'name' => $fileName,
                    'parents' => [$folderId],
                    'mimeType' => $mimeType,
                ]),
                'http_errors' => false,
            ]);

            $status = $response->getStatusCode();
            $location = $response->getHeaderLine('Location');

            if ($status >= 400 || $location === '') {
                throw new Exception("Failed to create resumable upload session (HTTP {$status}).");
            }

            return $location;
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
     * Recursively sync a local directory to a Google Drive folder (with deduplication).
     *
     * @param string        $localDir      Local directory path
     * @param string        $remoteFolder  Target Google Drive folder path
     * @param bool          $pruneVerified Delete local file after verifying remote MD5 matches
     * @param callable|null $onFileSynced  Optional callback: function(string $localPath, Drive\DriveFile $uploadedFile): void
     * @return array{synced: int, pruned: int, failed: string[]}
     * @throws Exception If local directory does not exist
     */
    public function syncDirectory(
        string $localDir,
        string $remoteFolder,
        bool $pruneVerified = false,
        ?callable $onFileSynced = null
    ): array {
        if (!is_dir($localDir)) {
            throw new Exception("Local directory does not exist: {$localDir}");
        }

        $baseDir = rtrim(realpath($localDir) ?: $localDir, DIRECTORY_SEPARATOR);
        $remoteBase = trim($remoteFolder, '/');
        $synced = 0;
        $pruned = 0;
        $failed = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($baseDir, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $fileInfo) {
            if (!$fileInfo->isFile()) {
                continue;
            }

            $path = $fileInfo->getPathname();
            $relative = ltrim(substr($path, strlen($baseDir)), DIRECTORY_SEPARATOR);
            $subDir = dirname($relative);

            if ($subDir === '.' || $subDir === '') {
                $targetFolder = $remoteBase;
            } else {
                $subDirNorm = str_replace(DIRECTORY_SEPARATOR, '/', $subDir);
                $targetFolder = ($remoteBase !== '' ? $remoteBase . '/' : '') . trim($subDirNorm, '/');
            }

            try {
                $uploadedFile = $this->uploadFile($path, $targetFolder, false, null, null, true);
                $synced++;

                $localMd5 = md5_file($path);
                $remoteMd5 = $uploadedFile->getMd5Checksum();
                if (!$remoteMd5 && $uploadedFile->getId()) {
                    $remoteMd5 = $this->getFileMetadata($uploadedFile->getId())->getMd5Checksum();
                }

                if ($pruneVerified && $localMd5 !== false && $remoteMd5 && strcasecmp($localMd5, $remoteMd5) === 0) {
                    if (@unlink($path)) {
                        $pruned++;
                    }
                }

                if ($onFileSynced !== null) {
                    $onFileSynced($path, $uploadedFile);
                }
            } catch (\Throwable $e) {
                $failed[] = $path;
            }
        }

        return [
            'synced' => $synced,
            'pruned' => $pruned,
            'failed' => $failed,
        ];
    }

    /**
     * Download a remote URL to a temporary file and upload it to Google Drive.
     *
     * @param string      $url        Remote HTTP/HTTPS URL
     * @param string      $folderName Target Google Drive folder path
     * @param bool        $makePublic Whether to make the uploaded file public
     * @param string|null $fileName   Optional custom filename (inferred from headers/URL if null)
     * @return Drive\DriveFile
     * @throws Exception If download or upload fails
     */
    public function uploadFromUrl(
        string $url,
        string $folderName,
        bool $makePublic = true,
        ?string $fileName = null
    ): Drive\DriveFile {
        $tempPath = tempnam(sys_get_temp_dir(), 'gdrive_url_');
        if ($tempPath === false) {
            throw new Exception('Unable to create temporary file for URL download.');
        }

        try {
            $http = $this->getService()->getClient()->getHttpClient();
            if (!$http) {
                $http = new \GuzzleHttp\Client();
            }

            $response = $http->request('GET', $url, [
                'sink' => $tempPath,
                'http_errors' => false,
            ]);

            if ($response->getStatusCode() >= 400) {
                throw new Exception("Failed to download URL ({$url}): HTTP " . $response->getStatusCode());
            }

            $resolvedName = $fileName;
            if ($resolvedName === null || $resolvedName === '') {
                $disposition = $response->getHeaderLine('Content-Disposition');
                if ($disposition !== '') {
                    if (preg_match("/filename\\*=UTF-8''([^;\\s]+)/i", $disposition, $m)) {
                        $resolvedName = rawurldecode($m[1]);
                    } elseif (preg_match('/filename="?([^";]+)"?/i', $disposition, $m)) {
                        $resolvedName = trim($m[1]);
                    }
                }

                if ($resolvedName === null || $resolvedName === '') {
                    $urlPath = parse_url($url, PHP_URL_PATH) ?: '';
                    $base = basename($urlPath);
                    $resolvedName = ($base !== '' && $base !== '/') ? $base : ('download_' . time());
                }

                if (pathinfo($resolvedName, PATHINFO_EXTENSION) === '') {
                    $contentType = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'))[0]));
                    if ($contentType === '' && file_exists($tempPath)) {
                        $contentType = (string) (mime_content_type($tempPath) ?: '');
                    }
                    $extMap = [
                        'image/jpeg' => 'jpg',
                        'image/jpg' => 'jpg',
                        'image/png' => 'png',
                        'image/webp' => 'webp',
                        'image/gif' => 'gif',
                        'application/pdf' => 'pdf',
                        'video/mp4' => 'mp4',
                        'audio/mpeg' => 'mp3',
                        'text/plain' => 'txt',
                        'text/csv' => 'csv',
                        'application/json' => 'json',
                        'application/zip' => 'zip',
                    ];
                    if (isset($extMap[$contentType])) {
                        $resolvedName .= '.' . $extMap[$contentType];
                    }
                }
            }

            return $this->uploadFile($tempPath, $folderName, $makePublic, $resolvedName);
        } finally {
            if (file_exists($tempPath)) {
                @unlink($tempPath);
            }
        }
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

            $response = $service->files->listFiles($this->buildListParams([
                'q' => $query,
                'fields' => 'files(id, name)',
            ]));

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
            } elseif ($this->sharedDriveId !== null) {
                $folderMetadata->setParents([$this->sharedDriveId]);
            }

            $folder = $service->files->create($folderMetadata, [
                'fields' => 'id',
                'supportsAllDrives' => $this->supportsAllDrives,
            ]);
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
            $this->getService()->files->delete($fileId, [
                'supportsAllDrives' => $this->supportsAllDrives,
            ]);
        });
        $this->clearMetadataCache($fileId);
    }

    /**
     * Move a file to trash (soft delete).
     *
     * @param string $fileId The ID of the file to trash
     * @return Drive\DriveFile The updated file object
     * @throws Exception If trashing fails
     */
    public function trashFile(string $fileId): Drive\DriveFile
    {
        $file = $this->callWithRetry(function () use ($fileId) {
            $fileMetadata = new Drive\DriveFile(['trashed' => true]);
            return $this->getService()->files->update($fileId, $fileMetadata, [
                'fields' => 'id, name, trashed, parents, webViewLink, webContentLink',
                'supportsAllDrives' => $this->supportsAllDrives,
            ]);
        });
        $this->clearMetadataCache($fileId);
        return $file;
    }

    /**
     * Restore a trashed file from trash.
     *
     * @param string $fileId The ID of the file to restore
     * @return Drive\DriveFile The updated file object
     * @throws Exception If restoring fails
     */
    public function restoreFile(string $fileId): Drive\DriveFile
    {
        $file = $this->callWithRetry(function () use ($fileId) {
            $fileMetadata = new Drive\DriveFile(['trashed' => false]);
            return $this->getService()->files->update($fileId, $fileMetadata, [
                'fields' => 'id, name, trashed, parents, webViewLink, webContentLink',
                'supportsAllDrives' => $this->supportsAllDrives,
            ]);
        });
        $this->clearMetadataCache($fileId);
        return $file;
    }

    /**
     * Move a file to a target folder path (creates target folders if needed).
     *
     * @param string $fileId           The ID of the file to move
     * @param string $targetFolderPath Target folder name or nested path (e.g. "Archive/2026")
     * @return Drive\DriveFile The updated file object
     * @throws Exception If moving fails
     */
    public function moveFile(string $fileId, string $targetFolderPath): Drive\DriveFile
    {
        $file = $this->callWithRetry(function () use ($fileId, $targetFolderPath) {
            $service = $this->getService();
            $current = $service->files->get($fileId, [
                'fields' => 'parents',
                'supportsAllDrives' => $this->supportsAllDrives,
            ]);
            $previousParents = implode(',', $current->getParents() ?: []);
            $targetFolderId = $this->getOrCreateFolderPath($targetFolderPath);

            $params = [
                'addParents' => $targetFolderId,
                'fields' => 'id, name, parents, webViewLink, webContentLink',
                'supportsAllDrives' => $this->supportsAllDrives,
            ];
            if ($previousParents !== '') {
                $params['removeParents'] = $previousParents;
            }

            return $service->files->update($fileId, new Drive\DriveFile(), $params);
        });
        $this->clearMetadataCache($fileId);
        return $file;
    }

    /**
     * Find an existing non-trashed file in Google Drive matching a local file's MD5 checksum.
     *
     * @param string      $filePath   Local file path
     * @param string|null $folderName Optional folder name/path to scope the search
     * @return Drive\DriveFile|null
     */
    public function findByMd5(string $filePath, ?string $folderName = null): ?Drive\DriveFile
    {
        if (!is_file($filePath)) {
            return null;
        }
        $md5 = md5_file($filePath);
        if ($md5 === false) {
            return null;
        }

        return $this->callWithRetry(function () use ($md5, $folderName) {
            $service = $this->getService();
            $query = "trashed = false and mimeType != 'application/vnd.google-apps.folder'";
            if ($folderName !== null && $folderName !== '') {
                $folderId = $this->getOrCreateFolderPath($folderName);
                $query .= " and '{$folderId}' in parents";
            }

            $pageToken = null;
            do {
                $params = [
                    'q' => $query,
                    'pageSize' => 100,
                    'fields' => 'nextPageToken, files(id, name, mimeType, size, md5Checksum, parents, webViewLink, webContentLink, thumbnailLink, hasThumbnail, videoMediaMetadata)',
                ];
                if ($pageToken !== null) {
                    $params['pageToken'] = $pageToken;
                }
                $res = $service->files->listFiles($this->buildListParams($params));
                foreach ($res->getFiles() as $file) {
                    $remoteMd5 = $file->getMd5Checksum();
                    if ($remoteMd5 !== null && strcasecmp($remoteMd5, $md5) === 0) {
                        return $file;
                    }
                }
                $pageToken = $res->getNextPageToken();
            } while ($pageToken !== null && $pageToken !== '');

            return null;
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
        $file = $this->callWithRetry(function () use ($fileId, $newName) {
            $fileMetadata = new Drive\DriveFile([
                'name' => $newName
            ]);
            
            return $this->getService()->files->update($fileId, $fileMetadata, [
                'fields' => 'id, name, parents, webViewLink, webContentLink',
                'supportsAllDrives' => $this->supportsAllDrives,
            ]);
        });
        $this->clearMetadataCache($fileId);
        return $file;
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
            $this->getService()->permissions->create($fileId, $permission, [
                'supportsAllDrives' => $this->supportsAllDrives,
            ]);
        });
        $this->clearMetadataCache($fileId);
    }

    /**
     * Share a file or folder with a specific email address and role.
     *
     * @param string $fileId                Google Drive file ID
     * @param string $email                 Recipient email address
     * @param string $role                  Permission role: 'reader', 'commenter', or 'writer'
     * @param bool   $sendNotificationEmail Whether to send a notification email
     * @return Drive\Permission
     * @throws Exception
     */
    public function shareWithEmail(string $fileId, string $email, string $role = 'reader', bool $sendNotificationEmail = false): Drive\Permission
    {
        if (!in_array($role, ['reader', 'commenter', 'writer'], true)) {
            throw new Exception("Invalid role '{$role}'. Allowed roles: reader, commenter, writer.");
        }

        return $this->callWithRetry(function () use ($fileId, $email, $role, $sendNotificationEmail) {
            $permission = new Drive\Permission([
                'type' => 'user',
                'role' => $role,
                'emailAddress' => $email,
            ]);

            return $this->getService()->permissions->create($fileId, $permission, [
                'supportsAllDrives' => $this->supportsAllDrives,
                'sendNotificationEmail' => $sendNotificationEmail,
            ]);
        });
    }

    /**
     * List all permissions on a Google Drive file or folder.
     *
     * @param string $fileId Google Drive file ID
     * @return Drive\Permission[]
     * @throws Exception
     */
    public function listPermissions(string $fileId): array
    {
        return $this->callWithRetry(function () use ($fileId) {
            $result = $this->getService()->permissions->listPermissions($fileId, [
                'fields' => 'permissions(id, type, role, emailAddress, displayName)',
                'supportsAllDrives' => $this->supportsAllDrives,
            ]);

            return $result->getPermissions() ?? [];
        });
    }

    /**
     * Revoke a specific permission from a Google Drive file or folder.
     *
     * @param string $fileId       Google Drive file ID
     * @param string $permissionId Permission ID to delete
     * @return void
     * @throws Exception
     */
    public function revokePermission(string $fileId, string $permissionId): void
    {
        $this->callWithRetry(function () use ($fileId, $permissionId) {
            $this->getService()->permissions->delete($fileId, $permissionId, [
                'supportsAllDrives' => $this->supportsAllDrives,
            ]);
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
     * Set the TTL (in seconds) for the in-memory metadata cache. Set to 0 to disable caching.
     */
    public function setMetadataCacheTtl(int $seconds): void
    {
        $this->metadataCacheTtl = max(0, $seconds);
    }

    /**
     * Clear cached metadata for a specific file ID, or clear the entire cache when null.
     */
    public function clearMetadataCache(?string $fileId = null): void
    {
        if ($fileId === null) {
            $this->metadataCache = [];
            return;
        }
        unset($this->metadataCache[$fileId]);
    }

    /**
     * Fetch file metadata from Google Drive (with in-memory TTL caching).
     *
     * @param string $fileId The ID of the file
     * @return Drive\DriveFile
     * @throws Exception
     */
    public function getFileMetadata(string $fileId): Drive\DriveFile
    {
        if ($this->metadataCacheTtl > 0 && isset($this->metadataCache[$fileId])) {
            if (time() < $this->metadataCache[$fileId]['expiresAt']) {
                return $this->metadataCache[$fileId]['data'];
            }
            unset($this->metadataCache[$fileId]);
        }

        $meta = $this->callWithRetry(function () use ($fileId) {
            return $this->getService()->files->get($fileId, [
                'fields' => 'id, name, mimeType, size, md5Checksum, hasThumbnail, thumbnailLink, videoMediaMetadata, imageMediaMetadata',
                'supportsAllDrives' => $this->supportsAllDrives,
            ]);
        });

        if ($this->metadataCacheTtl > 0) {
            $this->metadataCache[$fileId] = [
                'data' => $meta,
                'expiresAt' => time() + $this->metadataCacheTtl,
            ];
        }

        return $meta;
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
     * Export a Google Workspace document (Docs, Sheets, Slides) to a requested MIME type.
     *
     * @param string      $fileId         Google Drive file ID
     * @param string      $exportMimeType Target export MIME type (e.g. 'application/pdf')
     * @param string|null $destPath       Optional local file path to write the exported content
     * @return string Exported file bytes
     * @throws Exception
     */
    public function exportFile(string $fileId, string $exportMimeType, ?string $destPath = null): string
    {
        $content = $this->callWithRetry(function () use ($fileId, $exportMimeType) {
            /** @var ResponseInterface $response */
            $response = $this->getService()->files->export($fileId, $exportMimeType, [
                'alt' => 'media',
            ]);
            return $response->getBody()->getContents();
        });

        if ($destPath !== null && $destPath !== '') {
            if (file_put_contents($destPath, $content) === false) {
                throw new Exception("Unable to write exported file to: {$destPath}");
            }
        }

        return $content;
    }

    /**
     * Bundle multiple Google Drive files into a local ZIP archive.
     *
     * @param string[] $fileIds     Array of Google Drive file IDs
     * @param string   $destZipPath Destination local ZIP file path
     * @return string Path to the created ZIP archive
     * @throws Exception
     */
    public function createZipFromDriveFiles(array $fileIds, string $destZipPath): string
    {
        if (!class_exists('ZipArchive')) {
            throw new Exception('ZipArchive extension is required to create ZIP archives.');
        }

        $zip = new \ZipArchive();
        $res = $zip->open($destZipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        if ($res !== true) {
            throw new Exception("Unable to create ZIP archive at: {$destZipPath}");
        }

        $usedNames = [];
        try {
            foreach ($fileIds as $fileId) {
                $meta = $this->getFileMetadata($fileId);
                $rawName = basename($meta->getName() ?: ($fileId . '.bin'));
                $entryName = $rawName;

                if (isset($usedNames[$entryName])) {
                    $ext = pathinfo($rawName, PATHINFO_EXTENSION);
                    $stem = pathinfo($rawName, PATHINFO_FILENAME);
                    $counter = 1;
                    do {
                        $entryName = $ext !== ''
                            ? "{$stem} ({$counter}).{$ext}"
                            : "{$stem} ({$counter})";
                        $counter++;
                    } while (isset($usedNames[$entryName]));
                }
                $usedNames[$entryName] = true;

                $bytes = $this->getFileStream($fileId)->getContents();
                $zip->addFromString($entryName, $bytes);
            }
        } finally {
            $zip->close();
        }

        return $destZipPath;
    }

    /**
     * Bundle multiple Google Drive files into a temporary ZIP archive and stream it
     * directly as an HTTP attachment download.
     *
     * @param string[] $fileIds     Array of Google Drive file IDs
     * @param string   $zipFilename Suggested filename for the downloaded ZIP
     * @return void
     * @throws Exception
     */
    public function serveZip(array $fileIds, string $zipFilename = 'archive.zip'): void
    {
        $tempZip = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . 'gdrive_zip_' . bin2hex(random_bytes(8)) . '.zip';

        try {
            $this->createZipFromDriveFiles($fileIds, $tempZip);
            $size = filesize($tempZip);

            if (!headers_sent()) {
                header('Content-Type: application/zip');
                header('Content-Disposition: attachment; filename="' . addslashes(basename($zipFilename)) . '"');
                if ($size !== false) {
                    header('Content-Length: ' . $size);
                }
            }

            $handle = fopen($tempZip, 'rb');
            if ($handle === false) {
                throw new Exception("Unable to open temporary ZIP archive: {$tempZip}");
            }
            try {
                while (!feof($handle)) {
                    $chunk = fread($handle, 8192);
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    echo $chunk;
                }
            } finally {
                fclose($handle);
            }
        } finally {
            if (file_exists($tempZip)) {
                @unlink($tempZip);
            }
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
     * Serve a local file when available and readable (with HTTP 206 Range support),
     * falling back cleanly to streaming from Google Drive.
     *
     * @param string      $driveFileId Google Drive file ID (fallback)
     * @param string|null $localPath   Optional local file path
     * @param bool        $download    True for attachment download, false for inline display
     * @return void
     * @throws Exception
     */
    public function serveHybrid(string $driveFileId, ?string $localPath = null, bool $download = false): void
    {
        if ($localPath === null || $localPath === '' || !is_file($localPath) || !is_readable($localPath)) {
            $this->serveFile($driveFileId, $download);
            return;
        }

        $fileSize = filesize($localPath);
        if ($fileSize === false) {
            $this->serveFile($driveFileId, $download);
            return;
        }

        $mimeType = mime_content_type($localPath) ?: 'application/octet-stream';
        $md5 = @md5_file($localPath);
        $etag = '"' . ($md5 ?: md5($localPath . ':' . $fileSize . ':' . (int) @filemtime($localPath))) . '"';

        if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim($_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
            if (!headers_sent()) {
                http_response_code(304);
            }
            return;
        }

        $disposition = $download ? 'attachment' : 'inline';
        $rangeHeader = !empty($_SERVER['HTTP_RANGE']) ? trim($_SERVER['HTTP_RANGE']) : null;
        $start = 0;
        $end = $fileSize > 0 ? $fileSize - 1 : 0;
        $isPartial = false;

        if ($rangeHeader !== null && preg_match('/^bytes=(\d*)-(\d*)$/i', $rangeHeader, $matches)) {
            $startStr = $matches[1];
            $endStr = $matches[2];

            if ($startStr === '' && $endStr !== '') {
                $suffix = (int) $endStr;
                $start = max(0, $fileSize - $suffix);
                $end = $fileSize - 1;
            } else {
                $start = $startStr !== '' ? (int) $startStr : 0;
                $end = $endStr !== '' ? (int) $endStr : ($fileSize - 1);
            }

            $end = min($end, $fileSize - 1);
            if ($fileSize === 0 || $start > $end || $start >= $fileSize) {
                if (!headers_sent()) {
                    http_response_code(416);
                    header("Content-Range: bytes */{$fileSize}");
                }
                return;
            }
            $isPartial = true;
        }

        $length = $fileSize === 0 ? 0 : ($end - $start + 1);

        if (!headers_sent()) {
            http_response_code($isPartial ? 206 : 200);
            header('Content-Type: ' . $mimeType);
            header('Accept-Ranges: bytes');
            if ($isPartial) {
                header("Content-Range: bytes {$start}-{$end}/{$fileSize}");
            }
            header('Content-Length: ' . $length);
            header('ETag: ' . $etag);
            header('Content-Disposition: ' . $disposition . '; filename="' . addslashes(basename($localPath)) . '"');
        }

        if ($length === 0) {
            return;
        }

        $handle = fopen($localPath, 'rb');
        if ($handle === false) {
            return;
        }

        try {
            if ($start > 0) {
                fseek($handle, $start);
            }
            $remaining = $length;
            while ($remaining > 0 && !feof($handle)) {
                $chunkSize = min(8192, $remaining);
                $chunk = fread($handle, $chunkSize);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                echo $chunk;
                $remaining -= strlen($chunk);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Serve a resized & format-converted (webp/jpeg/png) image using GD with disk caching,
     * falling back to serveFile() if GD is unavailable or the file is not an image.
     *
     * @param string $fileId  Google Drive file ID
     * @param int         $width         Target width in pixels (0 keeps original width)
     * @param int         $quality       Output quality 0-100
     * @param string      $format        Target format: 'webp', 'jpeg', or 'png'
     * @param string|null $watermarkText Optional watermark text drawn at bottom-right
     * @return void
     * @throws Exception
     */
    public function serveOptimizedImage(string $fileId, int $width = 0, int $quality = 85, string $format = 'webp', ?string $watermarkText = null): void
    {
        $etag = '"' . md5("{$fileId}:{$width}:{$quality}:{$format}:{$watermarkText}") . '"';
        if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim((string) $_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
            if (!headers_sent()) {
                http_response_code(304);
                header('ETag: ' . $etag);
            }
            return;
        }

        $meta = $this->getFileMetadata($fileId);
        $mimeType = (string) ($meta->getMimeType() ?: '');

        $hasGd = function_exists('imagecreatefromstring');
        $hasImagick = class_exists(\Imagick::class);

        if ((!$hasGd && !$hasImagick) || strpos($mimeType, 'image/') !== 0) {
            $this->serveFile($fileId);
            return;
        }

        $normalizedFormat = strtolower($format);
        if ($normalizedFormat === 'jpg') {
            $normalizedFormat = 'jpeg';
        }
        if (!in_array($normalizedFormat, ['webp', 'jpeg', 'png'], true)) {
            $normalizedFormat = 'webp';
        }

        $formatFnMap = [
            'webp' => ['fn' => 'imagewebp', 'mime' => 'image/webp', 'ext' => 'webp'],
            'jpeg' => ['fn' => 'imagejpeg', 'mime' => 'image/jpeg', 'ext' => 'jpg'],
            'png'  => ['fn' => 'imagepng',  'mime' => 'image/png',  'ext' => 'png'],
        ];

        if ($hasGd && !function_exists($formatFnMap[$normalizedFormat]['fn'])) {
            $fallback = null;
            foreach ($formatFnMap as $fmt => $info) {
                if (function_exists($info['fn'])) {
                    $fallback = $fmt;
                    break;
                }
            }
            if ($fallback === null) {
                $this->serveFile($fileId);
                return;
            }
            $normalizedFormat = $fallback;
        }

        $outMime = $formatFnMap[$normalizedFormat]['mime'];
        $outExt = $formatFnMap[$normalizedFormat]['ext'];
        $quality = max(0, min(100, $quality));

        $cacheDir = $this->imageCacheDir !== null
            ? rtrim($this->imageCacheDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
            : rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . '/gdrive_img_cache/';
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }

        $cacheKey = sha1(
            $fileId . '|' . ($meta->getMd5Checksum() ?? '') . '|' . $width . '|' . $quality . '|' . $normalizedFormat
            . ($watermarkText !== null && $watermarkText !== '' ? '|' . $watermarkText : '')
        );
        $cacheFile = $cacheDir . $cacheKey . '.' . $outExt;

        if (file_exists($cacheFile) && is_readable($cacheFile)) {
            if (!headers_sent()) {
                header('Content-Type: ' . $outMime);
                header('Content-Length: ' . filesize($cacheFile));
                header('Cache-Control: public, max-age=86400');
                header('ETag: ' . $etag);
                header('X-Cache: HIT');
            }
            echo file_get_contents($cacheFile);
            return;
        }

        $raw = $this->getFileStream($fileId)->getContents();

        if ($hasGd) {
            $src = @imagecreatefromstring($raw);
            if ($src === false) {
                $this->serveFile($fileId);
                return;
            }

            $img = $src;
            $origW = imagesx($src);
            $origH = imagesy($src);

            if ($width > 0 && $origW > 0 && $origH > 0 && $origW !== $width) {
                $newW = $width;
                $newH = max(1, (int) round($origH * ($width / $origW)));
                $dst = imagecreatetruecolor($newW, $newH);
                if ($dst !== false) {
                    imagealphablending($dst, false);
                    imagesavealpha($dst, true);
                    imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $origW, $origH);
                    imagedestroy($src);
                    $img = $dst;
                }
            }

            if ($watermarkText !== null && $watermarkText !== '') {
                imagealphablending($img, true);
                $font = 3;
                $textWidth = imagefontwidth($font) * strlen($watermarkText);
                $textHeight = imagefontheight($font);
                $imgW = imagesx($img);
                $imgH = imagesy($img);
                $x = max(4, $imgW - $textWidth - 8);
                $y = max(4, $imgH - $textHeight - 8);
                $shadow = imagecolorallocatealpha($img, 0, 0, 0, 60);
                $white = imagecolorallocatealpha($img, 255, 255, 255, 20);
                if ($shadow !== false) {
                    imagestring($img, $font, $x + 1, $y + 1, $watermarkText, $shadow);
                }
                if ($white !== false) {
                    imagestring($img, $font, $x, $y, $watermarkText, $white);
                }
            }

            if ($normalizedFormat === 'webp') {
                imagewebp($img, $cacheFile, $quality);
            } elseif ($normalizedFormat === 'jpeg') {
                imagejpeg($img, $cacheFile, $quality);
            } else {
                imagesavealpha($img, true);
                $pngCompression = (int) round((100 - $quality) * 9 / 100);
                imagepng($img, $cacheFile, $pngCompression);
            }
            imagedestroy($img);
        } else {
            try {
                $imagick = new \Imagick();
                $imagick->readImageBlob($raw);
                if ($width > 0 && $imagick->getImageWidth() !== $width) {
                    $imagick->thumbnailImage($width, 0);
                }
                if ($watermarkText !== null && $watermarkText !== '') {
                    $draw = new \ImagickDraw();
                    $draw->setFillColor(new \ImagickPixel('rgba(255,255,255,0.85)'));
                    $draw->setFontSize(14);
                    $draw->setGravity(\Imagick::GRAVITY_SOUTHEAST);
                    $draw->annotation(10, 10, $watermarkText);
                    $imagick->drawImage($draw);
                }
                $imagick->setImageFormat($normalizedFormat);
                $imagick->setImageCompressionQuality($quality);
                $imagick->writeImage($cacheFile);
                $imagick->clear();
                $imagick->destroy();
            } catch (\Throwable $e) {
                $this->serveFile($fileId);
                return;
            }
        }

        if (!file_exists($cacheFile)) {
            $this->serveFile($fileId);
            return;
        }

        if (!headers_sent()) {
            header('Content-Type: ' . $outMime);
            header('Content-Length: ' . filesize($cacheFile));
            header('Cache-Control: public, max-age=86400');
            header('ETag: ' . $etag);
            header('X-Cache: MISS');
        }
        echo file_get_contents($cacheFile);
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
            $res = $service->files->listFiles($this->buildListParams([
                'q' => "'{$folderId}' in parents and trashed = false",
                'pageSize' => $pageSize,
                'fields' => 'files(id, name, mimeType, size, hasThumbnail, thumbnailLink, videoMediaMetadata, createdTime)',
                'orderBy' => 'createdTime desc',
            ]));
            return $res->getFiles();
        });
    }

    /**
     * List files inside a Google Drive folder with pagination support.
     *
     * @param string      $folderName Folder name or path
     * @param int         $pageSize   Maximum number of files per page
     * @param string|null $pageToken  Token from a previous paginated response
     * @return array{files: Drive\DriveFile[], nextPageToken: ?string}
     * @throws Exception
     */
    public function listFilesPaginated(string $folderName, int $pageSize = 50, ?string $pageToken = null): array
    {
        return $this->callWithRetry(function () use ($folderName, $pageSize, $pageToken) {
            $service = $this->getService();
            $folderId = $this->getOrCreateFolderPath($folderName);
            $params = $this->buildListParams([
                'q' => "'{$folderId}' in parents and trashed = false",
                'pageSize' => $pageSize,
                'fields' => 'nextPageToken, files(id, name, mimeType, size, md5Checksum, hasThumbnail, thumbnailLink, videoMediaMetadata, createdTime)',
                'orderBy' => 'createdTime desc',
            ]);
            if ($pageToken !== null && $pageToken !== '') {
                $params['pageToken'] = $pageToken;
            }
            $res = $service->files->listFiles($params);
            return [
                'files' => $res->getFiles(),
                'nextPageToken' => $res->getNextPageToken(),
            ];
        });
    }

    /**
     * Search files across Google Drive using a Drive query or plain search term.
     *
     * @param string      $query     Drive query (e.g. "name contains 'report' and trashed = false") or plain keyword
     * @param int         $pageSize  Maximum number of results per page
     * @param string|null $pageToken Token from a previous search response
     * @return array{files: Drive\DriveFile[], nextPageToken: ?string}
     * @throws Exception
     */
    public function searchFiles(string $query, int $pageSize = 20, ?string $pageToken = null): array
    {
        return $this->callWithRetry(function () use ($query, $pageSize, $pageToken) {
            $service = $this->getService();
            $hasOperator = preg_match('/\b(contains|in|and|or|trashed|mimeType|name)\b|[=<>!]/i', $query) === 1;
            $q = $hasOperator
                ? $query
                : "fullText contains '" . str_replace("'", "\\'", $query) . "' and trashed = false";

            $params = $this->buildListParams([
                'q' => $q,
                'pageSize' => $pageSize,
                'fields' => 'nextPageToken, files(id, name, mimeType, size, md5Checksum, parents, hasThumbnail, thumbnailLink, videoMediaMetadata, createdTime)',
            ]);
            if ($pageToken !== null && $pageToken !== '') {
                $params['pageToken'] = $pageToken;
            }
            $res = $service->files->listFiles($params);
            return [
                'files' => $res->getFiles(),
                'nextPageToken' => $res->getNextPageToken(),
            ];
        });
    }

    /**
     * Retrieve Google Drive storage quota information for the authenticated account.
     *
     * @return array{limit: int, usage: int, usageInDrive: int, freeBytes: int}
     * @throws Exception
     */
    public function getStorageQuota(): array
    {
        return $this->callWithRetry(function () {
            $about = $this->getService()->about->get(['fields' => 'storageQuota']);
            $quota = $about->getStorageQuota();
            $limit = (int) ($quota ? $quota->getLimit() : 0);
            $usage = (int) ($quota ? $quota->getUsage() : 0);
            $usageInDrive = (int) ($quota ? $quota->getUsageInDrive() : 0);
            $freeBytes = $limit > 0 ? max(0, $limit - $usage) : 0;

            return [
                'limit' => $limit,
                'usage' => $usage,
                'usageInDrive' => $usageInDrive,
                'freeBytes' => $freeBytes,
            ];
        });
    }

    /**
     * Run local environment and Google Drive connectivity diagnostics.
     *
     * @return array{
     *     credentials_exists: bool,
     *     auth_mode: string,
     *     token_exists: bool,
     *     drive_connected: bool,
     *     signing_secret_configured: bool,
     *     ffmpeg_available: bool,
     *     image_driver: string,
     *     errors: string[]
     * }
     */
    public function checkHealth(): array
    {
        $errors = [];
        $credentialsExists = $this->credentialsPath !== '' && file_exists($this->credentialsPath);
        if (!$credentialsExists) {
            $errors[] = 'Credentials file does not exist.';
        }

        $tokenExists = $this->tokenPath !== null && $this->tokenPath !== '' && file_exists($this->tokenPath);
        $driveConnected = false;

        try {
            $this->getStorageQuota();
            $driveConnected = true;
        } catch (\Throwable $e) {
            $errors[] = $e->getMessage();
        }

        $ffmpegAvailable = trim((string) @shell_exec('command -v ffmpeg')) !== ''
            && trim((string) @shell_exec('command -v ffprobe')) !== '';

        $imageDriver = function_exists('imagecreatefromstring')
            ? 'gd'
            : (class_exists(\Imagick::class) ? 'imagick' : 'none');

        return [
            'credentials_exists' => $credentialsExists,
            'auth_mode' => $this->isServiceAccount ? 'service_account' : 'oauth2',
            'token_exists' => $tokenExists,
            'drive_connected' => $driveConnected,
            'signing_secret_configured' => $this->signingSecret !== '',
            'ffmpeg_available' => $ffmpegAvailable,
            'image_driver' => $imageDriver,
            'errors' => $errors,
        ];
    }

    /**
     * Subscribe to push notifications (webhook) for changes to a specific Drive file.
     *
     * @param string      $fileId       Google Drive file ID to watch
     * @param string      $webhookUrl   HTTPS callback URL receiving Drive push notifications
     * @param string|null $channelId    Optional unique channel UUID (auto-generated if null)
     * @param string|null $token        Optional verification token echoed in X-Goog-Channel-Token
     * @param int|null    $expirationMs Optional Unix timestamp in milliseconds when channel expires
     * @return array{id: ?string, resourceId: ?string, resourceUri: ?string, expiration: ?string, token: ?string}
     * @throws Exception
     */
    public function watchFile(
        string $fileId,
        string $webhookUrl,
        ?string $channelId = null,
        ?string $token = null,
        ?int $expirationMs = null
    ): array {
        return $this->callWithRetry(function () use ($fileId, $webhookUrl, $channelId, $token, $expirationMs) {
            $channel = $this->buildChannel($webhookUrl, $channelId, $token, $expirationMs);
            $res = $this->getService()->files->watch($fileId, $channel, [
                'supportsAllDrives' => $this->supportsAllDrives,
            ]);

            return [
                'id' => $res->getId(),
                'resourceId' => $res->getResourceId(),
                'resourceUri' => $res->getResourceUri(),
                'expiration' => $res->getExpiration(),
                'token' => $res->getToken(),
            ];
        });
    }

    /**
     * Subscribe to push notifications (webhook) for Drive changes.
     *
     * @param string      $webhookUrl   HTTPS callback URL receiving Drive push notifications
     * @param string|null $pageToken    Starting changes page token (fetched automatically if null)
     * @param string|null $channelId    Optional unique channel UUID (auto-generated if null)
     * @param string|null $token        Optional verification token echoed in X-Goog-Channel-Token
     * @param int|null    $expirationMs Optional Unix timestamp in milliseconds when channel expires
     * @return array{id: ?string, resourceId: ?string, resourceUri: ?string, expiration: ?string, token: ?string, pageToken: string}
     * @throws Exception
     */
    public function watchChanges(
        string $webhookUrl,
        ?string $pageToken = null,
        ?string $channelId = null,
        ?string $token = null,
        ?int $expirationMs = null
    ): array {
        return $this->callWithRetry(function () use ($webhookUrl, $pageToken, $channelId, $token, $expirationMs) {
            $service = $this->getService();

            if ($pageToken === null || $pageToken === '') {
                $startParams = ['supportsAllDrives' => $this->supportsAllDrives];
                if ($this->sharedDriveId !== null) {
                    $startParams['driveId'] = $this->sharedDriveId;
                }
                $startRes = $service->changes->getStartPageToken($startParams);
                $pageToken = (string) $startRes->getStartPageToken();
            }

            $channel = $this->buildChannel($webhookUrl, $channelId, $token, $expirationMs);
            $watchParams = [
                'supportsAllDrives' => $this->supportsAllDrives,
                'includeItemsFromAllDrives' => $this->supportsAllDrives,
            ];
            if ($this->sharedDriveId !== null) {
                $watchParams['driveId'] = $this->sharedDriveId;
            }

            $res = $service->changes->watch($pageToken, $channel, $watchParams);

            return [
                'id' => $res->getId(),
                'resourceId' => $res->getResourceId(),
                'resourceUri' => $res->getResourceUri(),
                'expiration' => $res->getExpiration(),
                'token' => $res->getToken(),
                'pageToken' => $pageToken,
            ];
        });
    }

    /**
     * Stop an active Drive push notification channel.
     *
     * @param string $channelId  Channel ID returned by watchFile() or watchChanges()
     * @param string $resourceId Resource ID returned by watchFile() or watchChanges()
     * @return void
     * @throws Exception
     */
    public function stopChannel(string $channelId, string $resourceId): void
    {
        $this->callWithRetry(function () use ($channelId, $resourceId) {
            $channel = new Drive\Channel();
            $channel->setId($channelId);
            $channel->setResourceId($resourceId);
            $this->getService()->channels->stop($channel);
        });
    }

    /**
     * Build common listFiles parameters with Shared Drive support.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function buildListParams(array $params): array
    {
        $params['supportsAllDrives'] = $this->supportsAllDrives;
        $params['includeItemsFromAllDrives'] = $this->supportsAllDrives;

        if ($this->sharedDriveId !== null) {
            $params['driveId'] = $this->sharedDriveId;
            $params['corpora'] = 'drive';
        }

        return $params;
    }

    /**
     * Build a Google Drive push notification Channel object.
     */
    private function buildChannel(
        string $webhookUrl,
        ?string $channelId = null,
        ?string $token = null,
        ?int $expirationMs = null
    ): Drive\Channel {
        $channel = new Drive\Channel();
        $channel->setId(($channelId !== null && $channelId !== '') ? $channelId : self::generateUuidV4());
        $channel->setType('web_hook');
        $channel->setAddress($webhookUrl);

        if ($token !== null && $token !== '') {
            $channel->setToken($token);
        }
        if ($expirationMs !== null) {
            $channel->setExpiration((string) $expirationMs);
        }

        return $channel;
    }

    /**
     * Generate a random UUID v4 string.
     */
    private static function generateUuidV4(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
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
     * to WebM (VP8/Opus) or universal H.264/AAC MP4 (+faststart) when ffmpeg/ffprobe are available.
     * Returns the converted temp file path (caller should unlink if !== $filePath).
     *
     * @param string $filePath     Path to local video file
     * @param string $targetFormat Target container/codec profile: 'webm' (default) or 'mp4'
     * @return string
     */
    public static function ensureWebCompatibleVideo(string $filePath, string $targetFormat = 'webm'): string
    {
        if (!function_exists('exec')) {
            return $filePath;
        }

        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $videoExts = ['mp4', 'mov', 'mkv', 'avi', 'webm', 'm4v', 'flv', 'wmv', '3gp', 'ts', 'mts', 'm2ts', 'ogv', 'mpeg', 'mpg'];
        if (!in_array($ext, $videoExts, true)) {
            return $filePath;
        }

        $ffprobe = trim((string) @shell_exec('command -v ffprobe'));
        $ffmpeg = trim((string) @shell_exec('command -v ffmpeg'));
        if ($ffprobe === '' || $ffmpeg === '') {
            return $filePath;
        }

        $codec = strtolower(trim((string) @shell_exec(
            $ffprobe . ' -v error -select_streams v:0 -show_entries stream=codec_name -of default=noprint_wrappers=1:nokey=1 '
            . escapeshellarg($filePath) . ' 2>/dev/null'
        )));
        $imageCodecs = ['mjpeg', 'png', 'webp', 'bmp', 'tiff', 'gif', 'avif'];

        if ($codec === '' || in_array($codec, $imageCodecs, true)) {
            return $filePath;
        }

        $format = strtolower($targetFormat) === 'mp4' ? 'mp4' : 'webm';
        if ($format === 'mp4') {
            if ($codec === 'h264' && $ext === 'mp4') {
                return $filePath;
            }
            $outPath = sys_get_temp_dir() . '/gdrive_web_' . uniqid('', true) . '.mp4';
            $cmd = $ffmpeg . ' -y -i ' . escapeshellarg($filePath)
                . ' -c:v libx264 -preset fast -crf 23 -c:a aac -movflags +faststart '
                . escapeshellarg($outPath) . ' 2>/dev/null';
        } else {
            $webCodecs = ['vp8', 'vp9', 'av1'];
            $webContainers = ['webm'];
            if (in_array($codec, $webCodecs, true) && in_array($ext, $webContainers, true)) {
                return $filePath;
            }
            $outPath = sys_get_temp_dir() . '/gdrive_web_' . uniqid('', true) . '.webm';
            $cmd = $ffmpeg . ' -y -i ' . escapeshellarg($filePath)
                . ' -c:v libvpx -b:v 2M -crf 10 -deadline realtime -cpu-used 4 -c:a libopus '
                . escapeshellarg($outPath) . ' 2>/dev/null';
        }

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
        if ($this->isServiceAccount || !$this->tokenPath || !file_exists($this->tokenPath)) {
            // Service account or no token file. Caller must handle auth flow.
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
