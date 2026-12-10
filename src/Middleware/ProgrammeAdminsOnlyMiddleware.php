<?php

namespace kissj\Middleware;

use kissj\Authorization\AccessRefusal;
use kissj\Authorization\RefusalException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as ResponseHandler;

class ProgrammeAdminsOnlyMiddleware extends BaseMiddleware
{
    public function process(Request $request, ResponseHandler $handler): Response
    {
        if ($this->getUser($request)->role->isEligibleToManageProgrammes() === false) {
            throw new RefusalException(AccessRefusal::ProgrammeAdminOnly);
        }

        return $handler->handle($request);
    }
}
