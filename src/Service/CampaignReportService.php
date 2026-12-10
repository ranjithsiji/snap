<?php

declare(strict_types=1);

namespace JuryTool\Service;

use Doctrine\ORM\EntityManagerInterface;
use JuryTool\Domain\Entity\Campaign;
use JuryTool\Domain\Entity\CampaignReport;
use JuryTool\Domain\Entity\RoleAssignment;
use JuryTool\Domain\Entity\Round;
use JuryTool\Domain\Entity\RoundImage;
use JuryTool\Domain\Entity\User;
use JuryTool\Domain\Enum\ParticipantRole;
use JuryTool\Domain\Enum\RoundState;
use JuryTool\Domain\Enum\UserRole;
use JuryTool\Domain\Enum\VotingMethod;
use JuryTool\Infrastructure\Commons\CommonsClient;
use JuryTool\Support\DomainException;
use JuryTool\Support\Presenter;
use Psr\Log\LoggerInterface;

/**
 * Builds and publishes a campaign's public results report: who ran and
 * judged it, how each round went, and the winners.
 */
class CampaignReportService
{
    public const MAX_WINNERS = 50;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly StatisticsService $statistics,
        private readonly CommonsClient $commons,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function find(Campaign $campaign): ?CampaignReport
    {
        return $this->em->getRepository(CampaignReport::class)->findOneBy(['campaign' => $campaign]);
    }

    /**
     * The round the winners are read from: the last finalized one, which
     * in a full contest is the jury meeting.
     */
    public function winnersRound(Campaign $campaign): ?Round
    {
        $finalized = array_filter(
            $campaign->getRounds()->toArray(),
            static fn (Round $r): bool => $r->getState() === RoundState::Finalized,
        );

        usort($finalized, static fn (Round $a, Round $b): int => $b->getSequence() <=> $a->getSequence());

        return $finalized[0] ?? null;
    }

    /** Publishes the report, or rebuilds one already published. */
    public function publish(Campaign $campaign, User $actor, int $winnerCount, bool $includeComments): CampaignReport
    {
        if ($winnerCount < 1 || $winnerCount > self::MAX_WINNERS) {
            throw DomainException::badRequest(sprintf('Show between 1 and %d winners.', self::MAX_WINNERS));
        }

        $data = $this->build($campaign, $winnerCount, $includeComments);
        $report = $this->find($campaign);

        if ($report === null) {
            $report = new CampaignReport($campaign, $data, $winnerCount, $includeComments, $actor->getUsername());
            $this->em->persist($report);
        } else {
            $report->replace($data, $winnerCount, $includeComments, $actor->getUsername());
        }

        $this->em->flush();

        return $report;
    }

    public function unpublish(Campaign $campaign): bool
    {
        $report = $this->find($campaign);

        if ($report === null) {
            return false;
        }

        $this->em->remove($report);
        $this->em->flush();

        return true;
    }

    /** @return list<CampaignReport> Newest first. */
    public function published(): array
    {
        return $this->em->getRepository(CampaignReport::class)->findBy([], ['publishedAt' => 'DESC']);
    }

    /**
     * The report's contents, as stored and served.
     *
     * @return array<string, mixed>
     */
    public function build(Campaign $campaign, int $winnerCount, bool $includeComments): array
    {
        $final = $this->winnersRound($campaign);

        if ($final === null) {
            throw DomainException::badRequest(
                'Finalize at least one round before publishing results: the winners are taken from the last finalized round.'
            );
        }

        $rounds = $campaign->getRounds()->toArray();
        usort($rounds, static fn (Round $a, Round $b): int => $a->getSequence() <=> $b->getSequence());

        $jurors = [];
        $voteTotal = 0;
        $timeline = [];

        foreach ($rounds as $round) {
            $summary = $this->statistics->roundSummary($round);
            $votes = $this->statistics->voteCount($round);
            $voteTotal += $votes;

            foreach ($round->getJurors() as $juror) {
                if ($juror->isActive()) {
                    $jurors[$juror->getUsername()] = true;
                }
            }

            $timeline[] = [
                'name' => $round->getName(),
                'method' => $round->getVotingMethod()->value,
                'methodLabel' => $round->getVotingMethod()->label(),
                'state' => $round->getState()->value,
                'createdAt' => $round->getCreatedAt()->format(\DateTimeInterface::ATOM),
                'derivedFrom' => $round->getDerivedFrom()?->getName(),
                'entries' => (int) ($summary['files'] ?? 0),
                'disqualified' => (int) ($summary['disqualifiedFiles'] ?? 0),
                'jurors' => $round->activeJurorCount(),
                'votes' => $votes,
                'quorum' => $round->getVotingMethod() === VotingMethod::Meeting ? null : $round->effectiveQuorum(),
            ];
        }

        $project = $campaign->getProject();

        return [
            'campaign' => [
                'name' => $campaign->getName(),
                'slug' => $campaign->getSlug(),
                'project' => $project?->getName(),
                'description' => $campaign->getDescription(),
                'year' => $campaign->getYear(),
                'startsAt' => $campaign->getStartsAt()?->format(\DateTimeInterface::ATOM),
                'endsAt' => $campaign->getEndsAt()?->format(\DateTimeInterface::ATOM),
            ],
            'summary' => [
                'entries' => $this->entryCount($campaign),
                'rounds' => count($rounds),
                'jurors' => count($jurors),
                'votes' => $voteTotal,
            ],
            'organizers' => $this->organizers($campaign),
            'jurors' => array_keys($jurors),
            'rounds' => $timeline,
            'winnersRound' => [
                'name' => $final->getName(),
                'method' => $final->getVotingMethod()->value,
                'methodLabel' => $final->getVotingMethod()->label(),
            ],
            'winners' => $this->winners($final, $winnerCount, $includeComments),
            'includesComments' => $includeComments,
            'generatedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function winners(Round $round, int $count, bool $includeComments): array
    {
        $rows = array_slice($this->statistics->results($round), 0, $count);
        $captions = $this->captions($rows);
        $method = $round->getVotingMethod();

        return array_map(
            fn (array $row): array => [
                'position' => $row['position'],
                'title' => $row['title'],
                'name' => preg_replace('/^File:/i', '', (string) $row['title']),
                'descriptionUrl' => $row['descriptionUrl'],
                'thumbUrl' => Presenter::resizeThumb($row['thumbUrl'], 500) ?? $row['thumbUrl'],
                'uploader' => $row['uploader'],
                'uploadedAt' => $row['uploadedAt'],
                'caption' => $captions[(string) $row['title']] ?? null,
                'scoreLabel' => $this->scoreLabel($method, $row),
                'comments' => $includeComments
                    ? array_map(
                        static fn (array $c): array => ['juror' => $c['juror'], 'comment' => $c['comment']],
                        $row['comments'],
                    )
                    : [],
            ],
            $rows,
        );
    }

    /** What a winner's figures mean, in the round's own terms. */
    private function scoreLabel(VotingMethod $method, array $row): ?string
    {
        $votes = (int) $row['voteCount'];
        $average = $row['averageScore'];

        return match ($method) {
            VotingMethod::YesNo => sprintf('%d of %d juror(s) accepted', (int) $row['totalScore'], $votes),
            VotingMethod::Rating => $average !== null
                ? sprintf('%s★ average from %d vote(s)', number_format((float) $average, 2), $votes)
                : null,
            VotingMethod::RankOrder => $average !== null
                ? sprintf('Average rank %s from %d juror(s)', number_format((float) $average, 2), $votes)
                : null,
            VotingMethod::Meeting => 'Placed by the jury meeting',
        };
    }

    /**
     * Captions from each winner's description on Commons. A failure costs
     * the captions, not the report.
     *
     * @return array<string, string> title => caption
     */
    private function captions(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        try {
            $descriptions = $this->commons->descriptionsByTitle(
                array_map(static fn (array $r): string => (string) $r['title'], $rows)
            );
        } catch (\Throwable $e) {
            $this->logger->warning('Report captions could not be fetched', ['error' => $e->getMessage()]);

            return [];
        }

        $captions = [];

        foreach ($rows as $row) {
            $title = (string) $row['title'];
            $key = preg_match('/^File:/i', $title) ? $title : 'File:' . $title;

            if (isset($descriptions[$key])) {
                $captions[$title] = $descriptions[$key];
            }
        }

        return $captions;
    }

    /** Distinct files that took part in any of the campaign's rounds. */
    private function entryCount(Campaign $campaign): int
    {
        return (int) $this->em->createQuery(
            'SELECT COUNT(DISTINCT IDENTITY(ri.image)) FROM ' . RoundImage::class . ' ri
             JOIN ri.round r WHERE r.campaign = :campaign'
        )->setParameter('campaign', $campaign)->getSingleScalarResult();
    }

    /**
     * Who ran the campaign: the project's leads, its appointed organizers,
     * and the coordinators and organizers listed as participants.
     *
     * @return list<string>
     */
    private function organizers(Campaign $campaign): array
    {
        $names = [];

        foreach ($campaign->getProject()?->leadUsernames() ?? [] as $lead) {
            $names[$lead] = true;
        }

        $grants = $this->em->getRepository(RoleAssignment::class)->findBy([
            'campaign' => $campaign,
            'role' => UserRole::Organizer,
        ]);

        foreach ($grants as $grant) {
            $names[$grant->getUser()->getUsername()] = true;
        }

        foreach ($campaign->getParticipants() as $participant) {
            if (in_array($participant->getRole(), [ParticipantRole::Organizer, ParticipantRole::Coordinator], true)) {
                $names[$participant->getUsername()] = true;
            }
        }

        $list = array_keys($names);
        sort($list, SORT_NATURAL | SORT_FLAG_CASE);

        return $list;
    }
}
