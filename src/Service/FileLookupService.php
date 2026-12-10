<?php

declare(strict_types=1);

namespace JuryTool\Service;

use Doctrine\ORM\EntityManagerInterface;
use JuryTool\Domain\Entity\Campaign;
use JuryTool\Domain\Entity\CampaignImage;
use JuryTool\Domain\Entity\RoundImage;
use JuryTool\Domain\Entity\User;
use JuryTool\Domain\Enum\VotingMethod;
use JuryTool\Support\Presenter;

/**
 * Where one Commons file went: the campaigns and rounds it was entered in,
 * and how it fared.
 *
 * What it reveals depends on who asks. Anyone sees only campaigns whose
 * results are published, which says no more than the public report does.
 * The people running a campaign see it whether published or not, with
 * each round's votes and the file's place in the results.
 */
class FileLookupService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessControl $access,
        private readonly CampaignReportService $reports,
        private readonly StatisticsService $statistics,
    ) {
    }

    /**
     * "Foo bar.jpg", "File:Foo_bar.jpg" or a Commons URL, as the title the
     * import stored: "File:Foo bar.jpg".
     */
    public static function normaliseTitle(string $input): ?string
    {
        $title = trim($input);

        // A pasted link: keep what follows /wiki/ or ?title=.
        if (preg_match('#(?:/wiki/|[?&]title=)([^?&\#]+)#', $title, $m) === 1) {
            $title = $m[1];
        }

        $title = rawurldecode($title);
        $title = trim(str_replace('_', ' ', $title));
        $title = preg_replace('/^(File|Image)\s*:\s*/i', '', $title) ?? $title;
        $title = preg_replace('/\s+/u', ' ', $title) ?? $title;

        if ($title === '') {
            return null;
        }

        // MediaWiki titles always start with a capital.
        return 'File:' . mb_strtoupper(mb_substr($title, 0, 1)) . mb_substr($title, 1);
    }

    /**
     * @return array{title: string, file: array<string, mixed>|null, campaigns: list<array<string, mixed>>}
     */
    public function lookup(string $input, ?User $viewer): array
    {
        $title = self::normaliseTitle($input) ?? '';

        /** @var list<CampaignImage> $pooled */
        $pooled = $title === ''
            ? []
            : $this->em->getRepository(CampaignImage::class)->findBy(['title' => $title]);

        $campaigns = [];
        $file = null;

        foreach ($pooled as $image) {
            $campaign = $image->getCampaign();
            $report = $this->reports->find($campaign);
            $organizes = $viewer !== null
                && ($this->access->isAdmin($viewer) || $this->access->organizes($viewer, $campaign));

            if ($report === null && !$organizes) {
                continue;
            }

            $file ??= [
                'title' => $image->getTitle(),
                'name' => $image->getDisplayName(),
                'descriptionUrl' => $image->getDescriptionUrl(),
                'thumbUrl' => Presenter::resizeThumb($image->getThumbUrl(), 330) ?? $image->getThumbUrl(),
                'uploader' => $image->getUploader(),
            ];

            $placement = null;
            foreach ($report?->getData()['winners'] ?? [] as $winner) {
                if (($winner['title'] ?? null) === $image->getTitle()) {
                    $placement = (int) $winner['position'];
                }
            }

            $campaigns[] = [
                'name' => $campaign->getName(),
                'slug' => $campaign->getSlug(),
                'project' => $campaign->getProject()?->getName(),
                'reportPublished' => $report !== null,
                'placement' => $placement,
                'detailed' => $organizes,
                'rounds' => $this->rounds($image, $organizes),
            ];
        }

        return ['title' => $title, 'file' => $file, 'campaigns' => $campaigns];
    }

    /** @return list<array<string, mixed>> */
    private function rounds(CampaignImage $image, bool $detailed): array
    {
        /** @var list<RoundImage> $entries */
        $entries = $this->em->createQueryBuilder()
            ->select('ri', 'r')
            ->from(RoundImage::class, 'ri')
            ->join('ri.round', 'r')
            ->where('ri.image = :image')
            ->orderBy('r.sequence', 'ASC')
            ->setParameter('image', $image)
            ->getQuery()
            ->getResult();

        $rounds = [];

        foreach ($entries as $entry) {
            $round = $entry->getRound();

            $row = [
                'name' => $round->getName(),
                'method' => $round->getVotingMethod()->value,
                'methodLabel' => $round->getVotingMethod()->label(),
                'state' => $round->getState()->value,
                'disqualified' => $entry->isDisqualified(),
                'disqualificationReason' => $entry->getDisqualificationReason(),
            ];

            if ($detailed) {
                $row += $this->standing($entry);
            }

            $rounds[] = $row;
        }

        return $rounds;
    }

    /**
     * The file's place among the round's results, for its organizers.
     *
     * @return array<string, mixed>
     */
    private function standing(RoundImage $entry): array
    {
        $round = $entry->getRound();
        $results = $this->statistics->results($round);
        $standing = ['position' => null, 'of' => count($results), 'votes' => null, 'average' => null];

        foreach ($results as $row) {
            if ($row['roundImageId'] === $entry->getId()) {
                $standing['position'] = $row['position'];
                $standing['votes'] = $round->getVotingMethod() === VotingMethod::Meeting ? null : $row['voteCount'];
                $standing['average'] = $row['averageScore'];
            }
        }

        return $standing;
    }
}
