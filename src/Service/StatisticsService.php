<?php

declare(strict_types=1);

namespace JuryTool\Service;

use Doctrine\ORM\EntityManagerInterface;
use JuryTool\Domain\Entity\ConsensusRank;
use JuryTool\Domain\Entity\ImageAssignment;
use JuryTool\Domain\Entity\Round;
use JuryTool\Domain\Entity\RoundImage;
use JuryTool\Domain\Entity\RoundJuror;
use JuryTool\Domain\Entity\Vote;
use JuryTool\Domain\Enum\VotingMethod;

/**
 * Aggregate figures for the round dashboard and juror progress panels.
 *
 * Everything here is computed with aggregate SQL rather than by walking
 * entity collections, since a round can hold tens of thousands of images.
 */
class StatisticsService
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * Headline counters for the round file information panel.
     *
     * @return array<string, int|float|null>
     */
    public function roundSummary(Round $round): array
    {
        $counts = $this->em->createQuery(
            'SELECT
                COUNT(ri.id) AS total,
                SUM(CASE WHEN ri.isDisqualified = true THEN 1 ELSE 0 END) AS disqualified
             FROM ' . RoundImage::class . ' ri
             WHERE ri.round = :round'
        )->setParameter('round', $round)->getSingleResult();

        $total = (int) ($counts['total'] ?? 0);
        $disqualified = (int) ($counts['disqualified'] ?? 0);
        $qualified = $total - $disqualified;

        $jurors = $round->activeJurorCount();
        $quorum = $round->effectiveQuorum();

        // A "task" is one juror judging one image; the round is complete
        // when every qualified image has met quorum. Votes past quorum are
        // not further tasks: counting them made a round read 104% complete
        // once a juror had judged beyond their share.
        $totalTasks = $qualified * $quorum;
        $votesCast = $this->voteCount($round);
        $completedTasks = $this->tasksDone($round, $quorum);

        $imagesAtQuorum = $this->imagesMeetingQuorum($round, $quorum);

        return [
            'files' => $total,
            'qualifiedFiles' => $qualified,
            'disqualifiedFiles' => $disqualified,
            'jurors' => $jurors,
            'quorum' => $quorum,
            'tasks' => $totalTasks,
            'completedTasks' => $completedTasks,
            'votesCast' => $votesCast,
            'openTasks' => max(0, $totalTasks - $completedTasks),
            'percentComplete' => $totalTasks > 0
                ? round($completedTasks / $totalTasks * 100, 1)
                : 0.0,
            'imagesAtQuorum' => $imagesAtQuorum,
            'imagesRemaining' => max(0, $qualified - $imagesAtQuorum),
            'uploaders' => $this->uploaderCount($round),
            'fileTypes' => $this->fileTypes($round),
        ];
    }

    /**
     * Distinct file types in the round, as short labels ("jpeg", "png").
     *
     * @return list<string>
     */
    private function fileTypes(Round $round): array
    {
        $rows = $this->em->createQuery(
            'SELECT DISTINCT ci.mimeType AS mimeType
             FROM ' . RoundImage::class . ' ri
             JOIN ri.image ci
             WHERE ri.round = :round AND ci.mimeType IS NOT NULL'
        )->setParameter('round', $round)->getResult();

        $types = [];
        foreach ($rows as $row) {
            // "image/jpeg" reads better as just "jpeg" in the panel.
            $types[] = str_replace('image/', '', (string) $row['mimeType']);
        }

        sort($types);

        return $types;
    }

    /**
     * Per-juror progress: how many of their assigned images they have
     * judged, and how many remain.
     *
     * @return list<array<string, mixed>>
     */
    public function jurorProgress(Round $round): array
    {
        // Progress is measured against what the juror's queue will actually
        // hand them: the votes they have cast plus jurorRemaining(). It used
        // to be every qualified file in the round, which told a juror whose
        // share was finished that 216 of 225 images were still waiting while
        // their queue said "All done".

        $rows = $this->em->createQuery(
            'SELECT IDENTITY(v.juror) AS jurorId, COUNT(v.id) AS votes
             FROM ' . Vote::class . ' v
             JOIN ' . RoundImage::class . ' ri WITH v.image = ri
             WHERE ri.round = :round
             GROUP BY v.juror'
        )->setParameter('round', $round)->getResult();

        $votesByJuror = [];
        foreach ($rows as $row) {
            $votesByJuror[(int) $row['jurorId']] = (int) $row['votes'];
        }

        $progress = [];

        foreach ($round->getJurors() as $juror) {
            /** @var RoundJuror $juror */
            $cast = $votesByJuror[(int) $juror->getId()] ?? 0;
            $remaining = $juror->isActive() ? $this->jurorRemaining($round, $juror) : 0;
            $expectedPerJuror = $cast + $remaining;

            $progress[] = [
                'id' => $juror->getId(),
                'username' => $juror->getUsername(),
                'isActive' => $juror->isActive(),
                'hasLoggedIn' => $juror->getUser() !== null,
                'replacedUsername' => $juror->getReplacedUsername(),
                'votesCast' => $cast,
                'expected' => $expectedPerJuror,
                'remaining' => $remaining,
                'percentComplete' => $expectedPerJuror > 0
                    ? round($cast / $expectedPerJuror * 100, 1)
                    : 0.0,
            ];
        }

        return $progress;
    }

    /**
     * One juror's own tally, for the "show own statistics" panel.
     *
     * @return array<string, mixed>
     */
    public function ownStatistics(Round $round, RoundJuror $juror): array
    {
        $rows = $this->em->createQuery(
            'SELECT v.score AS score, COUNT(v.id) AS total
             FROM ' . Vote::class . ' v
             JOIN ' . RoundImage::class . ' ri WITH v.image = ri
             WHERE ri.round = :round AND v.juror = :juror
             GROUP BY v.score
             ORDER BY v.score ASC'
        )->setParameters(['round' => $round, 'juror' => $juror])->getResult();

        $tally = [];
        $total = 0;

        foreach ($rows as $row) {
            $score = (int) $row['score'];
            $count = (int) $row['total'];
            $tally[$score] = $count;
            $total += $count;
        }

        $stats = [
            'totalVotes' => $total,
            'tally' => $tally,
        ];

        // Yes/no rounds read more naturally as accepted vs declined.
        if ($round->getVotingMethod() === VotingMethod::YesNo) {
            $stats['accepted'] = $tally[1] ?? 0;
            $stats['declined'] = $tally[0] ?? 0;
        }

        return $stats;
    }

    /**
     * Results for a round: each qualified image with its aggregate score.
     *
     * Ordered best-first, which for ranking rounds means the lowest average
     * position rather than the highest score — and for a jury meeting, the
     * position the panel agreed, since a meeting has no votes of its own.
     * Each row carries the jurors' comments on the image.
     *
     * @return list<array<string, mixed>>
     */
    public function results(Round $round, bool $includeDisqualified = false): array
    {
        $rows = $round->getVotingMethod() === VotingMethod::Meeting
            ? $this->meetingRows($round, $includeDisqualified)
            : $this->votedRows($round, $includeDisqualified);

        $comments = $this->commentsByImage($round);

        $results = [];
        $position = 1;

        foreach ($rows as $row) {
            $results[] = [
                'position' => $position++,
                'roundImageId' => (int) $row['roundImageId'],
                'pageId' => (int) $row['pageId'],
                'title' => $row['title'],
                'descriptionUrl' => $row['descriptionUrl'],
                'thumbUrl' => $row['thumbUrl'],
                'uploader' => $row['uploader'],
                'uploadedAt' => $row['uploadedAt'] instanceof \DateTimeInterface
                    ? $row['uploadedAt']->format(\DateTimeInterface::ATOM)
                    : null,
                'width' => (int) $row['width'],
                'height' => (int) $row['height'],
                'isDisqualified' => (bool) $row['isDisqualified'],
                'disqualificationReason' => $row['disqualificationReason'],
                'voteCount' => (int) $row['voteCount'],
                'averageScore' => $row['averageScore'] !== null ? round((float) $row['averageScore'], 3) : null,
                'totalScore' => $row['totalScore'] !== null ? (int) $row['totalScore'] : 0,
                'comments' => $comments[(int) $row['campaignImageId']] ?? [],
            ];
        }

        return $results;
    }

    /** @return list<array<string, mixed>> */
    private function votedRows(Round $round, bool $includeDisqualified): array
    {
        $dql = 'SELECT
                    ri.id AS roundImageId,
                    IDENTITY(ri.image) AS campaignImageId,
                    ci.uploadedAt AS uploadedAt,
                    ci.commonsPageId AS pageId,
                    ci.title AS title,
                    ci.descriptionUrl AS descriptionUrl,
                    ci.thumbUrl AS thumbUrl,
                    ci.uploader AS uploader,
                    ci.width AS width,
                    ci.height AS height,
                    ri.isDisqualified AS isDisqualified,
                    ri.disqualificationReason AS disqualificationReason,
                    COUNT(v.id) AS voteCount,
                    AVG(v.score) AS averageScore,
                    SUM(v.score) AS totalScore
                FROM ' . RoundImage::class . ' ri
                JOIN ri.image ci
                LEFT JOIN ri.votes v
                WHERE ri.round = :round';

        if (!$includeDisqualified) {
            $dql .= ' AND ri.isDisqualified = false';
        }

        $dql .= ' GROUP BY ri.id, ci.commonsPageId, ci.title, ci.descriptionUrl,
                          ci.thumbUrl, ci.uploader, ci.uploadedAt, ci.width, ci.height,
                          ri.isDisqualified, ri.disqualificationReason';

        $dql .= $round->getVotingMethod() === VotingMethod::RankOrder
            ? ' ORDER BY averageScore ASC'
            : ' ORDER BY averageScore DESC, voteCount DESC';

        return $this->em->createQuery($dql)
            ->setParameter('round', $round)
            ->getResult();
    }

    /**
     * A meeting's images in the order the panel agreed. Rated nothing
     * itself, so vote figures are empty; the evidence is in the comments,
     * carried over from the round the meeting was opened from.
     *
     * @return list<array<string, mixed>>
     */
    private function meetingRows(Round $round, bool $includeDisqualified): array
    {
        $dql = 'SELECT
                    ri.id AS roundImageId,
                    IDENTITY(ri.image) AS campaignImageId,
                    ci.commonsPageId AS pageId,
                    ci.title AS title,
                    ci.descriptionUrl AS descriptionUrl,
                    ci.thumbUrl AS thumbUrl,
                    ci.uploader AS uploader,
                    ci.uploadedAt AS uploadedAt,
                    ci.width AS width,
                    ci.height AS height,
                    ri.isDisqualified AS isDisqualified,
                    ri.disqualificationReason AS disqualificationReason,
                    0 AS voteCount,
                    cr.position AS averageScore,
                    0 AS totalScore
                FROM ' . ConsensusRank::class . ' cr
                JOIN cr.image ri
                JOIN ri.image ci
                WHERE cr.round = :round';

        if (!$includeDisqualified) {
            $dql .= ' AND ri.isDisqualified = false';
        }

        $dql .= ' ORDER BY cr.position ASC';

        $rows = $this->em->createQuery($dql)->setParameter('round', $round)->getResult();

        // averageScore carried the agreed position only to share the row
        // shape; a meeting has no score to report.
        return array_map(static fn (array $row): array => ['averageScore' => null] + $row, $rows);
    }

    /**
     * Jurors' comments in a round, keyed by campaign image so a meeting can
     * show the remarks made on the same file in the round it came from.
     *
     * @return array<int, list<array{juror: string, score: int, comment: string}>>
     */
    public function commentsByImage(Round $round): array
    {
        $source = $round->getVotingMethod() === VotingMethod::Meeting ? $round->getDerivedFrom() : $round;

        if ($source === null) {
            return [];
        }

        $rows = $this->em->createQuery(
            'SELECT IDENTITY(ri.image) AS campaignImageId, j.username AS juror, v.score AS score, v.comment AS comment
             FROM ' . Vote::class . ' v
             JOIN v.image ri
             JOIN v.juror j
             WHERE ri.round = :round AND v.comment IS NOT NULL
             ORDER BY v.updatedAt ASC'
        )->setParameter('round', $source)->getArrayResult();

        $comments = [];

        foreach ($rows as $row) {
            $comments[(int) $row['campaignImageId']][] = [
                'juror' => (string) $row['juror'],
                'score' => (int) $row['score'],
                'comment' => (string) $row['comment'],
            ];
        }

        return $comments;
    }

    /**
     * How many images this juror's queue still holds for them — the same
     * rule VotingService::nextImagesFor() deals by: qualified images dealt
     * to them that they have not voted on and that are still short of
     * quorum. A ranking round asks every juror to order the whole set, so
     * there it is simply every image they have not ranked.
     */
    public function jurorRemaining(Round $round, RoundJuror $juror): int
    {
        $dql = 'SELECT COUNT(ri.id) FROM ' . RoundImage::class . ' ri
                WHERE ri.round = :round AND ri.isDisqualified = false
                  AND NOT EXISTS (
                      SELECT 1 FROM ' . Vote::class . ' mine WHERE mine.image = ri AND mine.juror = :juror
                  )';

        $parameters = ['round' => $round, 'juror' => $juror];

        // Outside ranking, the juror's own share — images dealt to them —
        // while still short of quorum: the same rule the queue deals by.
        if ($round->getVotingMethod() !== VotingMethod::RankOrder) {
            $dql .= ' AND EXISTS (
                    SELECT 1 FROM ' . ImageAssignment::class . ' share WHERE share.image = ri AND share.juror = :juror
                )
                AND (SELECT COUNT(v2.id) FROM ' . Vote::class . ' v2 WHERE v2.image = ri) < :quorum';
            $parameters['quorum'] = $round->effectiveQuorum();
        }

        return (int) $this->em->createQuery($dql)->setParameters($parameters)->getSingleScalarResult();
    }

    /** Votes counted only up to quorum per qualified image. */
    private function tasksDone(Round $round, int $quorum): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COALESCE(SUM(LEAST(per_image.votes, :quorum)), 0)
             FROM (
                 SELECT COUNT(v.id) AS votes
                 FROM round_image ri
                 LEFT JOIN vote v ON v.image_id = ri.id
                 WHERE ri.round_id = :round AND ri.is_disqualified = 0
                 GROUP BY ri.id
             ) per_image',
            ['quorum' => $quorum, 'round' => $round->getId()],
        );
    }

    public function voteCount(Round $round): int
    {
        return (int) $this->em->createQuery(
            'SELECT COUNT(v.id)
             FROM ' . Vote::class . ' v
             JOIN ' . RoundImage::class . ' ri WITH v.image = ri
             WHERE ri.round = :round'
        )->setParameter('round', $round)->getSingleScalarResult();
    }

    /** Qualified images that have collected at least `quorum` votes. */
    private function imagesMeetingQuorum(Round $round, int $quorum): int
    {
        $rows = $this->em->createQuery(
            'SELECT ri.id
             FROM ' . RoundImage::class . ' ri
             LEFT JOIN ri.votes v
             WHERE ri.round = :round AND ri.isDisqualified = false
             GROUP BY ri.id
             HAVING COUNT(v.id) >= :quorum'
        )->setParameters(['round' => $round, 'quorum' => $quorum])->getResult();

        return count($rows);
    }

    private function uploaderCount(Round $round): int
    {
        return (int) $this->em->createQuery(
            'SELECT COUNT(DISTINCT ci.uploader)
             FROM ' . RoundImage::class . ' ri
             JOIN ri.image ci
             WHERE ri.round = :round'
        )->setParameter('round', $round)->getSingleScalarResult();
    }
}
