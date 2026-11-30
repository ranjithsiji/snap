<?php

declare(strict_types=1);

namespace JuryTool\Tests\Unit;

use JuryTool\Domain\Entity\Campaign;
use JuryTool\Domain\Entity\CampaignImage;
use JuryTool\Domain\Entity\Project;
use JuryTool\Domain\Entity\Round;
use JuryTool\Domain\Entity\RoundImage;
use JuryTool\Domain\Entity\RoundJuror;
use JuryTool\Domain\Entity\Vote;
use JuryTool\Domain\Enum\VotingMethod;
use JuryTool\Service\CampaignReportService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Juror comments on votes, and how the public report words a winner's
 * standing.
 */
class CommentsAndReportTest extends TestCase
{
    private function vote(): Vote
    {
        $campaign = new Campaign(new Project('Earth', 'earth'), 'Earth 2026', 'earth-2026');
        $round = new Round($campaign, 'Round 1');
        $image = new RoundImage($round, new CampaignImage($campaign, 1, 'File:Example.jpg', 'https://example.org/Example.jpg'));

        return new Vote($image, new RoundJuror($round, 'Juror'), 1);
    }

    #[Test]
    public function a_comment_is_trimmed_and_an_empty_one_is_none(): void
    {
        $vote = $this->vote();

        $vote->setComment("  Strong light.\n ");
        $this->assertSame('Strong light.', $vote->getComment());

        $vote->setComment('   ');
        $this->assertNull($vote->getComment());

        $vote->setComment(null);
        $this->assertNull($vote->getComment());
    }

    #[Test]
    public function a_comment_is_capped(): void
    {
        $vote = $this->vote();
        $vote->setComment(str_repeat('é', Vote::MAX_COMMENT_LENGTH + 50));

        $this->assertSame(Vote::MAX_COMMENT_LENGTH, mb_strlen((string) $vote->getComment()));
    }

    /** The label must read in the round's own terms, not as a bare number. */
    #[Test]
    public function a_winners_standing_is_worded_for_its_round(): void
    {
        $service = (new \ReflectionClass(CampaignReportService::class))->newInstanceWithoutConstructor();
        $label = new \ReflectionMethod($service, 'scoreLabel');

        $row = ['voteCount' => 4, 'totalScore' => 3, 'averageScore' => 4.256];

        $this->assertSame('3 of 4 juror(s) accepted', $label->invoke($service, VotingMethod::YesNo, $row));
        $this->assertSame('4.26★ average from 4 vote(s)', $label->invoke($service, VotingMethod::Rating, $row));
        $this->assertSame('Average rank 4.26 from 4 juror(s)', $label->invoke($service, VotingMethod::RankOrder, $row));
        $this->assertSame('Placed by the jury meeting', $label->invoke($service, VotingMethod::Meeting, $row));
    }
}
