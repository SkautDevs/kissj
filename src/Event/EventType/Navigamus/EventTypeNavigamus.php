<?php

declare(strict_types=1);

namespace kissj\Event\EventType\Navigamus;

use kissj\Application\DateTimeUtils;
use kissj\Deal\EventDeal;
use kissj\Event\ContentArbiterIst;
use kissj\Event\ContentArbiterOrganizingTeam;
use kissj\Event\ContentArbiterPatrolLeader;
use kissj\Event\ContentArbiterPatrolParticipant;
use kissj\Event\ContentArbiter\ContentArbiterItem;
use kissj\Event\EventType\EventType;
use kissj\Participant\Ist\Ist;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRole;
use kissj\Participant\Patrol\PatrolLeader;

class EventTypeNavigamus extends EventType
{
    private const PRICE_TIER_1_END = '2025-03-05 23:59:59';
    private const PRICE_TIER_2_END = '2025-03-31 23:59:59';
    private const PRICE_TIER_3_END = '2025-04-30 23:59:59';

    public const string DETAIL_SUBCAMP_WITHOUT = 'detail.subcamp.without';

    private const array SUBCAMPS = [
        self::DETAIL_SUBCAMP_WITHOUT,
        'detail.subcamp.orange',
        'detail.subcamp.red',
        'detail.subcamp.green',
        'detail.subcamp.blue',
    ];

    /**
     * @return list<EventDeal>
     */
    #[\Override]
    public function getEventDeals(ParticipantRole $role): array
    {
        return match ($role) {
            ParticipantRole::PatrolLeader,
            ParticipantRole::TroopLeader,
            ParticipantRole::TroopParticipant,
            ParticipantRole::Ist,
            ParticipantRole::OrganizingTeam,
            ParticipantRole::TechnicalTeamLeader,
            ParticipantRole::TechnicalTeamParticipant => [
                new EventDeal(self::SLUG_SFH, 'https://skautdevs.github.io/sfh-velke-akce/navigamus/'),
            ],
            ParticipantRole::PatrolParticipant,
            ParticipantRole::Guest => [],
        };
    }

    public function getPrice(Participant $participant): int
    {
        $now = DateTimeUtils::getDateTime();
        $patrolPrice = match (true) {
            $now < DateTimeUtils::getDateTime(self::PRICE_TIER_1_END) => 1300,
            $now < DateTimeUtils::getDateTime(self::PRICE_TIER_2_END) => 1500,
            $now < DateTimeUtils::getDateTime(self::PRICE_TIER_3_END) => 1800,
            default => 2800,
        };

        return match (true) {
            $participant instanceof Ist => 500,
            $participant instanceof PatrolLeader => ($participant->getPatrolParticipantsCount() + 1) * $patrolPrice,
            default => parent::getPrice($participant),
        };
    }

    #[\Override]
    public function getContentArbiterIst(): ContentArbiterIst
    {
        $caIst = parent::getContentArbiterIst();
        $caIst->phone->allowed = true;
        $caIst->food->allowed = true;
        $caIst->food->options = ContentArbiterItem::selfMappedOptions($this->getFoodOptions());
        $caIst->unit->allowed = true;
        $caIst->preferredPosition->allowed = true;
        $caIst->preferredPosition->options = ContentArbiterItem::selfMappedOptions($this->getPositionOptions());
        $caIst->arrivalDate->allowed = true;
        $caIst->departureDate->allowed = true;

        return $caIst;
    }

    #[\Override]
    public function getContentArbiterPatrolLeader(): ContentArbiterPatrolLeader
    {
        $caPl = parent::getContentArbiterPatrolLeader();
        $caPl->phone->allowed = true;
        $caPl->food->allowed = true;
        $caPl->food->options = ContentArbiterItem::selfMappedOptions($this->getFoodOptions());
        $caPl->unit->allowed = true;
        $caPl->subcamp->allowed = true;
        $caPl->subcamp->options = ContentArbiterItem::selfMappedOptions(self::SUBCAMPS);
        $caPl->subcamp->defaultValue = self::DETAIL_SUBCAMP_WITHOUT;

        return $caPl;
    }

    #[\Override]
    public function getContentArbiterPatrolParticipant(): ContentArbiterPatrolParticipant
    {
        $caPp = parent::getContentArbiterPatrolParticipant();
        $caPp->food->allowed = true;
        $caPp->food->options = ContentArbiterItem::selfMappedOptions($this->getFoodOptions());
        $caPp->unit->allowed = true;

        return $caPp;
    }

    #[\Override]
    public function getContentArbiterOrganizingTeam(): ContentArbiterOrganizingTeam
    {
        $caOt = parent::getContentArbiterOrganizingTeam();
        $caOt->arrivalDate->allowed = true;
        $caOt->departureDate->allowed = true;

        return $caOt;
    }

    /**
     * @inheritDoc
     */
    public function getTranslationFilePaths(): array
    {
        return [
            'cs' => __DIR__ . '/cs_navigamus.yaml',
        ];
    }

    #[\Override]
    public function getStylesheetNameWithoutLeadingSlash(): string
    {
        return 'eventSpecificCss/stylesNavigamus27.css';
    }

    #[\Override]
    public function getThemeColorLight(): string
    {
        return '#f0f0f0';
    }

    #[\Override]
    public function getThemeColorDark(): string
    {
        return '#1b0e44';
    }

    #[\Override]
    public function getEmailStylesheetNameWithoutLeadingSlash(): string
    {
        return 'eventSpecificCss/emailNavigamus27.css';
    }

    #[\Override]
    public function getBadgeStylesheetNameWithoutLeadingSlash(): string
    {
        return 'eventSpecificCss/badgeNavigamus27.css';
    }

    #[\Override]
    public function getScriptNameWithoutLeadingSlash(): string
    {
        return 'navigamus27/tentacle.js';
    }

    /**
     * @inheritDoc
     */
    public function getFoodOptions(): array
    {
        return [
            'detail.foodWithout',
            'detail.foodVegetarian',
            'detail.foodLactoseFree',
            'detail.foodGlutenFree',
            'detail.foodOther',
        ];
    }

    /**
     * @inheritDoc
     */
    public function getPositionOptions(): array
    {
        return [
            'detail.position.registration',
            'detail.position.kitchen',
            'detail.position.hygiene',
            'detail.position.site',
            'detail.position.security',
            'detail.position.programme',
            'detail.position.other',
        ];
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function getLanguages(): array
    {
        return [
            'cs' => '🇨🇿 Česky',
            'sk' => '🇸🇰 Slovensky',
        ];
    }

    public function isLoginEmailAllowed(): bool
    {
        return false;
    }

    public function isLoginSkautisAllowed(): bool
    {
        return true;
    }

    #[\Override]
    protected function isReceiptAllowed(): bool
    {
        return true;
    }

    #[\Override]
    public function countContingentsTogetherForCapacity(): bool
    {
        return true;
    }
}
