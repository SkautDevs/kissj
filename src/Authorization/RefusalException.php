<?php

declare(strict_types=1);

namespace kissj\Authorization;

use Exception;

class RefusalException extends Exception
{
    public readonly Refusal $refusal;

    /**
     * @param array<string, string> $translationParams
     */
    public function __construct(RefusalReason $reason, array $translationParams = [])
    {
        parent::__construct($reason->code());
        $this->refusal = new Refusal($reason, $translationParams);
    }
}
