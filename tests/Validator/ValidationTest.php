<?php

declare(strict_types=1);

namespace GraphQL\Tests\Validator;

use GraphQL\Error\Error;
use GraphQL\Language\AST\NodeKind;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\Parser;
use GraphQL\Utils\BuildSchema;
use GraphQL\Utils\TypeInfo;
use GraphQL\Validator\DocumentValidator;
use GraphQL\Validator\Rules\CustomValidationRule;
use GraphQL\Validator\Rules\NoUndefinedVariables;
use GraphQL\Validator\Rules\NoUnusedFragments;
use GraphQL\Validator\Rules\NoUnusedVariables;
use GraphQL\Validator\Rules\ValidationRule;
use GraphQL\Validator\Rules\VariablesInAllowedPosition;
use GraphQL\Validator\ValidationAborted;
use GraphQL\Validator\ValidationContext;
use function array_map;
use function implode;
use function range;
use function sprintf;
use function str_repeat;

class ValidationTest extends ValidatorTestCase
{
    private const FRAGMENT_CHAIN_LENGTH = 300;

    // Validate: Supports full validation

    /**
     * @see it('validates queries')
     */
    public function testValidatesQueries() : void
    {
        $this->expectPassesCompleteValidation('
          query {
            catOrDog {
              ... on Cat {
                furColor
              }
              ... on Dog {
                isHousetrained
              }
            }
          }
        ');
    }

    /**
     * @see it('detects bad scalar parse')
     */
    public function testDetectsBadScalarParse() : void
    {
        $doc = '
      query {
        invalidArg(arg: "bad value")
      }
        ';

        $expectedError = [
            'message'   => 'Field "invalidArg" argument "arg" requires type Invalid, found "bad value"; Invalid scalar is always invalid: bad value',
            'locations' => [['line' => 3, 'column' => 25]],
        ];

        $this->expectInvalid(
            self::getTestSchema(),
            null,
            $doc,
            [$expectedError]
        );
    }

    public function testPassesValidationWithEmptyRules() : void
    {
        $query = '{invalid}';

        $expectedError = [
            'message'   => 'Cannot query field "invalid" on type "QueryRoot". Did you mean "invalidArg"?',
            'locations' => [['line' => 1, 'column' => 2]],
        ];
        $this->expectFailsCompleteValidation($query, [$expectedError]);
        $this->expectValid(self::getTestSchema(), [], $query);
    }

    // Validate: Limit maximum number of validation errors

    private const UNKNOWN_FIELDS_QUERY = '
      {
        firstUnknownField
        secondUnknownField
        thirdUnknownField
      }
    ';

    public function testReturnsAllErrorsWhenMaxErrorsEqualsNumberOfErrors() : void
    {
        $errors = DocumentValidator::validate(
            self::getTestSchema(),
            Parser::parse(self::UNKNOWN_FIELDS_QUERY, ['noLocation' => true]),
            null,
            null,
            ['maxErrors' => 3]
        );

        self::assertSame(
            [
                'Cannot query field "firstUnknownField" on type "QueryRoot".',
                'Cannot query field "secondUnknownField" on type "QueryRoot".',
                'Cannot query field "thirdUnknownField" on type "QueryRoot".',
            ],
            array_map(static function (Error $error) : string {
                return $error->getMessage();
            }, $errors)
        );
    }

    public function testAbortsWhenMaxErrorsIsLessThanNumberOfErrors() : void
    {
        $errors = DocumentValidator::validate(
            self::getTestSchema(),
            Parser::parse(self::UNKNOWN_FIELDS_QUERY, ['noLocation' => true]),
            null,
            null,
            ['maxErrors' => 2]
        );

        self::assertSame(
            [
                'Cannot query field "firstUnknownField" on type "QueryRoot".',
                'Cannot query field "secondUnknownField" on type "QueryRoot".',
                'Too many validation errors, error limit reached. Validation aborted.',
            ],
            array_map(static function (Error $error) : string {
                return $error->getMessage();
            }, $errors)
        );
    }

    public function testAbortsAtFirstErrorWhenMaxErrorsIsNegative() : void
    {
        $errors = DocumentValidator::validate(
            self::getTestSchema(),
            Parser::parse(self::UNKNOWN_FIELDS_QUERY, ['noLocation' => true]),
            null,
            null,
            ['maxErrors' => -1]
        );

        self::assertSame(
            ['Too many validation errors, error limit reached. Validation aborted.'],
            array_map(static function (Error $error) : string {
                return $error->getMessage();
            }, $errors)
        );
    }

    public function testAddsAbortErrorOnceWhenRuleSwallowsAbort() : void
    {
        $swallowingRule = new CustomValidationRule('SwallowingRule', static function (ValidationContext $context) : array {
            return [
                'Field' => static function () use ($context) : void {
                    try {
                        $context->reportError(new Error('Field error.'));
                    } catch (ValidationAborted $e) {
                    }
                },
            ];
        });

        $errors = DocumentValidator::validate(
            self::getTestSchema(),
            Parser::parse(self::UNKNOWN_FIELDS_QUERY),
            [$swallowingRule],
            null,
            ['maxErrors' => 1]
        );

        self::assertSame(
            ['Field error.', 'Too many validation errors, error limit reached. Validation aborted.'],
            array_map(static function (Error $error) : string {
                return $error->getMessage();
            }, $errors)
        );
    }

    public function testLimitsErrorsToOneHundredByDefault() : void
    {
        $fields = implode(' ', array_map(static function (int $i) : string {
            return 'unknownField' . $i;
        }, range(1, 150)));

        $errors = DocumentValidator::validate(self::getTestSchema(), Parser::parse('{ ' . $fields . ' }'));

        self::assertCount(101, $errors);
        self::assertSame('Too many validation errors, error limit reached. Validation aborted.', $errors[100]->getMessage());
    }

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-8vf2-xc29-jgjh
     */
    public function testSharesFragmentClosureOfOperationsSpreadingSameFragments() : void
    {
        self::assertSame([], self::validateOperationsSpreadingFragmentChain('s'));
    }

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-8vf2-xc29-jgjh
     */
    public function testAbortsVariableUsagesOfOperationsSpreadingFragmentChain() : void
    {
        self::assertSame(
            ['Fragment work limit reached. Validation aborted.'],
            self::validateOperationsSpreadingFragmentChain('s(a: $v)')
        );
    }

    public function testRaisesFragmentWorkLimitWithMaxFragmentWork() : void
    {
        $operations = str_repeat('query ($v: Int) { s(a: $v) ...F1 } ', self::FRAGMENT_CHAIN_LENGTH);

        $errors = DocumentValidator::validate(
            BuildSchema::build('type Query { s(a: Int): String }'),
            Parser::parse($operations . self::fragmentChain('s(a: $v)'), ['recursionLimit' => 0]),
            [new NoUnusedVariables()],
            null,
            ['maxFragmentWork' => 200000]
        );

        self::assertSame([], $errors);
    }

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-8vf2-xc29-jgjh
     */
    public function testSpendsFragmentWorkOnCachedFragmentClosureLookups() : void
    {
        $lookupPerOperationRule = new class extends ValidationRule
        {
            public function getVisitor(ValidationContext $context)
            {
                return [
                    NodeKind::OPERATION_DEFINITION => static function (OperationDefinitionNode $operation) use ($context) : void {
                        $context->getRecursivelyReferencedFragments($operation);
                    },
                ];
            }
        };
        $operations             = str_repeat('{ ...F1 } ', self::FRAGMENT_CHAIN_LENGTH);

        $errors = DocumentValidator::validate(
            BuildSchema::build('type Query { s(a: Int): String }'),
            Parser::parse($operations . self::fragmentChain('s'), ['recursionLimit' => 0]),
            [$lookupPerOperationRule]
        );

        self::assertSame(
            ['Fragment work limit reached. Validation aborted.'],
            array_map(static function (Error $error) : string {
                return $error->getMessage();
            }, $errors)
        );
    }

    public function testPassesWhenFragmentWorkEqualsMaxFragmentWork() : void
    {
        $errors = DocumentValidator::validate(
            BuildSchema::build('type Query { s: String }'),
            Parser::parse('{ ...F } fragment F on Query { s }'),
            [new NoUnusedFragments()],
            null,
            ['maxFragmentWork' => 2]
        );

        self::assertSame([], $errors);
    }

    public function testRejectsFieldComparisonWorkAfterAbort() : void
    {
        $context = self::contextAbortedByFragmentWork();

        $this->expectException(ValidationAborted::class);
        $context->spendFieldComparisonWork(1);
    }

    public function testRejectsFieldConflictsAfterAbort() : void
    {
        $context = self::contextAbortedByFragmentWork();

        $this->expectException(ValidationAborted::class);
        $context->countFieldConflict([]);
    }

    private static function contextAbortedByFragmentWork() : ValidationContext
    {
        $schema  = BuildSchema::build('type Query { s: String }');
        $context = new ValidationContext($schema, Parser::parse('{ s }'), new TypeInfo($schema), ['maxFragmentWork' => 0]);
        try {
            $context->spendFragmentWork(1);
        } catch (ValidationAborted $e) {
        }

        return $context;
    }

    /**
     * @return string[]
     */
    private static function validateOperationsSpreadingFragmentChain(string $selection) : array
    {
        $operations = str_repeat('query ($v: Int) { s(a: $v) ...F1 } ', self::FRAGMENT_CHAIN_LENGTH);

        $errors = DocumentValidator::validate(
            BuildSchema::build('type Query { s(a: Int): String }'),
            Parser::parse($operations . self::fragmentChain($selection), ['recursionLimit' => 0]),
            [new NoUnusedFragments(), new NoUnusedVariables(), new NoUndefinedVariables(), new VariablesInAllowedPosition()]
        );

        return array_map(static function (Error $error) : string {
            return $error->getMessage();
        }, $errors);
    }

    private static function fragmentChain(string $selection) : string
    {
        $fragments = array_map(
            static function (int $i) use ($selection) : string {
                return sprintf('fragment F%d on Query { %s ...F%d }', $i, $selection, $i + 1);
            },
            range(1, self::FRAGMENT_CHAIN_LENGTH - 1)
        );
        $last      = self::FRAGMENT_CHAIN_LENGTH;

        return implode(' ', $fragments) . sprintf(' fragment F%d on Query { %s }', $last, $selection);
    }
}
