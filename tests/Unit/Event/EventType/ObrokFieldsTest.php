<?php

declare(strict_types=1);

namespace Tests\Unit\Event\EventType;

use kissj\Event\ContentArbiter\AgeGroup;
use kissj\Event\EventType\EventTypeDefault;
use kissj\Event\EventType\Obrok\EventTypeObrok;
use kissj\Participant\Troop\TroopLeader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

class ObrokFieldsTest extends TestCase
{
    public function testIstArrivalDateHasHelpText(): void
    {
        $ca = (new EventTypeObrok())->getContentArbiterIst();

        self::assertSame('detail.arrivalDate-ist-helptext', $ca->arrivalDate->helpText);
    }

    public function testIstDepartureDateIsRequiredAndEditableAfterLock(): void
    {
        $ca = (new EventTypeObrok())->getContentArbiterIst();

        self::assertTrue($ca->departureDate->allowed);
        self::assertTrue($ca->departureDate->required);
        self::assertTrue($ca->departureDate->editableAfterLock);
        self::assertSame('detail.departureDate-helptext', $ca->departureDate->helpText);
    }

    public function testIstSkillsAreOptionalAndEditableAfterLock(): void
    {
        $ca = (new EventTypeObrok())->getContentArbiterIst();

        self::assertTrue($ca->skills->allowed);
        self::assertFalse($ca->skills->required);
        self::assertTrue($ca->skills->editableAfterLock);
        self::assertSame('detail.skills-ist-helptext', $ca->skills->helpText);
    }

    public function testIstPreferredPositionIsOptional(): void
    {
        $ca = (new EventTypeObrok())->getContentArbiterIst();

        self::assertTrue($ca->preferredPosition->allowed);
        self::assertFalse($ca->preferredPosition->required);
        self::assertTrue($ca->preferredPosition->editableAfterLock);
        self::assertSame('detail.preferredPosition-ist-helptext', $ca->preferredPosition->helpText);
    }

    public function testIstPositionOptions(): void
    {
        self::assertSame([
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
        ], array_keys((new EventTypeObrok())->getContentArbiterIst()->preferredPosition->options));
    }

    public function testIstDriverIsRequiredSelectWithObrokOptions(): void
    {
        $driver = (new EventTypeObrok())->getContentArbiterIst()->driver;

        self::assertTrue($driver->allowed);
        self::assertTrue($driver->required);
        self::assertTrue($driver->editableAfterLock);
        self::assertSame('detail.driver-ist-helptext', $driver->helpText);
        self::assertSame([
            'dont' => 'detail.driver-dont',
            'license without car' => 'detail.driver-licenseWithoutCar',
            'license with car' => 'detail.driver-licenseWithCar',
        ], $driver->options);
    }

    public function testDefaultDriverOptionsStayKmBased(): void
    {
        self::assertSame(
            ['dont', 'less 10000 km', 'more 10000 km'],
            array_keys((new EventTypeDefault())->getContentArbiterIst()->driver->options),
        );
    }

    public function testTroopRolesHaveNoArrivalOrDepartureDate(): void
    {
        $eventType = new EventTypeObrok();

        foreach ([$eventType->getContentArbiterTroopLeader(), $eventType->getContentArbiterTroopParticipant()] as $ca) {
            self::assertFalse($ca->arrivalDate->allowed);
            self::assertFalse($ca->departureDate->allowed);
            self::assertFalse($ca->food->allowed);
        }
    }

    public function testGuestArrivalDateHasGeneralHelpText(): void
    {
        $ca = (new EventTypeObrok())->getContentArbiterGuest();

        self::assertSame('detail.arrivalDate-helptext', $ca->arrivalDate->helpText);
    }

    public function testIstOnlyHelpTextsDoNotOverrideGeneralKeys(): void
    {
        $translations = Yaml::parseFile(__DIR__ . '/../../../../src/Event/EventType/Obrok/cs_obrok.yaml');
        self::assertIsArray($translations);
        self::assertIsArray($translations['detail']);

        self::assertArrayNotHasKey('arrivalDate-helptext', $translations['detail']);
        self::assertIsString($translations['detail']['arrivalDate-ist-helptext']);
        self::assertStringStartsWith(
            'Datum příjezdu můžeš měnit i po odeslání přihlášky. Servisáci',
            $translations['detail']['arrivalDate-ist-helptext'],
        );
        self::assertSame(
            'Vyber, co by tě bavilo. Volba je orientační, přesné rozdělení prací proběhne blíž před akcí.',
            $translations['detail']['preferredPosition-ist-helptext'],
        );
    }

    public function testIstLanguagesAreOptionalWithBuddyHelpText(): void
    {
        $ca = (new EventTypeObrok())->getContentArbiterIst();

        self::assertTrue($ca->languages->allowed);
        self::assertFalse($ca->languages->required);
        self::assertSame('detail.language-helptext', $ca->languages->helpText);
        self::assertSame('detail.language-ist-placeholder', $ca->languages->placeholder);
    }

    public function testGuestLanguagesKeepGeneralPlaceholder(): void
    {
        $ca = (new EventTypeObrok())->getContentArbiterGuest();

        self::assertSame('detail.language-placeholder', $ca->languages->placeholder);
    }

    public function testBuddyAndKindergartenCopy(): void
    {
        $translations = Yaml::parseFile(__DIR__ . '/../../../../src/Event/EventType/Obrok/cs_obrok.yaml');
        self::assertIsArray($translations);
        self::assertIsArray($translations['detail']);

        self::assertSame(
            'Bereš s sebou děti do školky? Napiš sem jejich počet a věk, případně jméno partnera, pokud bude na akci.'
            . ' Vyplňuje jen jeden z rodičů.'
            . ' Údaje jsou orientační, finální přihlášení do školky proběhne blíž před akcí.',
            $translations['detail']['notice-helptext'],
        );
        self::assertSame(
            'Chceš dělat buddyho zahraničním servisákům? Napiš sem „ano“ a jaké jazyky zvládáš a na jaké úrovni.',
            $translations['detail']['language-helptext'],
        );
        self::assertSame('ano, angličtina B1, němčina pasivně', $translations['detail']['language-ist-placeholder']);
        self::assertArrayNotHasKey('language-placeholder', $translations['detail']);
    }

    public function testIstNotesHaveKindergartenHelpText(): void
    {
        $ca = (new EventTypeObrok())->getContentArbiterIst();

        self::assertSame('detail.notice-helptext', $ca->notes->helpText);
    }

    public function testRolesUploadOnlyUnder18ParentalConsent(): void
    {
        $eventType = new EventTypeObrok();

        foreach ([
            $eventType->getContentArbiterIst(),
            $eventType->getContentArbiterTroopLeader(),
            $eventType->getContentArbiterTroopParticipant(),
        ] as $ca) {
            self::assertTrue($ca->parentalConsent->allowed);
            self::assertTrue($ca->parentalConsent->required);
            self::assertFalse($ca->parentalConsent->editableAfterLock);
            self::assertSame(AgeGroup::Under18, $ca->parentalConsent->ageGroup);
            self::assertSame('detail.parentalConsent-helptext', $ca->parentalConsent->helpText);
            self::assertFalse($ca->hospitalConsent->allowed);
            self::assertFalse($ca->childWorkCert->allowed);
            self::assertFalse($ca->adultEventCert->allowed);
        }
    }

    public function testParentalConsentUsesGuardianWording(): void
    {
        $translations = Yaml::parseFile(__DIR__ . '/../../../../src/Event/EventType/Obrok/cs_obrok.yaml');
        self::assertIsArray($translations);
        self::assertIsArray($translations['detail']);

        self::assertSame(
            'Souhlas zákonného zástupce s účastí na akci',
            $translations['detail']['parentalConsent'],
        );
        self::assertArrayNotHasKey('hospitalConsent-helptext', $translations['detail']);
    }

    public function testTroopRolesHaveUnder18GuardianContact(): void
    {
        $eventType = new EventTypeObrok();

        foreach ([$eventType->getContentArbiterTroopLeader(), $eventType->getContentArbiterTroopParticipant()] as $ca) {
            self::assertTrue($ca->emergencyContact->allowed);
            self::assertTrue($ca->emergencyContact->required);
            self::assertTrue($ca->emergencyContact->editableAfterLock);
            self::assertSame(AgeGroup::Under18, $ca->emergencyContact->ageGroup);
        }
    }

    public function testOrganizingTeamNotesHaveKindergartenHelpText(): void
    {
        $ca = (new EventTypeObrok())->getContentArbiterOrganizingTeam();

        self::assertSame('detail.notice-helptext', $ca->notes->helpText);
    }

    public function testGuardianContactIsRelabelled(): void
    {
        $translations = Yaml::parseFile(__DIR__ . '/../../../../src/Event/EventType/Obrok/cs_obrok.yaml');
        self::assertIsArray($translations);
        self::assertIsArray($translations['detail']);

        self::assertSame(
            'Kontakt na zákonného zástupce (jméno + telefon)',
            $translations['detail']['emergencyContact'],
        );
    }

    public function testMentalHealthIsRelabelled(): void
    {
        $czech = Yaml::parseFile(__DIR__ . '/../../../../src/Event/EventType/Obrok/cs_obrok.yaml');
        self::assertIsArray($czech);
        self::assertIsArray($czech['detail']);
        $english = Yaml::parseFile(__DIR__ . '/../../../../src/Event/EventType/Obrok/en_obrok.yaml');
        self::assertIsArray($english);
        self::assertIsArray($english['detail']);

        self::assertSame('Duševní zdraví a potřeby', $czech['detail']['psychicalIssues']);
        self::assertSame('Mental health and needs', $english['detail']['psychicalIssues']);
    }

    public function testOffersNoDeals(): void
    {
        $troopLeader = new TroopLeader();
        $troopLeader->tieCode = 'ABC123';

        self::assertSame([], (new EventTypeObrok())->getEventDeals($troopLeader));
    }

    public function testPrintedHandbookLabelPrefersPrint(): void
    {
        $translations = Yaml::parseFile(__DIR__ . '/../../../../src/Event/EventType/Obrok/cs_obrok.yaml');
        self::assertIsArray($translations);
        self::assertIsArray($translations['detail']);

        self::assertSame(
            'Preferuji tištěný handbook místo digitálního',
            $translations['detail']['printedHandbook-detail'],
        );
    }

    public function testHealthPlaceholderOmitsMedicaments(): void
    {
        $obrok = Yaml::parseFile(__DIR__ . '/../../../../src/Event/EventType/Obrok/cs_obrok.yaml');
        $base = Yaml::parseFile(__DIR__ . '/../../../../src/Templates/cs.yaml');
        self::assertIsArray($obrok);
        self::assertIsArray($obrok['detail']);
        self::assertIsArray($base);
        self::assertIsArray($base['detail']);

        self::assertSame('alergie, dlouhodobé problémy', $obrok['detail']['issues-placeholder']);
        self::assertSame('alergie, pravidelné léky, dlouhodobé problémy', $base['detail']['issues-placeholder']);
    }

    public function testNoLinksToOldObrokWebsite(): void
    {
        $contents = file_get_contents(__DIR__ . '/../../../../src/Event/EventType/Obrok/cs_obrok.yaml');

        self::assertIsString($contents);
        self::assertStringNotContainsString('obrok24.cz', $contents);
        self::assertStringContainsString("href='https://obrok.skaut.cz/registrace'", $contents);
    }
}
