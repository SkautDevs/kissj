<?php

declare(strict_types=1);

namespace Tests\Functional;

use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use kissj\Event\Event;
use kissj\Participant\ParticipantRepository;
use kissj\User\User;
use kissj\User\UserRepository;
use kissj\User\UserService;
use kissj\User\UserStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AppTestCase;

class AfterLockEditButtonTest extends AppTestCase
{
    /**
     * @return array<string, array{string, int, bool}>
     */
    public static function afterLockEditButtonCases(): array
    {
        return [
            'ist adult' => ['ist', 30, true],
            'ist minor' => ['ist', 15, true],
            'pl adult' => ['pl', 30, false],
            'pl minor' => ['pl', 15, false],
            'guest adult' => ['guest', 30, true],
            'guest minor' => ['guest', 15, true],
            'tl adult' => ['tl', 30, false],
            'tl minor' => ['tl', 15, true],
            'tp adult' => ['tp', 30, false],
            'tp minor' => ['tp', 15, true],
            'ot adult' => ['ot', 30, false],
            'ot minor' => ['ot', 15, false],
            'ttl adult' => ['ttl', 30, true],
            'ttl minor' => ['ttl', 15, true],
        ];
    }

    #[DataProvider('afterLockEditButtonCases')]
    public function testAfterLockEditButtonVisibility(string $role, int $ageInYears, bool $expectedVisible): void
    {
        self::assertSame($expectedVisible ? 1 : 0, $this->countEditButtons($role, $ageInYears));
    }

    public function testTroopParticipantWithoutBirthDateHasAfterLockEditButton(): void
    {
        self::assertSame(1, $this->countEditButtons('tp', null));
    }

    private function countEditButtons(string $role, ?int $ageInYears): int
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $user = $this->createPaidUser($event, $role, $ageInYears);

        $_SESSION['user'] = ['id' => $user->id];
        $response = $this->getTestApp(false)->handle(
            $this->createRequest('/v2/event/' . $event->slug . '/participant/dashboard'),
        );
        self::assertSame(200, $response->getStatusCode());

        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $html = (string) $response->getBody();
        self::assertNotSame('', $html);
        $document->loadHTML($html);
        libxml_clear_errors();
        $nodes = (new DOMXPath($document))->query('//a[contains(@href, "/participant/showChangeDetailsAfterLock")]');
        self::assertNotFalse($nodes);

        return $nodes->length;
    }

    private function createPaidUser(Event $event, string $role, ?int $ageInYears): User
    {
        $app = $this->getTestApp(false);
        $userService = $this->getService($app, UserService::class);
        $user = $userService->registerEmailUser('after-lock-' . uniqid('', true) . '@example.com', $event);
        $userService->createParticipantSetRole($user, $role);
        $user->status = UserStatus::Paid;
        $this->getService($app, UserRepository::class)->persist($user);

        if ($ageInYears !== null) {
            $participantRepository = $this->getService($app, ParticipantRepository::class);
            $participant = $participantRepository->getParticipantFromUser($user);
            $participant->birthDate = DateTimeImmutable::createFromInterface($event->startDay)
                ->modify('-' . $ageInYears . ' years');
            $participantRepository->persist($participant);
        }

        return $user;
    }
}
