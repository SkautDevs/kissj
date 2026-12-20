<?php

declare(strict_types=1);

namespace kissj\Participant;

use DateTimeInterface;
use kissj\Orm\EntityDatetime;
use kissj\Participant\Patrol\PatrolParticipant;
use kissj\Participant\TechnicalTeam\TechnicalTeamLeader;
use kissj\Participant\TechnicalTeam\TechnicalTeamParticipant;
use kissj\Deal\Deal;
use kissj\Payment\Payment;
use kissj\Payment\PaymentStatus;
use kissj\User\User;
use kissj\User\UserStatus;
use LeanMapper\Exception\Exception as LeanMapperException;
use LeanMapper\Exception\MemberAccessException;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumber;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use LogicException;
use Ramsey\Uuid\Uuid;

/**
 * Master table for all participants, using Single Table Inheritance
 * All commons are here, entities are separated of course (:
 *
 * @property int                    $id
 * @property User|null              $user m:hasOne
 * @property ParticipantRole|null   $role m:passThru(roleFromString|roleToString) #needed for DB (see Mapper.php)
 *
 * @property string|null            $contingent
 * @property string|null            $firstName
 * @property string|null            $lastName
 * @property string|null            $nickname m:passThru(nicknameFromString)
 * @property string|null            $permanentResidence
 * @property string|null            $telephoneNumber
 * @property string|null            $gender
 * @property string|null            $country
 * @property string|null            $email
 * @property string|null            $scoutUnit
 * @property string|null            $languages
 * @property DateTimeInterface|null $birthDate m:passThru(dateFromString|dateToString)
 * @property string|null            $birthPlace
 * @property string|null            $healthProblems
 * @property string|null            $medicaments
 * @property string|null            $psychicalHealthProblems
 * @property string|null            $foodPreferences
 * @property string|null            $idNumber
 * @property string|null            $scarf
 * @property string|null            $swimming
 * @property string|null            $tshirt m:useMethods(getTshirt|setThirt)
 * @property DateTimeInterface|null $arrivalDate m:passThru(dateFromString|dateToString)
 * @property DateTimeInterface|null $departureDate (departue_date) m:passThru(dateFromString|dateToString)
 * @property string|null            $uploadedParentalConsentFilename
 * @property string|null            $uploadedParentalConsentOriginalFilename
 * @property string|null            $uploadedParentalConsentContenttype
 * @property string|null            $uploadedHospitalConsentFilename
 * @property string|null            $uploadedHospitalConsentOriginalFilename
 * @property string|null            $uploadedHospitalConsentContenttype
 * @property string|null            $uploadedChildWorkCertFilename
 * @property string|null            $uploadedChildWorkCertOriginalFilename
 * @property string|null            $uploadedChildWorkCertContenttype
 * @property string|null            $uploadedAdultEventCertFilename
 * @property string|null            $uploadedAdultEventCertOriginalFilename
 * @property string|null            $uploadedAdultEventCertContenttype
 * @property string|null            $skills
 * @property array|null             $preferredPosition m:useMethods(getPreferredPosition|setPreferredPosition)
 * @property string|null            $driversLicense
 * @property boolean|null           $printedHandbook
 * @property string|null            $notes
 * @property DateTimeInterface|null $registrationCloseDate m:passThru(dateFromString|dateToString)
 * @property DateTimeInterface|null $registrationApproveDate m:passThru(dateFromString|dateToString)
 * @property DateTimeInterface|null $registrationPayDate m:passThru(dateFromString|dateToString)
 * @property string                 $adminNote
 * @property string                 $tieCode
 * @property string                 $entryCode
 * @property DateTimeInterface|null $entryDate m:passThru(dateFromString|dateToString)
 * @property DateTimeInterface|null $leaveDate m:passThru(dateFromString|dateToString)
 * @property string|null            $emergencyContact
 * @property string|null            $subcamp
 * @property string|null            $internalUniqueId
 * @property string|null            $internalCommonId
 *
 * @property Payment[]              $payment m:belongsToMany
 * @property Deal[]                 $deals m:belongsToMany
 */
class Participant extends EntityDatetime
{
    protected ?string $tshirtSize = null;
    protected ?string $tshirtShape = null;

    protected const int TIE_CODE_LENGTH = 6;
    protected const string PREFERRED_POSITION_DELIMITER = ' & ';

    public const string FOOD_OTHER = 'detail.foodOther'; // refactor into ContentArbiter
    public const string FOOD_NO_EVENT_FOOD = 'detail.foodNoEventFood';
    public const string SCARF_NO = 'no'; // refactor into ContentArbiter
    public const string SCARF_YES = 'yes'; // refactor into ContentArbiter

    protected function initDefaults(): void
    {
        parent::initDefaults();
        $this->tieCode = $this->generateTieCode();
        $this->entryCode = Uuid::uuid4()->toString();
        $this->adminNote = '';
    }

    public const array FILE_ITEM_IDS = [
        'parentalConsent',
        'hospitalConsent',
        'childWorkCert',
        'adultEventCert',
    ];

    public function getValueForField(string $field): mixed
    {
        if (in_array($field, self::FILE_ITEM_IDS, true)) {
            $field = 'uploaded' . ucfirst($field) . 'OriginalFilename';
        }

        try {
            return $this->__get($field);
        } catch (MemberAccessException $e) {
            throw new LogicException('Unknown participant field: ' . $field, 0, $e);
        } catch (LeanMapperException $e) {
            if ($this->isDetached()) {
                return null;
            }
            throw $e;
        }
    }

    public function getOriginalFilenameForStoredFile(string $storedFilename): ?string
    {
        foreach (self::FILE_ITEM_IDS as $fileItemId) {
            if ($this->getUploadedFilename($fileItemId) === $storedFilename) {
                /** @var string|null $original */
                $original = $this->__get('uploaded' . ucfirst($fileItemId) . 'OriginalFilename');

                return $original;
            }
        }

        return null;
    }

    public function getUploadedFilename(string $fileItemId): ?string
    {
        if (!in_array($fileItemId, self::FILE_ITEM_IDS, true)) {
            throw new LogicException('Unknown file item id: ' . $fileItemId);
        }

        /** @var string|null $filename */
        $filename = $this->__get('uploaded' . ucfirst($fileItemId) . 'Filename');

        return $filename;
    }

    public function setUploadedFile(
        string $fileItemId,
        string $filename,
        ?string $originalFilename,
        ?string $contentType,
    ): void {
        if (!in_array($fileItemId, self::FILE_ITEM_IDS, true)) {
            throw new LogicException('Unknown file item id: ' . $fileItemId);
        }

        $prefix = 'uploaded' . ucfirst($fileItemId);
        $this->__set($prefix . 'Filename', $filename);
        $this->__set($prefix . 'OriginalFilename', $originalFilename);
        $this->__set($prefix . 'Contenttype', $contentType);
    }

    public function setUser(User $user): void
    {
        // else  LeanMapper \ Exception \ MemberAccessException
        // Cannot write to read-only property 'user' in entity kissj\Participant\Participant.
        $this->row->user_id = $user->id;
        $this->row->cleanReferencedRowsCache('user', 'user_id');
    }

    public function getUserButNotNull(): User
    {
        if ($this instanceof PatrolParticipant) {
            $patrolLeaderUser = $this->patrolLeader->user;
            if ($patrolLeaderUser === null) {
                throw new LogicException('Missing user for patrol leader ID ' . $this->patrolLeader->id);
            }

            return $patrolLeaderUser;
        }

        if ($this instanceof TechnicalTeamParticipant) {
            $technicalTeamLeaderUser = $this->technicalTeamLeader->user;
            if ($technicalTeamLeaderUser === null) {
                throw new LogicException('Missing user for technical team leader ID ' . $this->technicalTeamLeader->id);
            }

            return $technicalTeamLeaderUser;
        }

        if ($this->user === null) {
            throw new LogicException('Missing user for participant ID ' . $this->id);
        }

        return $this->user;
    }

    public function hasOwnUser(): bool
    {
        return $this->getRoleOrFail()->hasOwnUser();
    }

    // mirrors the transfer route gates (paid status + open transfer), so the dashboard never offers a link that bounces
    public function canTransferOwnerTicket(): bool
    {
        $user = $this->getUserButNotNull();

        return $user->status === UserStatus::Paid
            && $this instanceof TechnicalTeamLeader === false
            && $user->event->isOwnerTicketTransferOpen();
    }

    public function getOwnOrLeaderContingent(): ?string
    {
        return $this->contingent;
    }

    public function getRoleOrFail(): ParticipantRole
    {
        if ($this->role === null) {
            throw new LogicException('Missing role for participant ID: ' . $this->id);
        }

        return $this->role;
    }

    public function getTshirt(): ?string
    {
        if ($this->row->hasColumn('tshirt') === false) {
            return null;
        }

        /** @var string|null $tshirt */
        $tshirt = $this->row->tshirt;

        return $tshirt;
    }

    public function setTshirt(?string $shape, ?string $size): void
    {
        $this->row->tshirt = (new Tshirt($shape, $size))->toStored();
        $this->tshirtSize = $size;
        $this->tshirtShape = $shape;
    }

    public function getTshirtShape(): ?string
    {
        return Tshirt::fromStored($this->getTshirt())->shape;
    }

    public function getTshirtSize(): ?string
    {
        return Tshirt::fromStored($this->getTshirt())->size;
    }

    public function getFullName(): string
    {
        return ($this->firstName ?? '')
            . ' ' . ($this->lastName ?? '')
            . ($this->nickname !== null ? ' - ' . $this->nickname : '');
    }

    public function getFirstAndLastName(): string
    {
        return trim(($this->firstName ?? '') . ' ' . ($this->lastName ?? ''));
    }

    public function getPreferredName(): string
    {
        if ($this->nickname !== null) {
            return $this->nickname;
        }

        if ($this->firstName !== null && $this->firstName !== '') {
            return $this->firstName;
        }

        return $this->getFirstAndLastName();
    }

    public function isFullNameNotEmpty(): bool
    {
        return $this->getFullName() !== ' ';
    }

    public function getAgeAtStartOfEvent(): ?int
    {
        $birthDate = $this->birthDate;
        if ($birthDate === null) {
            return null;
        }

        return (int)$birthDate->diff($this->getUserButNotNull()->event->startDay)->format('%y');
    }

    /**
     * @return Payment[]
     */
    public function getPayments(): array
    {
        return $this->payment;
    }

    public function getFirstPaidPayment(): ?Payment
    {
        return $this->getAllPaidPayment()[0] ?? null;
    }

    /**
     * @return list<Payment>
     */
    public function getAllPaidPayment(): array
    {
        return array_values(array_filter(
            $this->getPayments(),
            fn (Payment $payment): bool => $payment->status === PaymentStatus::Paid,
        ));
    }

    /**
     * @return list<Payment>
     */
    public function getPaidPaymentsWithNonZeroPrice(): array
    {
        return array_values(array_filter(
            $this->getAllPaidPayment(),
            fn (Payment $payment): bool => (float)$payment->price > 0,
        ));
    }

    /**
     * @return Payment[]
     */
    public function getNoncanceledPayments(): array
    {
        // TODO optimalize
        return array_filter($this->payment, function (Payment $payment): bool {
            return $payment->status !== PaymentStatus::Canceled;
        });
    }

    public function countWaitingPayments(): int
    {
        // TODO optimalize
        return count(array_filter($this->payment, function (Payment $payment): bool {
            return $payment->status === PaymentStatus::Waiting;
        }));
    }

    public function canReturnToApproval(): bool
    {
        return $this->getUserButNotNull()->status === UserStatus::Approved
            && $this->hasOwnUser()
            && $this->countWaitingPayments() === 0
            && $this->countPaidPayments() === 0;
    }

    public function countPaidPayments(): int
    {
        // TODO optimalize
        return count(array_filter($this->payment, function (Payment $payment): bool {
            return $payment->status === PaymentStatus::Paid;
        }));
    }

    public function getQrParticipantInfoString(): string
    {
        return $this->entryCode;
    }

    /**
     * @return list<string>
     */
    protected function getPreferredPosition(): array
    {
        if ($this->row->hasColumn('preferred_position') === false) {
            return [];
        }

        /** @var ?string $prefferedPositionFromDb */
        $prefferedPositionFromDb = $this->row->preferred_position;
        if ($prefferedPositionFromDb === null || $prefferedPositionFromDb === '') {
            return [];
        }

        return explode(self::PREFERRED_POSITION_DELIMITER, (string)$prefferedPositionFromDb);
    }

    /**
     * @param string[] $positions
     */
    public function setPreferredPosition(array $positions): void
    {
        $this->row->preferred_position = implode(self::PREFERRED_POSITION_DELIMITER, $positions);
    }

    public function roleFromString(string $role): ParticipantRole
    {
        return ParticipantRole::from($role);
    }

    public function roleToString(ParticipantRole $role): string
    {
        return $role->value;
    }

    protected function nicknameFromString(?string $nickname): ?string
    {
        $trimmed = trim($nickname ?? '');

        return $trimmed === '' ? null : $trimmed;
    }

    public static function normalizeTelephoneNumber(string $raw): string
    {
        $collapsed = self::collapseTelephoneInput($raw);
        $parsed = self::parseValidTelephoneNumber($collapsed);
        if ($parsed !== null) {
            return PhoneNumberUtil::getInstance()->format($parsed, PhoneNumberFormat::INTERNATIONAL);
        }

        return $collapsed;
    }

    public static function isValidTelephoneNumber(string $raw): bool
    {
        return self::parseValidTelephoneNumber(self::collapseTelephoneInput($raw)) !== null;
    }

    private static function collapseTelephoneInput(string $raw): string
    {
        $collapsed = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $raw) ?? $raw);
        if (str_starts_with($collapsed, '00')) {
            return '+' . substr($collapsed, 2);
        }

        return $collapsed;
    }

    private static function parseValidTelephoneNumber(string $collapsed): ?PhoneNumber
    {
        if (preg_match('/\p{L}/u', $collapsed) !== 0) {
            return null;
        }

        $compact = str_replace([' ', '-'], '', $collapsed);
        $candidate = preg_match('/^42[01][0-9]{9}$/', $compact) === 1
            ? '+' . $compact
            : $collapsed;

        $phoneUtil = PhoneNumberUtil::getInstance();

        try {
            $parsed = $phoneUtil->parse($candidate, 'CZ');

            return $phoneUtil->isValidNumber($parsed) ? $parsed : null;
        } catch (NumberParseException) {
            return null;
        }
    }

    public function setTelephoneNumberNormalized(?string $raw): void
    {
        if ($raw === null) {
            $this->telephoneNumber = null;

            return;
        }

        $this->telephoneNumber = self::normalizeTelephoneNumber($raw);
        if ($this->telephoneNumber === '') {
            $this->telephoneNumber = null;
        }
    }

    public function regenerateTieCode(): void
    {
        $this->tieCode = $this->generateTieCode();
    }

    private function generateTieCode(): string
    {
        return substr(
            str_shuffle(str_repeat('ABCDEFGHJKLMNOPQRSTUVWXYZ', self::TIE_CODE_LENGTH * 9)),
            0,
            self::TIE_CODE_LENGTH,
        );
    }

    public function findDeal(string $slug): ?Deal
    {
        foreach ($this->deals as $deal) {
            if ($deal->slug === $slug) {
                return $deal;
            }
        }

        return null;
    }
}
