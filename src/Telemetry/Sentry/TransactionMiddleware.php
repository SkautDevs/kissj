<?php

declare(strict_types=1);

namespace kissj\Telemetry\Sentry;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Sentry\SentrySdk;
use Sentry\Tracing\TransactionSource;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;
use Slim\Routing\RouteContext;
use Throwable;

use function Sentry\continueTrace;

readonly class TransactionMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        // secrets have to go here already: the SDK copies the name to the trace header, which UrlRedactor cannot reach
        $normalized = preg_replace(
            [
                '@(?<=/entry/code/)[^/]+@',
                '@(?<=/)\d+(?=/|$)@',
                '@(?<=/)[a-f0-9]{32}(?=/|$)@',
                '@(?<=/)[a-f0-9]{64}(?=/|$)@',
            ],
            ['{entryCode}', '{id}', '{file}', '{token}'],
            $path,
        ) ?? $path;

        $context = continueTrace(
            $request->getHeaderLine('sentry-trace'),
            $request->getHeaderLine('baggage'),
        )
            ->setName($request->getMethod() . ' ' . $normalized)
            ->setSource(TransactionSource::route())
            ->setOp('http.server');

        $hub = SentrySdk::getCurrentHub();
        $previousSpan = $hub->getSpan();
        $transaction = $hub->startTransaction($context);
        $hub->setSpan($transaction);

        try {
            $response = $handler->handle($request);
            $transaction->setHttpStatus($response->getStatusCode());

            return $response;
        } catch (HttpNotFoundException | HttpMethodNotAllowedException $e) {
            $transaction->setHttpStatus($e->getCode());
            if ($e->getRequest()->getAttribute(RouteContext::ROUTE) === null) {
                $transaction->setName('unmatched route');
                $transaction->getMetadata()->setSource(TransactionSource::custom());
            }

            throw $e;
        } catch (Throwable $e) {
            $transaction->setHttpStatus(500);

            throw $e;
        } finally {
            $transaction->finish();
            $hub->setSpan($previousSpan);
        }
    }

    public static function finishCurrent(int $httpStatus): void
    {
        $transaction = SentrySdk::getCurrentHub()->getTransaction();
        if ($transaction === null) {
            return;
        }

        $transaction->setHttpStatus($httpStatus);
        $transaction->finish();
    }
}
