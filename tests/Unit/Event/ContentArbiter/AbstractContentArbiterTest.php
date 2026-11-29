<?php

declare(strict_types=1);

namespace Tests\Unit\Event\ContentArbiter;

use kissj\Event\AbstractContentArbiter;
use kissj\Event\ContentArbiter\ContentArbiterItem;
use kissj\Event\ContentArbiter\ContentArbiterItemType;
use kissj\Event\ContentArbiterIst;
use PHPUnit\Framework\TestCase;

class AbstractContentArbiterTest extends TestCase
{
    public function testGetAllItemsMatchesContentArbiterItemProperties(): void
    {
        $ca = new ContentArbiterIst();
        $items = $ca->getAllItems();

        self::assertContainsOnlyInstancesOf(ContentArbiterItem::class, $items);

        $reflection = new \ReflectionClass(AbstractContentArbiter::class);
        $expectedCount = 0;
        foreach ($reflection->getProperties() as $property) {
            if (
                $property->getType() instanceof \ReflectionNamedType
                && $property->getType()->getName() === ContentArbiterItem::class
            ) {
                $expectedCount++;
            }
        }

        self::assertCount($expectedCount, $items, 'getAllItems() must return all ContentArbiterItem properties');
    }

    public function testGetAllowedItemsFiltersDisabledFields(): void
    {
        $ca = new ContentArbiterIst();
        $allowedItems = $ca->getAllowedItems();
        $allowedIds = array_map(fn (ContentArbiterItem $item) => $item->slug, $allowedItems);

        // phone is disabled by default
        self::assertNotContains('telephoneNumber', $allowedIds);
        // firstName is enabled by default
        self::assertContains('firstName', $allowedIds);
    }

    public function testGetAllowedItemsSortedByOrder(): void
    {
        $ca = new ContentArbiterIst();
        $allowedItems = $ca->getAllowedItems();
        $orders = array_map(fn (ContentArbiterItem $item) => $item->order, $allowedItems);

        $sorted = $orders;
        sort($sorted);
        self::assertSame($sorted, $orders);
    }

    public function testDefaultAllowedMatchesOldBoolDefaults(): void
    {
        $ca = new ContentArbiterIst();

        // Fields that were true by default
        self::assertTrue($ca->firstName->allowed);
        self::assertTrue($ca->lastName->allowed);
        self::assertTrue($ca->nickname->allowed);
        self::assertTrue($ca->address->allowed);
        self::assertTrue($ca->gender->allowed);
        self::assertTrue($ca->birthDate->allowed);
        self::assertTrue($ca->health->allowed);
        self::assertTrue($ca->psychicalHealth->allowed);
        self::assertTrue($ca->notes->allowed);

        // Fields that were false by default
        self::assertFalse($ca->contingent->allowed);
        self::assertFalse($ca->patrolName->allowed);
        self::assertFalse($ca->phone->allowed);
        self::assertFalse($ca->country->allowed);
        self::assertFalse($ca->email->allowed);
        self::assertFalse($ca->tshirt->allowed);
        self::assertFalse($ca->parentalConsent->allowed);
        self::assertFalse($ca->hospitalConsent->allowed);
        self::assertFalse($ca->childWorkCert->allowed);
        self::assertFalse($ca->adultEventCert->allowed);
    }

    public function testEnablingFieldMakesItAppearInAllowed(): void
    {
        $ca = new ContentArbiterIst();
        $ca->phone->allowed = true;
        $allowedIds = array_map(fn (ContentArbiterItem $item) => $item->slug, $ca->getAllowedItems());

        self::assertContains('telephoneNumber', $allowedIds);
    }

    public function testPhoneFieldHasCorrectTypeAndPattern(): void
    {
        $ca = new ContentArbiterIst();
        self::assertSame(ContentArbiterItemType::Phone, $ca->phone->type);
        self::assertSame('(\+|00)[0-9 ]+|(42[01] ?)?[0-9]{3} ?[0-9]{3} ?[0-9]{3}', $ca->phone->pattern);
    }

    public function testTshirtFieldIsCompositeType(): void
    {
        $ca = new ContentArbiterIst();
        self::assertSame(ContentArbiterItemType::TshirtComposite, $ca->tshirt->type);
    }

    public function testLabelsMatchTemplateTranslationKeys(): void
    {
        $ca = new ContentArbiterIst();

        self::assertSame('detail.firstName', $ca->firstName->label);
        self::assertSame('detail.scoutNick', $ca->nickname->label);
        self::assertSame('detail.issues', $ca->health->label);
        self::assertSame('detail.psychicalIssues', $ca->psychicalHealth->label);
        self::assertSame('detail.foodHeader', $ca->food->label);
        self::assertSame('detail.swimSkill', $ca->swimming->label);
        self::assertSame('detail.notice', $ca->notes->label);
        self::assertSame('detail.language', $ca->languages->label);
    }

    public function testFileAndPositionItemsCarryHelpTexts(): void
    {
        $ca = new ContentArbiterIst();

        $slugs = ['parentalConsent', 'hospitalConsent', 'childWorkCert', 'adultEventCert', 'preferredPosition'];
        foreach ($slugs as $slug) {
            self::assertSame('detail.' . $slug . '-helptext', $ca->$slug->helpText);
            self::assertNull($ca->$slug->placeholder);
        }
    }

    public function testPlaceholdersMatchTemplateTranslationKeys(): void
    {
        $ca = new ContentArbiterIst();

        self::assertSame('detail.firstNamePlaceholder', $ca->firstName->placeholder);
        self::assertSame('detail.scoutNickPlaceholder', $ca->nickname->placeholder);
        self::assertSame('detail.issues-placeholder', $ca->health->placeholder);
        self::assertSame('detail.medicaments-placeholder', $ca->medicaments->placeholder);
        self::assertSame('detail.psychicalIssues-placeholder', $ca->psychicalHealth->placeholder);
        self::assertSame('detail.emergencyContact-placeholder', $ca->emergencyContact->placeholder);
        self::assertSame('detail.language-placeholder', $ca->languages->placeholder);
        self::assertSame('detail.skills-placeholder', $ca->skills->placeholder);
        self::assertSame('detail.notice-placeholder', $ca->notes->placeholder);
        self::assertSame('detail.idNumber-placeholder', $ca->idNumber->placeholder);
    }

    public function testFieldTypesMatchTemplateRendering(): void
    {
        $ca = new ContentArbiterIst();

        self::assertSame(ContentArbiterItemType::Text, $ca->address->type);
        self::assertSame(ContentArbiterItemType::Text, $ca->health->type);
        self::assertSame(ContentArbiterItemType::Text, $ca->medicaments->type);
        self::assertSame(ContentArbiterItemType::Text, $ca->psychicalHealth->type);
        self::assertSame(ContentArbiterItemType::Select, $ca->driver->type);
        self::assertSame(ContentArbiterItemType::Select, $ca->scarf->type);
        self::assertSame(ContentArbiterItemType::Textarea, $ca->notes->type);
    }

    public function testSelectOptionsMatchTemplateValues(): void
    {
        $ca = new ContentArbiterIst();

        self::assertSame(
            ['man' => 'detail.genderMan', 'woman' => 'detail.genderWoman', 'other' => 'detail.genderOther'],
            $ca->gender->options,
        );
        self::assertSame(
            [
                'detail.swimSkillNo' => 'detail.swimSkillNo',
                'detail.swimSkillLess50' => 'detail.swimSkillLess50',
                'detail.swimSkillMore50' => 'detail.swimSkillMore50',
            ],
            $ca->swimming->options,
        );
        self::assertSame(
            [
                'dont' => 'detail.driver-dont',
                'less 10000 km' => 'detail.driver-less10k',
                'more 10000 km' => 'detail.driver-more10k',
            ],
            $ca->driver->options,
        );
        self::assertSame(['yes' => 'detail.scarfYes', 'no' => 'detail.scarfNo'], $ca->scarf->options);
    }

    public function testArrivalAndDepartureDatesDefaultToEditableAfterLockWithHelpText(): void
    {
        $ca = new ContentArbiterIst();

        self::assertTrue($ca->arrivalDate->editableAfterLock);
        self::assertSame('detail.arrivalDate-helptext', $ca->arrivalDate->helpText);
        self::assertTrue($ca->departureDate->editableAfterLock);
        self::assertSame('detail.departureDate-helptext', $ca->departureDate->helpText);
    }

    public function testEditableAfterLockDefaultsToFalseForAllOtherFields(): void
    {
        $ca = new ContentArbiterIst();

        foreach ($ca->getAllItems() as $item) {
            if ($item === $ca->arrivalDate || $item === $ca->departureDate) {
                continue;
            }
            self::assertFalse(
                $item->editableAfterLock,
                'Field ' . $item->slug . ' should default to editableAfterLock=false',
            );
        }
    }

    public function testGetEditableAfterLockItemsReturnsEmptyWhenDatesNotAllowed(): void
    {
        $ca = new ContentArbiterIst();

        self::assertSame([], $ca->getEditableAfterLockItems());
    }

    public function testGetEditableAfterLockItemsReturnsDatesWhenAllowed(): void
    {
        $ca = new ContentArbiterIst();
        $ca->arrivalDate->allowed = true;
        $ca->departureDate->allowed = true;

        self::assertSame([$ca->arrivalDate, $ca->departureDate], $ca->getEditableAfterLockItems());
    }

    public function testGetEditableAfterLockItemsReturnsOnlyAllowedAndEditableAfterLock(): void
    {
        $ca = new ContentArbiterIst();
        $ca->health->editableAfterLock = true;
        $ca->notes->editableAfterLock = true;

        $items = $ca->getEditableAfterLockItems();
        $slugs = array_map(fn (ContentArbiterItem $item) => $item->slug, $items);

        self::assertCount(2, $items);
        self::assertContains('healthProblems', $slugs);
        self::assertContains('notes', $slugs);
    }

    public function testGetEditableAfterLockItemsExcludesDisallowedFields(): void
    {
        $ca = new ContentArbiterIst();
        // phone is allowed=false by default
        $ca->phone->editableAfterLock = true;

        $items = $ca->getEditableAfterLockItems();
        $slugs = array_map(fn (ContentArbiterItem $item) => $item->slug, $items);

        self::assertNotContains('telephoneNumber', $slugs);
    }

    public function testGetEditableAfterLockItemsSortedByOrder(): void
    {
        $ca = new ContentArbiterIst();
        $ca->notes->editableAfterLock = true; // order 500
        $ca->health->editableAfterLock = true; // order 190

        $items = $ca->getEditableAfterLockItems();
        $orders = array_map(fn (ContentArbiterItem $item) => $item->order, $items);

        $sorted = $orders;
        sort($sorted);
        self::assertSame($sorted, $orders);
    }

    public function testAdminOnlyItemIsNotParticipantEditable(): void
    {
        $ca = new ContentArbiterIst();
        $ca->subcamp->allowed = true;
        $ca->subcamp->adminOnly = true;
        $ca->subcamp->editableAfterLock = true;

        self::assertContains($ca->subcamp, $ca->getAllowedItems());
        self::assertNotContains($ca->subcamp, $ca->getParticipantEditableItems());
        self::assertNotContains($ca->subcamp, $ca->getEditableAfterLockItems());
        self::assertContains($ca->firstName, $ca->getParticipantEditableItems());
    }
}
