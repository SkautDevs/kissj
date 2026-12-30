<?php

declare(strict_types=1);

namespace kissj\Telemetry;

enum MetricName: string
{
    case EmailsFailed = 'emails.failed';
    case EmailsSent = 'emails.sent';

    case LoginTokensCreated = 'login_tokens.created';
    case LoginTokensExchanged = 'login_tokens.exchanged';

    case OrdersExpired = 'orders.expired';
    case OrdersPlaced = 'orders.placed';
    case OrdersRefunded = 'orders.refunded';
    case OrdersReleased = 'orders.released';

    case PairingsApproved = 'pairings.approved';
    case PairingsPurged = 'pairings.purged';
    case PairingsRefused = 'pairings.refused';
    case PairingsStarted = 'pairings.started';

    case ParticipantsAdminEdited = 'participants.admin_edited';

    case PaymentsBankFetchFailed = 'payments.bank_fetch_failed';
    case PaymentsCancelled = 'payments.cancelled';
    case PaymentsConfirmed = 'payments.confirmed';
    case PaymentsMarkedPaired = 'payments.marked_paired';
    case PaymentsMarkedUnrelated = 'payments.marked_unrelated';
    case PaymentsMatched = 'payments.matched';
    case PaymentsPriceChanged = 'payments.price_changed';
    case PaymentsTransferred = 'payments.transferred';

    case PdfsGenerated = 'pdfs.generated';
    case PdfsGenerationTime = 'pdfs.generation_time';

    case ProgrammesEnrolled = 'programmes.enrolled';
    case ProgrammesEnrolmentRefused = 'programmes.enrolment_refused';
    case ProgrammesSwapped = 'programmes.swapped';
    case ProgrammesWithdrawn = 'programmes.withdrawn';

    case RegistrationsApproved = 'registrations.approved';
    case RegistrationsCreated = 'registrations.created';
    case RegistrationsDenied = 'registrations.denied';
    case RegistrationsEditedAfterLock = 'registrations.edited_after_lock';
    case RegistrationsLocked = 'registrations.locked';

    case SessionsRevoked = 'sessions.revoked';
}
