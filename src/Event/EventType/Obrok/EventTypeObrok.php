<?php

declare(strict_types=1);

namespace kissj\Event\EventType\Obrok;

use kissj\Deal\EventDeal;
use kissj\Event\ContentArbiter\AgeGroup;
use kissj\Event\ContentArbiterGuest;
use kissj\Event\ContentArbiterIst;
use kissj\Event\ContentArbiterTroopLeader;
use kissj\Event\ContentArbiterTroopParticipant;
use kissj\Event\ContentArbiter\ContentArbiterItem;
use kissj\Event\ContentArbiterOrganizingTeam;
use kissj\Event\EventType\EventType;
use kissj\Participant\Ist\Ist;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRole;
use kissj\Participant\Troop\TroopLeader;

class EventTypeObrok extends EventType
{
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
                new EventDeal(self::SLUG_SFH, 'https://skautdevs.github.io/sfh-velke-akce/obrok/'),
            ],
            ParticipantRole::PatrolParticipant,
            ParticipantRole::Guest => [],
        };
    }

    #[\Override]
    public function getPrice(Participant $participant): int
    {
        return match (true) {
            $participant instanceof Ist => 1000,
            $participant instanceof TroopLeader => (count($participant->troopParticipants) + 1) * 2000,
            default => parent::getPrice($participant),
        };
    }

    #[\Override]
    public function getPaidMailTranslationPrefix(Participant $participant): string
    {
        if ($participant instanceof Ist) {
            return 'email.payment-successful-ist';
        }

        return parent::getPaidMailTranslationPrefix($participant);
    }

    #[\Override]
    public function getContentArbiterIst(): ContentArbiterIst
    {
        $ca = parent::getContentArbiterIst();
        $ca->gender->allowed = false;
        $ca->phone->allowed = true;
        $ca->email->allowed = true;
        $ca->unit->allowed = true;
        $ca->medicaments->allowed = true;
        $ca->printedHandbook->allowed = true;
        $ca->food->allowed = true;
        $ca->food->options = ContentArbiterItem::selfMappedOptions($this->getFoodOptions());
        $ca->arrivalDate->allowed = true;
        $ca->arrivalDate->helpText = 'detail.arrivalDate-ist-helptext';
        $ca->departureDate->allowed = true;
        $ca->skills->allowed = true;
        $ca->skills->required = false;
        $ca->skills->editableAfterLock = true;
        $ca->skills->helpText = 'detail.skills-ist-helptext';
        $ca->driver->allowed = true;
        $ca->driver->editableAfterLock = true;
        $ca->driver->helpText = 'detail.driver-ist-helptext';
        $ca->driver->options = [
            'dont' => 'detail.driver-dont',
            'license without car' => 'detail.driver-licenseWithoutCar',
            'license with car' => 'detail.driver-licenseWithCar',
        ];
        $ca->preferredPosition->allowed = true;
        $ca->preferredPosition->required = false;
        $ca->preferredPosition->editableAfterLock = true;
        $ca->preferredPosition->helpText = 'detail.preferredPosition-ist-helptext';
        $ca->preferredPosition->options = ContentArbiterItem::selfMappedOptions($this->getPositionOptions());
        $ca->languages->allowed = true;
        $ca->languages->required = false;
        $ca->languages->helpText = 'detail.language-helptext';
        $ca->languages->placeholder = 'detail.language-ist-placeholder';
        $ca->parentalConsent->allowed = true;
        $ca->notes->helpText = 'detail.notice-helptext';

        return $ca;
    }

    #[\Override]
    public function getContentArbiterTroopLeader(): ContentArbiterTroopLeader
    {
        $ca = parent::getContentArbiterTroopLeader();
        $ca->gender->allowed = false;
        $ca->phone->allowed = true;
        $ca->email->allowed = true;
        $ca->unit->allowed = true;
        $ca->medicaments->allowed = true;
        $ca->printedHandbook->allowed = true;
        $ca->parentalConsent->allowed = true;
        $ca->emergencyContact->allowed = true;
        $ca->emergencyContact->ageGroup = AgeGroup::Under18;
        $ca->emergencyContact->editableAfterLock = true;
        $ca->subcamp->allowed = true;
        $ca->subcamp->adminOnly = true;
        $ca->subcamp->required = false;
        $ca->subcamp->options = [
            'orange' => 'detail.subcamp.orange',
            'green' => 'detail.subcamp.green',
            'purple' => 'detail.subcamp.purple',
            'white' => 'detail.subcamp.white',
        ];

        return $ca;
    }

    #[\Override]
    public function getContentArbiterTroopParticipant(): ContentArbiterTroopParticipant
    {
        $ca = parent::getContentArbiterTroopParticipant();
        $ca->gender->allowed = false;
        $ca->phone->allowed = true;
        $ca->email->allowed = true;
        $ca->unit->allowed = true;
        $ca->medicaments->allowed = true;
        $ca->printedHandbook->allowed = true;
        $ca->parentalConsent->allowed = true;
        $ca->emergencyContact->allowed = true;
        $ca->emergencyContact->ageGroup = AgeGroup::Under18;
        $ca->emergencyContact->editableAfterLock = true;

        return $ca;
    }

    #[\Override]
    public function getContentArbiterOrganizingTeam(): ContentArbiterOrganizingTeam
    {
        $ca = parent::getContentArbiterOrganizingTeam();
        $ca->notes->helpText = 'detail.notice-helptext';

        return $ca;
    }

    #[\Override]
    public function getContentArbiterGuest(): ContentArbiterGuest
    {
        $ca = parent::getContentArbiterGuest();
        $ca->gender->allowed = false;
        $ca->address->allowed = false;
        $ca->medicaments->allowed = true;
        $ca->printedHandbook->allowed = false;
        $ca->food->allowed = true;
        $ca->food->options = ContentArbiterItem::selfMappedOptions($this->getFoodOptions());
        $ca->arrivalDate->allowed = true;
        $ca->departureDate->allowed = true;
        $ca->languages->allowed = true;

        return $ca;
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function getTranslationFilePaths(): array
    {
        return [
            'cs' => __DIR__ . '/cs_obrok.yaml',
            'en' => __DIR__ . '/en_obrok.yaml',
        ];
    }

    #[\Override]
    public function getStylesheetNameWithoutLeadingSlash(): string
    {
        return 'eventSpecificCss/stylesObrok27.css';
    }

    #[\Override]
    public function getFaviconNameWithoutLeadingSlash(): string
    {
        return 'obrok27/favicon-32.png';
    }

    #[\Override]
    public function getAppleTouchIconNameWithoutLeadingSlash(): string
    {
        return 'obrok27/apple-touch-icon-180.png';
    }

    #[\Override]
    public function getThemeColorLight(): string
    {
        return '#F1F1F4';
    }

    #[\Override]
    public function getThemeColorDark(): string
    {
        return '#15133F';
    }

    #[\Override]
    public function getBadgeStylesheetNameWithoutLeadingSlash(): string
    {
        return 'eventSpecificCss/badgeObrok27.css';
    }

    #[\Override]
    public function getEmailStylesheetNameWithoutLeadingSlash(): string
    {
        return 'eventSpecificCss/emailObrok27.css';
    }

    #[\Override]
    public function getScriptNameWithoutLeadingSlash(): string
    {
        return 'obrok27/obrok27.js';
    }

    #[\Override]
    public function getCelebrationTemplate(): ?string
    {
        return 'widgets/obrok27Celebration.twig';
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function getLanguages(): array
    {
        return [
            'cs' => '🇨🇿 Česky',
            'en' => '🇬🇧 English',
        ];
    }

    /**
     * @inheritDoc
     */
    public function getFoodOptions(): array
    {
        return [
            'detail.foodWithout',
            'detail.foodVegetarian',
            'detail.foodVegan',
            'detail.foodLactoseFree',
            'detail.foodGlutenFree',
            'detail.foodOther',
        ];
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function getPositionOptions(): array
    {
        return [
            'detail.position.programme',
            'detail.position.security',
            'detail.position.kitchen',
            'detail.position.hygiene',
            'detail.position.fireWatch',
            'detail.position.warehouse',
            'detail.position.driver',
            'detail.position.electrician',
            'detail.position.subcampChief',
            'detail.position.registration',
            'detail.position.kindergarten',
            'detail.position.other',
        ];
    }

    #[\Override]
    public function isUnlockExpiredButtonAllowed(): bool
    {
        return true;
    }

    #[\Override]
    public function isLoginEmailAllowed(): bool
    {
        return false;
    }

    #[\Override]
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
    public function isOwnerTicketTransferAllowed(): bool
    {
        return true;
    }

    #[\Override]
    public function isTieCodeShownToIst(): bool
    {
        return true;
    }
}
