<?php

declare(strict_types=1);

namespace GraphQL\Type\Definition;

use GraphQL\Error\Error;
use GraphQL\Language\AST\FieldNode;
use GraphQL\Language\AST\FragmentDefinitionNode;
use GraphQL\Language\AST\FragmentSpreadNode;
use GraphQL\Language\AST\InlineFragmentNode;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\AST\SelectionSetNode;
use GraphQL\Type\Schema;
use function is_array;

/**
 * Structure containing information useful for field resolution process.
 *
 * Passed as 4th argument to every field resolver. See [docs on field resolving (data fetching)](data-fetching.md).
 */
class ResolveInfo
{
    /**
     * The most fields, fragments and merged keys a look-ahead visits before it throws an Error.
     */
    public const MAX_LOOK_AHEAD_FIELDS = 100000;

    /**
     * The definition of the field being resolved.
     *
     * @api
     * @var FieldDefinition
     */
    public $fieldDefinition;

    /**
     * The name of the field being resolved.
     *
     * @api
     * @var string
     */
    public $fieldName;

    /**
     * Expected return type of the field being resolved.
     *
     * @api
     * @var Type
     */
    public $returnType;

    /**
     * AST of all nodes referencing this field in the query.
     *
     * @api
     * @var FieldNode[]
     */
    public $fieldNodes = [];

    /**
     * Parent type of the field being resolved.
     *
     * @api
     * @var ObjectType
     */
    public $parentType;

    /**
     * Path to this field from the very root value.
     *
     * @api
     * @var string[]
     */
    public $path;

    /**
     * Instance of a schema used for execution.
     *
     * @api
     * @var Schema
     */
    public $schema;

    /**
     * AST of all fragments defined in query.
     *
     * @api
     * @var FragmentDefinitionNode[]
     */
    public $fragments = [];

    /**
     * Root value passed to query execution.
     *
     * @api
     * @var mixed
     */
    public $rootValue;

    /**
     * AST of operation definition node (query, mutation).
     *
     * @api
     * @var OperationDefinitionNode|null
     */
    public $operation;

    /**
     * Array of variables passed to query execution.
     *
     * @api
     * @var mixed[]
     */
    public $variableValues = [];

    /**
     * Lazily initialized.
     *
     * @var QueryPlan
     */
    private $queryPlan;

    /**
     * @param FieldNode[]              $fieldNodes
     * @param string[]                 $path
     * @param FragmentDefinitionNode[] $fragments
     * @param mixed|null               $rootValue
     * @param mixed[]                  $variableValues
     */
    public function __construct(
        FieldDefinition $fieldDefinition,
        iterable $fieldNodes,
        ObjectType $parentType,
        array $path,
        Schema $schema,
        array $fragments,
        $rootValue,
        ?OperationDefinitionNode $operation,
        array $variableValues
    ) {
        $this->fieldDefinition = $fieldDefinition;
        $this->fieldName       = $fieldDefinition->name;
        $this->returnType      = $fieldDefinition->getType();
        $this->fieldNodes      = $fieldNodes;
        $this->parentType      = $parentType;
        $this->path            = $path;
        $this->schema          = $schema;
        $this->fragments       = $fragments;
        $this->rootValue       = $rootValue;
        $this->operation       = $operation;
        $this->variableValues  = $variableValues;
    }

    /**
     * Helper method that returns names of all fields selected in query for
     * $this->fieldName up to $depth levels.
     *
     * Example:
     * query MyQuery{
     * {
     *   root {
     *     id,
     *     nested {
     *      nested1
     *      nested2 {
     *        nested3
     *      }
     *     }
     *   }
     * }
     *
     * Given this ResolveInfo instance is a part of "root" field resolution, and $depth === 1,
     * method will return:
     * [
     *     'id' => true,
     *     'nested' => [
     *         nested1 => true,
     *         nested2 => true
     *     ]
     * ]
     *
     * Warning: this method it is a naive implementation which does not take into account
     * conditional typed fragments. So use it with care for fields of interface and union types.
     *
     * @param int $depth How many levels to include in output
     *
     * @return array<string, mixed>
     *
     * @throws Error when the look-ahead visits more than self::MAX_LOOK_AHEAD_FIELDS fields, fragments and merged keys
     *
     * @api
     */
    public function getFieldSelection($depth = 0)
    {
        $fields          = [];
        $foldedFragments = [];
        $counter         = new LookAheadCounter();

        /** @var FieldNode $fieldNode */
        foreach ($this->fieldNodes as $fieldNode) {
            if ($fieldNode->selectionSet === null) {
                continue;
            }

            $this->mergeFieldSelections(
                $fields,
                $this->foldSelectionSet($fieldNode->selectionSet, $depth, $foldedFragments, $counter),
                $counter
            );
        }

        return $fields;
    }

    /**
     * @param mixed[] $options
     *
     * @throws Error when the look-ahead visits more than self::MAX_LOOK_AHEAD_FIELDS fields, fragments and merged keys
     */
    public function lookAhead(array $options = []) : QueryPlan
    {
        if (! isset($this->queryPlan)) {
            $this->queryPlan = new QueryPlan(
                $this->parentType,
                $this->schema,
                $this->fieldNodes,
                $this->variableValues,
                $this->fragments,
                $options
            );
        }

        return $this->queryPlan;
    }

    /**
     * Folds the selections of a fragment once per depth, however often it is spread.
     *
     * @param array<string, array<int, array<string, mixed>>> $foldedFragments
     *
     * @return array<string, mixed>
     *
     * @throws Error
     */
    private function foldSelectionSet(SelectionSetNode $selectionSet, int $descend, array &$foldedFragments, LookAheadCounter $counter) : array
    {
        $fields = [];
        foreach ($selectionSet->selections as $selectionNode) {
            $counter->countVisit();
            if ($selectionNode instanceof FieldNode) {
                $this->mergeFieldSelections(
                    $fields,
                    [
                        $selectionNode->name->value => $descend > 0 && $selectionNode->selectionSet !== null
                            ? $this->foldSelectionSet($selectionNode->selectionSet, $descend - 1, $foldedFragments, $counter)
                            : true,
                    ],
                    $counter
                );
            } elseif ($selectionNode instanceof FragmentSpreadNode) {
                $spreadName = $selectionNode->name->value;
                if (! isset($this->fragments[$spreadName])) {
                    continue;
                }

                $foldedFragment = $foldedFragments[$spreadName][$descend] ?? null;
                if ($foldedFragment === null) {
                    /** @var FragmentDefinitionNode $fragment */
                    $fragment       = $this->fragments[$spreadName];
                    $foldedFragment = $this->foldSelectionSet($fragment->selectionSet, $descend, $foldedFragments, $counter);

                    $foldedFragments[$spreadName][$descend] = $foldedFragment;
                } else {
                    $counter->countSelection($foldedFragment);
                }

                $this->mergeFieldSelections($fields, $foldedFragment, $counter);
            } elseif ($selectionNode instanceof InlineFragmentNode) {
                $this->mergeFieldSelections(
                    $fields,
                    $this->foldSelectionSet($selectionNode->selectionSet, $descend, $foldedFragments, $counter),
                    $counter
                );
            }
        }

        return $fields;
    }

    /**
     * Merges $additions into $selections, keeping a subtree over a leaf.
     *
     * @param array<string, mixed> $selections
     * @param array<string, mixed> $additions
     *
     * @throws Error
     */
    private function mergeFieldSelections(array &$selections, array $additions, LookAheadCounter $counter) : void
    {
        foreach ($additions as $fieldName => $addition) {
            $counter->countVisit();
            if (is_array($addition) && is_array($selections[$fieldName] ?? null)) {
                $this->mergeFieldSelections($selections[$fieldName], $addition, $counter);
            } elseif (! is_array($selections[$fieldName] ?? null)) {
                $selections[$fieldName] = $addition;
            }
        }
    }
}
