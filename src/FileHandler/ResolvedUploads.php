<?php

declare(strict_types=1);

namespace kissj\FileHandler;

use kissj\Authorization\Refusal;
use Slim\Psr7\UploadedFile;

readonly class ResolvedUploads
{
    /**
     * @param list<UploadedFile> $files
     * @param list<Refusal> $notices
     */
    public function __construct(
        public array $files,
        public array $notices,
    ) {
    }
}
