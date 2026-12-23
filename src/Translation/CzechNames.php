<?php

declare(strict_types=1);

namespace kissj\Translation;

use Symfony\Component\Translation\MessageCatalogueInterface;

/**
 * Names the API sends to event apps: Czech whatever the request's language, with a fallback for a missing one.
 */
readonly class CzechNames
{
    public const string LOCALE = 'cs';

    public function __construct(
        private MessageCatalogueInterface $catalogue,
    ) {
    }

    public function getName(string $key, string $fallback): string
    {
        return $this->catalogue->defines($key) ? $this->catalogue->get($key) : $fallback;
    }

    public function getDealName(string $slug): string
    {
        return $this->getName('deal.' . $slug, $slug);
    }
}
