<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use Override;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Equal;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\BinaryOp\NotIdentical;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\LNumber;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\VarLikeIdentifier;
use PhpParser\PrettyPrinter\Standard;
use PHPStan\Node\Expr\AlwaysRememberedExpr;
use PHPStan\Node\Printer\Printer;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\TrinaryLogic;
use PHPStan\Type\ArrayType;
use PHPStan\Type\ClassStringType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\FloatType;
use PHPStan\Type\Generic\GenericClassStringType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\ObjectWithoutClassType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\UnionType;
use PHPStan\Type\VerbosityLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use function implode;
use function sprintf;
use const PHP_INT_MAX;
use const PHP_INT_MIN;
use const PHP_VERSION_ID;

class TypeSpecifierTest extends PHPStanTestCase
{

	private const FALSEY_TYPE_DESCRIPTION = '0|0.0|\'\'|\'0\'|array{}|false|null';
	private const TRUTHY_TYPE_DESCRIPTION = 'mixed~(' . self::FALSEY_TYPE_DESCRIPTION . ')';
	private const SURE_NOT_FALSEY = '~' . self::FALSEY_TYPE_DESCRIPTION;
	private const SURE_NOT_TRUTHY = '~' . self::TRUTHY_TYPE_DESCRIPTION;

	/** @var Standard () */
	private Standard $printer;

	private TypeSpecifier $typeSpecifier;

	private Scope $scope;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();
		$reflectionProvider = self::createReflectionProvider();
		$this->printer = new Printer();
		$this->typeSpecifier = self::getContainer()->getService('typeSpecifier');
		$this->scope = self::createScopeFactory($reflectionProvider, $this->typeSpecifier)->create(ScopeContext::create(''));
		$this->scope = $this->scope->enterClass($reflectionProvider->getClass('DateTime'));
		$this->scope = $this->scope->assignVariable('bar', new ObjectType('Bar'), new ObjectType('Bar'), TrinaryLogic::createYes());
		$this->scope = $this->scope->assignVariable('stringOrNull', new UnionType([new StringType(), new NullType()]), new UnionType([new StringType(), new NullType()]), TrinaryLogic::createYes());
		$this->scope = $this->scope->assignVariable('string', new StringType(), new StringType(), TrinaryLogic::createYes());
		$this->scope = $this->scope->assignVariable('fooOrNull', new UnionType([new ObjectType('Foo'), new NullType()]), new UnionType([new ObjectType('Foo'), new NullType()]), TrinaryLogic::createYes());
		$this->scope = $this->scope->assignVariable('barOrNull', new UnionType([new ObjectType('Bar'), new NullType()]), new UnionType([new ObjectType('Bar'), new NullType()]), TrinaryLogic::createYes());
		$this->scope = $this->scope->assignVariable('barOrFalse', new UnionType([new ObjectType('Bar'), new ConstantBooleanType(false)]), new UnionType([new ObjectType('Bar'), new ConstantBooleanType(false)]), TrinaryLogic::createYes());
		$this->scope = $this->scope->assignVariable('stringOrFalse', new UnionType([new StringType(), new ConstantBooleanType(false)]), new UnionType([new StringType(), new ConstantBooleanType(false)]), TrinaryLogic::createYes());
		$this->scope = $this->scope->assignVariable('array', new ArrayType(new MixedType(), new MixedType()), new ArrayType(new MixedType(), new MixedType()), TrinaryLogic::createYes());
		$this->scope = $this->scope->assignVariable('foo', new MixedType(), new MixedType(), TrinaryLogic::createYes());
		$this->scope = $this->scope->assignVariable('classString', new ClassStringType(), new ClassStringType(), TrinaryLogic::createYes());
		$this->scope = $this->scope->assignVariable('genericClassString', new GenericClassStringType(new ObjectType('Bar')), new GenericClassStringType(new ObjectType('Bar')), TrinaryLogic::createYes());
		$this->scope = $this->scope->assignVariable('object', new ObjectWithoutClassType(), new ObjectWithoutClassType(), TrinaryLogic::createYes());
		$this->scope = $this->scope->assignVariable('int', new IntegerType(), new IntegerType(), TrinaryLogic::createYes());
		$this->scope = $this->scope->assignVariable('float', new FloatType(), new FloatType(), TrinaryLogic::createYes());
	}

	/**
	 * @param mixed[] $expectedPositiveResult
	 * @param mixed[] $expectedNegatedResult
	 */
	#[DataProvider('dataCondition')]
	public function testCondition(Expr $expr, array $expectedPositiveResult, array $expectedNegatedResult): void
	{
		$specifiedTypes = $this->typeSpecifier->specifyTypesInCondition($this->scope, $expr, TypeSpecifierContext::createTruthy());
		$actualResult = $this->toReadableResult($specifiedTypes);
		$this->assertSame($expectedPositiveResult, $actualResult, sprintf('if (%s)', $this->printer->prettyPrintExpr($expr)));

		$specifiedTypes = $this->typeSpecifier->specifyTypesInCondition($this->scope, $expr, TypeSpecifierContext::createFalsey());
		$actualResult = $this->toReadableResult($specifiedTypes);
		$this->assertSame($expectedNegatedResult, $actualResult, sprintf('if not (%s)', $this->printer->prettyPrintExpr($expr)));
	}

	public static function dataCondition(): iterable
	{
		if (PHP_VERSION_ID >= 80100) {
			yield [
				new Identical(
					new PropertyFetch(new Variable('foo'), 'bar'),
					new Expr\ClassConstFetch(new Name('Bug9499\\FooEnum'), 'A'),
				),
				[
					'$foo->bar' => 'Bug9499\FooEnum::A',
				],
				[
					'$foo->bar' => '~Bug9499\FooEnum::A',
				],
			];
			yield [
				new Identical(
					new AlwaysRememberedExpr(
						new PropertyFetch(new Variable('foo'), 'bar'),
						new ObjectType('Bug9499\\FooEnum'),
						new ObjectType('Bug9499\\FooEnum'),
					),
					new Expr\ClassConstFetch(new Name('Bug9499\\FooEnum'), 'A'),
				),
				[
					'__phpstanRemembered($foo->bar)' => 'Bug9499\FooEnum::A',
					'$foo->bar' => 'Bug9499\FooEnum::A',
				],
				[
					'__phpstanRemembered($foo->bar)' => '~Bug9499\FooEnum::A',
					'$foo->bar' => '~Bug9499\FooEnum::A',
				],
			];
		}
		yield from [
			[
				self::createFunctionCall('is_int'),
				['$foo' => 'int'],
				['$foo' => '~int'],
			],
			[
				self::createFunctionCall('is_numeric'),
				['$foo' => 'float|int|numeric-string', 'is_numeric($foo)' => self::SURE_NOT_FALSEY],
				['$foo' => '~float|int|numeric-string', 'is_numeric($foo)' => self::SURE_NOT_TRUTHY],
			],
			[
				self::createFunctionCall('is_scalar'),
				['$foo' => 'bool|float|int|string'],
				['$foo' => '~bool|float|int|string'],
			],
			[
				new Expr\BinaryOp\BooleanAnd(
					self::createFunctionCall('is_int'),
					self::createFunctionCall('random'),
				),
				['$foo' => 'int'],
				[],
			],
			[
				new Expr\BinaryOp\BooleanOr(
					self::createFunctionCall('is_int'),
					self::createFunctionCall('random'),
				),
				[],
				['$foo' => '~int'],
			],
			[
				new Expr\BinaryOp\LogicalAnd(
					self::createFunctionCall('is_int'),
					self::createFunctionCall('random'),
				),
				['$foo' => 'int'],
				[],
			],
			[
				new Expr\BinaryOp\LogicalOr(
					self::createFunctionCall('is_int'),
					self::createFunctionCall('random'),
				),
				[],
				['$foo' => '~int'],
			],
			[
				new Expr\BooleanNot(self::createFunctionCall('is_int')),
				['$foo' => '~int'],
				['$foo' => 'int'],
			],

			[
				new Expr\BinaryOp\BooleanAnd(
					new Expr\BooleanNot(self::createFunctionCall('is_int')),
					self::createFunctionCall('random'),
				),
				['$foo' => '~int'],
				[],
			],
			[
				new Expr\BinaryOp\BooleanOr(
					new Expr\BooleanNot(self::createFunctionCall('is_int')),
					self::createFunctionCall('random'),
				),
				[],
				['$foo' => 'int'],
			],
			[
				new Expr\BooleanNot(new Expr\BooleanNot(self::createFunctionCall('is_int'))),
				['$foo' => 'int'],
				['$foo' => '~int'],
			],
			[
				self::createInstanceOf('Foo'),
				['$foo' => 'Foo'],
				['$foo' => '~Foo'],
			],
			[
				new Expr\BooleanNot(self::createInstanceOf('Foo')),
				['$foo' => '~Foo'],
				['$foo' => 'Foo'],
			],
			[
				new Expr\Instanceof_(
					new Variable('foo'),
					new Variable('className'),
				),
				['$foo' => 'object'],
				[],
			],
			[
				new Equal(
					new FuncCall(new Name('get_class'), [
						new Arg(new Variable('foo')),
					]),
					new String_('Foo'),
				),
				['$foo' => 'Foo', 'get_class($foo)' => '\'Foo\'', 'get_class($foo) == \'Foo\'' => 'true'],
				['get_class($foo) == \'Foo\'' => 'false', 'get_class($foo)' => '~\'Foo\''],
			],
			[
				new Equal(
					new String_('Foo'),
					new FuncCall(new Name('get_class'), [
						new Arg(new Variable('foo')),
					]),
				),
				['$foo' => 'Foo', 'get_class($foo)' => '\'Foo\'', '\'Foo\' == get_class($foo)' => 'true'],
				['\'Foo\' == get_class($foo)' => 'false', 'get_class($foo)' => '~\'Foo\''],
			],
			[
				new Equal(
					new FuncCall(new Name('get_debug_type'), [
						new Arg(new Variable('foo')),
					]),
					new String_('Foo'),
				),
				['$foo' => 'Foo', 'get_debug_type($foo)' => '\'Foo\'', 'get_debug_type($foo) == \'Foo\'' => 'true'],
				['get_debug_type($foo) == \'Foo\'' => 'false', 'get_debug_type($foo)' => '~\'Foo\''],
			],
			[
				new Equal(
					new String_('Foo'),
					new FuncCall(new Name('get_debug_type'), [
						new Arg(new Variable('foo')),
					]),
				),
				['$foo' => 'Foo', 'get_debug_type($foo)' => '\'Foo\'', '\'Foo\' == get_debug_type($foo)' => 'true'],
				['\'Foo\' == get_debug_type($foo)' => 'false', 'get_debug_type($foo)' => '~\'Foo\''],
			],
			[
				new BooleanNot(
					new Expr\Instanceof_(
						new Variable('foo'),
						new Variable('className'),
					),
				),
				[],
				['$foo' => 'object'],
			],
			[
				new Variable('foo'),
				['$foo' => self::SURE_NOT_FALSEY],
				['$foo' => self::SURE_NOT_TRUTHY],
			],
			[
				new Expr\BinaryOp\BooleanAnd(
					new Variable('foo'),
					self::createFunctionCall('random'),
				),
				['$foo' => self::SURE_NOT_FALSEY],
				[],
			],
			[
				new Expr\BinaryOp\BooleanOr(
					new Variable('foo'),
					self::createFunctionCall('random'),
				),
				[],
				['$foo' => self::SURE_NOT_TRUTHY],
			],
			[
				new Expr\BooleanNot(new Variable('bar')),
				['$bar' => self::SURE_NOT_TRUTHY],
				['$bar' => self::SURE_NOT_FALSEY],
			],

			[
				new PropertyFetch(new Variable('this'), 'foo'),
				['$this->foo' => self::SURE_NOT_FALSEY],
				['$this->foo' => self::SURE_NOT_TRUTHY],
			],
			[
				new Expr\BinaryOp\BooleanAnd(
					new PropertyFetch(new Variable('this'), 'foo'),
					self::createFunctionCall('random'),
				),
				['$this->foo' => self::SURE_NOT_FALSEY],
				[],
			],
			[
				new Expr\BinaryOp\BooleanOr(
					new PropertyFetch(new Variable('this'), 'foo'),
					self::createFunctionCall('random'),
				),
				[],
				['$this->foo' => self::SURE_NOT_TRUTHY],
			],
			[
				new Expr\BooleanNot(new PropertyFetch(new Variable('this'), 'foo')),
				['$this->foo' => self::SURE_NOT_TRUTHY],
				['$this->foo' => self::SURE_NOT_FALSEY],
			],

			[
				new Expr\BinaryOp\BooleanOr(
					self::createFunctionCall('is_int'),
					self::createFunctionCall('is_string'),
				),
				['$foo' => 'int|string'],
				['$foo' => '~int|string'],
			],
			[
				new Expr\BinaryOp\BooleanOr(
					self::createFunctionCall('is_int'),
					new Expr\BinaryOp\BooleanOr(
						self::createFunctionCall('is_string'),
						self::createFunctionCall('is_bool'),
					),
				),
				['$foo' => 'bool|int|string'],
				['$foo' => '~bool|int|string'],
			],
			[
				new Expr\BinaryOp\BooleanOr(
					self::createFunctionCall('is_int', 'foo'),
					self::createFunctionCall('is_string', 'bar'),
				),
				['$foo' => 'int'],
				['$foo' => '~int', '$bar' => '~string'],
			],
			[
				new Expr\BinaryOp\BooleanAnd(
					new Expr\BinaryOp\BooleanOr(
						self::createFunctionCall('is_int', 'foo'),
						self::createFunctionCall('is_string', 'foo'),
					),
					self::createFunctionCall('random'),
				),
				['$foo' => 'int|string'],
				[],
			],
			[
				new Expr\BinaryOp\BooleanOr(
					new Expr\BinaryOp\BooleanAnd(
						self::createFunctionCall('is_int', 'foo'),
						self::createFunctionCall('is_string', 'foo'),
					),
					self::createFunctionCall('random'),
				),
				[],
				[],
			],
			[
				new Expr\BinaryOp\BooleanOr(
					new Expr\BinaryOp\BooleanAnd(
						self::createFunctionCall('is_int', 'foo'),
						self::createFunctionCall('is_string', 'bar'),
					),
					self::createFunctionCall('random'),
				),
				[],
				[],
			],
			[
				new Expr\BinaryOp\BooleanOr(
					new Expr\BinaryOp\BooleanAnd(
						new Expr\BooleanNot(self::createFunctionCall('is_int', 'foo')),
						new Expr\BooleanNot(self::createFunctionCall('is_string', 'foo')),
					),
					self::createFunctionCall('random'),
				),
				[],
				['$foo' => 'int|string'],
			],
			[
				new Expr\BinaryOp\BooleanAnd(
					new Expr\BinaryOp\BooleanOr(
						new Expr\BooleanNot(self::createFunctionCall('is_int', 'foo')),
						new Expr\BooleanNot(self::createFunctionCall('is_string', 'foo')),
					),
					self::createFunctionCall('random'),
				),
				[],
				[],
			],

			[
				new Identical(
					new Variable('foo'),
					new Expr\ConstFetch(new Name('true')),
				),
				['$foo' => 'true & ~' . self::FALSEY_TYPE_DESCRIPTION],
				['$foo' => '~true'],
			],
			[
				new Identical(
					new Variable('foo'),
					new Expr\ConstFetch(new Name('false')),
				),
				['$foo' => 'false & ~' . self::TRUTHY_TYPE_DESCRIPTION],
				['$foo' => '~false'],
			],
			[
				new Identical(
					self::createFunctionCall('is_int'),
					new Expr\ConstFetch(new Name('true')),
				),
				['is_int($foo)' => 'true', '$foo' => 'int'],
				['is_int($foo)' => '~true', '$foo' => '~int'],
			],
			[
				new Identical(
					self::createFunctionCall('is_string'),
					new Expr\ConstFetch(new Name('true')),
				),
				['is_string($foo)' => 'true', '$foo' => 'string'],
				['is_string($foo)' => '~true', '$foo' => '~string'],
			],
			[
				new Identical(
					self::createFunctionCall('is_int'),
					new Expr\ConstFetch(new Name('false')),
				),
				['is_int($foo)' => 'false', '$foo' => '~int'],
				['$foo' => 'int', 'is_int($foo)' => '~false'],
			],
			[
				new Equal(
					self::createFunctionCall('is_int'),
					new Expr\ConstFetch(new Name('true')),
				),
				['$foo' => 'int', 'is_int($foo) == true' => 'true'],
				['is_int($foo) == true' => 'false', '$foo' => '~int'],
			],
			[
				new Equal(
					self::createFunctionCall('is_int'),
					new Expr\ConstFetch(new Name('false')),
				),
				['is_int($foo) == false' => 'true', '$foo' => '~int'],
				['$foo' => 'int', 'is_int($foo) == false' => 'false'],
			],
			[
				new Equal(
					new Variable('foo'),
					new Expr\ConstFetch(new Name('false')),
				),
				['$foo == false' => 'true', '$foo' => self::SURE_NOT_TRUTHY],
				['$foo == false' => 'false', '$foo' => self::SURE_NOT_FALSEY],
			],
			[
				new Equal(
					new Variable('foo'),
					new Expr\ConstFetch(new Name('null')),
				),
				['$foo' => '0|0.0|\'\'|array{}|false|null', '$foo == null' => 'true'],
				['$foo == null' => 'false', '$foo' => '~0|0.0|\'\'|array{}|false|null'],
			],
			[
				new Expr\BinaryOp\Identical(
					new Variable('foo'),
					new Variable('bar'),
				),
				['$foo' => 'Bar', '$bar' => 'mixed', '$foo === $bar' => 'true'], // could be '$bar' => 'Bar'
				['$foo === $bar' => 'false'],
			],
			[
				new FuncCall(new Name('is_a'), [
					new Arg(new Variable('foo')),
					new Arg(new String_('Foo')),
				]),
				['$foo' => 'Foo', 'is_a($foo, \'Foo\')' => self::SURE_NOT_FALSEY],
				['$foo' => '~Foo', 'is_a($foo, \'Foo\')' => self::SURE_NOT_TRUTHY],
			],
			[
				new FuncCall(new Name('is_a'), [
					new Arg(new Variable('foo')),
					new Arg(new Variable('className')),
				]),
				['$foo' => 'object', 'is_a($foo, $className)' => self::SURE_NOT_FALSEY],
				['is_a($foo, $className)' => self::SURE_NOT_TRUTHY],
			],
			[
				new FuncCall(new Name('is_a'), [
					new Arg(new Variable('foo')),
					new Arg(new Expr\ClassConstFetch(
						new Name('static'),
						'class',
					)),
				]),
				['$foo' => 'static(DateTime)', 'is_a($foo, static::class)' => self::SURE_NOT_FALSEY],
				['is_a($foo, static::class)' => self::SURE_NOT_TRUTHY],
			],
			[
				new FuncCall(new Name('is_a'), [
					new Arg(new Variable('foo')),
					new Arg(new Variable('classString')),
				]),
				['$foo' => 'object', 'is_a($foo, $classString)' => self::SURE_NOT_FALSEY],
				['is_a($foo, $classString)' => self::SURE_NOT_TRUTHY],
			],
			[
				new FuncCall(new Name('is_a'), [
					new Arg(new Variable('foo')),
					new Arg(new Variable('genericClassString')),
				]),
				['$foo' => 'Bar', 'is_a($foo, $genericClassString)' => self::SURE_NOT_FALSEY],
				['is_a($foo, $genericClassString)' => self::SURE_NOT_TRUTHY],
			],
			[
				new FuncCall(new Name('is_a'), [
					new Arg(new Variable('foo')),
					new Arg(new String_('Foo')),
					new Arg(new Expr\ConstFetch(new Name('true'))),
				]),
				['$foo' => 'class-string<Foo>|Foo', 'is_a($foo, \'Foo\', true)' => self::SURE_NOT_FALSEY],
				['$foo' => '~class-string<Foo>|Foo', 'is_a($foo, \'Foo\', true)' => self::SURE_NOT_TRUTHY],
			],
			[
				new FuncCall(new Name('is_a'), [
					new Arg(new Variable('foo')),
					new Arg(new Variable('className')),
					new Arg(new Expr\ConstFetch(new Name('true'))),
				]),
				['$foo' => 'class-string|object', 'is_a($foo, $className, true)' => self::SURE_NOT_FALSEY],
				['is_a($foo, $className, true)' => self::SURE_NOT_TRUTHY],
			],
			[
				new FuncCall(new Name('is_a'), [
					new Arg(new Variable('foo')),
					new Arg(new String_('Foo')),
					new Arg(new Variable('unknown')),
				]),
				['$foo' => 'class-string<Foo>|Foo', 'is_a($foo, \'Foo\', $unknown)' => self::SURE_NOT_FALSEY],
				['$foo' => '~class-string<Foo>|Foo', 'is_a($foo, \'Foo\', $unknown)' => self::SURE_NOT_TRUTHY],
			],
			[
				new FuncCall(new Name('is_a'), [
					new Arg(new Variable('foo')),
					new Arg(new Variable('className')),
					new Arg(new Variable('unknown')),
				]),
				['$foo' => 'class-string|object', 'is_a($foo, $className, $unknown)' => self::SURE_NOT_FALSEY],
				['is_a($foo, $className, $unknown)' => self::SURE_NOT_TRUTHY],
			],
			[
				new Expr\Assign(
					new Variable('foo'),
					new Variable('stringOrNull'),
				),
				['$foo' => self::SURE_NOT_FALSEY],
				['$foo' => self::SURE_NOT_TRUTHY],
			],
			[
				new Expr\Assign(
					new Variable('foo'),
					new Variable('stringOrFalse'),
				),
				['$foo' => self::SURE_NOT_FALSEY],
				['$foo' => self::SURE_NOT_TRUTHY],
			],
			[
				new Expr\Assign(
					new Variable('foo'),
					new Variable('bar'),
				),
				['$foo' => self::SURE_NOT_FALSEY],
				['$foo' => self::SURE_NOT_TRUTHY],
			],
			[
				new Expr\Isset_([
					new Variable('stringOrNull'),
				]),
				[
					'$stringOrNull' => '~null',
				],
				[
					'$stringOrNull' => 'null',
				],
			],
			[
				new Expr\Isset_([
					new Variable('stringOrNull'),
					new Variable('barOrNull'),
				]),
				[
					'$stringOrNull' => '~null',
					'$barOrNull' => '~null',
				],
				[],
			],
			[
				new Expr\Isset_([
					new Variable('stringOrNull'),
					new Variable('barOrNull'),
					new Variable('fooOrNull'),
				]),
				[
					'$stringOrNull' => '~null',
					'$barOrNull' => '~null',
					'$fooOrNull' => '~null',
				],
				[],
			],
			[
				new Expr\BooleanNot(new Expr\Empty_(new Variable('stringOrNull'))),
				[
					'$stringOrNull' => '~0|0.0|\'\'|\'0\'|array{}|false|null',
				],
				[
					'$stringOrNull' => '\'\'|\'0\'|null',
				],
			],
			[
				new Expr\BinaryOp\Identical(
					new Variable('foo'),
					new LNumber(123),
				),
				[
					'$foo' => '123',
				],
				['$foo' => '~123'],
			],
			[
				new Expr\Empty_(new Variable('array')),
				[
					'$array' => '~mixed~(0|0.0|\'\'|\'0\'|array{}|false|null)',
				],
				[
					'$array' => '~0|0.0|\'\'|\'0\'|array{}|false|null',
				],
			],
			[
				new BooleanNot(new Expr\Empty_(new Variable('array'))),
				[
					'$array' => '~0|0.0|\'\'|\'0\'|array{}|false|null',
				],
				[
					'$array' => '~mixed~(0|0.0|\'\'|\'0\'|array{}|false|null)',
				],
			],
			[
				new FuncCall(new Name('count'), [
					new Arg(new Variable('array')),
				]),
				[
					'$array' => 'non-empty-array',
					'count($array)' => self::SURE_NOT_FALSEY,
				],
				[
					'$array' => '~non-empty-array',
					'count($array)' => self::SURE_NOT_TRUTHY,
				],
			],
			[
				new BooleanNot(new FuncCall(new Name('count'), [
					new Arg(new Variable('array')),
				])),
				[
					'$array' => '~non-empty-array',
					'count($array)' => self::SURE_NOT_TRUTHY,
				],
				[
					'$array' => 'non-empty-array',
					'count($array)' => self::SURE_NOT_FALSEY,
				],
			],
			[
				new FuncCall(new Name('sizeof'), [
					new Arg(new Variable('array')),
				]),
				[
					'$array' => 'non-empty-array',
					'sizeof($array)' => self::SURE_NOT_FALSEY,
				],
				[
					'$array' => '~non-empty-array',
					'sizeof($array)' => self::SURE_NOT_TRUTHY,
				],
			],
			[
				new BooleanNot(new FuncCall(new Name('sizeof'), [
					new Arg(new Variable('array')),
				])),
				[
					'$array' => '~non-empty-array',
					'sizeof($array)' => self::SURE_NOT_TRUTHY,
				],
				[
					'$array' => 'non-empty-array',
					'sizeof($array)' => self::SURE_NOT_FALSEY,
				],
			],
			[
				new Variable('foo'),
				[
					'$foo' => self::SURE_NOT_FALSEY,
				],
				[
					'$foo' => self::SURE_NOT_TRUTHY,
				],
			],
			[
				new Variable('array'),
				[
					'$array' => self::SURE_NOT_FALSEY,
				],
				[
					'$array' => self::SURE_NOT_TRUTHY,
				],
			],
			[
				new Equal(
					new Expr\Instanceof_(
						new Variable('foo'),
						new Variable('className'),
					),
					new LNumber(1),
				),
				['$foo' => 'object'],
				[],
			],
			[
				new Equal(
					new Expr\Instanceof_(
						new Variable('foo'),
						new Variable('className'),
					),
					new LNumber(0),
				),
				[],
				[
					'$foo' => 'object',
				],
			],
			[
				new Expr\Isset_(
					[
						new PropertyFetch(new Variable('foo'), new Identifier('bar')),
					],
				),
				[
					'$foo' => 'object&hasProperty(bar) & ~null',
					'$foo->bar' => '~null',
				],
				[],
			],
			[
				new Expr\Isset_(
					[
						new Expr\StaticPropertyFetch(new Name('Foo'), new VarLikeIdentifier('bar')),
					],
				),
				[
					'Foo::$bar' => '~null',
				],
				[],
			],
			[
				new Identical(
					new Variable('barOrNull'),
					new Expr\ConstFetch(new Name('null')),
				),
				[
					'$barOrNull' => 'null',
				],
				[
					'$barOrNull' => '~null',
				],
			],
			[
				new Identical(
					new Expr\Assign(
						new Variable('notNullBar'),
						new Variable('barOrNull'),
					),
					new Expr\ConstFetch(new Name('null')),
				),
				[
					'$notNullBar' => 'null',
					'$barOrNull' => 'null',
				],
				[
					'$notNullBar' => '~null',
					'$barOrNull' => '~null',
				],
			],
			[
				new NotIdentical(
					new Variable('barOrNull'),
					new Expr\ConstFetch(new Name('null')),
				),
				[
					'$barOrNull' => '~null',
				],
				[
					'$barOrNull' => 'null',
				],
			],
			[
				new Expr\BinaryOp\Smaller(
					new Variable('n'),
					new LNumber(3),
				),
				[
					'$n' => 'mixed~(NAN|float<3.0, max>|int<3, max>|true)',
					'$n < 3' => 'true',
				],
				[
					'$n' => 'mixed~(float<min, 2.9999999999999996>|int<min, 2>|false|null)',
					'$n < 3' => 'false',
				],
			],
			[
				new Expr\BinaryOp\Smaller(
					new Variable('n'),
					new LNumber(PHP_INT_MIN),
				),
				[
					'$n' => 'mixed~(NAN|float<-9.223372036854776E+18, max>|int<' . PHP_INT_MIN . ', max>|true)',
					'$n < (-9223372036854775807-1)' => 'true',
				],
				[
					'$n' => 'mixed~(float<min, -9.223372036854778E+18>|false|null)',
					'$n < (-9223372036854775807-1)' => 'false',
				],
			],
			[
				new Expr\BinaryOp\Greater(
					new Variable('n'),
					new LNumber(PHP_INT_MAX),
				),
				[
					'$n' => 'mixed~(NAN|bool|float<min, 9.223372036854776E+18>|int<min, ' . PHP_INT_MAX . '>|null)',
					'9223372036854775807 < $n' => 'true',
				],
				[
					'$n' => 'mixed~float<9.223372036854778E+18, max>',
					'9223372036854775807 < $n' => 'false',
				],
			],
			[
				new Expr\BinaryOp\SmallerOrEqual(
					new Variable('n'),
					new LNumber(PHP_INT_MIN),
				),
				[
					'$n' => 'mixed~(NAN|float<-9.223372036854775E+18, max>|int<' . (PHP_INT_MIN + 1) . ', max>)',
					'$n <= (-9223372036854775807-1)' => 'true',
				],
				[
					'$n' => 'mixed~(' . PHP_INT_MIN . '|bool|float<min, -9.223372036854776E+18>|null)',
					'$n <= (-9223372036854775807-1)' => 'false',
				],
			],
			[
				new Expr\BinaryOp\GreaterOrEqual(
					new Variable('n'),
					new LNumber(PHP_INT_MAX),
				),
				[
					'$n' => 'mixed~(NAN|float<min, 9.223372036854775E+18>|int<min, ' . (PHP_INT_MAX - 1) . '>|false|null)',
					'9223372036854775807 <= $n' => 'true',
				],
				[
					'$n' => 'mixed~(' . PHP_INT_MAX . '|float<9.223372036854776E+18, max>|true)',
					'9223372036854775807 <= $n' => 'false',
				],
			],
			[
				new Expr\BinaryOp\BooleanAnd(
					new Expr\BinaryOp\GreaterOrEqual(
						new Variable('n'),
						new LNumber(3),
					),
					new Expr\BinaryOp\SmallerOrEqual(
						new Variable('n'),
						new LNumber(5),
					),
				),
				[
					'$n' => 'mixed~(NAN|float<min, 2.9999999999999996>|float<5.000000000000001, max>|int<min, 2>|int<6, max>|false|null)',
					'3 <= $n' => 'true',
					'$n <= 5' => 'true',
				],
				[
					'$n' => 'mixed~(float<3.0, 5.0>|int<3, 5>|true)',
				],
			],
			[
				new Expr\BinaryOp\BooleanAnd(
					new Expr\Assign(
						new Variable('foo'),
						new LNumber(1),
					),
					new Expr\BinaryOp\SmallerOrEqual(
						new Variable('n'),
						new LNumber(5),
					),
				),
				[
					'$n' => 'mixed~(NAN|float<5.000000000000001, max>|int<6, max>)',
					'$n <= 5' => 'true',
					'$foo' => self::SURE_NOT_FALSEY,
				],
				[],
			],
			[
				new NotIdentical(
					new Expr\Assign(
						new Variable('notNullBar'),
						new Variable('barOrNull'),
					),
					new Expr\ConstFetch(new Name('null')),
				),
				[
					'$notNullBar' => '~null',
					'$barOrNull' => '~null',
				],
				[
					'$notNullBar' => 'null',
					'$barOrNull' => 'null',
				],
			],
			[
				new Identical(
					new Variable('barOrFalse'),
					new Expr\ConstFetch(new Name('false')),
				),
				[
					'$barOrFalse' => 'false & ' . self::SURE_NOT_TRUTHY,
				],
				[
					'$barOrFalse' => '~false',
				],
			],
			[
				new Identical(
					new Expr\Assign(
						new Variable('notFalseBar'),
						new Variable('barOrFalse'),
					),
					new Expr\ConstFetch(new Name('false')),
				),
				[
					'$notFalseBar' => 'false & ' . self::SURE_NOT_TRUTHY,
					'$barOrFalse' => 'false',
				],
				[
					'$notFalseBar' => '~false',
					'$barOrFalse' => '~false',
				],
			],
			[
				new Identical(
					new Expr\ConstFetch(new Name('null')),
					new Expr\AssignOp\Coalesce(
						new Variable('a'),
						new Expr\Ternary(
							new Variable('b'),
							new Variable('b'),
							new Expr\ConstFetch(
								new Name('null'),
							),
						),
					),
				),
				[
					'$a' => 'null',
				],
				[
					'$a' => '~null',
				],
			],
			[
				new NotIdentical(
					new Variable('barOrFalse'),
					new Expr\ConstFetch(new Name('false')),
				),
				[
					'$barOrFalse' => '~false',
				],
				[
					'$barOrFalse' => 'false & ' . self::SURE_NOT_TRUTHY,
				],
			],
			[
				new NotIdentical(
					new Expr\Assign(
						new Variable('notFalseBar'),
						new Variable('barOrFalse'),
					),
					new Expr\ConstFetch(new Name('false')),
				),
				[
					'$notFalseBar' => '~false',
					'$barOrFalse' => '~false',
				],
				[
					'$notFalseBar' => 'false & ' . self::SURE_NOT_TRUTHY,
					'$barOrFalse' => 'false',
				],
			],
			[
				new Expr\Instanceof_(
					new Expr\Assign(
						new Variable('notFalseBar'),
						new Variable('barOrFalse'),
					),
					new Name('Bar'),
				),
				[
					'$notFalseBar' => 'Bar',
					'$barOrFalse' => 'Bar',
				],
				[
					'$notFalseBar' => '~Bar',
					'$barOrFalse' => '~Bar',
				],
			],
			[
				new Expr\BinaryOp\BooleanOr(
					new FuncCall(new Name('array_key_exists'), [
						new Arg(new String_('foo')),
						new Arg(new Variable('array')),
					]),
					new FuncCall(new Name('array_key_exists'), [
						new Arg(new String_('bar')),
						new Arg(new Variable('array')),
					]),
				),
				[
					'$array' => 'non-empty-array',
				],
				[
					'$array' => PHP_VERSION_ID < 80000 ? '~hasOffset(\'bar\')|hasOffset(\'foo\')' : "array & ~hasOffset('bar')|hasOffset('foo')",
					'array_key_exists(\'foo\', $array)' => self::SURE_NOT_TRUTHY,
					'array_key_exists(\'bar\', $array)' => self::SURE_NOT_TRUTHY,
				],
			],
			[
				new BooleanNot(new Expr\BinaryOp\BooleanOr(
					new FuncCall(new Name('array_key_exists'), [
						new Arg(new String_('foo')),
						new Arg(new Variable('array')),
					]),
					new FuncCall(new Name('array_key_exists'), [
						new Arg(new String_('bar')),
						new Arg(new Variable('array')),
					]),
				)),
				[
					'$array' => PHP_VERSION_ID < 80000 ? '~hasOffset(\'bar\')|hasOffset(\'foo\')' : "array & ~hasOffset('bar')|hasOffset('foo')",
					'array_key_exists(\'foo\', $array)' => self::SURE_NOT_TRUTHY,
					'array_key_exists(\'bar\', $array)' => self::SURE_NOT_TRUTHY,
				],
				[
					'$array' => 'non-empty-array',
				],
			],
			[
				new FuncCall(new Name('array_key_exists'), [
					new Arg(new String_('foo')),
					new Arg(new Variable('array')),
				]),
				[
					'$array' => 'non-empty-array&hasOffset(\'foo\')',
					'array_key_exists(\'foo\', $array)' => self::SURE_NOT_FALSEY,
				],
				[
					'$array' => PHP_VERSION_ID < 80000 ? '~hasOffset(\'foo\')' : "array<mixed~'foo', mixed> & ~hasOffset('foo')",
					'array_key_exists(\'foo\', $array)' => self::SURE_NOT_TRUTHY,
				],
			],
			[
				new Expr\BinaryOp\BooleanOr(
					new FuncCall(new Name('key_exists'), [
						new Arg(new String_('foo')),
						new Arg(new Variable('array')),
					]),
					new FuncCall(new Name('key_exists'), [
						new Arg(new String_('bar')),
						new Arg(new Variable('array')),
					]),
				),
				[
					'$array' => 'non-empty-array',
				],
				[
					'$array' => PHP_VERSION_ID < 80000 ? '~hasOffset(\'bar\')|hasOffset(\'foo\')' : "array & ~hasOffset('bar')|hasOffset('foo')",
					'key_exists(\'foo\', $array)' => self::SURE_NOT_TRUTHY,
					'key_exists(\'bar\', $array)' => self::SURE_NOT_TRUTHY,
				],
			],
			[
				new BooleanNot(new Expr\BinaryOp\BooleanOr(
					new FuncCall(new Name('key_exists'), [
						new Arg(new String_('foo')),
						new Arg(new Variable('array')),
					]),
					new FuncCall(new Name('key_exists'), [
						new Arg(new String_('bar')),
						new Arg(new Variable('array')),
					]),
				)),
				[
					'$array' => PHP_VERSION_ID < 80000 ? '~hasOffset(\'bar\')|hasOffset(\'foo\')' : "array & ~hasOffset('bar')|hasOffset('foo')",
					'key_exists(\'foo\', $array)' => self::SURE_NOT_TRUTHY,
					'key_exists(\'bar\', $array)' => self::SURE_NOT_TRUTHY,
				],
				[
					'$array' => 'non-empty-array',
				],
			],
			[
				new FuncCall(new Name('key_exists'), [
					new Arg(new String_('foo')),
					new Arg(new Variable('array')),
				]),
				[
					'$array' => 'non-empty-array&hasOffset(\'foo\')',
					'key_exists(\'foo\', $array)' => self::SURE_NOT_FALSEY,
				],
				[
					'$array' => PHP_VERSION_ID < 80000 ? '~hasOffset(\'foo\')' : "array<mixed~'foo', mixed> & ~hasOffset('foo')",
					'key_exists(\'foo\', $array)' => self::SURE_NOT_TRUTHY,
				],
			],
			[
				new FuncCall(new Name('is_subclass_of'), [
					new Arg(new Variable('string')),
					new Arg(new Variable('stringOrNull')),
				]),
				[
					'$string' => 'class-string|object',
					'is_subclass_of($string, $stringOrNull)' => self::SURE_NOT_FALSEY,
				],
				['is_subclass_of($string, $stringOrNull)' => self::SURE_NOT_TRUTHY],
			],
			[
				new FuncCall(new Name('is_subclass_of'), [
					new Arg(new Variable('object')),
					new Arg(new Variable('stringOrNull')),
					new Arg(new Expr\ConstFetch(new Name('false'))),
				]),
				['is_subclass_of($object, $stringOrNull, false)' => self::SURE_NOT_FALSEY],
				['is_subclass_of($object, $stringOrNull, false)' => self::SURE_NOT_TRUTHY],
			],
			[
				new FuncCall(new Name('is_subclass_of'), [
					new Arg(new Variable('string')),
					new Arg(new Variable('stringOrNull')),
					new Arg(new Expr\ConstFetch(new Name('false'))),
				]),
				[
					'$string' => 'object',
					'is_subclass_of($string, $stringOrNull, false)' => self::SURE_NOT_FALSEY,
				],
				['is_subclass_of($string, $stringOrNull, false)' => self::SURE_NOT_TRUTHY],
			],
			[
				new FuncCall(new Name('is_subclass_of'), [
					new Arg(new Variable('string')),
					new Arg(new Variable('genericClassString')),
				]),
				[
					'$string' => 'Bar|class-string<Bar>',
					'is_subclass_of($string, $genericClassString)' => self::SURE_NOT_FALSEY,
				],
				['is_subclass_of($string, $genericClassString)' => self::SURE_NOT_TRUTHY],
			],
			[
				new FuncCall(new Name('is_subclass_of'), [
					new Arg(new Variable('object')),
					new Arg(new Variable('genericClassString')),
					new Arg(new Expr\ConstFetch(new Name('false'))),
				]),
				[
					'$object' => 'Bar',
					'is_subclass_of($object, $genericClassString, false)' => self::SURE_NOT_FALSEY,
				],
				['is_subclass_of($object, $genericClassString, false)' => self::SURE_NOT_TRUTHY],
			],
			[
				new FuncCall(new Name('is_subclass_of'), [
					new Arg(new Variable('string')),
					new Arg(new Variable('genericClassString')),
					new Arg(new Expr\ConstFetch(new Name('false'))),
				]),
				[
					'$string' => 'Bar',
					'is_subclass_of($string, $genericClassString, false)' => self::SURE_NOT_FALSEY,
				],
				['is_subclass_of($string, $genericClassString, false)' => self::SURE_NOT_TRUTHY],
			],
			[
				new Expr\BinaryOp\BooleanOr(
					new Expr\BinaryOp\BooleanAnd(
						self::createFunctionCall('is_string', 'a'),
						new NotIdentical(new String_(''), new Variable('a')),
					),
					new Identical(new Expr\ConstFetch(new Name('null')), new Variable('a')),
				),
				['$a' => 'non-empty-string|null'],
				['$a' => 'mixed~non-empty-string & ~null'],
			],
			[
				new Expr\BinaryOp\BooleanOr(
					new Expr\BinaryOp\BooleanAnd(
						self::createFunctionCall('is_string', 'a'),
						new Expr\BinaryOp\Greater(
							self::createFunctionCall('strlen', 'a'),
							new LNumber(0),
						),
					),
					new Identical(new Expr\ConstFetch(new Name('null')), new Variable('a')),
				),
				['$a' => 'non-empty-string|null'],
				['$a' => '~non-empty-string|null'],
			],
			[
				new Expr\BinaryOp\BooleanOr(
					new Expr\BinaryOp\BooleanAnd(
						self::createFunctionCall('is_array', 'a'),
						new Expr\BinaryOp\Greater(
							self::createFunctionCall('count', 'a'),
							new LNumber(0),
						),
					),
					new Identical(new Expr\ConstFetch(new Name('null')), new Variable('a')),
				),
				['$a' => 'non-empty-array<mixed, mixed>|null'],
				['$a' => '~non-empty-array<mixed, mixed>|null'],
			],
			[
				new Expr\BinaryOp\BooleanAnd(
					self::createFunctionCall('is_array', 'foo'),
					new Identical(
						new FuncCall(
							new Name('array_filter'),
							[new Arg(new Variable('foo')), new Arg(new String_('is_string')), new Arg(new ConstFetch(new Name('ARRAY_FILTER_USE_KEY')))],
						),
						new Variable('foo'),
					),
				),
				[
					'$foo' => 'array<string, mixed>',
					'array_filter($foo, \'is_string\', ARRAY_FILTER_USE_KEY)' => 'array<mixed, mixed>',
					'array_filter($foo, \'is_string\', ARRAY_FILTER_USE_KEY) === $foo' => 'true',
					'is_array($foo)' => self::SURE_NOT_FALSEY,
				],
				[],
			],
			[
				new Expr\BinaryOp\BooleanAnd(
					self::createFunctionCall('is_array', 'foo'),
					new Expr\BinaryOp\GreaterOrEqual(
						new FuncCall(
							new Name('count'),
							[new Arg(new Variable('foo'))],
						),
						new LNumber(2),
					),
				),
				[
					'$foo' => 'non-empty-array<mixed, mixed>',
					'count($foo)' => 'mixed~(NAN|float<min, 1.9999999999999998>|int<min, 1>|false|null)',
					'is_array($foo)' => self::SURE_NOT_FALSEY,
				],
				[],
			],
			[
				new Expr\BinaryOp\BooleanAnd(
					self::createFunctionCall('is_array', 'foo'),
					new Identical(
						new FuncCall(
							new Name('count'),
							[new Arg(new Variable('foo'))],
						),
						new LNumber(2),
					),
				),
				[
					'$foo' => 'non-empty-array<mixed, mixed>',
					'count($foo)' => '2',
					'is_array($foo)' => self::SURE_NOT_FALSEY,
				],
				[],
			],
			[
				new Expr\BinaryOp\BooleanAnd(
					self::createFunctionCall('is_string', 'foo'),
					new NotIdentical(
						new FuncCall(
							new Name('strlen'),
							[new Arg(new Variable('foo'))],
						),
						new LNumber(0),
					),
				),
				[
					'$foo' => "string & ~''",
					'strlen($foo)' => '~0',
				],
				[
					'$foo' => 'mixed~non-empty-string',
				],
			],
			[
				new Expr\BinaryOp\BooleanAnd(
					self::createFunctionCall('is_numeric', 'int'),
					new Expr\BinaryOp\Equal(
						new Variable('int'),
						new Expr\Cast\Int_(new Variable('int')),
					),
				),
				[
					'$int' => 'int',
					'(int) $int' => 'int',
					'is_numeric($int)' => self::SURE_NOT_FALSEY,
				],
				[],
			],
			[
				new Expr\BinaryOp\BooleanAnd(
					self::createFunctionCall('is_numeric', 'float'),
					new Expr\BinaryOp\Equal(
						new Variable('float'),
						new Expr\Cast\Int_(new Variable('float')),
					),
				),
				[
					'$float' => 'float<-9.223372036854776E+18, 9.223372036854776E+18>|int|numeric-string',
					'(int) $float' => PHP_VERSION_ID < 80000 ? 'bool|float<min, max>|int|object|resource|string|null' : '\'-INF\'|\'INF\'|bool|float<min, max>|int|object|resource|numeric-string|null',
					'is_numeric($float)' => self::SURE_NOT_FALSEY,
				],
				[],
			],
			[
				new Expr\NullsafeMethodCall(new Variable('fooOrNull'), new Identifier('doFoo')),
				[
					'$fooOrNull' => '~null',
					'$fooOrNull?->doFoo()' => '~0|0.0|\'\'|\'0\'|array{}|false|null',
					'$fooOrNull->doFoo()' => '~0|0.0|\'\'|\'0\'|array{}|false|null',
				],
				[],
			],
			[
				new FuncCall(new Name('in_array'), [
					new Arg(new Variable('string')),
					new Arg(new Expr\Array_([
						new Node\ArrayItem(new String_('foo')),
						new Node\ArrayItem(new String_('bar')),
					])),
					new Arg(new ConstFetch(new Name('true'))),
				]),
				['$string' => '\'bar\'|\'foo\''],
				['$string' => '~\'bar\'|\'foo\''],
			],
			[
				new NotIdentical(
					new Expr\NullsafeMethodCall(new Variable('fooOrNull'), new Identifier('doFoo')),
					new ConstFetch(new Name('true')),
				),
				['$fooOrNull?->doFoo()' => '~true'],
				[
					'$fooOrNull?->doFoo()' => 'true & ~0|0.0|\'\'|\'0\'|array{}|false|null',
					'$fooOrNull' => '~null',
					'$fooOrNull->doFoo()' => '~0|0.0|\'\'|\'0\'|array{}|false|null',
				],
			],
			[
				new NotIdentical(
					new FuncCall(new Name('in_array'), [
						new Arg(new Variable('string')),
						new Arg(new Expr\Array_([
							new Node\ArrayItem(new String_('foo')),
							new Node\ArrayItem(new String_('bar')),
						])),
						new Arg(new ConstFetch(new Name('true'))),
					]),
					new ConstFetch(new Name('true')),
				),
				[
					'in_array($string, [\'foo\', \'bar\'], true)' => '~true',
					'$string' => '~\'bar\'|\'foo\'',
				],
				[
					'in_array($string, [\'foo\', \'bar\'], true)' => 'true',
					'$string' => '\'bar\'|\'foo\'',
				],
			],
		];
	}

	/**
	 * @param array<string, string> $expectedResult
	 */
	#[DataProvider('dataCreateForCall')]
	public function testCreateForCall(Expr $expr, array $expectedResult): void
	{
		$specifiedTypes = $this->typeSpecifier->create($expr, new ConstantIntegerType(3), TypeSpecifierContext::createTrue(), $this->scope);
		$this->assertSame($expectedResult, $this->toReadableResult($specifiedTypes));
	}

	/**
	 * @return iterable<array{Expr, array<string, string>}>
	 */
	public static function dataCreateForCall(): iterable
	{
		// printf() prints, but the same arguments give the same result
		yield [
			new FuncCall(new Name('printf'), [new Arg(new String_('abc'))]),
			['printf(\'abc\')' => '3'],
		];
		yield [
			new FuncCall(new Name('time')),
			[],
		];
	}

	/**
	 * @param array<string, string> $expectedResult
	 */
	#[DataProvider('dataCreateForCoalesce')]
	public function testCreateForCoalesce(Expr\BinaryOp\Coalesce $expr, Type $type, TypeSpecifierContext $context, array $expectedResult): void
	{
		$specifiedTypes = $this->typeSpecifier->create($expr, $type, $context, $this->scope);
		$this->assertSame($expectedResult, $this->toReadableResult($specifiedTypes));
	}

	/**
	 * @return iterable<array{Expr\BinaryOp\Coalesce, Type, TypeSpecifierContext, array<string, string>}>
	 */
	public static function dataCreateForCoalesce(): iterable
	{
		// a null left side would make the coalesce the right side, which the
		// type rules out, so the left side is narrowed to non-null
		yield [
			new Expr\BinaryOp\Coalesce(new Variable('stringOrNull'), new LNumber(1)),
			new UnionType([new ConstantStringType('a'), new NullType()]),
			TypeSpecifierContext::createTrue(),
			[
				'$stringOrNull' => '\'a\'',
				'$stringOrNull ?? 1' => '\'a\'|null',
			],
		];
		yield [
			new Expr\BinaryOp\Coalesce(new Variable('stringOrNull'), new String_('')),
			new StringType(),
			TypeSpecifierContext::createFalse(),
			[
				'$stringOrNull' => '~string|null',
				'$stringOrNull ?? \'\'' => '~string',
			],
		];
	}

	/**
	 * @return mixed[]
	 */
	private function toReadableResult(SpecifiedTypes $specifiedTypes): array
	{
		$typesDescription = [];

		foreach ($specifiedTypes->getSureTypes() as $exprString => [1 => $exprType]) {
			$typesDescription[$exprString][] = $exprType->describe(VerbosityLevel::precise());
		}

		foreach ($specifiedTypes->getAlternativeTypes() as $exprString => [$exprNode, $terms]) {
			// evaluate the alternative-form entry against the test scope, the
			// same way applySpecifiedTypes() evaluates it at the application
			// point - the readable result matches the old eager normalize form
			$parts = [];
			foreach ($terms as [$sure, $subtract]) {
				$base = $sure ?? $this->scope->getType($exprNode);
				$parts[] = $subtract !== null ? TypeCombinator::remove($base, $subtract) : $base;
			}
			$typesDescription[$exprString][] = TypeCombinator::union(...$parts)->describe(VerbosityLevel::precise());
		}

		foreach ($specifiedTypes->getSureNotTypes() as $exprString => [1 => $exprType]) {
			$typesDescription[$exprString][] = '~' . $exprType->describe(VerbosityLevel::precise());
		}

		$descriptions = [];
		foreach ($typesDescription as $exprString => $exprTypes) {
			$descriptions[$exprString] = implode(' & ', $exprTypes);
		}

		return $descriptions;
	}

	/**
	 * @param non-empty-string $className
	 */
	private static function createInstanceOf(string $className, string $variableName = 'foo'): Expr\Instanceof_
	{
		return new Expr\Instanceof_(new Variable($variableName), new Name($className));
	}

	/**
	 * @param non-empty-string $functionName
	 */
	private static function createFunctionCall(string $functionName, string $variableName = 'foo'): FuncCall
	{
		return new FuncCall(new Name($functionName), [new Arg(new Variable($variableName))]);
	}

}
