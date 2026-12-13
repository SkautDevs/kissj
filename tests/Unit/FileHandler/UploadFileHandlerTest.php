<?php

declare(strict_types=1);

namespace Tests\Unit\FileHandler;

use kissj\FileHandler\ResolvedUploads;
use kissj\FileHandler\UploadFileHandler;
use LogicException;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Slim\Psr7\Stream;
use Slim\Psr7\UploadedFile;

class UploadFileHandlerTest extends TestCase
{
    private UploadFileHandler $handler;

    protected function setUp(): void
    {
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('warning')->byDefault();
        $this->handler = new UploadFileHandler($logger);
    }

    protected function tearDown(): void
    {
        Mockery::close();
    }

    public function testMissingUploadFileKeyGivesNoFileAndNoNotice(): void
    {
        $result = $this->handler->resolveUploadedFile($this->requestWith([]), 'uploadFile');

        $this->assertNothingResolved($result);
    }

    public function testNonUploadedFileInstanceGivesNoFileAndNoNotice(): void
    {
        $request = $this->requestWith(['uploadFile' => 'not-an-uploaded-file']);

        $this->assertNothingResolved($this->handler->resolveUploadedFile($request, 'uploadFile'));
    }

    public function testSuccessfulUploadReturnsFile(): void
    {
        $uploadedFile = $this->fileOf(5_000_000, 'application/pdf');

        $result = $this->resolveFile($uploadedFile);

        self::assertSame([$uploadedFile], $result->files);
        self::assertSame([], $result->notices);
    }

    public function testFileExceeding10MbGivesTooBigNoticeNamingTheFile(): void
    {
        $uploadedFile = $this->fileOf(10_000_001, 'application/pdf', 'big.pdf');

        $result = $this->resolveFile($uploadedFile);

        $this->assertSingleNotice($result, 'tooBig', 'big.pdf');
    }

    public function testFileExactly10MbReturnsFile(): void
    {
        $uploadedFile = $this->fileOf(10_000_000, 'application/pdf');

        $result = $this->resolveFile($uploadedFile);

        self::assertSame([$uploadedFile], $result->files);
        self::assertSame([], $result->notices);
    }

    public function testNullFileSizeThrowsException(): void
    {
        $uploadedFile = Mockery::mock(UploadedFile::class);
        $uploadedFile->allows('getError')->andReturns(UPLOAD_ERR_OK);
        $uploadedFile->allows('getSize')->andReturns(null);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Uploaded file size is null.');

        $this->resolveFile($uploadedFile);
    }

    public function testUploadErrIniSizeGivesTooBigNotice(): void
    {
        $uploadedFile = Mockery::mock(UploadedFile::class);
        $uploadedFile->allows('getError')->andReturns(UPLOAD_ERR_INI_SIZE);
        $uploadedFile->allows('getClientFilename')->andReturns('huge.pdf');

        $result = $this->resolveFile($uploadedFile);

        $this->assertSingleNotice($result, 'tooBig', 'huge.pdf');
    }

    public function testUploadErrFormSizeGivesTooBigNotice(): void
    {
        $uploadedFile = Mockery::mock(UploadedFile::class);
        $uploadedFile->allows('getError')->andReturns(UPLOAD_ERR_FORM_SIZE);
        $uploadedFile->allows('getClientFilename')->andReturns('huge.pdf');

        $result = $this->resolveFile($uploadedFile);

        $this->assertSingleNotice($result, 'tooBig', 'huge.pdf');
    }

    public function testOtherUploadErrorGivesGeneralNoticeAndLogsIt(): void
    {
        $uploadedFile = Mockery::mock(UploadedFile::class);
        $uploadedFile->allows('getError')->andReturns(UPLOAD_ERR_PARTIAL);
        $uploadedFile->allows('getClientFilename')->andReturns('half.pdf');
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('warning')
            ->once()
            ->with('Unexpected file upload error', ['error' => UPLOAD_ERR_PARTIAL, 'slug' => 'uploadFile']);

        $result = (new UploadFileHandler($logger))
            ->resolveUploadedFile($this->requestWith(['uploadFile' => $uploadedFile]), 'uploadFile');

        $this->assertSingleNotice($result, 'general', 'half.pdf');
    }

    public function testNoFileUploadErrorGivesNoFileAndNoNotice(): void
    {
        $uploadedFile = Mockery::mock(UploadedFile::class);
        $uploadedFile->allows('getError')->andReturns(UPLOAD_ERR_NO_FILE);

        $result = $this->resolveFile($uploadedFile);

        $this->assertNothingResolved($result);
    }

    public function testDisallowedContentTypeGivesInvalidTypeNotice(): void
    {
        $uploadedFile = $this->fileOf(5_000_000, 'application/x-executable', 'virus.exe');

        $result = $this->resolveFile($uploadedFile);

        $this->assertSingleNotice($result, 'invalidType', 'virus.exe');
    }

    public function testNullContentTypeGivesInvalidTypeNotice(): void
    {
        $uploadedFile = $this->fileOf(5_000_000, null, 'unknown.bin');

        $result = $this->resolveFile($uploadedFile);

        $this->assertSingleNotice($result, 'invalidType', 'unknown.bin');
    }

    public function testFileWithoutClientFilenameGivesNoticeWithEmptyName(): void
    {
        $uploadedFile = $this->fileOf(10_000_001, 'application/pdf', null);

        $result = $this->resolveFile($uploadedFile);

        $this->assertSingleNotice($result, 'tooBig', '');
    }

    public function testPngContentTypeIsAllowed(): void
    {
        $uploadedFile = $this->fileOf(5_000_000, 'image/png');

        $result = $this->resolveFile($uploadedFile);

        self::assertSame([$uploadedFile], $result->files);
    }

    public function testJpegContentTypeIsAllowed(): void
    {
        $uploadedFile = $this->fileOf(5_000_000, 'image/jpeg');

        $result = $this->resolveFile($uploadedFile);

        self::assertSame([$uploadedFile], $result->files);
    }

    public function testResolveByCustomKeyReturnsFile(): void
    {
        $uploadedFile = $this->fileOf(5_000_000, 'application/pdf');

        $request = $this->requestWith(['parentalConsent' => $uploadedFile]);
        $result = $this->handler->resolveUploadedFile($request, 'parentalConsent');

        self::assertSame([$uploadedFile], $result->files);
    }

    public function testResolveByCustomKeyMissingGivesNoFileAndNoNotice(): void
    {
        $result = $this->handler->resolveUploadedFile($this->requestWith([]), 'parentalConsent');

        $this->assertNothingResolved($result);
    }

    public function testResolveUploadedImagesAcceptsRealPngBytesAndRewindsStream(): void
    {
        $stream = $this->streamWith($this->pngBytes());
        $uploadedFile = $this->imageUploadWithStream($stream);

        $result = $this->handler->resolveUploadedImages($this->requestWith(['image' => $uploadedFile]), 'image');

        self::assertSame([$uploadedFile], $result->files);
        self::assertSame([], $result->notices);
        self::assertSame(0, $stream->tell());
    }

    public function testResolveUploadedImagesRefusesHtmlDisguisedAsPng(): void
    {
        $uploadedFile = $this->imageUploadWithStream($this->streamWith('<html><script>alert(1)</script></html>'));

        $result = $this->handler->resolveUploadedImages($this->requestWith(['image' => $uploadedFile]), 'image');

        $this->assertSingleNotice($result, 'invalidType', 'photo.png');
    }

    public function testMultipleImagesAreResolvedInOrder(): void
    {
        $first = $this->imageUploadWithStream($this->streamWith($this->pngBytes()));
        $second = $this->imageUploadWithStream($this->streamWith($this->pngBytes()));

        $result = $this->handler->resolveUploadedImages($this->requestWith(['images' => [$first, $second]]), 'images');

        self::assertSame([$first, $second], $result->files);
        self::assertSame([], $result->notices);
    }

    public function testSingleImageUnderTheKeyIsResolvedAsList(): void
    {
        $uploadedFile = $this->imageUploadWithStream($this->streamWith($this->pngBytes()));

        $result = $this->handler->resolveUploadedImages($this->requestWith(['images' => $uploadedFile]), 'images');

        self::assertSame([$uploadedFile], $result->files);
    }

    public function testNoFileChosenGivesNothingResolved(): void
    {
        $noFile = Mockery::mock(UploadedFile::class);
        $noFile->allows('getError')->andReturns(UPLOAD_ERR_NO_FILE);

        $this->assertNothingResolved(
            $this->handler->resolveUploadedImages($this->requestWith(['images' => [$noFile]]), 'images'),
        );
        $this->assertNothingResolved($this->handler->resolveUploadedImages($this->requestWith([]), 'images'));
    }

    public function testInvalidImageIsDroppedWithNoticeAndOthersKept(): void
    {
        $disguisedText = $this->imageUploadWithStream($this->streamWith('just some text, not a picture'));
        $valid = $this->imageUploadWithStream($this->streamWith($this->pngBytes()));

        $result = $this->handler->resolveUploadedImages(
            $this->requestWith(['images' => [$disguisedText, $valid]]),
            'images',
        );

        self::assertSame([$valid], $result->files);
        self::assertCount(1, $result->notices);
        self::assertSame('invalidType', $result->notices[0]->reason->code());
    }

    /**
     * @param array<string, mixed> $uploadedFiles
     */
    private function requestWith(array $uploadedFiles): Request&MockInterface
    {
        $request = Mockery::mock(Request::class);
        $request->allows('getUploadedFiles')->andReturns($uploadedFiles);

        return $request;
    }

    private function fileOf(
        int $size,
        ?string $contentType,
        ?string $clientName = 'file.pdf',
    ): UploadedFile&MockInterface {
        $uploadedFile = Mockery::mock(UploadedFile::class);
        $uploadedFile->allows('getError')->andReturns(UPLOAD_ERR_OK);
        $uploadedFile->allows('getSize')->andReturns($size);
        $uploadedFile->allows('getClientMediaType')->andReturns($contentType);
        $uploadedFile->allows('getClientFilename')->andReturns($clientName);

        return $uploadedFile;
    }

    private function resolveFile(UploadedFile $uploadedFile): ResolvedUploads
    {
        return $this->handler->resolveUploadedFile($this->requestWith(['uploadFile' => $uploadedFile]), 'uploadFile');
    }

    private function assertNothingResolved(ResolvedUploads $result): void
    {
        self::assertSame([], $result->files);
        self::assertSame([], $result->notices);
    }

    private function assertSingleNotice(ResolvedUploads $result, string $code, string $name): void
    {
        self::assertSame([], $result->files);
        self::assertCount(1, $result->notices);
        self::assertSame($code, $result->notices[0]->reason->code());
        self::assertSame(['%name%' => $name], $result->notices[0]->translationParams);
    }

    private function imageUploadWithStream(Stream $stream): UploadedFile&MockInterface
    {
        $uploadedFile = $this->fileOf((int)$stream->getSize(), 'image/png', 'photo.png');
        $uploadedFile->allows('getStream')->andReturns($stream);

        return $uploadedFile;
    }

    private function streamWith(string $contents): Stream
    {
        $resource = fopen('php://temp', 'rb+');
        if ($resource === false) {
            throw new LogicException('cannot open php://temp');
        }
        fwrite($resource, $contents);
        rewind($resource);

        return new Stream($resource);
    }

    private function pngBytes(): string
    {
        $image = imagecreatetruecolor(1, 1);
        if ($image === false) {
            throw new LogicException('cannot create image');
        }
        ob_start();
        imagepng($image);

        return (string)ob_get_clean();
    }
}
