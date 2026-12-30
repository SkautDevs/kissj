<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\FlashMessages\FlashMessagesBySession;
use kissj\Mailer\FailedEmails;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentStatus;
use kissj\User\UserStatus;
use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Slim\App;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tests\AppTestCase;

class FailedEmailWarningTest extends AppTestCase
{
    public function testAdminActionIsSavedAndWarnsWhenTheEmailFails(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Closed);
        $adminApp = $this->loginAdminForEvent($app, $event);
        $this->failSending($adminApp, new TransportException('mail server is down'));
        $this->expectLog(Level::Error, 'Failed to send an email');

        $response = $adminApp->handle($this->createRequest(
            $this->urlFor($app, 'admin-deny-participant', $event, ['participantId' => (string)$ist->id]),
            'POST',
            ['reason' => 'reason'],
        ));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame($this->urlFor($app, 'admin-show-approving', $event), $response->getHeaderLine('Location'));
        self::assertSame(
            UserStatus::Open,
            $this->getFreshParticipant($adminApp, $ist)->getUserButNotNull()->status,
        );
        self::assertSame(
            [
                ['type' => 'info', 'message' => $this->translate($adminApp, 'flash.info.denied')],
                ['type' => 'warning', 'message' => $this->translate($adminApp, 'flash.warning.emailNotSent')],
            ],
            $this->dumpFlashMessages($adminApp),
        );
    }

    public function testNoWarningWhenTheEmailIsSent(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Closed);
        $adminApp = $this->loginAdminForEvent($app, $event);

        $emails = $this->captureEmails($adminApp, fn () => $adminApp->handle($this->createRequest(
            $this->urlFor($app, 'admin-deny-participant', $event, ['participantId' => (string)$ist->id]),
            'POST',
            ['reason' => 'reason'],
        )));

        self::assertCount(1, $emails);
        self::assertSame(
            [['type' => 'info', 'message' => $this->translate($adminApp, 'flash.info.denied')]],
            $this->dumpFlashMessages($adminApp),
        );
    }

    public function testTwoFailedEmailsGiveOneWarning(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $giver = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '500', participant: $giver);
        $recipient = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $adminApp = $this->loginAdminForEvent($app, $event);
        $this->failSending($adminApp, new TransportException('mail server is down'));
        $this->expectLog(Level::Error, 'Failed to send an email');

        $response = $adminApp->handle($this->createRequest(
            $this->urlFor($app, 'admin-transfer-payment', $event),
            'POST',
            [
                'emailFrom' => $giver->getUserButNotNull()->email,
                'emailTo' => $recipient->getUserButNotNull()->email,
            ],
        ));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame($this->urlFor($app, 'admin-dashboard', $event), $response->getHeaderLine('Location'));
        self::assertCount(2, $this->getLoggedContexts('Failed to send an email'));
        self::assertSame(
            UserStatus::Open,
            $this->getFreshParticipant($adminApp, $giver)->getUserButNotNull()->status,
        );
        self::assertSame(
            UserStatus::Paid,
            $this->getFreshParticipant($adminApp, $recipient)->getUserButNotNull()->status,
        );
        self::assertSame(
            [
                ['type' => 'success', 'message' => $this->translate($adminApp, 'flash.success.transfer')],
                ['type' => 'warning', 'message' => $this->translate($adminApp, 'flash.warning.emailNotSent')],
            ],
            $this->dumpFlashMessages($adminApp),
        );
    }

    public function testRefusalAfterAFailedEmailStillWarns(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Open);
        $adminApp = $this->loginAdminForEvent($app, $event);
        $this->getService($adminApp, FailedEmails::class)->add();

        $response = $adminApp->handle($this->createRequest(
            $this->urlFor($app, 'admin-deny-participant', $event, ['participantId' => (string)$ist->id]),
            'POST',
            ['reason' => 'reason'],
        ));

        $this->assertRedirectedToLanding($app, $event, $response);
        self::assertSame(
            [
                ['type' => 'warning', 'message' => $this->translate($adminApp, 'flash.warning.notWaitingForApproval')],
                ['type' => 'warning', 'message' => $this->translate($adminApp, 'flash.warning.emailNotSent')],
            ],
            $this->dumpFlashMessages($adminApp),
        );
    }

    public function testJsonApprovalIsSavedAndGivesANoticeWhenTheEmailFails(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Closed);
        $adminApp = $this->loginAdminForEvent($app, $event);
        $this->failSending($adminApp, new TransportException('mail server is down'));
        $this->expectLog(Level::Error, 'Failed to send an email');

        $response = $adminApp->handle($this->createRequest(
            $this->urlFor($app, 'admin-approve-json', $event, ['participantId' => (string)$ist->id]),
            'POST',
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['notices' => [$this->translate($adminApp, 'flash.warning.emailNotSent')]],
            $this->decodeJson($response),
        );
        self::assertSame(
            UserStatus::Approved,
            $this->getFreshParticipant($adminApp, $ist)->getUserButNotNull()->status,
        );
        self::assertSame([], $this->dumpFlashMessages($adminApp));
    }

    public function testJsonApprovalGivesNoNoticeWhenTheEmailIsSent(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Closed);
        $adminApp = $this->loginAdminForEvent($app, $event);

        $response = $adminApp->handle($this->createRequest(
            $this->urlFor($app, 'admin-approve-json', $event, ['participantId' => (string)$ist->id]),
            'POST',
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['notices' => []], $this->decodeJson($response));
        self::assertSame(
            UserStatus::Approved,
            $this->getFreshParticipant($adminApp, $ist)->getUserButNotNull()->status,
        );
    }

    public function testJsonPaymentConfirmationIsSavedAndGivesANoticeWhenTheEmailFails(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $payment = $this->createFinancesPayment($app, $event, PaymentStatus::Waiting, '500', participant: $ist);
        $adminApp = $this->loginAdminForEvent($app, $event);
        $this->failSending($adminApp, new TransportException('mail server is down'));
        $this->expectLog(Level::Error, 'Failed to send an email');

        $response = $adminApp->handle($this->createRequest(
            $this->urlFor($app, 'admin-confirm-payment-json', $event, ['paymentId' => (string)$payment->id]),
            'POST',
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['notices' => [$this->translate($adminApp, 'flash.warning.emailNotSent')]],
            $this->decodeJson($response),
        );
        self::assertSame(
            PaymentStatus::Paid,
            $this->getService($adminApp, PaymentRepository::class)->getById($payment->id, $event)->status,
        );
        self::assertSame([], $this->dumpFlashMessages($adminApp));
    }

    public function testFailedLoginEmailShowsOnlyTheLoginError(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->failSending($app, new TransportException('mail server is down'));
        $this->expectLog(Level::Error, 'Error sending login email');

        $response = $app->handle($this->createRequest(
            $this->urlFor($app, 'loginAskEmail', $event),
            'POST',
            ['email' => 'failed-login-' . bin2hex(random_bytes(4)) . '@example.com'],
        ));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame($this->urlFor($app, 'loginAskEmail', $event), $response->getHeaderLine('Location'));
        self::assertSame(
            [['type' => 'error', 'message' => $this->translate($app, 'flash.error.mailError')]],
            $this->dumpFlashMessages($app),
        );
    }

    #[DataProvider('translationProvider')]
    public function testTranslationExistsInAllLanguages(string $locale, string $expected): void
    {
        self::assertSame(
            $expected,
            $this->getService($this->getTestApp(), TranslatorInterface::class)
                ->trans('flash.warning.emailNotSent', locale: $locale),
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function translationProvider(): array
    {
        return [
            'cs' => ['cs', 'Změna je uložená, ale e-mail s oznámením se nepodařilo odeslat.'],
            'en' => ['en', 'The change was saved, but the notification email could not be sent.'],
            'sk' => ['sk', 'Zmena je uložená, ale e-mail s oznámením sa nepodarilo odoslať.'],
        ];
    }

    #[DataProvider('localeProvider')]
    public function testSuccessMessagesDoNotClaimASentEmail(string $locale): void
    {
        $translator = $this->getService($this->getTestApp(), TranslatorInterface::class);
        $keys = [
            'flash.info.paymentCanceled',
            'flash.info.confirmPaymentPartial',
            'flash.info.denied',
            'flash.info.generatedPayments',
            'flash.info.duePaymentDenied',
            'flash.success.confirmPayment',
            'flash.success.approved',
            'flash.success.approvedWithoutPayment',
            'flash.success.tpApproved',
            'flash.success.paymentPriceChanged',
            'flash.success.returnedToApproval',
        ];

        foreach ($keys as $key) {
            $text = $translator->trans($key, locale: $locale);

            self::assertNotSame($key, $text);
            self::assertDoesNotMatchRegularExpression(
                '/mail|odesl|odosl|poslán|rozposl|rozosl|sent/iu',
                $text,
                $key,
            );
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function localeProvider(): array
    {
        return [
            'cs' => ['cs'],
            'en' => ['en'],
            'sk' => ['sk'],
        ];
    }

    /**
     * @param App<ContainerInterface> $app
     * @return array<array{type: string, message: string}>
     */
    private function dumpFlashMessages(App $app): array
    {
        return $this->getService($app, FlashMessagesBySession::class)->dumpMessagesIntoArray();
    }
}
