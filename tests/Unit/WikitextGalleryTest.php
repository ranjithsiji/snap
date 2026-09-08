<?php

declare(strict_types=1);

namespace JuryTool\Tests\Unit;

use JuryTool\Support\WikitextGallery;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The winners gallery a campaign publishes on Commons.
 *
 * Pinned against the shape of a real published page, because the syntax
 * is unforgiving in ways that are invisible until the page renders: a
 * stray "File:" prefix, an unbalanced bracket or a pipe inside a caption
 * all break the gallery rather than merely looking wrong.
 */
class WikitextGalleryTest extends TestCase
{
    /** @return list<array<string, mixed>> */
    private static function results(int $count): array
    {
        $rows = [];

        for ($i = 1; $i <= $count; $i++) {
            $rows[] = [
                'position' => $i,
                'title' => "File:Photo $i.jpg",
                'uploader' => "Photographer$i",
            ];
        }

        return $rows;
    }

    #[Test]
    public function itWrapsTheEntriesInAPackedHoverGallery(): void
    {
        $out = WikitextGallery::render(self::results(3), 3);

        self::assertStringStartsWith("<gallery heights=250px mode=packed-hover>\n", $out);
        self::assertStringEndsWith("</gallery>\n", $out);
    }

    /**
     * The gallery takes a bare filename. A leading "File:" carried over
     * from the stored title renders as a broken entry.
     */
    #[Test]
    public function itStripsTheFilePrefixFromEachEntry(): void
    {
        $out = WikitextGallery::render(self::results(1), 1);

        self::assertStringContainsString('Photo 1.jpg|', $out);
        self::assertStringNotContainsString('File:Photo 1.jpg|', $out);
    }

    /** The first ten placed winners carry the green medal badge. */
    #[Test]
    public function theTopTenGetMedalBadgesAndTheRestPlainIcons(): void
    {
        $out = WikitextGallery::render(self::results(12), 12);

        self::assertStringContainsString('[[File:1 green.svg|25px|link=]]', $out);
        self::assertStringContainsString('[[File:10 green.svg|25px|link=]]', $out);
        self::assertStringContainsString('[[File:11 icon.svg|25px]]', $out);
        self::assertStringContainsString('[[File:12 icon.svg|25px]]', $out);
    }

    #[Test]
    public function itCreditsThePhotographerWithAUserPageLink(): void
    {
        $out = WikitextGallery::render(self::results(1), 1);

        self::assertStringContainsString(
            'Photograph: [[User:Photographer1|Photographer1]]',
            $out,
        );
    }

    /**
     * An unlinked "Unknown" beats [[User:]], which renders as an error on
     * Commons.
     */
    #[Test]
    public function aMissingUploaderIsNotLinked(): void
    {
        $rows = [['position' => 1, 'title' => 'File:Photo.jpg', 'uploader' => null]];

        $out = WikitextGallery::render($rows, 1);

        self::assertStringContainsString('Photograph: Unknown', $out);
        self::assertStringNotContainsString('[[User:|', $out);
    }

    #[Test]
    public function itUsesTheCaptionWhereOneWasFetched(): void
    {
        $out = WikitextGallery::render(self::results(2), 2, [
            1 => 'Elephant family waiting to cross the road',
        ]);

        self::assertStringContainsString('Elephant family waiting to cross the road', $out);
        // The one without a description still says so plainly.
        self::assertStringContainsString('DESCRIPTION NEEDED', $out);
    }

    /** The limit is what separates winners from the rest of the round. */
    #[Test]
    public function itIncludesOnlyTheRequestedNumberOfWinners(): void
    {
        $out = WikitextGallery::render(self::results(50), 3);

        self::assertStringContainsString('Photo 3.jpg', $out);
        self::assertStringNotContainsString('Photo 4.jpg', $out);
    }

    /** Every entry is one line: a newline inside one would end it early. */
    #[Test]
    public function eachEntryOccupiesExactlyOneLine(): void
    {
        $lines = explode("\n", trim(WikitextGallery::render(self::results(5), 5)));

        // Five entries, plus the opening and closing tags.
        self::assertCount(7, $lines);
    }
}
