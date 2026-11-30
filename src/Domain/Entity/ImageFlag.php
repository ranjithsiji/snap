<?php

declare(strict_types=1);

namespace JuryTool\Domain\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * A juror's report that an image should not be in the round: a copyright
 * problem, the wrong contest, a duplicate, a watermark.
 *
 * A flag judges eligibility, not quality, so it is not a vote and does not
 * touch the image's standing by itself. It waits for an organizer, who
 * either disqualifies the image or dismisses the flag. Either way the flag
 * is kept, resolved, so the record shows who raised it and what came of it.
 *
 * One flag per juror per image: flagging again updates the reason and, if
 * the earlier flag had been dismissed, raises it afresh.
 */
#[ORM\Entity]
#[ORM\Table(name: 'image_flag')]
#[ORM\UniqueConstraint(name: 'uniq_flag_image_juror', columns: ['image_id', 'juror_id'])]
#[ORM\Index(name: 'idx_flag_open', columns: ['image_id', 'resolved_at'])]
class ImageFlag
{
    public const MAX_REASON_LENGTH = 500;

    public const RESOLVED_DISQUALIFIED = 'disqualified';
    public const RESOLVED_DISMISSED = 'dismissed';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: RoundImage::class)]
    #[ORM\JoinColumn(name: 'image_id', nullable: false, onDelete: 'CASCADE')]
    private RoundImage $image;

    #[ORM\ManyToOne(targetEntity: RoundJuror::class)]
    #[ORM\JoinColumn(name: 'juror_id', nullable: false, onDelete: 'CASCADE')]
    private RoundJuror $juror;

    #[ORM\Column(type: 'string', length: 500)]
    private string $reason;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'resolved_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $resolvedAt = null;

    #[ORM\Column(name: 'resolved_by', type: 'string', length: 255, nullable: true)]
    private ?string $resolvedBy = null;

    /** RESOLVED_DISQUALIFIED or RESOLVED_DISMISSED once resolved. */
    #[ORM\Column(type: 'string', length: 16, nullable: true)]
    private ?string $resolution = null;

    public function __construct(RoundImage $image, RoundJuror $juror, string $reason)
    {
        $this->image = $image;
        $this->juror = $juror;
        $this->setReason($reason);
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getImage(): RoundImage
    {
        return $this->image;
    }

    public function getJuror(): RoundJuror
    {
        return $this->juror;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    /** Re-raises the flag with a (possibly new) reason. */
    public function raise(string $reason): void
    {
        $this->setReason($reason);
        $this->createdAt = new DateTimeImmutable();
        $this->resolvedAt = null;
        $this->resolvedBy = null;
        $this->resolution = null;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isOpen(): bool
    {
        return $this->resolvedAt === null;
    }

    public function resolve(string $resolution, string $byUsername): void
    {
        $this->resolution = $resolution;
        $this->resolvedBy = $byUsername;
        $this->resolvedAt = new DateTimeImmutable();
    }

    public function getResolution(): ?string
    {
        return $this->resolution;
    }

    public function getResolvedBy(): ?string
    {
        return $this->resolvedBy;
    }

    public function getResolvedAt(): ?DateTimeImmutable
    {
        return $this->resolvedAt;
    }

    private function setReason(string $reason): void
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new \InvalidArgumentException('A flag needs a reason.');
        }

        $this->reason = mb_substr($reason, 0, self::MAX_REASON_LENGTH);
    }
}
