<?php

declare(strict_types=1);

namespace JuryTool\Service;

use Doctrine\ORM\EntityManagerInterface;
use JuryTool\Domain\Entity\ImageFlag;
use JuryTool\Domain\Entity\Round;
use JuryTool\Domain\Entity\RoundImage;
use JuryTool\Domain\Entity\User;
use JuryTool\Support\DomainException;

/**
 * Keeping ineligible images out of a round by hand: jurors flag what looks
 * wrong, and organizers disqualify, requalify, or dismiss the flag.
 *
 * The automatic file-settings rules catch what can be measured — size,
 * upload date, type, who uploaded it. This covers what cannot: a copyright
 * problem, a photo entered in the wrong contest, a duplicate.
 */
class ImageReviewService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly VotingService $voting,
    ) {
    }

    /** Raises, or re-raises, this juror's flag on an image. */
    public function flag(RoundImage $image, User $user, string $reason): ImageFlag
    {
        $this->assertOpen($image->getRound());

        $juror = $this->voting->resolveJuror($image->getRound(), $user);

        if (trim($reason) === '') {
            throw DomainException::badRequest('Say what is wrong with the image.');
        }

        $flag = $this->em->getRepository(ImageFlag::class)->findOneBy(['image' => $image, 'juror' => $juror]);

        if ($flag === null) {
            $flag = new ImageFlag($image, $juror, $reason);
            $this->em->persist($flag);
        } else {
            $flag->raise($reason);
        }

        $this->em->flush();

        return $flag;
    }

    /** Withdraws this juror's flag, if it is still waiting on an organizer. */
    public function unflag(RoundImage $image, User $user): void
    {
        $juror = $this->voting->resolveJuror($image->getRound(), $user);
        $flag = $this->em->getRepository(ImageFlag::class)->findOneBy(['image' => $image, 'juror' => $juror]);

        // A resolved flag is part of the record of what an organizer
        // decided, so only an open one can be taken back.
        if ($flag !== null && $flag->isOpen()) {
            $this->em->remove($flag);
            $this->em->flush();
        }
    }

    /**
     * Which of these images this user has an open flag on, for showing the
     * flag button's state on the voting screen.
     *
     * @param list<int> $imageIds
     * @return array<int, string> image id => reason
     */
    public function openFlagsBy(Round $round, User $user, array $imageIds): array
    {
        if ($imageIds === []) {
            return [];
        }

        $juror = $this->voting->resolveJuror($round, $user);

        $rows = $this->em->createQuery(
            'SELECT IDENTITY(f.image) AS imageId, f.reason
             FROM ' . ImageFlag::class . ' f
             WHERE f.juror = :juror AND f.image IN (:ids) AND f.resolvedAt IS NULL'
        )->setParameters(['juror' => $juror, 'ids' => $imageIds])->getArrayResult();

        $flags = [];
        foreach ($rows as $row) {
            $flags[(int) $row['imageId']] = (string) $row['reason'];
        }

        return $flags;
    }

    /**
     * Images with flags still waiting on an organizer, most-flagged first,
     * each with the flags raised against it.
     *
     * @return list<array{image: RoundImage, flags: list<ImageFlag>}>
     */
    public function flaggedImages(Round $round): array
    {
        /** @var list<ImageFlag> $flags */
        $flags = $this->em->createQueryBuilder()
            ->select('f', 'ri', 'ci', 'j')
            ->from(ImageFlag::class, 'f')
            ->join('f.image', 'ri')
            ->join('ri.image', 'ci')
            ->join('f.juror', 'j')
            ->where('ri.round = :round')
            ->andWhere('f.resolvedAt IS NULL')
            ->orderBy('f.createdAt', 'ASC')
            ->setParameter('round', $round)
            ->getQuery()
            ->getResult();

        $byImage = [];
        foreach ($flags as $flag) {
            $id = (int) $flag->getImage()->getId();
            $byImage[$id] ??= ['image' => $flag->getImage(), 'flags' => []];
            $byImage[$id]['flags'][] = $flag;
        }

        $grouped = array_values($byImage);
        usort($grouped, static fn (array $a, array $b): int => count($b['flags']) <=> count($a['flags']));

        return $grouped;
    }

    public function openFlagCount(Round $round): int
    {
        return (int) $this->em->createQuery(
            'SELECT COUNT(DISTINCT IDENTITY(f.image)) FROM ' . ImageFlag::class . ' f
             JOIN f.image ri
             WHERE ri.round = :round AND f.resolvedAt IS NULL'
        )->setParameter('round', $round)->getSingleScalarResult();
    }

    /**
     * Disqualifies an image by an organizer's decision. Votes already cast
     * on it are kept but no longer count: results, derivation and the
     * juror queue all pass over disqualified images.
     */
    public function disqualify(RoundImage $image, User $actor, string $reason): void
    {
        $this->assertOpen($image->getRound());

        $reason = trim($reason);

        if ($reason === '') {
            throw DomainException::badRequest('Give a reason for disqualifying the image.');
        }

        $image->disqualifyManually(mb_substr($reason, 0, 255), $actor->getUsername());
        $this->resolveFlags($image, ImageFlag::RESOLVED_DISQUALIFIED, $actor);

        $this->em->flush();
    }

    /** Admits an image by an organizer's decision, overriding any rule. */
    public function requalify(RoundImage $image, User $actor): void
    {
        $this->assertOpen($image->getRound());

        $image->requalifyManually($actor->getUsername());
        // Requalifying answers any open flags too: the organizer has looked
        // at the image and decided it belongs.
        $this->resolveFlags($image, ImageFlag::RESOLVED_DISMISSED, $actor);

        $this->em->flush();
    }

    /** Closes an image's open flags without changing its standing. */
    public function dismissFlags(RoundImage $image, User $actor): int
    {
        $count = $this->resolveFlags($image, ImageFlag::RESOLVED_DISMISSED, $actor);
        $this->em->flush();

        return $count;
    }

    private function resolveFlags(RoundImage $image, string $resolution, User $actor): int
    {
        $open = $this->em->getRepository(ImageFlag::class)->findBy(['image' => $image, 'resolvedAt' => null]);

        foreach ($open as $flag) {
            $flag->resolve($resolution, $actor->getUsername());
        }

        return count($open);
    }

    /**
     * A finalized round's results are what was published; changing which
     * images count would change them after the fact.
     */
    private function assertOpen(Round $round): void
    {
        if ($round->getState()->isFinal()) {
            throw DomainException::badRequest(
                'This round is finalized, so its images can no longer be flagged, disqualified or requalified.'
            );
        }
    }
}
