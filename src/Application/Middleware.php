<?php

declare(strict_types=1);

namespace kissj\Application;

use kissj\ErrorHandlerGetter;
use kissj\Middleware\ContentSecurityPolicyMiddleware;
use kissj\Middleware\EntityNotFoundMiddleware;
use kissj\Middleware\EventInfoMiddleware;
use kissj\Middleware\LocalizationResolverMiddleware;
use kissj\Middleware\MonologContextMiddleware;
use kissj\Middleware\PhoneDetectionMiddleware;
use kissj\Settings\EnvSettings;
use kissj\Telemetry\Sentry\ContextMiddleware;
use kissj\Telemetry\Sentry\HttpContextMiddleware;
use kissj\Telemetry\Sentry\TransactionMiddleware;
use kissj\Middleware\UserAuthenticationMiddleware;
use Middlewares\TrailingSlash;
use Psr\Container\ContainerInterface;
use Selective\BasePath\BasePathMiddleware;
use Slim\App;
use Slim\Middleware\ContentLengthMiddleware;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;
use Zeuxisoo\Whoops\Slim\WhoopsMiddleware;

class Middleware
{
    /**
     * @param App<ContainerInterface> $app
     * @return App<ContainerInterface>
     */
    public function addMiddlewaresInto(App $app): App
    {
        // CONTENT LENGTH
        $app->add(new ContentLengthMiddleware());

        // ENTITY NOT FOUND
        $app->add(EntityNotFoundMiddleware::class);

        // LOCALIZATION RESOLVER
        // https://github.com/willdurand/Negotiation
        $app->add(LocalizationResolverMiddleware::class);

        // PHONE OR COMPUTER
        $app->add(PhoneDetectionMiddleware::class);

        // Monolog additional context
        $app->add(MonologContextMiddleware::class);

        // additional context for telemetry
        $app->add(ContextMiddleware::class);

        // USER AUTHENTICATION
        $app->add(UserAuthenticationMiddleware::class);

        // EVENT INFO
        $app->add(EventInfoMiddleware::class);

        // HTTP request context for telemetry
        $app->add(HttpContextMiddleware::class);

        // ROUTING
        $app->addRoutingMiddleware();
        $app->add(new BasePathMiddleware($app)); // must be after addRoutingMiddleware()

        // TWIG
        $app->add(TwigMiddleware::createFromContainer($app, Twig::class));

        // TRAILING SLASH REMOVER
        $app->add(new TrailingSlash(false)); // remove trailing slash

        // CONTENT SECURITY POLICY
        $app->add(ContentSecurityPolicyMiddleware::class);

        // DEBUGGER - keep as last as possible to execute as soon as possible
        $errorHandlers = [];
        $container = $app->getContainer();
        if ($container === null) {
            throw new \RuntimeException('Cannot get container');
        }
        if (EnvSettings::fromContainer($container)->debug === false) {
            $errorHandlers = [(new ErrorHandlerGetter($container))->getErrorHandler()];
        }
        $app->add(new WhoopsMiddleware([], $errorHandlers));

        // TELEMETRY - must be the absolute outermost middleware so that
        $app->add(TransactionMiddleware::class);

        return $app;
    }
}
