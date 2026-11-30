<?php

declare(strict_types=1);

namespace JuryTool\Action;

use JuryTool\Domain\Entity\User;
use JuryTool\Middleware\AuthenticationMiddleware;
use JuryTool\Service\FileLookupService;
use JuryTool\Support\DomainException;
use JuryTool\Support\Json;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Looking a Commons file up by name. Public: signing in only widens what
 * is shown to campaigns the viewer runs.
 */
class FileActions
{
    public function __construct(private readonly FileLookupService $lookup)
    {
    }

    public function lookup(Request $request, Response $response): Response
    {
        $title = trim((string) ($request->getQueryParams()['title'] ?? ''));

        if ($title === '') {
            throw DomainException::badRequest('Give a file name, e.g. "Example.jpg", or a link to it on Commons.');
        }

        $viewer = $request->getAttribute(AuthenticationMiddleware::USER_ATTRIBUTE);

        return Json::write($response, $this->lookup->lookup($title, $viewer instanceof User ? $viewer : null));
    }
}
