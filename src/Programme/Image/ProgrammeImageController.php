<?php

declare(strict_types=1);

namespace kissj\Programme\Image;

use kissj\AbstractController;
use kissj\Application\DateTimeUtils;
use kissj\FileHandler\File;
use OpenApi\Spec as OA;
use Psr\Http\Message\ResponseInterface as Response;

class ProgrammeImageController extends AbstractController
{
    public function __construct(
        private readonly ProgrammeImageRepository $programmeImageRepository,
        private readonly ProgrammeImageService $programmeImageService,
    ) {
    }

    #[OA\Operation\Get(
        path: '/v3/programme/image/{filename}',
        operationId: 'programme-api-image',
        summary: 'Gets the full image of a programme.',
        description: 'Use the URL from the images of a programme. The random filename is the only credential,'
            . ' a found image may be cached for good.',
        tags: ['event'],
        parameters: [
            new OA\Parameter\Path(
                name: 'filename',
                description: 'Filename of the image, taken from the url of a programme image.',
                schema: new OA\Schema(type: 'string', pattern: '^[a-f0-9]{32}$'),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The image with the content type stored at its upload. Images uploaded since programmes'
                    . ' have several images are WebP or JPEG. An older original keeps the type its upload stored:'
                    . ' usually JPEG, PNG or GIF, but that upload did not always check the type, so any other type is'
                    . ' possible.',
                content: [
                    new OA\MediaType(
                        mediaType: 'image/webp',
                        schema: new OA\Schema(type: 'string', contentMediaType: 'image/webp'),
                    ),
                    new OA\MediaType(
                        mediaType: 'image/jpeg',
                        schema: new OA\Schema(type: 'string', contentMediaType: 'image/jpeg'),
                    ),
                    new OA\MediaType(
                        mediaType: 'image/png',
                        schema: new OA\Schema(type: 'string', contentMediaType: 'image/png'),
                    ),
                    new OA\MediaType(
                        mediaType: 'image/gif',
                        schema: new OA\Schema(type: 'string', contentMediaType: 'image/gif'),
                    ),
                    new OA\MediaType(mediaType: '*/*', schema: new OA\Schema(type: 'string')),
                ],
            ),
            new OA\Response(
                response: 404,
                description: 'No image of a programme that is not deleted, of an event with eventApp, has this'
                    . ' filename, or its file cannot be read. The body is empty.',
            ),
        ],
        security: [],
    )]
    public function full(Response $response, string $filename): Response
    {
        $image = $this->programmeImageRepository->findServableByFilename($filename, DateTimeUtils::getDateTime());
        $file = $image === null ? null : $this->programmeImageService->openFull($image);

        return $file === null ? $response->withStatus(404) : $this->withImageHeaders($response, $file);
    }

    #[OA\Operation\Get(
        path: '/v3/programme/image/{filename}/thumb',
        operationId: 'programme-api-image-thumb',
        summary: 'Gets the thumbnail of an image of a programme, a square of 256 pixels.',
        description: 'Use the URL from the images of a programme. The random filename is the only credential,'
            . ' a found thumbnail may be cached for good.',
        tags: ['event'],
        parameters: [
            new OA\Parameter\Path(
                name: 'filename',
                description: 'Filename of the full image, taken from the thumbUrl of a programme image.',
                schema: new OA\Schema(type: 'string', pattern: '^[a-f0-9]{32}$'),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The thumbnail, WebP or JPEG.',
                content: [
                    new OA\MediaType(
                        mediaType: 'image/webp',
                        schema: new OA\Schema(type: 'string', contentMediaType: 'image/webp'),
                    ),
                    new OA\MediaType(
                        mediaType: 'image/jpeg',
                        schema: new OA\Schema(type: 'string', contentMediaType: 'image/jpeg'),
                    ),
                ],
            ),
            new OA\Response(
                response: 404,
                description: 'No image of a programme that is not deleted, of an event with eventApp, has this'
                    . ' filename, or no thumbnail can be made from it. The body is empty. When the image exists'
                    . ' but has no thumbnail, the answer may be cached for an hour.',
            ),
        ],
        security: [],
    )]
    public function thumb(Response $response, string $filename): Response
    {
        $image = $this->programmeImageRepository->findServableByFilename($filename, DateTimeUtils::getDateTime());
        if ($image === null) {
            return $response->withStatus(404);
        }

        $file = $this->programmeImageService->openThumb($image);
        if ($file === null) {
            // an over-cap, undecodable or missing original: without a cache every request would read it again
            return $response->withStatus(404)->withHeader('Cache-Control', 'public, max-age=3600');
        }

        return $this->withImageHeaders($response, $file);
    }

    /**
     * Images change only under new names, so any cache may keep them for good. No credentials are allowed:
     * the random filename is the only capability.
     */
    private function withImageHeaders(Response $response, File $file): Response
    {
        return $this->withUntrustedFileSecurityHeaders($response)
            ->withHeader('Content-Type', $file->mimeContentType)
            ->withHeader('Cache-Control', 'public, max-age=31536000, immutable')
            ->withHeader('Access-Control-Allow-Origin', '*')
            ->withBody($file->stream);
    }
}
