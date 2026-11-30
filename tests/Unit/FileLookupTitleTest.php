<?php

declare(strict_types=1);

namespace JuryTool\Tests\Unit;

use JuryTool\Service\FileLookupService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Whatever someone pastes into the file lookup has to become the title the
 * import stored, or the lookup quietly finds nothing.
 */
class FileLookupTitleTest extends TestCase
{
    /** @return iterable<string, array{string, string|null}> */
    public static function inputs(): iterable
    {
        yield 'bare name' => ['Foo bar.jpg', 'File:Foo bar.jpg'];
        yield 'prefixed, underscores, lower-case first letter' => ['File:foo_bar.jpg', 'File:Foo bar.jpg'];
        yield 'Image: alias' => ['image:x.png', 'File:X.png'];
        yield 'wiki link' => ['https://commons.wikimedia.org/wiki/File:Wanze_JR.jpg', 'File:Wanze JR.jpg'];
        yield 'index.php link, encoded' => ['https://commons.wikimedia.org/w/index.php?title=File:A%20b.jpg&oldid=1', 'File:A b.jpg'];
        yield 'blank' => ['   ', null];
    }

    #[Test]
    #[DataProvider('inputs')]
    public function an_input_becomes_the_stored_title(string $input, ?string $expected): void
    {
        $this->assertSame($expected, FileLookupService::normaliseTitle($input));
    }
}
