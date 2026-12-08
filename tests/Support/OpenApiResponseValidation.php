<?php

declare(strict_types=1);

namespace Tests\Support;

use kissj\Api\OpenApiGenerator;
use League\OpenAPIValidation\PSR7\Exception\ValidationFailed;
use League\OpenAPIValidation\PSR7\PathFinder;
use League\OpenAPIValidation\PSR7\ResponseValidator;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use PHPUnit\Framework\ExpectationFailedException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

class OpenApiResponseValidation implements MiddlewareInterface
{
    private static ?ResponseValidator $validator = null;

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        $method = $request->getMethod();
        if ($method === 'OPTIONS') {
            return $response;
        }

        $path = $request->getUri()->getPath();
        $addresses = (new PathFinder(self::getValidator()->getSchema(), $path, strtolower($method)))->search();
        if ($addresses === []) {
            return $response;
        }

        try {
            self::getValidator()->validate($addresses[0], $response);
        } catch (ValidationFailed $exception) {
            throw new ExpectationFailedException(
                sprintf(
                    '%s %s does not match api/openapi.yaml: %s%s',
                    $method,
                    $path,
                    $exception->getMessage(),
                    $exception->getPrevious() === null ? '' : ' (' . $exception->getPrevious()->getMessage() . ')',
                ),
                null,
                $exception,
            );
        }
        $response->getBody()->rewind();

        return $response;
    }

    private static function getValidator(): ResponseValidator
    {
        return self::$validator ??= (new ValidatorBuilder())
            ->fromYamlFile(OpenApiGenerator::FILE)
            ->getResponseValidator();
    }
}
