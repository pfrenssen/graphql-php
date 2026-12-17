<?php

declare(strict_types=1);

namespace GraphQL\Validator\Rules;

use GraphQL\Error\Error;
use GraphQL\Language\AST\FragmentDefinitionNode;
use GraphQL\Language\AST\FragmentSpreadNode;
use GraphQL\Language\AST\NodeKind;
use GraphQL\Language\Visitor;
use GraphQL\Language\VisitorOperation;
use GraphQL\Utils\Utils;
use GraphQL\Validator\ValidationAborted;
use GraphQL\Validator\ValidationContext;
use function array_pop;
use function array_slice;
use function array_values;
use function count;
use function implode;
use function sprintf;
use function strlen;
use function substr;

class NoFragmentCycles extends ValidationRule
{
    protected const MAX_CYCLE_DETAIL_LENGTH = 1000;

    /** @var bool[] */
    public $visitedFrags;

    /** @var FragmentSpreadNode[] */
    public $spreadPath;

    /** @var (int|null)[] */
    public $spreadPathIndexByName;

    public function getVisitor(ValidationContext $context)
    {
        // Tracks already visited fragments to maintain O(N) and to ensure that cycles
        // are not redundantly reported.
        $this->visitedFrags = [];

        // Array of AST nodes used to produce meaningful errors
        $this->spreadPath = [];

        // Position in the spread path
        $this->spreadPathIndexByName = [];

        return [
            NodeKind::OPERATION_DEFINITION => static function () : VisitorOperation {
                return Visitor::skipNode();
            },
            NodeKind::FRAGMENT_DEFINITION  => function (FragmentDefinitionNode $node) use ($context) : VisitorOperation {
                $this->detectCycles($node, $context);

                return Visitor::skipNode();
            },
        ];
    }

    /**
     * @throws ValidationAborted
     */
    private function detectCycles(FragmentDefinitionNode $fragment, ValidationContext $context) : void
    {
        $spreadNodes = $this->enterFragment($fragment, $context);
        if ($spreadNodes === null) {
            return;
        }

        try {
            $stack = [[$fragment->name->value, $spreadNodes, 0]];
            while ($stack !== []) {
                $top                                        = count($stack) - 1;
                [$fragmentName, $spreadNodes, $spreadIndex] = $stack[$top];

                if (! isset($spreadNodes[$spreadIndex])) {
                    array_pop($stack);
                    if ($stack !== []) {
                        array_pop($this->spreadPath);
                    }

                    $this->spreadPathIndexByName[$fragmentName] = null;
                    continue;
                }

                $stack[$top] = [$fragmentName, $spreadNodes, $spreadIndex + 1];
                $spreadNode  = $spreadNodes[$spreadIndex];
                $spreadName  = $spreadNode->name->value;
                $cycleIndex  = $this->spreadPathIndexByName[$spreadName] ?? null;

                $this->spreadPath[] = $spreadNode;
                if ($cycleIndex === null) {
                    $spreadFragment        = $context->getFragment($spreadName);
                    $spreadFragmentSpreads = $spreadFragment === null
                        ? null
                        : $this->enterFragment($spreadFragment, $context);
                    if ($spreadFragmentSpreads !== null) {
                        $stack[] = [$spreadName, $spreadFragmentSpreads, 0];
                        continue;
                    }
                } else {
                    $this->reportCycle($spreadName, $cycleIndex, $context);
                }

                array_pop($this->spreadPath);
            }
        } finally {
            // Keep no nodes of the document after the walk ends or aborts.
            $this->spreadPath            = [];
            $this->spreadPathIndexByName = [];
        }
    }

    /**
     * @return FragmentSpreadNode[]|null
     *
     * @throws ValidationAborted
     */
    private function enterFragment(FragmentDefinitionNode $fragment, ValidationContext $context) : ?array
    {
        $fragmentName = $fragment->name->value;
        if (isset($this->visitedFrags[$fragmentName])) {
            return null;
        }

        $this->visitedFrags[$fragmentName] = true;

        $spreadNodes = $context->getFragmentSpreads($fragment);
        $context->spendFragmentWork(count($spreadNodes));
        if (count($spreadNodes) === 0) {
            return null;
        }

        $this->spreadPathIndexByName[$fragmentName] = count($this->spreadPath);

        return array_values($spreadNodes);
    }

    /**
     * @throws ValidationAborted
     */
    private function reportCycle(string $spreadName, int $cycleIndex, ValidationContext $context) : void
    {
        $context->spendFragmentWork(count($this->spreadPath) - $cycleIndex);

        $cyclePath     = array_slice($this->spreadPath, $cycleIndex);
        $fragmentNames = Utils::map(array_slice($cyclePath, 0, -1), static function ($s) {
            return $s->name->value;
        });

        $context->reportError(new Error(
            self::cycleErrorMessage($spreadName, $fragmentNames),
            $cyclePath
        ));
    }

    /**
     * @param string[] $spreadNames
     */
    public static function cycleErrorMessage($fragName, array $spreadNames = [])
    {
        return sprintf(
            'Cannot spread fragment "%s" within itself%s.',
            static::abbreviate((string) $fragName),
            count($spreadNames) > 0 ? ' via ' . static::abbreviate(implode(', ', $spreadNames)) : ''
        );
    }

    protected static function abbreviate(string $text) : string
    {
        return strlen($text) > static::MAX_CYCLE_DETAIL_LENGTH
            ? substr($text, 0, static::MAX_CYCLE_DETAIL_LENGTH) . '...'
            : $text;
    }
}
