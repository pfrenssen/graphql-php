<?php

declare(strict_types=1);

namespace GraphQL\Tests\Executor;

use Exception;
use GraphQL\Executor\Values;
use GraphQL\Language\AST\NamedTypeNode;
use GraphQL\Language\AST\NameNode;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\AST\VariableDefinitionNode;
use GraphQL\Language\AST\VariableNode;
use GraphQL\Language\Parser;
use GraphQL\Type\Definition\CustomScalarType;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use PHPUnit\Framework\TestCase;
use function array_fill;
use function array_map;
use function count;
use function implode;
use function range;
use function str_repeat;
use function var_export;
use const PHP_INT_MAX;

class ValuesTest extends TestCase
{
    /** @var Schema */
    private static $schema;

    private const TOO_MANY_ERRORS = 'Too many errors processing variables, error limit reached. Execution aborted.';

    public function testAbortsCoercionAfterTooManyErrors() : void
    {
        [$errors] = self::coerceLimitVariables(
            'query($first: [Int], $second: [Int]) { a: test(list: $first) b: test(list: $second) }',
            ['first' => array_fill(0, 30, 'x'), 'second' => array_fill(0, 30, 'x')]
        );

        self::assertCount(51, $errors);
        self::assertStringStartsWith('Variable "$second" got invalid value ', $errors[49]->getMessage());
        self::assertStringContainsString('at value[19]', $errors[49]->getMessage());
        self::assertSame(self::TOO_MANY_ERRORS, $errors[50]->getMessage());
    }

    public function testAbortsAfterTooManyMissingVariables() : void
    {
        $variableDefinitions = implode(' ', array_map(static function (int $number) : string {
            return '$v' . $number . ': Int!';
        }, range(1, 60)));

        [$errors] = self::coerceLimitVariables('query(' . $variableDefinitions . ') { a: test }', []);

        self::assertCount(51, $errors);
        self::assertSame('Variable "$v50" of required type "Int!" was not provided.', $errors[49]->getMessage());
        self::assertSame(self::TOO_MANY_ERRORS, $errors[50]->getMessage());
    }

    public function testTruncatesLargeInvalidValuesInErrorMessages() : void
    {
        [$errors] = self::coerceLimitVariables(
            'query($input: TestLimitInput) { a: test(input: $input) }',
            ['input' => ['unknown' => str_repeat('x', 2000)]]
        );

        self::assertSame(
            'Variable "$input" got invalid value {"unknown":"' . str_repeat('x', 985) . '...; '
            . 'Field "unknown" is not defined by type TestLimitInput.',
            $errors[0]->getMessage()
        );
    }

    public function testAbortsAfterTheGivenMaxErrors() : void
    {
        [$errors] = self::coerceLimitVariables(
            'query($first: [Int]) { a: test(list: $first) }',
            ['first' => ['x', 'x']],
            1
        );

        self::assertCount(2, $errors);
        self::assertSame(self::TOO_MANY_ERRORS, $errors[1]->getMessage());
    }

    public function testAcceptsTheLargestMaxErrors() : void
    {
        [$errors] = self::coerceLimitVariables(
            'query($first: [Int]) { a: test(list: $first) }',
            ['first' => ['x']],
            PHP_INT_MAX
        );

        self::assertCount(1, $errors);
    }

    public function testCoercesValidVariablesWithANegativeMaxErrors() : void
    {
        self::assertSame(
            [null, ['first' => [1]]],
            self::coerceLimitVariables('query($first: [Int]) { a: test(list: $first) }', ['first' => [1]], -1)
        );
    }

    public function testReportsErrorsUpToTheLimitWithoutAborting() : void
    {
        [$errors] = self::coerceLimitVariables(
            'query($first: [Int]) { a: test(list: $first) }',
            ['first' => array_fill(0, 50, 'x')]
        );

        self::assertCount(50, $errors);
        self::assertStringContainsString('at value[49]', $errors[49]->getMessage());
    }

    /**
     * @return mixed[][]
     */
    public function tooManyErrorsProvider() : array
    {
        $unknownFields = [];
        foreach (range(1, 1000) as $number) {
            $unknownFields['unknown' . $number] = 1;
        }

        return [
            'list of strings' => ['query($v: [String]) { a: test(strings: $v) }', array_fill(0, 1000, [])],
            'nested list' => ['query($v: [[Int]]) { a: test(nested: $v) }', array_fill(0, 10, array_fill(0, 100, 'x'))],
            'list of input objects' => [
                'query($v: [TestLimitInput]) { a: test(inputs: $v) }',
                array_fill(0, 10, ['terms' => array_fill(0, 100, [])]),
            ],
            'list of input objects with unknown fields' => [
                'query($v: [TestLimitInput]) { a: test(inputs: $v) }',
                array_fill(0, 1000, ['unknown' => 1]),
            ],
            'input object with unknown fields' => ['query($v: TestLimitInput) { a: test(input: $v) }', $unknownFields],
        ];
    }

    /**
     * @param mixed $value
     *
     * @dataProvider tooManyErrorsProvider
     */
    public function testAbortsCoercionOfAnyInputShape(string $query, $value) : void
    {
        [$errors] = self::coerceLimitVariables($query, ['v' => $value]);

        self::assertCount(51, $errors);
        self::assertSame(self::TOO_MANY_ERRORS, $errors[50]->getMessage());
    }

    public function testStopsCoercingItemsOnceTheLimitIsReached() : void
    {
        $calls = 0;

        $scalar = new CustomScalarType([
            'name'         => 'CountingScalar',
            'serialize'    => static function ($value) {
                return $value;
            },
            'parseValue'   => static function () use (&$calls) : void {
                $calls++;

                throw new Exception('Invalid.');
            },
            'parseLiteral' => static function () : void {
            },
        ]);

        $schema = new Schema([
            'query' => new ObjectType([
                'name'   => 'Query',
                'fields' => [
                    'test' => [
                        'type' => Type::boolean(),
                        'args' => ['nested' => Type::listOf(Type::listOf($scalar))],
                    ],
                ],
            ]),
        ]);

        $operation = Parser::parse('query($v: [[CountingScalar]]) { test(nested: $v) }')->definitions[0];
        self::assertInstanceOf(OperationDefinitionNode::class, $operation);

        [$errors] = Values::getVariableValues(
            $schema,
            $operation->variableDefinitions,
            ['v' => array_fill(0, 10, array_fill(0, 100, 1))]
        );

        self::assertCount(51, $errors);
        self::assertSame(51, $calls);
    }

    /**
     * @param mixed[] $variables
     *
     * @return mixed[]
     */
    private static function coerceLimitVariables(
        string $query,
        array $variables,
        int $maxErrors = Values::DEFAULT_MAX_ERRORS
    ) : array {
        $input = new InputObjectType([
            'name'   => 'TestLimitInput',
            'fields' => ['terms' => Type::listOf(Type::string())],
        ]);

        $schema = new Schema([
            'query' => new ObjectType([
                'name'   => 'Query',
                'fields' => [
                    'test' => [
                        'type' => Type::boolean(),
                        'args' => [
                            'list' => Type::listOf(Type::int()),
                            'strings' => Type::listOf(Type::string()),
                            'nested' => Type::listOf(Type::listOf(Type::int())),
                            'input' => $input,
                            'inputs' => Type::listOf($input),
                        ],
                    ],
                ],
            ]),
        ]);

        $operation = Parser::parse($query)->definitions[0];
        self::assertInstanceOf(OperationDefinitionNode::class, $operation);

        return Values::getVariableValues($schema, $operation->variableDefinitions, $variables, $maxErrors);
    }

    public function testGetIDVariableValues() : void
    {
        $this->expectInputVariablesMatchOutputVariables(['idInput' => '123456789']);
        self::assertEquals(
            [null, ['idInput' => '123456789']],
            $this->runTestCase(['idInput' => 123456789]),
            'Integer ID was not converted to string'
        );
    }

    private function expectInputVariablesMatchOutputVariables($variables) : void
    {
        self::assertEquals(
            $variables,
            $this->runTestCase($variables)[1],
            'Output variables did not match input variables' . "\n" . var_export($variables, true) . "\n"
        );
    }

    /**
     * @param mixed[] $variables
     *
     * @return mixed[]
     */
    private function runTestCase($variables) : array
    {
        return Values::getVariableValues(self::getSchema(), self::getVariableDefinitionNodes(), $variables);
    }

    private static function getSchema() : Schema
    {
        if (! self::$schema) {
            self::$schema = new Schema([
                'query' => new ObjectType([
                    'name'   => 'Query',
                    'fields' => [
                        'test' => [
                            'type' => Type::boolean(),
                            'args' => [
                                'idInput'     => Type::id(),
                                'boolInput'   => Type::boolean(),
                                'intInput'    => Type::int(),
                                'stringInput' => Type::string(),
                                'floatInput'  => Type::float(),
                            ],
                        ],
                    ],
                ]),
            ]);
        }

        return self::$schema;
    }

    /**
     * @return VariableDefinitionNode[]
     */
    private static function getVariableDefinitionNodes() : array
    {
        $idInputDefinition     = new VariableDefinitionNode([
            'variable' => new VariableNode(['name' => new NameNode(['value' => 'idInput'])]),
            'type'     => new NamedTypeNode(['name' => new NameNode(['value' => 'ID'])]),
        ]);
        $boolInputDefinition   = new VariableDefinitionNode([
            'variable' => new VariableNode(['name' => new NameNode(['value' => 'boolInput'])]),
            'type'     => new NamedTypeNode(['name' => new NameNode(['value' => 'Boolean'])]),
        ]);
        $intInputDefinition    = new VariableDefinitionNode([
            'variable' => new VariableNode(['name' => new NameNode(['value' => 'intInput'])]),
            'type'     => new NamedTypeNode(['name' => new NameNode(['value' => 'Int'])]),
        ]);
        $stringInputDefinition = new VariableDefinitionNode([
            'variable' => new VariableNode(['name' => new NameNode(['value' => 'stringInput'])]),
            'type'     => new NamedTypeNode(['name' => new NameNode(['value' => 'String'])]),
        ]);
        $floatInputDefinition  = new VariableDefinitionNode([
            'variable' => new VariableNode(['name' => new NameNode(['value' => 'floatInput'])]),
            'type'     => new NamedTypeNode(['name' => new NameNode(['value' => 'Float'])]),
        ]);

        return [$idInputDefinition, $boolInputDefinition, $intInputDefinition, $stringInputDefinition, $floatInputDefinition];
    }

    public function testGetBooleanVariableValues() : void
    {
        $this->expectInputVariablesMatchOutputVariables(['boolInput' => true]);
        $this->expectInputVariablesMatchOutputVariables(['boolInput' => false]);
    }

    public function testGetIntVariableValues() : void
    {
        $this->expectInputVariablesMatchOutputVariables(['intInput' => -1]);
        $this->expectInputVariablesMatchOutputVariables(['intInput' => 0]);
        $this->expectInputVariablesMatchOutputVariables(['intInput' => 1]);

        // Test the int size limit
        $this->expectInputVariablesMatchOutputVariables(['intInput' => 2147483647]);
        $this->expectInputVariablesMatchOutputVariables(['intInput' => -2147483648]);
    }

    public function testGetStringVariableValues() : void
    {
        $this->expectInputVariablesMatchOutputVariables(['stringInput' => 'meow']);
        $this->expectInputVariablesMatchOutputVariables(['stringInput' => '']);
        $this->expectInputVariablesMatchOutputVariables(['stringInput' => '1']);
        $this->expectInputVariablesMatchOutputVariables(['stringInput' => '0']);
        $this->expectInputVariablesMatchOutputVariables(['stringInput' => 'false']);
        $this->expectInputVariablesMatchOutputVariables(['stringInput' => '1.2']);
    }

    public function testGetFloatVariableValues() : void
    {
        $this->expectInputVariablesMatchOutputVariables(['floatInput' => 1.2]);
        $this->expectInputVariablesMatchOutputVariables(['floatInput' => 1.0]);
        $this->expectInputVariablesMatchOutputVariables(['floatInput' => 1]);
        $this->expectInputVariablesMatchOutputVariables(['floatInput' => 0]);
        $this->expectInputVariablesMatchOutputVariables(['floatInput' => 1e3]);
    }

    public function testBooleanForIDVariableThrowsError() : void
    {
        $this->expectGraphQLError(['idInput' => true]);
    }

    private function expectGraphQLError($variables) : void
    {
        $result = $this->runTestCase($variables);
        self::assertNotNull($result[0]);
        self::assertGreaterThan(0, count($result[0]));
    }

    public function testFloatForIDVariableThrowsError() : void
    {
        $this->expectGraphQLError(['idInput' => 1.0]);
    }

    /**
     * Helpers for running test cases and making assertions
     */
    public function testStringForBooleanVariableThrowsError() : void
    {
        $this->expectGraphQLError(['boolInput' => 'true']);
    }

    public function testIntForBooleanVariableThrowsError() : void
    {
        $this->expectGraphQLError(['boolInput' => 1]);
    }

    public function testFloatForBooleanVariableThrowsError() : void
    {
        $this->expectGraphQLError(['boolInput' => 1.0]);
    }

    public function testStringForIntVariableThrowsError() : void
    {
        $this->expectGraphQLError(['intInput' => 'true']);
    }

    public function testPositiveBigIntForIntVariableThrowsError() : void
    {
        $this->expectGraphQLError(['intInput' => 2147483648]);
    }

    public function testNegativeBigIntForIntVariableThrowsError() : void
    {
        $this->expectGraphQLError(['intInput' => -2147483649]);
    }
}
