<?php

use Open\GoogleDrive\GoogleDriveService;
use Google\Client;
use Google\Service\Drive;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class GoogleDriveServiceTest extends TestCase
{
    public function testGetEmbedLinkReturnsViewUrl(): void
    {
        $service = $this->getServiceWithoutAuth();
        $this->assertSame(
            'https://drive.google.com/uc?export=view&id=abc123',
            $service->getEmbedLink('abc123')
        );
    }

    public function testGetPreviewLinkReturnsPreviewUrl(): void
    {
        $service = $this->getServiceWithoutAuth();
        $this->assertSame(
            'https://drive.google.com/file/d/abc123/preview',
            $service->getPreviewLink('abc123')
        );
    }

    public function testGetThumbnailLinkReturnsThumbnailUrl(): void
    {
        $service = $this->getServiceWithoutAuth();
        $this->assertSame(
            'https://drive.google.com/thumbnail?sz=w200&id=abc123',
            $service->getThumbnailLink('abc123')
        );
    }

    public function testGetThumbnailLinkCustomWidth(): void
    {
        $service = $this->getServiceWithoutAuth();
        $this->assertSame(
            'https://drive.google.com/thumbnail?sz=w500&id=abc123',
            $service->getThumbnailLink('abc123', 500)
        );
    }

    public function testGetFileMetadataRequestsExpectedFields(): void
    {
        $history = [];
        $service = $this->getServiceWithMockResponses([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'file123',
                'name' => 'photo.jpg',
                'mimeType' => 'image/jpeg',
                'size' => '12345',
                'md5Checksum' => 'deadbeef',
            ])),
        ], $history);

        $meta = $service->getFileMetadata('file123');

        $this->assertSame('file123', $meta->getId());
        $this->assertSame('photo.jpg', $meta->getName());
        $this->assertSame('image/jpeg', $meta->getMimeType());
        $this->assertSame('12345', $meta->getSize());
        $this->assertSame('deadbeef', $meta->getMd5Checksum());
        $this->assertCount(1, $history);
        $this->assertStringContainsString('supportsAllDrives=true', $history[0]['request']->getUri()->getQuery());
    }

    public function testGetFileContentUsesAltMediaAndReturnsBinaryStream(): void
    {
        $history = [];
        $service = $this->getServiceWithMockResponses([
            new Response(200, ['Content-Type' => 'image/jpeg'], 'FAKE_JPEG_BYTES'),
        ], $history);

        $response = $service->getFileContent('file123');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('FAKE_JPEG_BYTES', $response->getBody()->getContents());
        $this->assertCount(1, $history);
        $this->assertStringContainsString('alt=media', $history[0]['request']->getUri()->getQuery());
    }

    public function testDownloadFileWritesNonZeroBytesUsingAltMedia(): void
    {
        $history = [];
        $service = $this->getServiceWithMockResponses([
            new Response(200, ['Content-Type' => 'image/jpeg'], 'BINARY_IMAGE_DATA'),
        ], $history);

        $dest = tempnam(sys_get_temp_dir(), 'gdrive_dl');
        try {
            $service->downloadFile('file123', $dest);
            $this->assertSame('BINARY_IMAGE_DATA', file_get_contents($dest));
            $this->assertGreaterThan(0, filesize($dest));
        } finally {
            if (file_exists($dest)) {
                unlink($dest);
            }
        }
    }

    public function testServeFileOutputsStreamedBytes(): void
    {
        $history = [];
        $service = $this->getServiceWithMockResponses([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'file123',
                'name' => 'photo.jpg',
                'mimeType' => 'image/jpeg',
                'size' => '15',
                'md5Checksum' => 'abc123',
            ])),
            new Response(200, ['Content-Type' => 'image/jpeg'], 'STREAMED_PIXELS'),
        ], $history);

        ob_start();
        $service->serveFile('file123');
        $output = ob_get_clean();

        $this->assertSame('STREAMED_PIXELS', $output);
        $this->assertCount(2, $history);
    }

    public function testServeFileBlockDirectVisitReturnsEmptyOutput(): void
    {
        $history = [];
        $service = $this->getServiceWithMockResponses([], $history);

        unset($_SERVER['HTTP_SEC_FETCH_DEST']);
        ob_start();
        $service->serveFile('file123', false, true);
        $output = ob_get_clean();

        $this->assertSame('', $output);
        $this->assertCount(0, $history);
    }

    public function testSignUrlAndVerifySignature(): void
    {
        $signed = GoogleDriveService::signUrl('543255100246635', 'my-secret', 60);
        $this->assertTrue(GoogleDriveService::verifySignature('543255100246635', $signed['expires'], $signed['sig'], 'my-secret'));
        $this->assertFalse(GoogleDriveService::verifySignature('543255100246635', $signed['expires'], 'bad-sig', 'my-secret'));
        $this->assertFalse(GoogleDriveService::verifySignature('543255100246635', time() - 10, $signed['sig'], 'my-secret'));
    }

    public function testCreateSignedUrlAndHotlinkVerification(): void
    {
        $service = $this->getServiceWithoutAuth();
        $url = $service->createSignedUrl('https://example.com/image/543.jpg?thumb=1', '543', 5, '1.2.3.4', 'my-secret');
        $this->assertStringContainsString('token=', $url);
        $this->assertStringNotContainsString('expires=', $url);
        $this->assertStringNotContainsString('sig=', $url);

        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $data = GoogleDriveService::decryptToken($q['token'], 'my-secret', '543', '1.2.3.4');
        $this->assertNotNull($data);
        $this->assertSame('543', $data['id']);

        $this->assertNull(GoogleDriveService::decryptToken($q['token'] . 'x', 'my-secret', '543', '1.2.3.4'));
        $this->assertNull(GoogleDriveService::decryptToken($q['token'], 'my-secret', '999', '1.2.3.4'));
        $this->assertNull(GoogleDriveService::decryptToken($q['token'], 'my-secret', '543', '9.9.9.9'));

        $this->assertTrue(GoogleDriveService::verifyHotlinkAndSignature(
            '543', time() + 60, GoogleDriveService::signUrl('543', 'my-secret', 60, '1.2.3.4')['sig'],
            'my-secret', ['example.com'], '1.2.3.4', false, 'https://example.com/page', null, 'same-origin'
        ));
        $this->assertFalse(GoogleDriveService::verifyHotlinkAndSignature(
            '543', time() + 60, 'bad', 'my-secret', ['example.com'], '1.2.3.4', false, 'https://evil.com/page', null, 'cross-site'
        ));
    }

    public function testServiceAccountAutoDetectionWithoutTokenPath(): void
    {
        $pkey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($pkey, $privateKeyPem);

        $saFile = tempnam(sys_get_temp_dir(), 'gdrive_sa');
        file_put_contents($saFile, json_encode([
            'type' => 'service_account',
            'project_id' => 'test-project',
            'private_key_id' => 'key-id-123',
            'private_key' => $privateKeyPem,
            'client_email' => 'bot@test-project.iam.gserviceaccount.com',
            'client_id' => '1234567890',
            'auth_uri' => 'https://accounts.google.com/o/oauth2/auth',
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ]));

        try {
            $service = new GoogleDriveService($saFile);
            $this->assertTrue($service->isServiceAccount());
            $this->assertTrue($service->getClient()->isUsingApplicationDefaultCredentials());
            $drive = $service->getService();
            $this->assertInstanceOf(Drive::class, $drive);
        } finally {
            if (file_exists($saFile)) {
                unlink($saFile);
            }
        }
    }

    public function testMetadataCacheHitAndInvalidation(): void
    {
        $metaPayload = json_encode([
            'id' => 'file123',
            'name' => 'photo.jpg',
            'mimeType' => 'image/jpeg',
            'size' => '100',
        ]);

        $history = [];
        $service = $this->getServiceWithMockResponses([
            new Response(200, ['Content-Type' => 'application/json'], $metaPayload),
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['id' => 'file123', 'name' => 'renamed.jpg'])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['id' => 'file123', 'name' => 'renamed.jpg'])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['id' => 'file123', 'name' => 'renamed.jpg'])),
        ], $history);

        // First call hits API
        $m1 = $service->getFileMetadata('file123');
        // Second call uses cache (no HTTP call)
        $m2 = $service->getFileMetadata('file123');
        $this->assertSame('photo.jpg', $m1->getName());
        $this->assertSame('photo.jpg', $m2->getName());
        $this->assertCount(1, $history);

        // renameFile invalidates cache for file123
        $service->renameFile('file123', 'renamed.jpg');
        $m3 = $service->getFileMetadata('file123');
        $this->assertSame('renamed.jpg', $m3->getName());
        $this->assertCount(3, $history);

        // Manual clearMetadataCache forces refetch
        $service->clearMetadataCache('file123');
        $service->getFileMetadata('file123');
        $this->assertCount(4, $history);
    }

    public function testTrashAndRestoreFileInvalidateCache(): void
    {
        $history = [];
        $service = $this->getServiceWithMockResponses([
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['id' => 'f1', 'name' => 'doc.pdf'])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['id' => 'f1', 'name' => 'doc.pdf', 'trashed' => true])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['id' => 'f1', 'name' => 'doc.pdf', 'trashed' => true])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['id' => 'f1', 'name' => 'doc.pdf', 'trashed' => false])),
        ], $history);

        $service->getFileMetadata('f1');
        $trashed = $service->trashFile('f1');
        $this->assertTrue($trashed->getTrashed());
        $trashBody = json_decode((string) $history[1]['request']->getBody(), true);
        $this->assertTrue($trashBody['trashed']);

        // Cache was invalidated by trashFile, so getFileMetadata hits API again
        $service->getFileMetadata('f1');
        $this->assertCount(3, $history);

        $restored = $service->restoreFile('f1');
        $this->assertFalse($restored->getTrashed());
        $restoreBody = json_decode((string) $history[3]['request']->getBody(), true);
        $this->assertFalse($restoreBody['trashed']);
    }

    public function testMoveFileUpdatesParents(): void
    {
        $history = [];
        $service = $this->getServiceWithMockResponses([
            // 1. files->get('f1', ['fields' => 'parents'])
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['parents' => ['old_parent']])),
            // 2. getOrCreateFolderPath('Archive') -> listFiles
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['files' => [['id' => 'archive_id', 'name' => 'Archive']]])),
            // 3. files->update('f1', ...)
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['id' => 'f1', 'name' => 'doc.pdf', 'parents' => ['archive_id']])),
        ], $history);

        $moved = $service->moveFile('f1', 'Archive');
        $this->assertSame(['archive_id'], $moved->getParents());
        $updateQuery = $history[2]['request']->getUri()->getQuery();
        $this->assertStringContainsString('addParents=archive_id', $updateQuery);
        $this->assertStringContainsString('removeParents=old_parent', $updateQuery);
    }

    public function testFindByMd5AndUploadDeduplicateWithProgress(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'gdrive_up');
        file_put_contents($tmpFile, 'HELLO_WORLD_CONTENT');
        $expectedMd5 = md5_file($tmpFile);

        try {
            // Case 1: findByMd5 finds existing file, uploadFile with deduplicate=true skips upload
            $history1 = [];
            $service1 = $this->getServiceWithMockResponses([
                new Response(200, ['Content-Type' => 'application/json'], json_encode(['files' => [['id' => 'folder_1', 'name' => 'Uploads']]])),
                new Response(200, ['Content-Type' => 'application/json'], json_encode([
                    'files' => [['id' => 'existing_1', 'name' => 'hello.txt', 'md5Checksum' => $expectedMd5]],
                ])),
            ], $history1);

            $deduped = $service1->uploadFile($tmpFile, 'Uploads', true, 'hello.txt', null, true);
            $this->assertSame('existing_1', $deduped->getId());
            $this->assertCount(2, $history1);
            $this->assertSame($expectedMd5, $deduped->getMd5Checksum());
            $this->assertStringNotContainsString('md5Checksum =', urldecode($history1[1]['request']->getUri()->getQuery()));

            // Case 2: uploadFile with onProgress callback
            $history2 = [];
            $service2 = $this->getServiceWithMockResponses([
                new Response(200, ['Content-Type' => 'application/json'], json_encode(['files' => [['id' => 'folder_1', 'name' => 'Uploads']]])),
                new Response(200, ['Content-Type' => 'application/json'], json_encode(['id' => 'new_1', 'name' => 'hello.txt'])),
                new Response(200, ['Content-Type' => 'application/json'], json_encode(['id' => 'perm_1'])),
            ], $history2);

            $progressCalls = [];
            $uploaded = $service2->uploadFile($tmpFile, 'Uploads', true, 'hello.txt', function (int $bytes, int $total) use (&$progressCalls) {
                $progressCalls[] = [$bytes, $total];
            });

            $this->assertSame('new_1', $uploaded->getId());
            $this->assertCount(1, $progressCalls);
            $this->assertSame([strlen('HELLO_WORLD_CONTENT'), strlen('HELLO_WORLD_CONTENT')], $progressCalls[0]);
        } finally {
            if (file_exists($tmpFile)) {
                unlink($tmpFile);
            }
        }
    }

    public function testListFilesPaginatedAndSearchFiles(): void
    {
        $history = [];
        $service = $this->getServiceWithMockResponses([
            // listFilesPaginated: getOrCreateFolderPath
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['files' => [['id' => 'fld1', 'name' => 'Docs']]])),
            // listFilesPaginated: listFiles
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'nextPageToken' => 'tok_page_2',
                'files' => [['id' => 'f1', 'name' => 'a.pdf']],
            ])),
            // searchFiles with plain keyword
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'nextPageToken' => null,
                'files' => [['id' => 'f2', 'name' => 'invoice.pdf']],
            ])),
        ], $history);

        $page = $service->listFilesPaginated('Docs', 10, 'tok_page_1');
        $this->assertCount(1, $page['files']);
        $this->assertSame('f1', $page['files'][0]->getId());
        $this->assertSame('tok_page_2', $page['nextPageToken']);
        $this->assertStringContainsString('pageToken=tok_page_1', $history[1]['request']->getUri()->getQuery());

        $search = $service->searchFiles('invoice', 20);
        $this->assertCount(1, $search['files']);
        $this->assertSame('f2', $search['files'][0]->getId());
        $this->assertNull($search['nextPageToken']);
        $this->assertStringContainsString("fullText contains 'invoice'", urldecode($history[2]['request']->getUri()->getQuery()));
    }

    public function testGetStorageQuota(): void
    {
        $history = [];
        $service = $this->getServiceWithMockResponses([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'storageQuota' => [
                    'limit' => '16106127360',
                    'usage' => '5368709120',
                    'usageInDrive' => '4000000000',
                ],
            ])),
        ], $history);

        $quota = $service->getStorageQuota();
        $this->assertSame([
            'limit' => 16106127360,
            'usage' => 5368709120,
            'usageInDrive' => 4000000000,
            'freeBytes' => 10737418240,
        ], $quota);
    }

    public function testServeHybridLocalHitFullAndPartialRange(): void
    {
        $history = [];
        $service = $this->getServiceWithMockResponses([], $history);
        $tmpFile = tempnam(sys_get_temp_dir(), 'gdrive_hybrid_');
        file_put_contents($tmpFile, '0123456789ABCDEF');

        try {
            unset($_SERVER['HTTP_RANGE'], $_SERVER['HTTP_IF_NONE_MATCH']);
            ob_start();
            $service->serveHybrid('drive-id-ignored', $tmpFile);
            $fullOutput = ob_get_clean();

            $this->assertSame('0123456789ABCDEF', $fullOutput);
            $this->assertCount(0, $history);

            $_SERVER['HTTP_RANGE'] = 'bytes=2-6';
            ob_start();
            $service->serveHybrid('drive-id-ignored', $tmpFile);
            $rangeOutput = ob_get_clean();

            $this->assertSame('23456', $rangeOutput);
            $this->assertCount(0, $history);
        } finally {
            unset($_SERVER['HTTP_RANGE'], $_SERVER['HTTP_IF_NONE_MATCH']);
            if (file_exists($tmpFile)) {
                unlink($tmpFile);
            }
        }
    }

    public function testServeHybridFallsBackToDriveWhenLocalMissing(): void
    {
        $history = [];
        $service = $this->getServiceWithMockResponses([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'drive123',
                'name' => 'remote.txt',
                'mimeType' => 'text/plain',
                'size' => '12',
                'md5Checksum' => 'abc',
            ])),
            new Response(200, ['Content-Type' => 'text/plain'], 'REMOTE_BYTES'),
        ], $history);

        unset($_SERVER['HTTP_RANGE'], $_SERVER['HTTP_IF_NONE_MATCH']);
        ob_start();
        $service->serveHybrid('drive123', '/nonexistent/path/file.txt');
        $output = ob_get_clean();

        $this->assertSame('REMOTE_BYTES', $output);
        $this->assertCount(2, $history);
    }

    public function testSyncDirectoryRecursiveAndPruneVerified(): void
    {
        $baseDir = sys_get_temp_dir() . '/gdrive_sync_test_' . uniqid();
        mkdir($baseDir . '/sub', 0775, true);
        $rootFile = $baseDir . '/a.txt';
        $subFile = $baseDir . '/sub/b.txt';
        file_put_contents($rootFile, 'hello root');
        file_put_contents($subFile, 'hello sub');

        $md5Map = [
            'a.txt' => md5_file($rootFile),
            'b.txt' => md5_file($subFile),
        ];
        $createdParents = [];
        $history = [];

        $handler = function ($request) use (&$createdParents, $md5Map) {
            $uri = (string) $request->getUri();
            $method = $request->getMethod();

            if ($method === 'GET' && strpos($uri, '/drive/v3/files') !== false) {
                parse_str((string) $request->getUri()->getQuery(), $qs);
                $q = $qs['q'] ?? '';
                if (strpos($q, 'vnd.google-apps.folder') !== false) {
                    if (preg_match("/name='([^']+)'/", $q, $m)) {
                        $folderName = $m[1];
                        return \GuzzleHttp\Promise\Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], json_encode([
                            'files' => [['id' => 'folder_' . $folderName, 'name' => $folderName]],
                        ])));
                    }
                }
                return \GuzzleHttp\Promise\Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], json_encode(['files' => []])));
            }

            if ($method === 'POST' && strpos($uri, '/upload/drive/v3/files') !== false) {
                $body = (string) $request->getBody();
                $fileName = (strpos($body, 'b.txt') !== false || strpos($body, 'hello sub') !== false) ? 'b.txt' : 'a.txt';
                if (preg_match('/"parents":\["([^"]+)"\]/', $body, $pm)) {
                    $createdParents[$fileName] = $pm[1];
                }
                return \GuzzleHttp\Promise\Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], json_encode([
                    'id' => 'id_' . $fileName,
                    'name' => $fileName,
                    'md5Checksum' => $md5Map[$fileName],
                ])));
            }

            return \GuzzleHttp\Promise\Create::promiseFor(new Response(404));
        };

        $service = $this->getServiceWithoutAuth();
        $service->getClient()->setAccessToken([
            'access_token' => 'ya29.test-access-token',
            'expires_in' => 3600,
            'created' => time(),
        ]);
        $stack = HandlerStack::create($handler);
        $stack->push(Middleware::history($history));
        $service->getClient()->setHttpClient(new GuzzleClient(['handler' => $stack]));

        $syncedCallbacks = [];
        try {
            $result = $service->syncDirectory($baseDir, 'Backups', true, function ($path, $file) use (&$syncedCallbacks) {
                $syncedCallbacks[] = basename($path) . ':' . $file->getId();
            });

            $this->assertSame(2, $result['synced']);
            $this->assertSame(2, $result['pruned']);
            $this->assertSame([], $result['failed']);
            $this->assertFileDoesNotExist($rootFile);
            $this->assertFileDoesNotExist($subFile);
            $this->assertSame('folder_Backups', $createdParents['a.txt'] ?? null);
            $this->assertSame('folder_sub', $createdParents['b.txt'] ?? null);
            $this->assertCount(2, $syncedCallbacks);
        } finally {
            @unlink($rootFile);
            @unlink($subFile);
            @rmdir($baseDir . '/sub');
            @rmdir($baseDir);
        }
    }

    public function testUploadFromUrlDownloadsAndUploads(): void
    {
        $history = [];
        $service = $this->getServiceWithMockResponses([
            new Response(200, ['Content-Type' => 'image/png'], 'PNG_BINARY_DATA'),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'files' => [['id' => 'folder_Images', 'name' => 'Images']],
            ])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'uploaded_img_1',
                'name' => 'avatar.png',
                'mimeType' => 'image/png',
            ])),
        ], $history);

        $file = $service->uploadFromUrl('https://example.com/avatar', 'Images', false);

        $this->assertSame('uploaded_img_1', $file->getId());
        $this->assertSame('avatar.png', $file->getName());
        $this->assertSame('https://example.com/avatar', (string) $history[0]['request']->getUri());
    }

    public function testExportFileReturnsAndWritesContent(): void
    {
        $history = [];
        $service = $this->getServiceWithMockResponses([
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF-1.4 MOCK'),
        ], $history);

        $dest = tempnam(sys_get_temp_dir(), 'gdrive_exp_');
        try {
            $bytes = $service->exportFile('doc123', 'application/pdf', $dest);

            $this->assertSame('%PDF-1.4 MOCK', $bytes);
            $this->assertSame('%PDF-1.4 MOCK', file_get_contents($dest));
            $this->assertStringContainsString('/drive/v3/files/doc123/export', $history[0]['request']->getUri()->getPath());
            $this->assertStringContainsString('mimeType=application%2Fpdf', $history[0]['request']->getUri()->getQuery());
        } finally {
            if (file_exists($dest)) {
                unlink($dest);
            }
        }
    }

    public function testCreateZipFromDriveFilesCreatesValidArchive(): void
    {
        if (!class_exists('ZipArchive')) {
            $this->markTestSkipped('ZipArchive extension is not available.');
        }

        $history = [];
        $service = $this->getServiceWithMockResponses([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'f1',
                'name' => 'first.txt',
                'mimeType' => 'text/plain',
            ])),
            new Response(200, ['Content-Type' => 'text/plain'], 'FIRST_CONTENT'),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'f2',
                'name' => 'second.txt',
                'mimeType' => 'text/plain',
            ])),
            new Response(200, ['Content-Type' => 'text/plain'], 'SECOND_CONTENT'),
        ], $history);

        $zipPath = tempnam(sys_get_temp_dir(), 'gdrive_zip_') . '.zip';
        try {
            $resultPath = $service->createZipFromDriveFiles(['f1', 'f2'], $zipPath);

            $this->assertSame($zipPath, $resultPath);
            $this->assertFileExists($zipPath);

            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($zipPath) === true);
            $this->assertSame('FIRST_CONTENT', $zip->getFromName('first.txt'));
            $this->assertSame('SECOND_CONTENT', $zip->getFromName('second.txt'));
            $zip->close();
        } finally {
            if (file_exists($zipPath)) {
                unlink($zipPath);
            }
        }
    }

    public function testServeOptimizedImageFallbackForNonImage(): void
    {
        $history = [];
        $service = $this->getServiceWithMockResponses([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'pdf1',
                'name' => 'doc.pdf',
                'mimeType' => 'application/pdf',
                'size' => '8',
                'md5Checksum' => 'pdfmd5',
            ])),
            new Response(200, ['Content-Type' => 'application/pdf'], 'PDF_DATA'),
        ], $history);

        ob_start();
        $service->serveOptimizedImage('pdf1', 200, 80, 'webp');
        $output = ob_get_clean();

        $this->assertSame('PDF_DATA', $output);
        $this->assertCount(2, $history);
    }

    public function testServeOptimizedImageWithGdResizesAndCaches(): void
    {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagewebp')) {
            $this->markTestSkipped('GD with WebP support is not available.');
        }

        $im = imagecreatetruecolor(100, 50);
        ob_start();
        imagepng($im);
        $pngBytes = ob_get_clean();
        imagedestroy($im);

        $fileId = 'img_gd_' . uniqid();
        $md5 = md5($pngBytes);
        $cacheFile = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            . '/gdrive_img_cache/'
            . sha1($fileId . '|' . $md5 . '|40|80|webp')
            . '.webp';

        $history = [];
        $service = $this->getServiceWithMockResponses([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => $fileId,
                'name' => 'sample.png',
                'mimeType' => 'image/png',
                'size' => (string) strlen($pngBytes),
                'md5Checksum' => $md5,
            ])),
            new Response(200, ['Content-Type' => 'image/png'], $pngBytes),
        ], $history);

        try {
            ob_start();
            $service->serveOptimizedImage($fileId, 40, 80, 'webp');
            $webpOutput = ob_get_clean();

            $this->assertNotEmpty($webpOutput);
            $this->assertFileExists($cacheFile);
            $resized = @imagecreatefromstring($webpOutput);
            $this->assertNotFalse($resized);
            $this->assertSame(40, imagesx($resized));
            $this->assertSame(20, imagesy($resized));
            imagedestroy($resized);

            // Second call should hit disk cache without another media fetch
            ob_start();
            $service->serveOptimizedImage($fileId, 40, 80, 'webp');
            $cachedOutput = ob_get_clean();

            $this->assertSame($webpOutput, $cachedOutput);
            $this->assertCount(2, $history);
        } finally {
            if (file_exists($cacheFile)) {
                unlink($cacheFile);
            }
        }
    }

    public function testSetSharedDriveConfiguresListAndMutationQueries(): void
    {
        $history = [];
        $service = $this->getServiceWithMockResponses([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'files' => [['id' => 'f1', 'name' => 'doc.txt']],
                'nextPageToken' => null,
            ])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'f1',
                'name' => 'doc.txt',
            ])),
            new Response(204),
        ], $history);

        $this->assertTrue($service->isSupportsAllDrives());
        $this->assertNull($service->getSharedDriveId());

        $ret = $service->setSharedDrive('0ADrive123', true);
        $this->assertSame($service, $ret);
        $this->assertTrue($service->isSupportsAllDrives());
        $this->assertSame('0ADrive123', $service->getSharedDriveId());

        $searchRes = $service->searchFiles('doc');
        $this->assertCount(1, $searchRes['files']);
        $searchQuery = $history[0]['request']->getUri()->getQuery();
        $this->assertStringContainsString('supportsAllDrives=true', $searchQuery);
        $this->assertStringContainsString('includeItemsFromAllDrives=true', $searchQuery);
        $this->assertStringContainsString('driveId=0ADrive123', $searchQuery);
        $this->assertStringContainsString('corpora=drive', $searchQuery);

        $service->setSharedDrive(null, false);
        $this->assertFalse($service->isSupportsAllDrives());
        $this->assertNull($service->getSharedDriveId());

        $service->renameFile('f1', 'renamed.txt');
        $renameQuery = $history[1]['request']->getUri()->getQuery();
        $this->assertStringContainsString('supportsAllDrives=false', $renameQuery);

        $service->deleteFile('f1');
        $deleteQuery = $history[2]['request']->getUri()->getQuery();
        $this->assertStringContainsString('supportsAllDrives=false', $deleteQuery);
    }

    public function testServeZipStreamsValidZipArchive(): void
    {
        if (!class_exists('ZipArchive')) {
            $this->markTestSkipped('ZipArchive extension is not available.');
        }

        $history = [];
        $service = $this->getServiceWithMockResponses([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'z1',
                'name' => 'alpha.txt',
                'mimeType' => 'text/plain',
            ])),
            new Response(200, ['Content-Type' => 'text/plain'], 'ALPHA'),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'z2',
                'name' => 'beta.txt',
                'mimeType' => 'text/plain',
            ])),
            new Response(200, ['Content-Type' => 'text/plain'], 'BETA'),
        ], $history);

        ob_start();
        $service->serveZip(['z1', 'z2'], 'bundle.zip');
        $zipBytes = ob_get_clean();

        $this->assertNotEmpty($zipBytes);
        $tmpZip = tempnam(sys_get_temp_dir(), 'serve_zip_') . '.zip';
        file_put_contents($tmpZip, $zipBytes);

        try {
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($tmpZip) === true);
            $this->assertSame('ALPHA', $zip->getFromName('alpha.txt'));
            $this->assertSame('BETA', $zip->getFromName('beta.txt'));
            $zip->close();
        } finally {
            if (file_exists($tmpZip)) {
                unlink($tmpZip);
            }
        }
    }

    public function testSetImageCacheDirAndEtagNotModified(): void
    {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagewebp')) {
            $this->markTestSkipped('GD with WebP support is not available.');
        }

        $im = imagecreatetruecolor(60, 30);
        ob_start();
        imagepng($im);
        $pngBytes = ob_get_clean();
        imagedestroy($im);

        $fileId = 'img_custom_' . uniqid();
        $md5 = md5($pngBytes);
        $customDir = sys_get_temp_dir() . '/gdrive_custom_cache_' . uniqid();
        $expectedCacheFile = $customDir . '/' . sha1($fileId . '|' . $md5 . '|30|75|webp') . '.webp';

        $history = [];
        $service = $this->getServiceWithMockResponses([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => $fileId,
                'name' => 'custom.png',
                'mimeType' => 'image/png',
                'size' => (string) strlen($pngBytes),
                'md5Checksum' => $md5,
            ])),
            new Response(200, ['Content-Type' => 'image/png'], $pngBytes),
        ], $history);

        $service->setImageCacheDir($customDir);

        $prevIfNoneMatch = $_SERVER['HTTP_IF_NONE_MATCH'] ?? null;
        try {
            ob_start();
            $service->serveOptimizedImage($fileId, 30, 75, 'webp');
            $firstOut = ob_get_clean();

            $this->assertNotEmpty($firstOut);
            $this->assertFileExists($expectedCacheFile);
            $this->assertCount(2, $history);

            // Second call hits custom cache directory
            ob_start();
            $service->serveOptimizedImage($fileId, 30, 75, 'webp');
            $secondOut = ob_get_clean();

            $this->assertSame($firstOut, $secondOut);
            $this->assertCount(2, $history);

            // Matching ETag returns empty body (304 Not Modified) without API calls
            $_SERVER['HTTP_IF_NONE_MATCH'] = '"' . md5("{$fileId}:30:75:webp:") . '"';
            ob_start();
            $service->serveOptimizedImage($fileId, 30, 75, 'webp');
            $notModifiedOut = ob_get_clean();

            $this->assertSame('', $notModifiedOut);
            $this->assertCount(2, $history);
        } finally {
            if ($prevIfNoneMatch === null) {
                unset($_SERVER['HTTP_IF_NONE_MATCH']);
            } else {
                $_SERVER['HTTP_IF_NONE_MATCH'] = $prevIfNoneMatch;
            }
            if (file_exists($expectedCacheFile)) {
                unlink($expectedCacheFile);
            }
            if (is_dir($customDir)) {
                @rmdir($customDir);
            }
        }
    }

    public function testWatchFileWatchChangesAndStopChannel(): void
    {
        $history = [];
        $service = $this->getServiceWithMockResponses([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'chan-1',
                'resourceId' => 'res-1',
                'resourceUri' => 'https://www.googleapis.com/drive/v3/files/file1',
                'expiration' => '1800000000000',
                'token' => 'secret-tok',
            ])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'startPageToken' => '42',
            ])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'chan-2',
                'resourceId' => 'res-2',
                'resourceUri' => 'https://www.googleapis.com/drive/v3/changes',
                'expiration' => '1800000000000',
            ])),
            new Response(204),
        ], $history);

        $fileChannel = $service->watchFile('file1', 'https://example.com/webhook', 'chan-1', 'secret-tok', 1800000000000);
        $this->assertSame('chan-1', $fileChannel['id']);
        $this->assertSame('res-1', $fileChannel['resourceId']);
        $this->assertSame('secret-tok', $fileChannel['token']);

        $watchReqBody = json_decode((string) $history[0]['request']->getBody(), true);
        $this->assertSame('web_hook', $watchReqBody['type']);
        $this->assertSame('https://example.com/webhook', $watchReqBody['address']);
        $this->assertSame('chan-1', $watchReqBody['id']);

        $changesChannel = $service->watchChanges('https://example.com/changes', null, 'chan-2');
        $this->assertSame('chan-2', $changesChannel['id']);
        $this->assertSame('res-2', $changesChannel['resourceId']);
        $this->assertSame('42', $changesChannel['pageToken']);

        $service->stopChannel('chan-1', 'res-1');
        $stopReqBody = json_decode((string) $history[3]['request']->getBody(), true);
        $this->assertSame('chan-1', $stopReqBody['id']);
        $this->assertSame('res-1', $stopReqBody['resourceId']);
        $this->assertCount(4, $history);
    }

    public function testCliHelpExitsZero(): void
    {
        $binPath = __DIR__ . '/../bin/open-gdrive';
        $this->assertFileExists($binPath);

        $output = [];
        $exitCode = 1;
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($binPath) . ' --help', $output, $exitCode);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('open-gdrive', implode("\n", $output));
    }

    public function testCreateResumableUploadSessionSuccessAndError(): void
    {
        $history = [];
        $sessionUri = 'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&upload_id=abc123';
        $service = $this->getServiceWithMockResponses([
            // 1. getOrCreateFolderPath('Uploads') -> listFiles
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'files' => [['id' => 'folder_up_1', 'name' => 'Uploads']],
            ])),
            // 2. POST resumable session -> 200 with Location
            new Response(200, ['Location' => $sessionUri]),
            // 3. POST resumable session -> 403 error
            new Response(403, [], 'Forbidden'),
        ], $history);

        $result = $service->createResumableUploadSession('video.mp4', 'Uploads', 'video/mp4', 'https://app.example.com');
        $this->assertSame($sessionUri, $result);

        $req = $history[1]['request'];
        $this->assertSame('POST', $req->getMethod());
        $this->assertStringContainsString('uploadType=resumable', (string) $req->getUri());
        $this->assertStringContainsString('supportsAllDrives=true', (string) $req->getUri());
        $this->assertSame('video/mp4', $req->getHeaderLine('X-Upload-Content-Type'));
        $this->assertSame('https://app.example.com', $req->getHeaderLine('Origin'));

        $body = json_decode((string) $req->getBody(), true);
        $this->assertSame('video.mp4', $body['name']);
        $this->assertSame(['folder_up_1'], $body['parents']);
        $this->assertSame('video/mp4', $body['mimeType']);

        $this->expectException(\Exception::class);
        $service->createResumableUploadSession('fail.mp4', 'Uploads', 'video/mp4');
    }

    public function testServeOptimizedImageWithWatermarkAndEtag(): void
    {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagewebp')) {
            $this->markTestSkipped('GD with WebP support is not available.');
        }

        $im = imagecreatetruecolor(120, 60);
        ob_start();
        imagepng($im);
        $pngBytes = ob_get_clean();
        imagedestroy($im);

        $fileId = 'img_wm_' . uniqid();
        $md5 = md5($pngBytes);
        $watermark = 'CONFIDENTIAL';
        $customDir = sys_get_temp_dir() . '/gdrive_wm_cache_' . uniqid();
        $expectedCacheFile = $customDir . '/' . sha1($fileId . '|' . $md5 . '|80|80|webp|' . $watermark) . '.webp';

        $history = [];
        $service = $this->getServiceWithMockResponses([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => $fileId,
                'name' => 'wm.png',
                'mimeType' => 'image/png',
                'size' => (string) strlen($pngBytes),
                'md5Checksum' => $md5,
            ])),
            new Response(200, ['Content-Type' => 'image/png'], $pngBytes),
        ], $history);

        $service->setImageCacheDir($customDir);

        $prevIfNoneMatch = $_SERVER['HTTP_IF_NONE_MATCH'] ?? null;
        try {
            ob_start();
            $service->serveOptimizedImage($fileId, 80, 80, 'webp', $watermark);
            $out = ob_get_clean();

            $this->assertNotEmpty($out);
            $this->assertFileExists($expectedCacheFile);
            $this->assertCount(2, $history);

            $_SERVER['HTTP_IF_NONE_MATCH'] = '"' . md5("{$fileId}:80:80:webp:{$watermark}") . '"';
            ob_start();
            $service->serveOptimizedImage($fileId, 80, 80, 'webp', $watermark);
            $notModified = ob_get_clean();

            $this->assertSame('', $notModified);
            $this->assertCount(2, $history);
        } finally {
            if ($prevIfNoneMatch === null) {
                unset($_SERVER['HTTP_IF_NONE_MATCH']);
            } else {
                $_SERVER['HTTP_IF_NONE_MATCH'] = $prevIfNoneMatch;
            }
            if (file_exists($expectedCacheFile)) {
                unlink($expectedCacheFile);
            }
            if (is_dir($customDir)) {
                @rmdir($customDir);
            }
        }
    }

    public function testShareWithEmailListPermissionsAndRevokePermission(): void
    {
        $history = [];
        $service = $this->getServiceWithMockResponses([
            // 1. shareWithEmail -> permissions.create
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'perm_1',
                'type' => 'user',
                'role' => 'writer',
                'emailAddress' => 'alice@example.com',
            ])),
            // 2. listPermissions -> permissions.list
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'permissions' => [
                    ['id' => 'perm_1', 'type' => 'user', 'role' => 'writer', 'emailAddress' => 'alice@example.com', 'displayName' => 'Alice'],
                ],
            ])),
            // 3. revokePermission -> permissions.delete
            new Response(204),
        ], $history);

        $perm = $service->shareWithEmail('file_123', 'alice@example.com', 'writer', true);
        $this->assertSame('perm_1', $perm->getId());
        $this->assertSame('writer', $perm->getRole());
        $createQuery = $history[0]['request']->getUri()->getQuery();
        $this->assertStringContainsString('supportsAllDrives=true', $createQuery);
        $this->assertStringContainsString('sendNotificationEmail=true', $createQuery);

        $perms = $service->listPermissions('file_123');
        $this->assertCount(1, $perms);
        $this->assertSame('alice@example.com', $perms[0]->getEmailAddress());
        $listQuery = $history[1]['request']->getUri()->getQuery();
        $this->assertStringContainsString('supportsAllDrives=true', $listQuery);

        $service->revokePermission('file_123', 'perm_1');
        $this->assertSame('DELETE', $history[2]['request']->getMethod());
        $this->assertStringContainsString('supportsAllDrives=true', $history[2]['request']->getUri()->getQuery());

        $this->expectException(\Exception::class);
        $service->shareWithEmail('file_123', 'bob@example.com', 'owner');
    }

    public function testCheckHealthConnectedAndDisconnected(): void
    {
        $credentials = tempnam(sys_get_temp_dir(), 'gdrive_health_creds');
        file_put_contents($credentials, json_encode([
            'installed' => [
                'client_id' => 'test-client-id',
                'client_secret' => 'test-client-secret',
                'redirect_uris' => ['urn:ietf:wg:oauth:2.0:oob'],
            ],
        ]));
        $token = tempnam(sys_get_temp_dir(), 'gdrive_health_token');
        file_put_contents($token, json_encode([
            'access_token' => 'ya29.test-access-token',
            'refresh_token' => '1//test-refresh-token',
            'expires_in' => 3600,
            'created' => time(),
        ]));

        try {
            $history = [];
            $connectedService = new GoogleDriveService($credentials, $token, 'my-secret');
            $connectedService->getClient()->setAccessToken([
                'access_token' => 'ya29.test-access-token',
                'expires_in' => 3600,
                'created' => time(),
            ]);
            $mock = new MockHandler([
                new Response(200, ['Content-Type' => 'application/json'], json_encode([
                    'storageQuota' => ['limit' => '1000', 'usage' => '100', 'usageInDrive' => '100'],
                ])),
            ]);
            $stack = HandlerStack::create($mock);
            $stack->push(Middleware::history($history));
            $connectedService->getClient()->setHttpClient(new GuzzleClient(['handler' => $stack]));

            $healthOk = $connectedService->checkHealth();
            $this->assertTrue($healthOk['credentials_exists']);
            $this->assertSame('oauth2', $healthOk['auth_mode']);
            $this->assertTrue($healthOk['token_exists']);
            $this->assertTrue($healthOk['drive_connected']);
            $this->assertTrue($healthOk['signing_secret_configured']);
            $this->assertIsBool($healthOk['ffmpeg_available']);
            $this->assertContains($healthOk['image_driver'], ['gd', 'imagick', 'none']);
            $this->assertSame([], $healthOk['errors']);

            // Disconnected (Drive API returns 500) must not throw
            $failingHistory = [];
            $failingService = $this->getServiceWithMockResponses([
                new Response(500, ['Content-Type' => 'application/json'], json_encode(['error' => ['message' => 'Backend Error']])),
            ], $failingHistory);

            $healthFail = $failingService->checkHealth();
            $this->assertFalse($healthFail['drive_connected']);
            $this->assertNotEmpty($healthFail['errors']);
        } finally {
            @unlink($credentials);
            @unlink($token);
        }
    }

    public function testEnsureWebCompatibleVideoMp4AndNonVideoSkip(): void
    {
        $txtFile = tempnam(sys_get_temp_dir(), 'gdrive_txt_') . '.txt';
        file_put_contents($txtFile, 'not a video');
        try {
            $this->assertSame($txtFile, GoogleDriveService::ensureWebCompatibleVideo($txtFile, 'mp4'));
        } finally {
            @unlink($txtFile);
        }

        $ffmpeg = trim((string) @shell_exec('command -v ffmpeg'));
        $ffprobe = trim((string) @shell_exec('command -v ffprobe'));
        if ($ffmpeg === '' || $ffprobe === '') {
            $this->markTestSkipped('ffmpeg/ffprobe not available for MP4 transcode test.');
        }

        $webmInput = sys_get_temp_dir() . '/gdrive_test_src_' . uniqid() . '.webm';
        $genCmd = $ffmpeg . ' -y -f lavfi -i color=c=blue:s=64x64:d=0.4 -c:v libvpx ' . escapeshellarg($webmInput) . ' 2>/dev/null';
        @exec($genCmd, $genOut, $genCode);
        if ($genCode !== 0 || !file_exists($webmInput)) {
            $this->markTestSkipped('Unable to generate synthetic WebM video with ffmpeg.');
        }

        $mp4Out = null;
        try {
            $mp4Out = GoogleDriveService::ensureWebCompatibleVideo($webmInput, 'mp4');
            $this->assertNotSame($webmInput, $mp4Out);
            $this->assertStringEndsWith('.mp4', $mp4Out);
            $this->assertFileExists($mp4Out);

            $codec = strtolower(trim((string) @shell_exec(
                $ffprobe . ' -v error -select_streams v:0 -show_entries stream=codec_name -of default=noprint_wrappers=1:nokey=1 '
                . escapeshellarg($mp4Out) . ' 2>/dev/null'
            )));
            $this->assertSame('h264', $codec);

            // Calling again on H.264 .mp4 should skip transcoding and return same path
            $this->assertSame($mp4Out, GoogleDriveService::ensureWebCompatibleVideo($mp4Out, 'mp4'));
        } finally {
            @unlink($webmInput);
            if ($mp4Out !== null && $mp4Out !== $webmInput && file_exists($mp4Out)) {
                @unlink($mp4Out);
            }
        }
    }

    private function getServiceWithMockResponses(array $responses, array &$history): GoogleDriveService
    {
        $service = $this->getServiceWithoutAuth();
        $service->getClient()->setAccessToken([
            'access_token' => 'ya29.test-access-token',
            'expires_in' => 3600,
            'created' => time(),
        ]);
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $guzzle = new GuzzleClient(['handler' => $stack]);
        $service->getClient()->setHttpClient($guzzle);

        return $service;
    }

    private function getServiceWithoutAuth(): GoogleDriveService
    {
        $credentials = tempnam(sys_get_temp_dir(), 'gdrive_creds');
        file_put_contents($credentials, json_encode([
            'installed' => [
                'client_id' => 'test-client-id',
                'client_secret' => 'test-client-secret',
                'redirect_uris' => ['urn:ietf:wg:oauth:2.0:oob'],
            ],
        ]));

        $token = tempnam(sys_get_temp_dir(), 'gdrive_token');
        file_put_contents($token, json_encode([
            'access_token' => 'ya29.test-access-token',
            'refresh_token' => '1//test-refresh-token',
            'expires_in' => 3600,
            'created' => time(),
        ]));

        $service = new GoogleDriveService($credentials, $token);

        unlink($credentials);
        unlink($token);

        return $service;
    }
}
