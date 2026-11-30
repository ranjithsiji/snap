<?php

declare(strict_types=1);

namespace JuryTool\Action;

use JuryTool\Domain\Entity\Campaign;
use JuryTool\Domain\Entity\CampaignReport;
use JuryTool\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use JuryTool\Middleware\AuthenticationMiddleware;
use JuryTool\Service\AccessControl;
use JuryTool\Service\ActivityLogger;
use JuryTool\Service\CampaignReportService;
use JuryTool\Support\CampaignSlug;
use JuryTool\Support\DomainException;
use JuryTool\Support\Json;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * A campaign's public results report.
 *
 * Organizers of the campaign publish, republish and unpublish it; once
 * published anyone can read it, signed in or not, which is the point of a
 * results page.
 */
class ReportActions
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessControl $access,
        private readonly CampaignReportService $reports,
        private readonly ActivityLogger $log,
    ) {
    }

    // --- Organizers --------------------------------------------------------

    /** Whether the campaign's report is published, and what it can be built from. */
    public function status(Request $request, Response $response, array $args): Response
    {
        $campaign = $this->campaign($request, $args['id']);
        $report = $this->reports->find($campaign);
        $final = $this->reports->winnersRound($campaign);

        return Json::write($response, [
            'report' => $report !== null ? $this->meta($report) : null,
            'winnersRound' => $final !== null
                ? ['id' => $final->getId(), 'name' => $final->getName(), 'method' => $final->getVotingMethod()->label()]
                : null,
            'maxWinners' => CampaignReportService::MAX_WINNERS,
        ]);
    }

    public function publish(Request $request, Response $response, array $args): Response
    {
        $actor = $this->actor($request);
        $campaign = $this->campaign($request, $args['id']);
        $body = Json::body($request);

        $republish = $this->reports->find($campaign) !== null;
        $report = $this->reports->publish(
            $campaign,
            $actor,
            Json::int($body, 'winners', 10),
            Json::bool($body, 'includeComments', false),
        );

        $this->log->record(
            $actor,
            $republish ? 'report.republish' : 'report.publish',
            sprintf('%s the results report for "%s"', $republish ? 'Republished' : 'Published', $campaign->getName()),
            'Campaign',
            $campaign->getId(),
            ['winners' => $report->getWinnerCount(), 'comments' => $report->includesComments()],
            $request,
        );

        return Json::write($response, ['report' => $this->meta($report)]);
    }

    public function unpublish(Request $request, Response $response, array $args): Response
    {
        $actor = $this->actor($request);
        $campaign = $this->campaign($request, $args['id']);

        if ($this->reports->unpublish($campaign)) {
            $this->log->record(
                $actor,
                'report.unpublish',
                sprintf('Unpublished the results report for "%s"', $campaign->getName()),
                'Campaign',
                $campaign->getId(),
                null,
                $request,
            );
        }

        return Json::write($response, ['report' => null]);
    }

    // --- Public -------------------------------------------------------------

    /** Every published report, newest first, for the public results index. */
    public function index(Request $request, Response $response): Response
    {
        return Json::write($response, [
            'reports' => array_map(function (CampaignReport $r): array {
                $data = $r->getData();

                return $this->meta($r) + [
                    'project' => $data['campaign']['project'] ?? null,
                    'year' => $data['campaign']['year'] ?? null,
                    'entries' => $data['summary']['entries'] ?? null,
                    'cover' => $data['winners'][0]['thumbUrl'] ?? null,
                ];
            }, $this->reports->published()),
        ]);
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        $campaign = CampaignSlug::find($this->em, (string) $args['slug']);
        $report = $campaign !== null ? $this->reports->find($campaign) : null;

        // An unpublished report and a missing campaign read the same, so the
        // page does not reveal which campaigns exist.
        if ($report === null) {
            throw DomainException::notFound('Report');
        }

        return Json::write($response, ['report' => $this->meta($report) + ['data' => $report->getData()]]);
    }

    /** @return array<string, mixed> */
    private function meta(CampaignReport $report): array
    {
        return [
            'campaign' => $report->getCampaign()->getName(),
            'slug' => $report->getCampaign()->getSlug(),
            'publishedAt' => $report->getPublishedAt()->format(\DateTimeInterface::ATOM),
            'publishedBy' => $report->getPublishedBy(),
            'winners' => $report->getWinnerCount(),
            'includesComments' => $report->includesComments(),
        ];
    }

    private function actor(Request $request): User
    {
        $actor = $request->getAttribute(AuthenticationMiddleware::USER_ATTRIBUTE);

        return $actor instanceof User ? $actor : throw DomainException::unauthorized();
    }

    /** The campaign, refused unless the caller organizes it. */
    private function campaign(Request $request, string $id): Campaign
    {
        $campaign = CampaignSlug::find($this->em, $id);

        if ($campaign === null) {
            throw DomainException::notFound('Campaign');
        }

        $this->access->requireOrganizer($this->actor($request), $campaign);

        return $campaign;
    }
}
