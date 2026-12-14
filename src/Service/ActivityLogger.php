<?php

declare(strict_types=1);

namespace JuryTool\Service;

use Doctrine\ORM\EntityManagerInterface;
use JuryTool\Domain\Entity\ActivityLog;
use JuryTool\Domain\Entity\Round;
use JuryTool\Domain\Entity\RoundImage;
use JuryTool\Domain\Entity\User;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Records what users do, for the admin dashboard's audit feed.
 */
class ActivityLogger
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * Writes a log entry.
     *
     * @param array<string, mixed>|null $context Extra structured detail.
     */
    public function record(
        ?User $actor,
        string $action,
        string $summary,
        ?string $subjectType = null,
        ?int $subjectId = null,
        ?array $context = null,
        ?Request $request = null,
        ?int $campaignId = null,
    ): void {
        $entry = new ActivityLog($actor, $action, $summary);

        if ($subjectType !== null) {
            $entry->setSubject($subjectType, $subjectId);
        }

        // Given explicitly where the subject is already gone (a deleted
        // round), otherwise worked out from the subject itself.
        $entry->setCampaignId($campaignId ?? $this->campaignOf($subjectType, $subjectId));

        $entry->setContext($context);

        if ($request !== null) {
            $entry->setIpAddress($this->clientIp($request));
        }

        $this->em->persist($entry);
        $this->em->flush();
    }

    /**
     * The campaign a subject belongs to: the campaign itself, a round's
     * campaign, or the campaign of a round's image.
     */
    public function campaignOf(?string $subjectType, ?int $subjectId): ?int
    {
        if ($subjectId === null) {
            return null;
        }

        return match ($subjectType) {
            'Campaign' => $subjectId,
            'Round' => $this->em->find(Round::class, $subjectId)?->getCampaign()->getId(),
            'RoundImage' => $this->em->find(RoundImage::class, $subjectId)?->getRound()->getCampaign()->getId(),
            default => null,
        };
    }

    /**
     * Fills campaign_id on entries written before it existed, from their
     * subjects. Entries about rounds deleted since cannot be traced and stay
     * empty. Safe to repeat: only empty rows are looked at.
     *
     * @return int Rows filled.
     */
    public function backfillCampaigns(): int
    {
        $conn = $this->em->getConnection();

        return (int) $conn->executeStatement(
            "UPDATE activity_log SET campaign_id = subject_id
             WHERE campaign_id IS NULL AND subject_type = 'Campaign' AND subject_id IS NOT NULL"
        ) + (int) $conn->executeStatement(
            "UPDATE activity_log l JOIN round r ON r.id = l.subject_id
             SET l.campaign_id = r.campaign_id
             WHERE l.campaign_id IS NULL AND l.subject_type = 'Round'"
        ) + (int) $conn->executeStatement(
            "UPDATE activity_log l
             JOIN round_image ri ON ri.id = l.subject_id
             JOIN round r ON r.id = ri.round_id
             SET l.campaign_id = r.campaign_id
             WHERE l.campaign_id IS NULL AND l.subject_type = 'RoundImage'"
        );
    }

    /**
     * A page of log entries, newest first.
     *
     * @return array{entries: list<array<string, mixed>>, total: int}
     */
    public function recent(
        int $limit = 50,
        int $offset = 0,
        ?string $action = null,
        ?string $actor = null,
        ?int $campaignId = null,
        ?string $search = null,
    ): array {
        $build = function (bool $counting) use ($action, $actor, $campaignId, $search) {
            $qb = $this->em->createQueryBuilder()
                ->from(ActivityLog::class, 'l')
                ->select($counting ? 'COUNT(l.id)' : 'l');

            if ($campaignId !== null) {
                $qb->andWhere('l.campaignId = :campaign')->setParameter('campaign', $campaignId);
            }

            // Searched in the database, so it covers the whole log and not
            // just the page on screen.
            if ($search !== null && trim($search) !== '') {
                $qb->andWhere('(l.summary LIKE :search OR l.actorUsername LIKE :search OR l.action LIKE :search)')
                    ->setParameter('search', '%' . addcslashes(trim($search), '%_\\') . '%');
            }

            if ($action !== null && $action !== '') {
                // Prefix match, so "round" selects every round.* action.
                $qb->andWhere('l.action LIKE :action')
                    ->setParameter('action', $action . '%');
            }

            if ($actor !== null && $actor !== '') {
                $qb->andWhere('l.actorUsername = :actor')
                    ->setParameter('actor', User::canonicaliseUsername($actor));
            }

            return $qb;
        };

        $total = (int) $build(true)->getQuery()->getSingleScalarResult();

        $rows = $build(false)
            ->orderBy('l.createdAt', 'DESC')
            ->addOrderBy('l.id', 'DESC')
            ->setMaxResults($limit)
            ->setFirstResult($offset)
            ->getQuery()
            ->getResult();

        return [
            'entries' => array_map(
                static fn (ActivityLog $l): array => [
                    'id' => $l->getId(),
                    'actor' => $l->getActorUsername(),
                    'action' => $l->getAction(),
                    'summary' => $l->getSummary(),
                    'subjectType' => $l->getSubjectType(),
                    'subjectId' => $l->getSubjectId(),
                    'context' => $l->getContext(),
                    'campaignId' => $l->getCampaignId(),
                    'ipAddress' => $l->getIpAddress(),
                    'createdAt' => $l->getCreatedAt()->format(\DateTimeInterface::ATOM),
                ],
                $rows,
            ),
            'total' => $total,
        ];
    }

    /**
     * Distinct action names present in the log, for the filter dropdown.
     *
     * @return list<string>
     */
    public function knownActions(): array
    {
        $rows = $this->em->createQuery(
            'SELECT DISTINCT l.action FROM ' . ActivityLog::class . ' l ORDER BY l.action ASC'
        )->getResult();

        return array_map(static fn (array $row): string => (string) $row['action'], $rows);
    }

    /**
     * Best guess at the caller's address.
     *
     * Proxy headers are only trusted when the tool sits behind one — on
     * Toolforge it does — so the direct address is preferred and the
     * forwarded chain used only as a fallback.
     */
    private function clientIp(Request $request): ?string
    {
        $server = $request->getServerParams();

        $forwarded = $request->getHeaderLine('X-Forwarded-For');

        if ($forwarded !== '') {
            // Left-most entry is the original client.
            $first = trim(explode(',', $forwarded)[0]);

            if (filter_var($first, FILTER_VALIDATE_IP) !== false) {
                return $first;
            }
        }

        $remote = $server['REMOTE_ADDR'] ?? null;

        return is_string($remote) ? $remote : null;
    }
}
