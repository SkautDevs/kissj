<?php

declare(strict_types=1);

namespace kissj\FileHandler;

use kissj\Application\ImageUtils;
use kissj\Authorization\Refusal;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Slim\Psr7\UploadedFile;

readonly class UploadFileHandler
{
    private const array ALLOWED_CONTENT_TYPES = [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/gif',
    ];

    public function __construct(
        private LoggerInterface $logger,
    ) {
    }

    public function resolveUploadedFile(Request $request, string $slug): ResolvedUploads
    {
        $uploadedFile = $request->getUploadedFiles()[$slug] ?? null;
        $candidates = $uploadedFile instanceof UploadedFile ? [$uploadedFile] : [];

        return $this->resolve($candidates, $slug, false);
    }

    public function resolveUploadedImages(Request $request, string $slug): ResolvedUploads
    {
        $uploaded = $request->getUploadedFiles()[$slug] ?? [];
        $candidates = $uploaded instanceof UploadedFile ? [$uploaded] : $uploaded;
        if (is_array($candidates) === false) {
            return new ResolvedUploads([], []);
        }

        return $this->resolve(
            array_values(array_filter($candidates, fn (mixed $candidate): bool => $candidate instanceof UploadedFile)),
            $slug,
            true,
        );
    }

    /**
     * @param list<UploadedFile> $candidates
     */
    private function resolve(array $candidates, string $slug, bool $imagesOnly): ResolvedUploads
    {
        $files = [];
        $notices = [];
        foreach ($candidates as $candidate) {
            if ($candidate->getError() === UPLOAD_ERR_NO_FILE) {
                continue;
            }

            $reason = $this->findRefusal($candidate, $slug, $imagesOnly);
            if ($reason === null) {
                $files[] = $candidate;
            } else {
                $notices[] = new Refusal($reason, ['%name%' => $candidate->getClientFilename() ?? '']);
            }
        }

        return new ResolvedUploads($files, $notices);
    }

    private function findRefusal(UploadedFile $uploadedFile, string $slug, bool $imagesOnly): ?UploadRefusal
    {
        $errorNum = $uploadedFile->getError();

        switch ($errorNum) {
            case UPLOAD_ERR_OK:
                $fileSize = $uploadedFile->getSize();
                if ($fileSize === null) {
                    throw new \RuntimeException('Uploaded file size is null.');
                }
                if ($fileSize > 10_000_000) { // 10MB
                    return UploadRefusal::TooBig;
                }

                $contentType = $uploadedFile->getClientMediaType();
                if ($contentType === null || in_array($contentType, self::ALLOWED_CONTENT_TYPES, true) === false) {
                    return UploadRefusal::InvalidType;
                }

                if ($imagesOnly && $this->isSupportedRasterImage($uploadedFile) === false) {
                    return UploadRefusal::InvalidType;
                }

                return null;
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                return UploadRefusal::TooBig;
            default:
                $this->logger->warning('Unexpected file upload error', ['error' => $errorNum, 'slug' => $slug]);

                return UploadRefusal::General;
        }
    }

    private function isSupportedRasterImage(UploadedFile $uploadedFile): bool
    {
        $stream = $uploadedFile->getStream();
        $isSupportedImage = ImageUtils::isSupportedRasterImage((string)$stream);
        $stream->rewind();

        return $isSupportedImage;
    }
}
