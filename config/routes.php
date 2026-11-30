<?php

declare(strict_types=1);

use JuryTool\Action\Admin\CampaignActions;
use JuryTool\Action\FileActions;
use JuryTool\Action\ReportActions;
use JuryTool\Action\Admin\CommonsActions;
use JuryTool\Action\Admin\ImageReviewActions;
use JuryTool\Action\Admin\ProjectActions;
use JuryTool\Action\Admin\RoundActions;
use JuryTool\Action\Admin\UserActions;
use JuryTool\Action\Auth\AuthActions;
use JuryTool\Action\Jury\JuryActions;
use JuryTool\Action\Jury\MeetingActions;
use JuryTool\Middleware\RequireRole;
use JuryTool\Service\AccessControl;
use JuryTool\Support\Json;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

return function (App $app): void {
    // Scoped authorisation needs the container; the role middleware is a
    // coarse gate and each action re-checks against the actual project or
    // campaign it is acting on.
    $access = $app->getContainer()->get(AccessControl::class);

    // The OAuth callback is also reachable at the top level, because the
    // URL registered with Wikimedia must match byte for byte and a shorter
    // one is easier to get right. It is declared before the SPA catch-all
    // so Vue Router can never shadow it.
    $app->get('/wikicallback', [AuthActions::class, 'oauthCallback']);

    // For Toolforge's --health-check-path: an HTTP check that confirms PHP
    // itself can answer, rather than the default TCP check, which only
    // confirms something is listening on the port — true the instant the
    // process binds it, well before lighttpd/php-fpm can actually serve a
    // request. A closure rather than an Action class on purpose: nothing
    // here should depend on the database or anything else that could turn
    // an unrelated outage into every request during a deploy racing an
    // unready pod, which is the whole reason this route exists.
    $app->get('/api/health', function (Request $request, Response $response): Response {
        return Json::write($response, ['status' => 'ok']);
    });

    $app->group('/api', function (RouteCollectorProxy $api) use ($access): void {
        // --- Authentication -------------------------------------------
        $api->get('/auth/me', [AuthActions::class, 'me']);
        $api->post('/auth/login', [AuthActions::class, 'login']);
        $api->post('/auth/logout', [AuthActions::class, 'logout']);
        $api->get('/auth/wikimedia', [AuthActions::class, 'oauthStart']);
        $api->get('/auth/callback', [AuthActions::class, 'oauthCallback']);

        // Published results reports: public by design, no sign-in needed.
        $api->get('/public/reports', [ReportActions::class, 'index']);
        $api->get('/public/reports/{slug}', [ReportActions::class, 'show']);
        $api->get('/public/files', [FileActions::class, 'lookup']);

        // --- Juror ----------------------------------------------------
        $api->group('', function (RouteCollectorProxy $jury) use ($access): void {
            $jury->get('/my/rounds', [JuryActions::class, 'myRounds']);
            $jury->get('/my/rounds/{id}', [JuryActions::class, 'round']);
            $jury->get('/my/rounds/{id}/queue', [JuryActions::class, 'queue']);
            $jury->get('/my/rounds/{id}/gallery', [JuryActions::class, 'gallery']);
            $jury->get('/my/rounds/{id}/votes', [JuryActions::class, 'previousVotes']);
            $jury->post('/my/rounds/{id}/rank', [JuryActions::class, 'rank']);
            $jury->post('/my/images/{imageId}/vote', [JuryActions::class, 'vote']);
            $jury->post('/my/images/{imageId}/skip', [JuryActions::class, 'skip']);
            $jury->post('/my/images/{imageId}/favorite', [JuryActions::class, 'favorite']);
            $jury->post('/my/images/{imageId}/comment', [JuryActions::class, 'comment']);
            $jury->post('/my/images/{imageId}/flag', [JuryActions::class, 'flag']);
            $jury->delete('/my/images/{imageId}/flag', [JuryActions::class, 'unflag']);

            // Final jury meeting. Asynchronous by design: the panel usually
            // talks over a video call and records the outcome here.
            $jury->get('/meetings/{id}', [MeetingActions::class, 'show']);
            $jury->post('/meetings/{id}/order', [MeetingActions::class, 'reorder']);
            $jury->get('/meetings/{id}/proposals', [MeetingActions::class, 'proposals']);
            $jury->post('/meetings/{id}/proposals', [MeetingActions::class, 'propose']);
            $jury->get('/meetings/{id}/conflicts', [MeetingActions::class, 'conflicts']);
            $jury->post('/meetings/{id}/images/{imageId}/opinions', [MeetingActions::class, 'opine']);
            $jury->post('/meetings/opinions/{opinionId}/endorse', [MeetingActions::class, 'endorse']);
            $jury->get('/meetings/{id}/images/{imageId}/comments', [MeetingActions::class, 'imageComments']);
            $jury->post('/meetings/{id}/images/{imageId}/comments', [MeetingActions::class, 'comment']);
            $jury->post('/meetings/{id}/comments', [MeetingActions::class, 'comment']);
            $jury->patch('/meetings/comments/{commentId}', [MeetingActions::class, 'editComment']);
            $jury->post('/meetings/{id}/finalize', [MeetingActions::class, 'finalize']);
            $jury->post('/meetings/{id}/reopen', [MeetingActions::class, 'reopen']);
        })->add(RequireRole::jury($access));

        // --- Projects. Visibility is scoped inside the actions, since a
        // juror may see the project of a round they judge without holding
        // any role over it.
        $api->group('', function (RouteCollectorProxy $proj) use ($access): void {
            $proj->get('/projects', [ProjectActions::class, 'list']);
            $proj->get('/projects/{id}', [ProjectActions::class, 'show']);
            $proj->post('/projects', [ProjectActions::class, 'create']);
            $proj->patch('/projects/{id}', [ProjectActions::class, 'update']);
            $proj->delete('/projects/{id}', [ProjectActions::class, 'delete']);
            $proj->post('/projects/{id}/leads', [ProjectActions::class, 'appointLead']);
            $proj->delete('/projects/{id}/leads/{userId}', [ProjectActions::class, 'removeLead']);
        })->add(RequireRole::jury($access));

        // --- Organizer: runs the contest, including all round management
        $api->group('', function (RouteCollectorProxy $org) use ($access): void {
            $org->post('/campaigns/{id}/organizers', [CampaignActions::class, 'appointOrganizer']);
            $org->delete('/campaigns/{id}/organizers/{userId}', [CampaignActions::class, 'removeOrganizer']);
            $org->get('/commons/users', [CommonsActions::class, 'searchUsers']);
            $org->get('/commons/categories', [CommonsActions::class, 'searchCategories']);
            // Whether imports are running off the replica or the API.
            $org->get('/commons/status', [CommonsActions::class, 'status']);

            $org->get('/campaigns', [CampaignActions::class, 'list']);
            $org->post('/campaigns', [CampaignActions::class, 'create']);
            $org->post('/campaigns/{id}/reimport', [CampaignActions::class, 'reimport']);
            $org->put('/campaigns/{id}/participants', [CampaignActions::class, 'setParticipants']);
            $org->get('/campaigns/{id}', [CampaignActions::class, 'show']);
            $org->patch('/campaigns/{id}', [CampaignActions::class, 'update']);
            $org->get('/campaigns/{id}/activity', [CampaignActions::class, 'activity']);
            $org->get('/campaigns/{id}/report', [ReportActions::class, 'status']);
            $org->post('/campaigns/{id}/report', [ReportActions::class, 'publish']);
            $org->delete('/campaigns/{id}/report', [ReportActions::class, 'unpublish']);

            $org->post('/campaigns/{campaignId}/rounds', [RoundActions::class, 'create']);
            $org->get('/rounds/{id}', [RoundActions::class, 'show']);
            $org->patch('/rounds/{id}', [RoundActions::class, 'update']);
            $org->delete('/rounds/{id}', [RoundActions::class, 'delete']);
            $org->post('/rounds/{id}/state/{state}', [RoundActions::class, 'transition']);
            $org->post('/rounds/{id}/allocate', [RoundActions::class, 'allocate']);
            // Before /import/{sourceId}/retry, so "preview" is not read as
            // a source id.
            $org->get('/rounds/{id}/import/preview', [RoundActions::class, 'importPreview']);
            $org->post('/rounds/{id}/import', [RoundActions::class, 'import']);
            $org->post('/rounds/{id}/import/{sourceId}/retry', [RoundActions::class, 'retryImport']);
            $org->get('/rounds/{id}/thresholds', [RoundActions::class, 'thresholds']);
            $org->post('/rounds/{id}/jurors/{jurorId}/replace', [RoundActions::class, 'replaceJuror']);
            $org->get('/rounds/{id}/images', [RoundActions::class, 'images']);
            $org->get('/rounds/{id}/flags', [ImageReviewActions::class, 'flagged']);
            $org->post('/rounds/{id}/images/{imageId}/disqualify', [ImageReviewActions::class, 'disqualify']);
            $org->post('/rounds/{id}/images/{imageId}/requalify', [ImageReviewActions::class, 'requalify']);
            $org->post('/rounds/{id}/images/{imageId}/flags/dismiss', [ImageReviewActions::class, 'dismissFlags']);
            $org->get('/rounds/{id}/results', [RoundActions::class, 'results']);
            $org->get('/rounds/{id}/export', [RoundActions::class, 'export']);
            $org->post('/rounds/{id}/derive/preview', [RoundActions::class, 'previewDerivation']);
            $org->post('/rounds/{id}/derive', [RoundActions::class, 'derive']);
            $org->post('/rounds/{id}/meeting', [RoundActions::class, 'createMeeting']);
        })->add(RequireRole::organizer($access));

        // --- Administrator: campaigns themselves, and the admin dashboard
        $api->group('', function (RouteCollectorProxy $admin) use ($access): void {
            $admin->delete('/campaigns/{id}', [CampaignActions::class, 'delete']);

            // Undoing an accidental finalize. Deliberately here rather than
            // with the organizer's round routes above — see RoundActions.
            $admin->post('/rounds/{id}/reopen', [RoundActions::class, 'reopen']);

            $admin->get('/admin/overview', [UserActions::class, 'overview']);
            $admin->get('/admin/rounds', [RoundActions::class, 'listAll']);
            $admin->get('/admin/activity', [UserActions::class, 'activity']);

            $admin->get('/admin/users', [UserActions::class, 'list']);
            $admin->post('/admin/users', [UserActions::class, 'create']);
            $admin->patch('/admin/users/{id}', [UserActions::class, 'update']);
            $admin->patch('/admin/users/{id}/role', [UserActions::class, 'setRole']);
            $admin->patch('/admin/users/{id}/active', [UserActions::class, 'setActive']);
            $admin->post('/admin/users/{id}/password', [UserActions::class, 'resetPassword']);

            // Where a user's authority actually comes from: the role column
            // is only a summary of these scoped grants.
            $admin->get('/admin/users/{id}/roles', [UserActions::class, 'roles']);
            $admin->post('/admin/users/{id}/roles', [UserActions::class, 'grantRole']);
            $admin->delete('/admin/users/{id}/roles/{grantId}', [UserActions::class, 'revokeRole']);

            $admin->delete('/admin/users/{id}', [UserActions::class, 'delete']);
        })->add(RequireRole::admin($access));
    });

    // Anything that is not the API belongs to the SPA, which owns its own
    // client-side routing: serve the built index.html and let Vue Router
    // resolve the path.
    $app->get('/{path:.*}', function (Request $request, Response $response, array $args): Response {
        $public = dirname(__DIR__) . '/public';
        $path = (string) ($args['path'] ?? '');

        // Static files reach this route rather than a web server's static
        // handler, and answering them with index.html hands a browser HTML
        // where it asked for a stylesheet — which it then refuses, leaving
        // the page unstyled. Serve the real file.
        //
        // Two shapes are allowed: a plain filename at the docroot
        // (favicon.ico, logo.svg, robots.txt) and anything under assets/,
        // which is where Vite writes the bundles. Both are matched
        // strictly, so no path can contain a segment that climbs out of
        // public/.
        $isRootFile = $path !== '' && !str_contains($path, '/');
        $isAsset = (bool) preg_match('#^assets/[A-Za-z0-9._-]+$#', $path);

        if ($isRootFile || $isAsset) {
            $file = $public . '/' . $path;

            if (is_file($file)) {
                $types = [
                    'css' => 'text/css; charset=utf-8',
                    'js' => 'text/javascript; charset=utf-8',
                    'ico' => 'image/x-icon',
                    'svg' => 'image/svg+xml',
                    'png' => 'image/png',
                    'jpg' => 'image/jpeg',
                    'woff2' => 'font/woff2',
                    'webmanifest' => 'application/manifest+json',
                    'txt' => 'text/plain; charset=utf-8',
                    'xml' => 'application/xml',
                ];

                $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));

                if (isset($types[$extension])) {
                    $contents = (string) file_get_contents($file);

                    $response->getBody()->write($contents);

                    // Content-Length matters in front of lighttpd: without
                    // it mod_compress has no size to work from and the
                    // browser receives a truncated body — a stylesheet that
                    // arrives empty rather than failing outright, so the
                    // page renders unstyled with a 200 in the network log.
                    return $response
                        ->withHeader('Content-Type', $types[$extension])
                        ->withHeader('Content-Length', (string) strlen($contents));
                }
            }
        }

        $index = $public . '/index.html';

        if (!is_file($index)) {
            $response->getBody()->write(
                'Frontend is not built yet. Run "pnpm install && pnpm run build" in frontend/.'
            );

            return $response->withStatus(503)->withHeader('Content-Type', 'text/plain');
        }

        $response->getBody()->write((string) file_get_contents($index));

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    });
};
