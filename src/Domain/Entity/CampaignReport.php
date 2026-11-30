<?php

declare(strict_types=1);

namespace JuryTool\Domain\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * A campaign's published results, readable by anyone at /results/<slug>.
 *
 * A snapshot, built when an organizer publishes and stored as it was then,
 * rather than read live from the rounds: a public record should not shift
 * because a round was reopened or an image requalified afterwards.
 * Publishing again rebuilds it; unpublishing removes it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'campaign_report')]
#[ORM\UniqueConstraint(name: 'uniq_report_campaign', columns: ['campaign_id'])]
class CampaignReport
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Campaign::class)]
    #[ORM\JoinColumn(name: 'campaign_id', nullable: false, onDelete: 'CASCADE')]
    private Campaign $campaign;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json')]
    private array $data;

    #[ORM\Column(name: 'winner_count', type: 'integer')]
    private int $winnerCount;

    #[ORM\Column(name: 'includes_comments', type: 'boolean')]
    private bool $includesComments;

    #[ORM\Column(name: 'published_at', type: 'datetime_immutable')]
    private DateTimeImmutable $publishedAt;

    #[ORM\Column(name: 'published_by', type: 'string', length: 255)]
    private string $publishedBy;

    /** @param array<string, mixed> $data */
    public function __construct(Campaign $campaign, array $data, int $winnerCount, bool $includesComments, string $publishedBy)
    {
        $this->campaign = $campaign;
        $this->replace($data, $winnerCount, $includesComments, $publishedBy);
    }

    /** @param array<string, mixed> $data */
    public function replace(array $data, int $winnerCount, bool $includesComments, string $publishedBy): void
    {
        $this->data = $data;
        $this->winnerCount = $winnerCount;
        $this->includesComments = $includesComments;
        $this->publishedBy = $publishedBy;
        $this->publishedAt = new DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCampaign(): Campaign
    {
        return $this->campaign;
    }

    /** @return array<string, mixed> */
    public function getData(): array
    {
        return $this->data;
    }

    public function getWinnerCount(): int
    {
        return $this->winnerCount;
    }

    public function includesComments(): bool
    {
        return $this->includesComments;
    }

    public function getPublishedAt(): DateTimeImmutable
    {
        return $this->publishedAt;
    }

    public function getPublishedBy(): string
    {
        return $this->publishedBy;
    }
}
