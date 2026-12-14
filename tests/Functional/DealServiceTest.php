<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Application\DateTimeUtils;
use kissj\Deal\Deal;
use kissj\Deal\DealRepository;
use kissj\Deal\DealService;
use kissj\Event\EventRepository;
use kissj\Participant\Participant;
use kissj\User\UserRepository;
use kissj\User\UserStatus;
use LeanMapper\Connection;
use LeanMapper\IEntityFactory;
use LeanMapper\IMapper;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class DealServiceTest extends AppTestCase
{
    private const string API_BASE_URL = 'https://kissj.example/base';

    public function testObtainDealCreatesARowWithATokenOnce(): void
    {
        $app = $this->getTestApp();
        $ist = $this->createNavigamusIst($app);

        $first = $this->getService($app, DealService::class)->obtainDeal($ist, 'sfh');
        $second = $this->getService($app, DealService::class)->obtainDeal($ist, 'sfh');

        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string)$first->token);
        self::assertSame('', $first->urlAddress);
        self::assertSame('', $first->data);
        self::assertFalse($first->isDone);
        self::assertSame($first->id, $second->id);
        self::assertSame($first->token, $second->token);
        self::assertSame(1, $this->countDealRows($app, $ist));
    }

    public function testObtainDealGivesATokenToAnOldRowAndKeepsItsState(): void
    {
        $app = $this->getTestApp();
        $ist = $this->createNavigamusIst($app);
        $this->insertDealRow($app, $ist, null, true, '2026-05-01 10:00:00', 'by admin');

        $deal = $this->getService($app, DealService::class)->obtainDeal($ist, 'sfh');

        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string)$deal->token);
        self::assertTrue($deal->isDone);
        self::assertSame('by admin', $deal->data);
        self::assertNotNull($deal->doneAt);
        self::assertSame('2026-05-01 10:00:00', $deal->doneAt->format('Y-m-d H:i:s'));
        self::assertSame($deal->token, $this->fetchToken($app, $ist));
        self::assertSame(1, $this->countDealRows($app, $ist));
    }

    public function testObtainDealFindsARowTheLoadedEntityDoesNotKnow(): void
    {
        $app = $this->getTestApp();
        $ist = $this->createNavigamusIst($app);
        self::assertSame([], $ist->deals);
        $this->insertDealRow($app, $ist, str_repeat('a', 64), false, null, '');

        $deal = $this->getService($app, DealService::class)->obtainDeal($ist, 'sfh');

        self::assertSame(str_repeat('a', 64), $deal->token);
        self::assertSame(1, $this->countDealRows($app, $ist));
    }

    public function testOfferedDealCarriesTheLink(): void
    {
        $app = $this->getTestApp();
        $this->openOffer($app);
        $ist = $this->createNavigamusIst($app);

        $offered = $this->getService($app, DealService::class)->getOfferedDeals($ist, self::API_BASE_URL);

        self::assertCount(1, $offered);
        self::assertSame('sfh', $offered[0]->slug);
        self::assertFalse($offered[0]->isDone);
        self::assertNull($offered[0]->doneAt);
        self::assertSame(
            'https://skautdevs.github.io/sfh-velke-akce/navigamus/#token=' . $this->fetchToken($app, $ist)
            . '&api=https%3A%2F%2Fkissj.example%2Fbase',
            $offered[0]->link,
        );
    }

    public function testNothingIsOfferedAfterTheEndDayOrWhenCancelled(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $service = $this->getService($app, DealService::class);

        $this->mutateEventForTest($app->getContainer(), $event, ['endDay' => DateTimeUtils::getDateTime('yesterday')]);
        $ist = $this->createNavigamusIst($app);
        self::assertSame([], $service->getOfferedDeals($ist, self::API_BASE_URL));
        self::assertSame(0, $this->countDealRows($app, $ist));

        $this->mutateEventForTest($app->getContainer(), $event, ['endDay' => DateTimeUtils::getDateTime('today')]);
        $ist = $this->getFreshParticipant($app, $ist);
        self::assertCount(1, $service->getOfferedDeals($ist, self::API_BASE_URL));

        $this->mutateEventForTest($app->getContainer(), $event, ['endDay' => DateTimeUtils::getDateTime('+10 days')]);
        $cancelled = $this->createNavigamusIst($app);
        $user = $cancelled->getUserButNotNull();
        $user->status = UserStatus::Cancelled;
        $this->getService($app, UserRepository::class)->persist($user);
        self::assertSame(
            [],
            $service->getOfferedDeals($this->getFreshParticipant($app, $cancelled), self::API_BASE_URL),
        );
        self::assertSame(0, $this->countDealRows($app, $cancelled));
    }

    public function testNothingIsOfferedToARoleWithoutDeals(): void
    {
        $app = $this->getTestApp();
        $this->openOffer($app);
        $guest = $this->createParticipantWithRole($app->getContainer(), 'guest', $this->getNavigamusTestEvent($app));

        self::assertSame([], $this->getService($app, DealService::class)->getOfferedDeals($guest, self::API_BASE_URL));
        self::assertSame(0, $this->countDealRows($app, $guest));
    }

    public function testNothingIsOfferedAtTheDefaultEventType(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $this->mutateEventForTest($app->getContainer(), $event, ['endDay' => DateTimeUtils::getDateTime('+10 days')]);
        $ist = $this->createParticipantWithRole($app->getContainer(), 'ist', $event);

        self::assertSame([], $this->getService($app, DealService::class)->getOfferedDeals($ist, self::API_BASE_URL));
        self::assertSame(0, $this->countDealRows($app, $ist));
    }

    public function testObtainDealReadsTheRowAgainWhenTheInsertHitsTheUniqueIndex(): void
    {
        $app = $this->getTestApp();
        $ist = $this->createNavigamusIst($app);
        $this->insertDealRow($app, $ist, str_repeat('b', 64), false, null, '');
        $racingRepository = new class (
            $this->getService($app, Connection::class),
            $this->getService($app, IMapper::class),
            $this->getService($app, IEntityFactory::class),
        ) extends DealRepository {
            protected $table = 'deal';

            private bool $isFirstLookup = true;

            public function findOneForParticipant(Participant $participant, string $slug): ?Deal
            {
                if ($this->isFirstLookup) {
                    $this->isFirstLookup = false;

                    return null;
                }

                return parent::findOneForParticipant($participant, $slug);
            }
        };

        $deal = (new DealService($racingRepository))->obtainDeal($ist, 'sfh');

        self::assertSame(str_repeat('b', 64), $deal->token);
        self::assertSame(1, $this->countDealRows($app, $ist));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function openOffer(App $app): void
    {
        $this->mutateEventForTest(
            $app->getContainer(),
            $this->getNavigamusTestEvent($app),
            ['endDay' => DateTimeUtils::getDateTime('+10 days')],
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createNavigamusIst(App $app): Participant
    {
        return $this->createPaidIstOnEvent($app, $this->getNavigamusTestEvent($app), 'deal-' . uniqid());
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function countDealRows(App $app, Participant $participant): int
    {
        $count = $this->getService($app, Connection::class)
            ->fetchSingle('SELECT COUNT(*) FROM deal WHERE participant_id = %i', $participant->id);
        self::assertIsInt($count);

        return $count;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function fetchToken(App $app, Participant $participant): string
    {
        $token = $this->getService($app, Connection::class)
            ->fetchSingle('SELECT token FROM deal WHERE participant_id = %i', $participant->id);
        self::assertIsString($token);

        return $token;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function insertDealRow(
        App $app,
        Participant $participant,
        ?string $token,
        bool $isDone,
        ?string $doneAt,
        string $data,
    ): void {
        $this->getService($app, Connection::class)->query(
            'INSERT INTO deal (slug, is_done, done_at, url_address, data, token, participant_id, created_at,'
            . ' updated_at) VALUES (%s, %b, %sN, %s, %s, %sN, %i, %s, %s)',
            'sfh',
            $isDone,
            $doneAt,
            '',
            $data,
            $token,
            $participant->id,
            '2026-01-01 00:00:00',
            '2026-01-01 00:00:00',
        );
    }
}
