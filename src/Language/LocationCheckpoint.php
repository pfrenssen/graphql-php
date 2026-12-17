<?php

declare(strict_types=1);

namespace GraphQL\Language;

/**
 * Location state of a Source at a character position, so that locating a later position
 * does not rescan the body from the start.
 */
class LocationCheckpoint
{
    /** @var int Character position in the body. */
    public $position;

    /** @var int 1-indexed line of the position. */
    public $line;

    /** @var int Character position of the start of that line. */
    public $lineStartPosition;

    /** @var int Byte offset in the scanned body of the position. */
    public $byteOffset;

    public function __construct(int $position, int $line, int $lineStartPosition, int $byteOffset)
    {
        $this->position          = $position;
        $this->line              = $line;
        $this->lineStartPosition = $lineStartPosition;
        $this->byteOffset        = $byteOffset;
    }
}
