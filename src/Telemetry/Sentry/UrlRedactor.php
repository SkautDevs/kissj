<?php

declare(strict_types=1);

namespace kissj\Telemetry\Sentry;

use kissj\Middleware\DeviceSessionMiddleware;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\Logs\Log;

readonly class UrlRedactor
{
    public const string REDACTED = '<url-redacted>';

    private const string MASKED_VALUE = '<redacted>';

    private const array SAFE_BODY_FIELDS = [
        'contingent',
        'subcamp',
        'gender',
        'country',
        'tshirtShape',
        'tshirtSize',
        'scarf',
        'swimming',
        'arrivalDate',
        'departureDate',
        'driversLicense',
        'preferredPosition',
        'printedHandbook',

        'role',
        'roles',
        'action',
        'price',
        'newPrice',
        'count',
        'participantId',

        'sectionId',
        'capacity',
        'start',
        'end',
        'isAutoenrolled',
        'isExclusive',
        'programmeEnrolmentStart',
        'programmeEnrolmentEnd',

        'allowPatrols',
        'allowTroops',
        'allowIsts',
        'allowGuests',
        'allowOrganizingTeam',
        'allowTechnicalTeams',

        'minimalPatrolParticipantsCount',
        'maximalPatrolParticipantsCount',
        'minimalTroopParticipantsCount',
        'maximalTroopParticipantsCount',
        'maximalClosedParticipantsCount',
        'maximalClosedPatrolsCount',
        'maximalClosedTroopLeadersCount',
        'maximalClosedTroopParticipantsCount',
        'maximalClosedIstsCount',
        'maximalClosedGuestsCount',
        'maximalClosedOrganizingTeamCount',
    ];

    public static function redact(string $value): string
    {
        $value = preg_replace('~/tryLogin/[^/?#]+~', '/tryLogin/' . self::REDACTED, $value);
        if ($value === null) {
            return self::REDACTED;
        }

        $value = preg_replace('~\\\\/tryLogin\\\\/[^\\\\"?#]+~', '\\\\/tryLogin\\\\/' . self::REDACTED, $value);
        if ($value === null) {
            return self::REDACTED;
        }

        $value = preg_replace('~/programme/image/[a-f0-9]{32}~', '/programme/image/' . self::REDACTED, $value);
        if ($value === null) {
            return self::REDACTED;
        }

        $value = preg_replace(
            '~\\\\/programme\\\\/image\\\\/[a-f0-9]{32}~',
            '\\\\/programme\\\\/image\\\\/' . self::REDACTED,
            $value,
        );
        if ($value === null) {
            return self::REDACTED;
        }

        $value = preg_replace('~/deal/[a-f0-9]{64}~', '/deal/' . self::REDACTED, $value);
        if ($value === null) {
            return self::REDACTED;
        }

        $value = preg_replace('~\\\\/deal\\\\/[a-f0-9]{64}~', '\\\\/deal\\\\/' . self::REDACTED, $value);
        if ($value === null) {
            return self::REDACTED;
        }

        $value = preg_replace('~/entry/code/[^/?#\s"\'`]+~', '/entry/code/' . self::REDACTED, $value);
        if ($value === null) {
            return self::REDACTED;
        }

        $value = preg_replace(
            '~\\\\/entry\\\\/code\\\\/[^\\\\"?#\s]+~',
            '\\\\/entry\\\\/code\\\\/' . self::REDACTED,
            $value,
        );
        if ($value === null) {
            return self::REDACTED;
        }

        $value = preg_replace('~(^|[?&])(ot_token|ttl_token)=[^&#]*~', '${1}${2}=' . self::REDACTED, $value);
        if ($value === null) {
            return self::REDACTED;
        }

        $value = preg_replace('~(^|[?&])kod=[^&#\s"\'`\\\\]*~', '${1}kod=' . self::REDACTED, $value);
        if ($value === null) {
            return self::REDACTED;
        }

        // the login token in any other spelling: encoded, escaped, in capitals or in the middle of a text
        $value = preg_replace('~(kod(?:=|%3D))[0-9a-f]{64,}~i', '${1}' . self::REDACTED, $value);
        if ($value === null) {
            return self::REDACTED;
        }

        $value = preg_replace('~fioapi\.fio\.cz(\\\\?/)[^\s"\'`]*~i', 'fioapi.fio.cz${1}' . self::REDACTED, $value);
        if ($value === null) {
            return self::REDACTED;
        }

        $value = preg_replace('~(/|\\\\/)[a-f0-9]{32}(?=/|\\\\/|[?#\s"\'`]|$)~', '${1}' . self::REDACTED, $value);
        if ($value === null) {
            return self::REDACTED;
        }

        $value = preg_replace('~(?:\R|\\\\n)(?:DETAIL|LINE \d+):.*~s', '', $value);
        if ($value === null) {
            return self::REDACTED;
        }

        return $value;
    }

    public static function scrub(Event $event): Event
    {
        $transaction = $event->getTransaction();
        if ($transaction !== null) {
            $event->setTransaction(self::redact($transaction));
        }

        $request = $event->getRequest();
        foreach (['url', 'query_string'] as $key) {
            $value = $request[$key] ?? null;
            if (is_string($value)) {
                $request[$key] = self::redact($value);
            }
        }

        if (array_key_exists('data', $request)) {
            $request['data'] = self::maskBody($request['data']);
        }

        $headers = $request['headers'] ?? null;
        if (is_array($headers)) {
            $request['headers'] = self::redactHeaders($headers);
        }

        $event->setRequest($request);

        $httpContext = $event->getContexts()['http'] ?? null;
        if (is_array($httpContext)) {
            $url = $httpContext['url'] ?? null;
            if (is_string($url)) {
                $httpContext['url'] = self::redact($url);
                $event->setContext('http', $httpContext);
            }
        }

        $message = $event->getMessage();
        if ($message !== null) {
            $formatted = $event->getMessageFormatted();
            $event->setMessage(
                self::redact($message),
                array_map(self::redact(...), $event->getMessageParams()),
                $formatted === null ? null : self::redact($formatted),
            );
        }

        // the Monolog handler copies the URL of the request here
        $event->setExtra(self::redactValues($event->getExtra()));

        self::scrubSpans($event);
        self::scrubBreadcrumbs($event);
        self::scrubExceptions($event);

        return $event;
    }

    public static function scrubLog(Log $log): Log
    {
        $log->setBody(self::redact($log->getBody()));

        foreach ($log->attributes()->all() as $key => $attribute) {
            $value = $attribute->getValue();
            if (is_string($value)) {
                $log->setAttribute($key, self::redact($value));
            }
        }

        return $log;
    }

    private static function scrubSpans(Event $event): void
    {
        foreach ($event->getSpans() as $span) {
            $description = $span->getDescription();
            if ($description !== null) {
                $span->setDescription(self::redact($description));
            }

            foreach ($span->getData() as $key => $value) {
                if (is_string($value)) {
                    $span->setData([$key => self::redact($value)]);
                }
            }
        }
    }

    private static function scrubBreadcrumbs(Event $event): void
    {
        $event->setBreadcrumb(array_map(self::scrubBreadcrumb(...), $event->getBreadcrumbs()));
    }

    private static function scrubBreadcrumb(Breadcrumb $breadcrumb): Breadcrumb
    {
        $message = $breadcrumb->getMessage();
        if ($message !== null) {
            $breadcrumb = $breadcrumb->withMessage(self::redact($message));
        }

        foreach ($breadcrumb->getMetadata() as $name => $value) {
            if (is_string($value)) {
                $breadcrumb = $breadcrumb->withMetadata($name, self::redact($value));
            }
        }

        return $breadcrumb;
    }

    /**
     * The SDK hands over the raw text of a body whose Content-Type is not exactly application/json or whose JSON is
     * broken. Text that does not decode could hold a secret in any form, so none of it is sent.
     */
    private static function maskBody(mixed $body): mixed
    {
        if (is_string($body)) {
            $body = json_decode($body, true);
        }

        if (is_array($body) === false) {
            return self::MASKED_VALUE;
        }

        return array_replace(
            array_fill_keys(array_keys($body), self::MASKED_VALUE),
            self::redactValues(array_intersect_key($body, array_flip(self::SAFE_BODY_FIELDS))),
        );
    }

    private static function scrubExceptions(Event $event): void
    {
        foreach ($event->getExceptions() as $exception) {
            $exception->setValue(self::redact($exception->getValue()));
        }
    }

    /**
     * @param array<mixed> $headers
     * @return array<mixed>
     */
    private static function redactHeaders(array $headers): array
    {
        foreach ($headers as $name => $value) {
            if (strcasecmp((string)$name, DeviceSessionMiddleware::HEADER) === 0) {
                $headers[$name] = self::REDACTED;
                continue;
            }

            if (is_string($value)) {
                $headers[$name] = self::redact($value);
                continue;
            }

            if (is_array($value)) {
                $headers[$name] = array_map(
                    static fn (mixed $item): mixed => is_string($item) ? self::redact($item) : $item,
                    $value,
                );
            }
        }

        return $headers;
    }

    /**
     * @template TKey of array-key
     * @param array<TKey, mixed> $values
     * @return array<TKey, mixed>
     */
    private static function redactValues(array $values): array
    {
        return array_map(
            static fn (mixed $value): mixed => match (true) {
                is_string($value) => self::redact($value),
                is_array($value) => self::redactValues($value),
                default => $value,
            },
            $values,
        );
    }
}
