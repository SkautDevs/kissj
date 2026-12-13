<?php

declare(strict_types=1);

namespace Fixture\Phpstan {
    use kissj\AbstractController;
    use kissj\FlashMessages\FlashMessagesBySession;

    class ServiceWritingFlash
    {
        public function __construct(private FlashMessagesBySession $flashMessages)
        {
        }

        public function write(): void
        {
            $this->flashMessages->warning('flash.warning.something');
        }
    }

    class ServiceWritingFlashNullsafe
    {
        public function __construct(private ?FlashMessagesBySession $flashMessages)
        {
        }

        public function write(): void
        {
            $this->flashMessages?->warning('flash.warning.something');
        }
    }

    class ServiceWritingFlashNullableTarget
    {
        public function __construct(private ?FlashMessagesBySession $flashMessages)
        {
        }

        public function write(): void
        {
            $this->flashMessages->warning('flash.warning.something');
        }
    }

    class ControllerWritingFlash extends AbstractController
    {
        public function write(FlashMessagesBySession $flashMessages): void
        {
            $flashMessages->error('flash.error.something');
        }
    }

    class ServiceDumpingFlash
    {
        public function __construct(private FlashMessagesBySession $flashMessages)
        {
        }

        /**
         * @return array<array{type: string, message: string}>
         */
        public function dump(): array
        {
            return $this->flashMessages->dumpMessagesIntoArray();
        }
    }
}
