<?php

declare(strict_types=1);

namespace GraphQL\Tests\Validator;

use GraphQL\Error\Error;
use GraphQL\Language\Parser;
use GraphQL\Validator\DocumentValidator;
use GraphQL\Validator\Rules\CustomValidationRule;
use GraphQL\Validator\ValidationAborted;
use GraphQL\Validator\ValidationContext;
use function array_map;
use function implode;
use function range;

class ValidationTest extends ValidatorTestCase
{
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
}
