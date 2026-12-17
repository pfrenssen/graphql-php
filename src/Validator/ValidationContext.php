<?php

declare(strict_types=1);

namespace GraphQL\Validator;

use GraphQL\Error\Error;
use GraphQL\Error\InvariantViolation;
use GraphQL\Language\AST\DocumentNode;
use GraphQL\Language\AST\FieldNode;
use GraphQL\Language\AST\FragmentDefinitionNode;
use GraphQL\Language\AST\FragmentSpreadNode;
use GraphQL\Language\AST\HasSelectionSet;
use GraphQL\Language\AST\InlineFragmentNode;
use GraphQL\Language\AST\Node;
use GraphQL\Language\AST\NodeKind;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\AST\SelectionSetNode;
use GraphQL\Language\AST\VariableNode;
use GraphQL\Language\Visitor;
use GraphQL\Type\Definition\CompositeType;
use GraphQL\Type\Definition\EnumType;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\InputType;
use GraphQL\Type\Definition\ListOfType;
use GraphQL\Type\Definition\NonNull;
use GraphQL\Type\Definition\OutputType;
use GraphQL\Type\Definition\ScalarType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use GraphQL\Utils\TypeInfo;
use SplObjectStorage;
use function array_keys;
use function array_merge;
use function array_pop;
use function assert;
use function count;
use function implode;
use function ksort;
use const PHP_INT_MAX;

/**
 * An instance of this class is passed as the "this" context to all validators,
 * allowing access to commonly useful contextual information from within a
 * validation rule.
 */
class ValidationContext extends ASTValidationContext
{
    /** @var TypeInfo */
    private $typeInfo;

    /** @var FragmentDefinitionNode[] */
    private $fragments;

    /** @var SplObjectStorage */
    private $fragmentSpreads;

    /** @var array<string, FragmentDefinitionNode[]> */
    private $recursivelyReferencedFragments = [];

    /** @var array<string, mixed[][]> */
    private $recursiveFragmentVariableUsages = [];

    /** @var int */
    private $remainingFragmentWork;

    /** @var int */
    private $remainingFieldComparisonWork;

    /** @var int */
    private $remainingFieldConflicts;

    /** @var bool */
    private $aborted = false;

    /** @var SplObjectStorage */
    private $variableUsages;

    /** @var SplObjectStorage */
    private $recursiveVariableUsages;

    /** @var int */
    private $maxErrors;

    /**
     * Without a maxErrors option the context does not limit errors, unlike
     * DocumentValidator::validate(), which defaults it to DocumentValidator::DEFAULT_MAX_ERRORS.
     *
     * @param array{maxErrors?: int, maxFragmentWork?: int, maxFieldComparisonWork?: int, maxFieldConflicts?: int} $options
     */
    public function __construct(Schema $schema, DocumentNode $ast, TypeInfo $typeInfo, array $options = [])
    {
        parent::__construct($ast, $schema);
        $this->typeInfo                     = $typeInfo;
        $this->maxErrors                    = $options['maxErrors'] ?? PHP_INT_MAX;
        $this->remainingFragmentWork        = $options['maxFragmentWork'] ?? DocumentValidator::DEFAULT_MAX_FRAGMENT_WORK;
        $this->remainingFieldComparisonWork = $options['maxFieldComparisonWork'] ?? DocumentValidator::DEFAULT_MAX_FIELD_COMPARISON_WORK;
        $this->remainingFieldConflicts      = $options['maxFieldConflicts'] ?? DocumentValidator::DEFAULT_MAX_FIELD_CONFLICTS;
        $this->fragmentSpreads              = new SplObjectStorage();
        $this->variableUsages               = new SplObjectStorage();
        $this->recursiveVariableUsages      = new SplObjectStorage();
    }

    /**
     * Aborts validation once the fragment work of all rules exceeds the maxFragmentWork validation option.
     *
     * @throws ValidationAborted
     */
    public function spendFragmentWork(int $cost) : void
    {
        if (! $this->aborted && $cost <= $this->remainingFragmentWork) {
            $this->remainingFragmentWork -= $cost;

            return;
        }

        $this->abort(new Error('Fragment work limit reached. Validation aborted.'));
    }

    /**
     * Aborts validation once comparing fields for OverlappingFieldsCanBeMerged exceeds the maxFieldComparisonWork validation option.
     *
     * @throws ValidationAborted
     */
    public function spendFieldComparisonWork(int $cost) : void
    {
        if (! $this->aborted && $cost <= $this->remainingFieldComparisonWork) {
            $this->remainingFieldComparisonWork -= $cost;

            return;
        }

        $this->abort(new Error('Field comparison work limit reached. Validation aborted.'));
    }

    /**
     * Aborts validation once OverlappingFieldsCanBeMerged finds more conflicts than the maxFieldConflicts validation option.
     *
     * @param Node[] $nodes
     *
     * @throws ValidationAborted
     */
    public function countFieldConflict(array $nodes) : void
    {
        if (! $this->aborted && $this->remainingFieldConflicts > 0) {
            --$this->remainingFieldConflicts;

            return;
        }

        $this->abort(new Error('Field conflict limit reached. Validation aborted.', $nodes));
    }

    /**
     * @throws ValidationAborted
     */
    public function reportError(Error $error)
    {
        if ($this->aborted) {
            throw new ValidationAborted();
        }

        if (count($this->errors) >= $this->maxErrors) {
            $this->abort(new Error('Too many validation errors, error limit reached. Validation aborted.'));
        }

        $this->errors[] = $error;
    }

    /**
     * Adds the error that aborts validation, once, and aborts validation.
     *
     * @throws ValidationAborted
     */
    private function abort(Error $error) : void
    {
        if (! $this->aborted) {
            $this->errors[] = $error;
            $this->aborted  = true;
        }

        throw new ValidationAborted();
    }

    /**
     * @return mixed[][] List of ['node' => VariableNode, 'type' => ?InputObjectType]
     */
    public function getRecursiveVariableUsages(OperationDefinitionNode $operation)
    {
        $usages = $this->recursiveVariableUsages[$operation] ?? null;

        if ($usages === null) {
            $fragmentNamesKey = $this->fragmentNamesKey([$operation]);
            if (! isset($this->recursiveFragmentVariableUsages[$fragmentNamesKey])) {
                $allUsages = [];
                foreach ($this->getRecursivelyReferencedFragments($operation) as $fragment) {
                    $fragmentUsages = $this->getVariableUsages($fragment);
                    $this->spendFragmentWork(count($fragmentUsages));
                    $allUsages[] = $fragmentUsages;
                }
                $this->recursiveFragmentVariableUsages[$fragmentNamesKey] = array_merge([], ...$allUsages);
            }

            $fragmentUsages = $this->recursiveFragmentVariableUsages[$fragmentNamesKey];
            $this->spendFragmentWork(count($fragmentUsages));

            $usages                                    = array_merge($this->getVariableUsages($operation), $fragmentUsages);
            $this->recursiveVariableUsages[$operation] = $usages;
        }

        return $usages;
    }

    /**
     * @return mixed[][] List of ['node' => VariableNode, 'type' => ?InputObjectType]
     */
    private function getVariableUsages(HasSelectionSet $node)
    {
        $usages = $this->variableUsages[$node] ?? null;

        if ($usages === null) {
            $newUsages = [];
            $typeInfo  = new TypeInfo($this->schema);
            Visitor::visit(
                $node,
                Visitor::visitWithTypeInfo(
                    $typeInfo,
                    [
                        NodeKind::VARIABLE_DEFINITION => static function () : bool {
                            return false;
                        },
                        NodeKind::VARIABLE            => static function (VariableNode $variable) use (
                            &$newUsages,
                            $typeInfo
                        ) : void {
                            $newUsages[] = [
                                'node' => $variable,
                                'type' => $typeInfo->getInputType(),
                                'defaultValue' => $typeInfo->getDefaultValue(),
                            ];
                        },
                    ]
                )
            );
            $usages                      = $newUsages;
            $this->variableUsages[$node] = $usages;
        }

        return $usages;
    }

    /**
     * @return FragmentDefinitionNode[]
     *
     * @throws ValidationAborted
     */
    public function getRecursivelyReferencedFragments(OperationDefinitionNode $operation)
    {
        return $this->getRecursivelyReferencedFragmentsForOperations([$operation]);
    }

    /**
     * Fragments referenced, directly or transitively, by any of the given operations.
     * The result is shared between operations that spread the same fragments.
     *
     * @param OperationDefinitionNode[] $operations
     *
     * @return FragmentDefinitionNode[]
     *
     * @throws ValidationAborted
     */
    public function getRecursivelyReferencedFragmentsForOperations(array $operations)
    {
        $fragmentNamesKey = $this->fragmentNamesKey($operations);
        $fragments        = $this->recursivelyReferencedFragments[$fragmentNamesKey] ?? null;

        if ($fragments === null) {
            $fragments = $this->computeRecursivelyReferencedFragments($operations);
            $this->recursivelyReferencedFragments[$fragmentNamesKey] = $fragments;
        }
        $this->spendFragmentWork(count($fragments));

        return $fragments;
    }

    /**
     * @param OperationDefinitionNode[] $operations
     *
     * @return FragmentDefinitionNode[]
     *
     * @throws ValidationAborted
     */
    private function computeRecursivelyReferencedFragments(array $operations) : array
    {
        $collectedNames = $this->spreadFragmentNames($operations);
        $this->spendFragmentWork(count($collectedNames));

        $fragments    = [];
        $namesToVisit = array_keys($collectedNames);
        for ($i = 0; $i < count($namesToVisit); ++$i) {
            $fragment = $this->getFragment((string) $namesToVisit[$i]);
            if ($fragment === null) {
                continue;
            }

            $fragments[] = $fragment;
            $spreads     = $this->getFragmentSpreads($fragment);
            $this->spendFragmentWork(count($spreads));
            foreach ($spreads as $spread) {
                $fragmentName = $spread->name->value;
                if (isset($collectedNames[$fragmentName])) {
                    continue;
                }

                $collectedNames[$fragmentName] = true;
                $namesToVisit[]                = $fragmentName;
            }
        }

        return $fragments;
    }

    /**
     * @param OperationDefinitionNode[] $operations
     */
    private function fragmentNamesKey(array $operations) : string
    {
        $fragmentNames = $this->spreadFragmentNames($operations);
        ksort($fragmentNames);

        return implode(',', array_keys($fragmentNames));
    }

    /**
     * @param OperationDefinitionNode[] $operations
     *
     * @return array<string, true>
     */
    private function spreadFragmentNames(array $operations) : array
    {
        $fragmentNames = [];
        foreach ($operations as $operation) {
            foreach ($this->getFragmentSpreads($operation) as $spread) {
                $fragmentNames[$spread->name->value] = true;
            }
        }

        return $fragmentNames;
    }

    /**
     * @param OperationDefinitionNode|FragmentDefinitionNode $node
     *
     * @return FragmentSpreadNode[]
     */
    public function getFragmentSpreads(HasSelectionSet $node) : array
    {
        $spreads = $this->fragmentSpreads[$node] ?? null;
        if ($spreads === null) {
            $spreads = [];
            /** @var SelectionSetNode[] $setsToVisit */
            $setsToVisit = [$node->selectionSet];
            while (count($setsToVisit) > 0) {
                $set = array_pop($setsToVisit);

                foreach ($set->selections as $selection) {
                    if ($selection instanceof FragmentSpreadNode) {
                        $spreads[] = $selection;
                    } else {
                        assert($selection instanceof FieldNode || $selection instanceof InlineFragmentNode);
                        $selectionSet = $selection->selectionSet;
                        if ($selectionSet !== null) {
                            $setsToVisit[] = $selectionSet;
                        }
                    }
                }
            }
            $this->fragmentSpreads[$node] = $spreads;
        }

        return $spreads;
    }

    /**
     * @param string $name
     *
     * @return FragmentDefinitionNode|null
     */
    public function getFragment($name)
    {
        $fragments = $this->fragments;
        if (! $fragments) {
            $fragments = [];
            foreach ($this->getDocument()->definitions as $statement) {
                if (! ($statement instanceof FragmentDefinitionNode)) {
                    continue;
                }

                $fragments[$statement->name->value] = $statement;
            }
            $this->fragments = $fragments;
        }

        return $fragments[$name] ?? null;
    }

    public function getType() : ?OutputType
    {
        return $this->typeInfo->getType();
    }

    /**
     * @return (CompositeType & Type) | null
     */
    public function getParentType() : ?CompositeType
    {
        return $this->typeInfo->getParentType();
    }

    /**
     * @return (Type & InputType) | null
     */
    public function getInputType() : ?InputType
    {
        return $this->typeInfo->getInputType();
    }

    /**
     * @return (Type&InputType)|null
     */
    public function getParentInputType() : ?InputType
    {
        return $this->typeInfo->getParentInputType();
    }

    /**
     * @return FieldDefinition
     */
    public function getFieldDef()
    {
        return $this->typeInfo->getFieldDef();
    }

    public function getDirective()
    {
        return $this->typeInfo->getDirective();
    }

    public function getArgument()
    {
        return $this->typeInfo->getArgument();
    }
}
