<?php

declare(strict_types=1);

namespace GraphQL\Tests\Utils;

use GraphQL\Utils\BlockString;
use PHPUnit\Framework\TestCase;
use function str_repeat;

class BlockStringTest extends TestCase
{
    public function testRemovesCommonIndentationFromAllLinesButFirst() : void
    {
        self::assertSame(
            "first\nsecond\n  third",
            BlockString::value("first\n    second\n      third\n")
        );
    }

    public function testCountsTabsAsIndentation() : void
    {
        self::assertSame("first\nsecond", BlockString::value("first\n\t\tsecond\n"));
    }

    public function testIgnoresBlankLinesWhenComputingIndentation() : void
    {
        self::assertSame("a\nb\n    \nc", BlockString::value("a\n  b\n      \n  c"));
    }

    public function testHandlesMultibyteCharacters() : void
    {
        self::assertSame("é\nè", BlockString::value("é\n  è"));
    }

    public function testDedentsLongIndentationRun() : void
    {
        $value = BlockString::value("a\n" . str_repeat(' ', 200000) . "b");

        self::assertSame('a' . "\n" . 'b', $value);
    }
}
