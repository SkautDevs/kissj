<?php

declare(strict_types=1);

namespace kissj\Participant;

use kissj\Authorization\Refusal;
use kissj\Event\ContentArbiter\ContentArbiterItem;
use kissj\Event\ContentArbiter\ContentArbiterItemType;
use kissj\FileHandler\SaveFileHandler;
use kissj\FileHandler\UploadFileHandler;
use Psr\Http\Message\ServerRequestInterface as Request;

readonly class ParticipantFileService
{
    public function __construct(
        private SaveFileHandler $saveFileHandler,
        private UploadFileHandler $uploadFileHandler,
    ) {
    }

    /**
     * @param list<ContentArbiterItem> $items
     * @return list<Refusal>
     */
    public function handleUploadedFiles(Participant $participant, Request $request, array $items): array
    {
        $notices = [];
        foreach ($items as $item) {
            if ($item->type !== ContentArbiterItemType::File) {
                continue;
            }

            $resolved = $this->uploadFileHandler->resolveUploadedFile($request, $item->slug);
            foreach ($resolved->files as $uploadedFile) {
                $this->saveFileHandler->saveFileTo($participant, $uploadedFile, $item->slug);
            }
            array_push($notices, ...$resolved->notices);
        }

        return $notices;
    }
}
