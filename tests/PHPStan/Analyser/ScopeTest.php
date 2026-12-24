<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name\FullyQualified;
use PHPStan\DependencyInjection\BleedingEdgeToggle;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\TrinaryLogic;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\IntegerRangeType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\UnionType;
use PHPStan\Type\VerbosityLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use WeakReference;
use function array_key_exists;
use function array_values;
use function gc_disable;
use function gc_enable;
use function get_class;

class ScopeTest extends PHPStanTestCase
{

	public static function dataGeneralize(): array
	{
		// A directly constructed shape is a legacy (unsealed) one only while bleeding
		// edge is off - the toggle is process-global, and PHPUnit 9 evaluates the
		// provider after earlier test classes may have left it on. The inputs are
		// pinned to legacy shapes, so the expectations below are for those.
		return BleedingEdgeToggle::withBleedingEdge(false, static fn (): array => [
			[
				new ConstantStringType('a'),
				new ConstantStringType('a'),
				'\'a\'',
			],
			[
				new ConstantStringType('a'),
				new ConstantStringType('b'),
				'literal-string&lowercase-string&non-falsy-string',
			],
			[
				new ConstantIntegerType(0),
				new ConstantIntegerType(1),
				'int<0, max>',
			],
			[
				new UnionType([
					new ConstantIntegerType(0),
					new ConstantIntegerType(1),
				]),
				new UnionType([
					new ConstantIntegerType(0),
					new ConstantIntegerType(1),
					new ConstantIntegerType(2),
				]),
				'int<0, max>',
			],
			[
				new UnionType([
					new ConstantIntegerType(0),
					new ConstantIntegerType(1),
					new ConstantStringType('foo'),
				]),
				new UnionType([
					new ConstantIntegerType(0),
					new ConstantIntegerType(1),
					new ConstantStringType('foo'),
				]),
				'0|1|\'foo\'',
			],
			[
				new UnionType([
					new ConstantIntegerType(0),
					new ConstantIntegerType(1),
					new ConstantStringType('foo'),
				]),
				new UnionType([
					new ConstantIntegerType(0),
					new ConstantIntegerType(1),
					new ConstantIntegerType(2),
					new ConstantStringType('foo'),
				]),
				'\'foo\'|int<0, max>',
			],
			[
				new ConstantBooleanType(false),
				new UnionType([
					new ObjectType('Foo'),
					new ConstantBooleanType(false),
				]),
				'Foo|false',
			],
			[
				new UnionType([
					new ObjectType('Foo'),
					new ConstantBooleanType(false),
				]),
				new ConstantBooleanType(false),
				'Foo|false',
			],
			[
				new ObjectType('Foo'),
				new ConstantBooleanType(false),
				'Foo|false',
			],
			[
				new ConstantArrayType([
					new ConstantStringType('a'),
				], [
					new ConstantIntegerType(1),
				]),
				new ConstantArrayType([
					new ConstantStringType('a'),
				], [
					new ConstantIntegerType(1),
				]),
				'array{a: 1}',
			],
			[
				new ConstantArrayType([
					new ConstantStringType('a'),
					new ConstantStringType('b'),
				], [
					new ConstantIntegerType(1),
					new ConstantIntegerType(1),
				]),
				new ConstantArrayType([
					new ConstantStringType('a'),
					new ConstantStringType('b'),
				], [
					new ConstantIntegerType(2),
					new ConstantIntegerType(1),
				]),
				'array{a: int<1, max>, b: 1}',
			],
			[
				new ConstantArrayType([
					new ConstantStringType('a'),
				], [
					new ConstantIntegerType(1),
				]),
				new ConstantArrayType([
					new ConstantStringType('a'),
					new ConstantStringType('b'),
				], [
					new ConstantIntegerType(1),
					new ConstantIntegerType(1),
				]),
				'non-empty-array<\'a\'|\'b\', 1>',
			],
			[
				new ConstantArrayType([
					new ConstantStringType('a'),
				], [
					new ConstantIntegerType(1),
				]),
				new ConstantArrayType([
					new ConstantStringType('a'),
					new ConstantStringType('b'),
				], [
					new ConstantIntegerType(1),
					new ConstantIntegerType(2),
				]),
				'non-empty-array<\'a\'|\'b\', 1|2>',
			],
			[
				new UnionType([
					new ConstantIntegerType(0),
					new ConstantIntegerType(1),
				]),
				new UnionType([
					new ConstantIntegerType(-1),
					new ConstantIntegerType(0),
					new ConstantIntegerType(1),
				]),
				'int<min, 1>',
			],
			[
				new UnionType([
					new ConstantIntegerType(0),
					new ConstantIntegerType(2),
				]),
				new UnionType([
					new ConstantIntegerType(0),
					new ConstantIntegerType(1),
					new ConstantIntegerType(2),
				]),
				'0|1|2',
			],
			[
				new UnionType([
					new ConstantIntegerType(0),
					new ConstantIntegerType(1),
					new ConstantIntegerType(2),
				]),
				new UnionType([
					new ConstantIntegerType(0),
					new ConstantIntegerType(2),
				]),
				'0|1|2',
			],
			[
				IntegerRangeType::fromInterval(0, 16),
				IntegerRangeType::fromInterval(1, 17),
				'int<0, max>',
			],
			[
				IntegerRangeType::fromInterval(0, 16),
				IntegerRangeType::fromInterval(-1, 15),
				'int<min, 16>',
			],
			[
				IntegerRangeType::fromInterval(0, 16),
				IntegerRangeType::fromInterval(1, null),
				'int<0, max>',
			],
			[
				IntegerRangeType::fromInterval(0, 16),
				IntegerRangeType::fromInterval(null, 15),
				'int<min, 16>',
			],
			[
				IntegerRangeType::fromInterval(0, 16),
				IntegerRangeType::fromInterval(0, null),
				'int<0, max>',
			],
			[
				IntegerRangeType::fromInterval(0, 16),
				IntegerRangeType::fromInterval(null, 16),
				'int<min, 16>',
			],
		]);
	}

	#[DataProvider('dataGeneralize')]
	public function testGeneralize(Type $a, Type $b, string $expectedTypeDescription): void
	{
		/** @var ScopeFactory $scopeFactory */
		$scopeFactory = self::getContainer()->getByType(ScopeFactory::class);
		$scopeA = $scopeFactory->create(ScopeContext::create('file.php'))->assignVariable('a', $a, $a, TrinaryLogic::createYes());
		$scopeB = $scopeFactory->create(ScopeContext::create('file.php'))->assignVariable('a', $b, $b, TrinaryLogic::createYes());
		$resultScope = $scopeA->generalizeWith($scopeB);
		$this->assertSame($expectedTypeDescription, $resultScope->getVariableType('a')->describe(VerbosityLevel::precise()));
	}

	public function testGetConstantType(): void
	{
		/** @var ScopeFactory $scopeFactory */
		$scopeFactory = self::getContainer()->getByType(ScopeFactory::class);
		$scope = $scopeFactory->create(ScopeContext::create(__DIR__ . '/data/compiler-halt-offset.php'));
		$node = new ConstFetch(new FullyQualified('__COMPILER_HALT_OFFSET__'));
		$type = $scope->getType($node);
		$this->assertSame('int<1, max>', $type->describe(VerbosityLevel::precise()));
	}

	public function testDefinedVariables(): void
	{
		/** @var ScopeFactory $scopeFactory */
		$scopeFactory = self::getContainer()->getByType(ScopeFactory::class);
		$scope = $scopeFactory->create(ScopeContext::create('file.php'))
			->assignVariable('a', new ConstantStringType('a'), new StringType(), TrinaryLogic::createYes())
			->assignVariable('b', new ConstantStringType('b'), new StringType(), TrinaryLogic::createMaybe());

		$this->assertSame(['a'], $scope->getDefinedVariables());
	}

	public function testMaybeDefinedVariables(): void
	{
		/** @var ScopeFactory $scopeFactory */
		$scopeFactory = self::getContainer()->getByType(ScopeFactory::class);
		$scope = $scopeFactory->create(ScopeContext::create('file.php'))
			->assignVariable('a', new ConstantStringType('a'), new StringType(), TrinaryLogic::createYes())
			->assignVariable('b', new ConstantStringType('b'), new StringType(), TrinaryLogic::createMaybe());

		$this->assertSame(['b'], $scope->getMaybeDefinedVariables());
	}

	private static function createScopeWithMemos(): MutatingScope
	{
		$scope = self::getContainer()->getByType(ScopeFactory::class)->create(ScopeContext::create('file.php'))
			->assignVariable('a', new ConstantStringType('a'), new StringType(), TrinaryLogic::createYes());
		$scope->resolvedTypes['$b'] = new StringType();
		$scope->getPhpVersion();
		$scope->doNotTreatPhpDocTypesAsCertain();
		$scope->toNodeCallbackScope();
		$scope->exitFirstLevelStatements();

		return $scope;
	}

	/** @return array<string, array{ReflectionProperty, bool}> the instance properties and whether the constructor sets them */
	private static function getScopeProperties(MutatingScope $scope): array
	{
		$constructorParameters = [];
		foreach ((new ReflectionMethod(MutatingScope::class, '__construct'))->getParameters() as $parameter) {
			$constructorParameters[$parameter->getName()] = true;
		}

		$properties = [];
		for ($class = new ReflectionClass($scope); $class !== false; $class = $class->getParentClass()) {
			foreach ($class->getProperties() as $property) {
				if ($property->isStatic()) {
					continue;
				}
				$properties[$property->getName()] = [$property, isset($constructorParameters[$property->getName()])];
			}
		}

		return $properties;
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testDerivedScopeKeepsStateAndForgetsMemos(): void
	{
		$walkScope = self::createScopeWithMemos();
		$nodeCallbackScope = $walkScope->toNodeCallbackScope()
			->filterByTruthyValue(new Variable('a'))
			->filterByFalseyValue(new Variable('b'));
		$nodeCallbackScope->getType(new Variable('a'));
		$nodeCallbackScope->getNativeType(new Variable('a'));
		$nodeCallbackScope->getPhpVersion();
		$nodeCallbackScope->doNotTreatPhpDocTypesAsCertain();
		$nodeCallbackScope->exitFirstLevelStatements();

		foreach ([$walkScope, $nodeCallbackScope] as $scope) {
			$derived = (new ReflectionMethod($scope, 'derive'))->invoke($scope);
			$this->assertInstanceOf(MutatingScope::class, $derived);
			$this->assertNotSame($scope, $derived);
			$this->assertSame(get_class($scope), get_class($derived));
			foreach (self::getScopeProperties($scope) as $name => [$property, $isState]) {
				$expected = $isState ? $property->getValue($scope) : ($property->getDeclaringClass()->getDefaultProperties()[$name] ?? null);
				$this->assertSame($expected, $property->getValue($derived), $name);
			}
		}
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testDerivedScopeChangesOnlyWhatItsMethodSets(): void
	{
		$expr = new Variable('a');
		$superglobal = new Variable('_GET');
		$types = ['$a' => ExpressionTypeHolder::createYes($expr, new ConstantStringType('a'))];
		$nativeTypes = ['$a' => ExpressionTypeHolder::createYes($expr, new StringType())];
		$volatileTypes = $types + ['$_GET' => ExpressionTypeHolder::createYes($superglobal, new ConstantStringType('a'))];
		$volatileNativeTypes = $nativeTypes + ['$_GET' => ExpressionTypeHolder::createYes($superglobal, new StringType())];

		$original = self::createScopeWithMemos();
		$state = [
			'expressionTypes' => $volatileTypes,
			'nativeExpressionTypes' => $volatileNativeTypes,
			'conditionalExpressions' => ['$a' => []],
			'currentlyAssignedExpressions' => ['$b' => true],
			'currentlyAllowedUndefinedExpressions' => ['$b' => true],
			'inFunctionCallsStack' => [[null, null]],
			'inFirstLevelStatement' => !$original->isInFirstLevelStatement(),
			'afterExtractCall' => true,
		];
		$scope = $original->duplicateWith(...array_values($state));
		$this->assertScopeDiffersOnlyIn($state, $original, $scope);

		$this->assertScopeDiffersOnlyIn([
			'expressionTypes' => $volatileNativeTypes,
			'nativeExpressionTypes' => [],
			'conditionalExpressions' => [],
			'nativeTypesPromoted' => true,
		], $scope, $scope->doNotTreatPhpDocTypesAsCertain());
		$this->assertScopeDiffersOnlyIn([
			'expressionTypes' => $types,
			'nativeExpressionTypes' => $nativeTypes,
		], $scope, $scope->invalidateVolatileExpressions());

		$resolvedTypes = ['$c' => new StringType()];
		$scope->resolvedTypes = $resolvedTypes;

		$assigned = $scope->enterExpressionAssign($expr);
		$this->assertScopeDiffersOnlyIn([
			'currentlyAssignedExpressions' => ['$b' => true, '$a' => true],
			'inFunctionCallsStack' => [],
		], $scope, $assigned, $resolvedTypes);
		$assigned = $assigned->pushInFunctionCall(null, null, true);
		$this->assertScopeDiffersOnlyIn([
			'currentlyAssignedExpressions' => ['$b' => true],
			'inFunctionCallsStack' => [],
		], $assigned, $assigned->exitExpressionAssign($expr), $resolvedTypes);

		$allowed = $scope->setAllowedUndefinedExpression($expr);
		$this->assertScopeDiffersOnlyIn([
			'currentlyAllowedUndefinedExpressions' => ['$b' => true, '$a' => true],
			'inFunctionCallsStack' => [],
		], $scope, $allowed, $resolvedTypes);
		$allowed = $allowed->pushInFunctionCall(null, null, true);
		$this->assertScopeDiffersOnlyIn([
			'currentlyAllowedUndefinedExpressions' => ['$b' => true],
			'inFunctionCallsStack' => [],
		], $allowed, $allowed->unsetAllowedUndefinedExpression($expr), $resolvedTypes);
	}

	/**
	 * @param array<string, mixed> $changes
	 * @param array<string, Type> $resolvedTypes
	 */
	private function assertScopeDiffersOnlyIn(array $changes, MutatingScope $before, MutatingScope $after, array $resolvedTypes = []): void
	{
		$this->assertNotSame($before, $after);
		$this->assertSame($resolvedTypes, $after->resolvedTypes);
		foreach (self::getScopeProperties($before) as $name => [$property, $isState]) {
			if (!$isState) {
				continue;
			}
			$this->assertSame(array_key_exists($name, $changes) ? $changes[$name] : $property->getValue($before), $property->getValue($after), $name);
		}
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testNodeCallbackScopeTakesOverTheWholeState(): void
	{
		$scope = self::createScopeWithMemos()->pushInFunctionCall(null, null, false);
		$nodeCallbackScope = $scope->toNodeCallbackScope();
		$this->assertInstanceOf(NodeCallbackScope::class, $nodeCallbackScope);
		$this->assertSame($scope, $nodeCallbackScope->toWalkScope());

		$nodeCallbackProperties = self::getScopeProperties($nodeCallbackScope);
		foreach (self::getScopeProperties($scope) as $name => [$property, $isState]) {
			if (!$isState || $name === 'scopeFactory') {
				continue;
			}
			$this->assertSame($property->getValue($scope), $nodeCallbackProperties[$name][0]->getValue($nodeCallbackScope), $name);
		}
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testScopesDoNotOutliveTheirFile(): void
	{
		$nodeCallback = static function (): void {
		};
		$factory = self::getContainer()->getByType(InternalScopeFactoryFactory::class)->create($nodeCallback);
		$scope = $factory->create(ScopeContext::create('file.php'));
		$scope->toNodeCallbackScope()->getPhpVersion();
		$services = (new ReflectionProperty(MutatingScope::class, 'services'))->getValue($scope);
		$reference = WeakReference::create($services);

		// the cycle collector is disabled during the analysis, only refcounting frees
		gc_disable();
		try {
			unset($factory, $scope, $services);
			$this->assertNull($reference->get());
		} finally {
			gc_enable();
		}
	}

}
