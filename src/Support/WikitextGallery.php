<?php

declare(strict_types=1);

namespace JuryTool\Support;

/**
 * Builds the winners gallery a campaign publishes on Commons.
 *
 * The shape is the one Wiki Loves pages have used for years: a
 * mode=packed-hover gallery, one line per winner, each carrying a rank
 * badge, a caption and the photographer\'s attribution.
 *
 * Captions are the one part this cannot produce. They are editorial prose
 * about the photograph — "Elephant family waiting to cross the road in
 * Kaziranga National Park" — and nothing in a vote tally implies them, so
 * they are emitted as a visible placeholder for the coordinator to write
 * over. Everything else is derived, which is the tedious half: filenames,
 * badge numbering, and the [[User:x|y]] attribution links whose bracket
 * syntax is easy to get subtly wrong by hand.
 */
final class WikitextGallery
{
    /**
     * Winners above this rank get the green medal badge; the rest get the
     * plain icon. Ten matches the convention on the published pages.
     */
    private const MEDAL_CUTOFF = 10;

    private const CAPTION_PLACEHOLDER = 'DESCRIPTION NEEDED';

    /**
     * @param list<array<string, mixed>> $results Rows from StatisticsService::results()
     * @param int $limit How many winners to include
     * @param array<int, string> $captions Caption per position, where written
     */
    public static function render(array $results, int $limit, array $captions = []): string
    {
        $lines = ['<gallery heights=250px mode=packed-hover>'];

        foreach (array_slice($results, 0, $limit) as $row) {
            $position = (int) $row['position'];
            $lines[] = self::line($row, $position, $captions[$position] ?? null);
        }

        $lines[] = '</gallery>';

        return implode("\n", $lines) . "\n";
    }

    /** One gallery entry: file, badge, caption, photographer. */
    private static function line(array $row, int $position, ?string $caption): string
    {
        // The gallery takes a bare filename; a leading "File:" here would
        // render as a broken entry.
        $file = preg_replace('/^File:/i', '', (string) $row['title']) ?? (string) $row['title'];

        $badge = $position <= self::MEDAL_CUTOFF
            ? sprintf('[[File:%d green.svg|25px|link=]]', $position)
            : sprintf('[[File:%d icon.svg|25px]]', $position);

        $text = $caption !== null && trim($caption) !== ''
            ? trim($caption)
            : self::CAPTION_PLACEHOLDER;

        return sprintf(
            '%s|%s %s <br/>Photograph: %s',
            $file,
            $badge,
            $text,
            self::attribution($row['uploader'] ?? null),
        );
    }

    /**
     * The photographer\'s credit, linked to their user page.
     *
     * An uploader can be missing — an image imported before the uploader
     * was recorded — and an unlinked "Unknown" is better than a link to
     * [[User:]], which renders as an error on Commons.
     */
    private static function attribution(?string $uploader): string
    {
        $name = trim((string) $uploader);

        if ($name === '') {
            return 'Unknown';
        }

        return sprintf('[[User:%s|%s]]', $name, $name);
    }
}
