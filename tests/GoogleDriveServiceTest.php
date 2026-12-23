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
