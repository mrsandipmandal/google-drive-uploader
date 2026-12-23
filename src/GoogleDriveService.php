<?php
/**
 * @author Sandip Mandal
 * @link   https://mrsandipmandal.github.io
 * @repo   https://github.com/mrsandipmandal/google-drive-uploader.git
 */

namespace Open\GoogleDrive;

use Google\Client;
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

    /**
     * @param string $credentialsPath Path to credentials.json
     * @param string $tokenPath Path to token.json
     */
    public function __construct(string $credentialsPath, string $tokenPath)
    {
        $this->credentialsPath = $credentialsPath;
        $this->tokenPath = $tokenPath;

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

            $content = file_get_contents($filePath);
            $mimeType = mime_content_type($filePath);

            $file = $service->files->create($fileMetadata, [
                'data' => $content,
                'mimeType' => $mimeType,
                'uploadType' => 'multipart',
                'supportsAllDrives' => true,
                'fields' => 'id, name, mimeType, parents, webViewLink, webContentLink, thumbnailLink'
            ]);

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
                'fields' => 'id, name, mimeType, size, md5Checksum',
                'supportsAllDrives' => true,
            ]);
        });
    }

    /**
     * Fetch raw file content response from Google Drive using alt=media.
     * Works for both public and private files without exposing Drive URLs.
     *
     * @param string $fileId The ID of the file
     * @return ResponseInterface
     * @throws Exception
     */
    public function getFileContent(string $fileId): ResponseInterface
    {
        return $this->callWithRetry(function () use ($fileId) {
            return $this->getService()->files->get($fileId, [
                'alt' => 'media',
                'supportsAllDrives' => true,
            ]);
        });
    }

    /**
     * Get a PSR-7 readable stream for the file content.
     *
     * @param string $fileId The ID of the file
     * @return StreamInterface
     * @throws Exception
     */
    public function getFileStream(string $fileId): StreamInterface
    {
        return $this->getFileContent($fileId)->getBody();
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
     * Works for both public and private files without exposing Drive URLs.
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

        $stream = $this->getFileStream($fileId);
        $mimeType = $meta->getMimeType() ?: 'application/octet-stream';
        $fileName = $meta->getName() ?: ($fileId . '.bin');
        $disposition = $download ? 'attachment' : 'inline';

        if (!headers_sent()) {
            header('Content-Type: ' . $mimeType);
            if ($meta->getSize()) {
                header('Content-Length: ' . $meta->getSize());
            }
            if ($etag) {
                header('ETag: ' . $etag);
            }
            header('Cache-Control: public, max-age=86400');
            header('Content-Disposition: ' . $disposition . '; filename="' . addslashes(basename($fileName)) . '"');
        }

        while (!$stream->eof()) {
            echo $stream->read(8192);
            flush();
        }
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
