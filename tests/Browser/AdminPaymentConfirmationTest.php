<?php

declare(strict_types=1);

namespace Tests\Browser;

use Facebook\WebDriver\WebDriverBy;
use Facebook\WebDriver\WebDriverElement;
use kissj\Event\EventRepository;
use kissj\Payment\PaymentStatus;
use kissj\User\UserRepository;
use kissj\User\UserRole;
use kissj\User\UserStatus;
use PHPUnit\Framework\Attributes\DataProvider;

class AdminPaymentConfirmationTest extends BrowserTestCase
{
    private const string CONFIRM_BUTTON = '.payment form.js-ajax-submit input[type="submit"]';

    private const string READ_NOTICES = <<<'JS'
        return [...document.querySelectorAll('.alert-info')]
            .filter((notice) => notice.checkVisibility())
            .map((notice) => notice.textContent.trim());
        JS;

    #[DataProvider('confirmations')]
    public function testConfirmedPaymentLeavesThePageAndAPartialOneLeavesANotice(
        int $waitingPaymentCount,
        bool $isNoticeExpected,
    ): void {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        for ($i = 0; $i < $waitingPaymentCount; $i++) {
            $this->createFinancesPayment($app, $event, PaymentStatus::Waiting, '450', participant: $participant);
        }
        $admin = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Open);
        $adminUser = $admin->getUserButNotNull();
        $adminUser->role = UserRole::Admin;
        $this->getService($app, UserRepository::class)->persist($adminUser);

        $this->startServer();
        $this->startBrowser(self::COMPUTER_USER_AGENT, javascript: true);
        $this->logIn($app, $admin);
        $this->browser()->get($this->server()->url($this->urlFor($app, 'admin-show-payments', $event)));
        self::assertSame([], $this->browser()->executeScript(self::READ_NOTICES));
        self::assertCount($waitingPaymentCount, $this->findConfirmButtons());

        $this->findConfirmButtons()[0]->click();

        $this->waitUntil(
            fn (): bool => count($this->findConfirmButtons()) === $waitingPaymentCount - 1,
            'The confirmed payment did not leave the page',
        );
        self::assertSame(
            $isNoticeExpected ? [$this->translate($app, 'flash.info.confirmPaymentPartial')] : [],
            $this->browser()->executeScript(self::READ_NOTICES),
        );
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function confirmations(): array
    {
        return [
            'one of two waiting payments' => [2, true],
            'the only waiting payment' => [1, false],
        ];
    }

    /**
     * @return list<WebDriverElement>
     */
    private function findConfirmButtons(): array
    {
        return array_values($this->browser()->findElements(WebDriverBy::cssSelector(self::CONFIRM_BUTTON)));
    }
}
