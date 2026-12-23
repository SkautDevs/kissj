<?php

declare(strict_types=1);

namespace kissj\Device\DTO;

readonly class AppLoginQrDTO
{
    public function __construct(
        public string $qrSvg,
        public int $validForSeconds,
    ) {
    }
}
