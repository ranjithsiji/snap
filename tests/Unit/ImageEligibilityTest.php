<?php

declare(strict_types=1);

namespace JuryTool\Tests\Unit;

use JuryTool\Domain\Entity\Campaign;
use JuryTool\Domain\Entity\CampaignImage;
use JuryTool\Domain\Entity\Project;
use JuryTool\Domain\Entity\Round;
use JuryTool\Domain\Entity\RoundImage;
use JuryTool\Service\DisqualificationEvaluator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The file-type rule, and an organizer's own decision on an image.
 */
class ImageEligibilityTest extends TestCase
{
    private Campaign $campaign;

    protected function setUp(): void
    {
        $this->campaign = new Campaign(new Project('Earth', 'earth'), 'Earth 2026', 'earth-2026');
    }

    private function round(array $allowed): Round
    {
        $round = new Round($this->campaign, 'Round 1');
        $round->getFileSettings()->setDisqualifyByFileType(true);
        $round->getFileSettings()->setAllowedFileTypes($allowed);

        return $round;
    }

    private function image(?string $mime): CampaignImage
    {
        $image = new CampaignImage($this->campaign, 1, 'File:Example', 'https://example.org/Example');
        $image->setMimeType($mime);

        return $image;
    }

    #[Test]
    public function an_accepted_type_passes_and_another_is_disqualified(): void
    {
        $evaluator = new DisqualificationEvaluator($this->round(['jpeg', 'png']));

        $this->assertNull($evaluator->reasonFor($this->image('image/jpeg')));
        $this->assertNull($evaluator->reasonFor($this->image('IMAGE/PNG')));
        $this->assertSame('File type SVG is not accepted', $evaluator->reasonFor($this->image('image/svg+xml')));
        $this->assertSame('File type GIF is not accepted', $evaluator->reasonFor($this->image('image/gif')));
    }

    /** A video or PDF can reach a round through the Commons API path. */
    #[Test]
    public function a_file_that_is_not_an_image_is_never_accepted(): void
    {
        $evaluator = new DisqualificationEvaluator($this->round(['jpeg']));

        $this->assertSame('File type video/webm is not an image', $evaluator->reasonFor($this->image('video/webm')));
    }

    /** No recorded type says nothing about the file, so it is not punished. */
    #[Test]
    public function a_file_with_no_recorded_type_is_let_through(): void
    {
        $evaluator = new DisqualificationEvaluator($this->round(['jpeg']));

        $this->assertNull($evaluator->reasonFor($this->image(null)));
    }

    #[Test]
    public function the_rule_does_nothing_while_switched_off(): void
    {
        $round = $this->round(['jpeg']);
        $round->getFileSettings()->setDisqualifyByFileType(false);

        $this->assertNull((new DisqualificationEvaluator($round))->reasonFor($this->image('image/svg+xml')));
        $this->assertTrue($round->getFileSettings()->hasNoDisqualificationRules());
    }

    /** Whatever the client sends, the stored list is plain, unique subtypes. */
    #[Test]
    public function the_allowed_list_is_normalised(): void
    {
        $round = $this->round(['image/JPEG', ' png ', 'png', 'not a type!', '', 'svg+xml']);

        $this->assertSame(['jpeg', 'png', 'svg+xml'], $round->getFileSettings()->getAllowedFileTypes());
    }

    #[Test]
    public function a_derived_round_inherits_the_file_type_rule(): void
    {
        $source = $this->round(['png']);
        $next = new Round($this->campaign, 'Round 2');
        $next->getFileSettings()->copyFrom($source->getFileSettings());

        $this->assertTrue($next->getFileSettings()->disqualifiesByFileType());
        $this->assertSame(['png'], $next->getFileSettings()->getAllowedFileTypes());
    }

    /**
     * A decision by hand is what reapplyRules() checks before touching an
     * image, so both directions must record one — and a rule-made
     * disqualification must not.
     */
    #[Test]
    public function only_an_organizers_decision_is_marked_as_manual(): void
    {
        $round = new Round($this->campaign, 'Round 1');
        $image = new RoundImage($round, $this->image('image/jpeg'));

        $image->disqualify('Resolution too low');
        $this->assertFalse($image->hasManualDecision());

        $image->requalifyManually('Organizer');
        $this->assertFalse($image->isDisqualified());
        $this->assertSame(RoundImage::MANUAL_QUALIFIED, $image->getManualStatus());
        $this->assertSame('Organizer', $image->getManualBy());

        $image->disqualifyManually('Copyright violation', 'Organizer');
        $this->assertTrue($image->isDisqualified());
        $this->assertSame('Copyright violation', $image->getDisqualificationReason());
        $this->assertSame(RoundImage::MANUAL_DISQUALIFIED, $image->getManualStatus());
    }
}
