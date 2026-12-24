<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Exit_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Stmt;
use PHPStan\Dependency\Dependencies;
use PHPStan\Parser\Parser;
use PHPStan\ShouldNotHappenException;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\TrinaryLogic;
use PHPStan\Type\ArrayType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NullType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\VoidType;
use PHPUnit\Framework\Attributes\DataProvider;
use function count;
use function get_class;
use function sprintf;

class ExpressionResultTest extends PHPStanTestCase
{

	public static function dataIsAlwaysTerminating(): array
	{
		return [
			[
				'sprintf("hello %s", "abc");',
				false,
			],
			[
				'isset($x);',
				false,
			],
			[
				'$x ? "def" : "abc";',
				false,
			],
			[
				'(string) $x;',
				false,
			],
			[
				'$x || exit();',
				false,
			],
			[
				'$x ?? exit();',
				false,
			],
			[
				'sprintf("hello %s", exit());',
				true,
			],
			[
				'(string) exit();',
				true,
			],
			[
				'!exit();',
				true,
			],
			[
				'eval(exit());',
				true,
			],
			[
				'empty(exit());',
				true,
			],
			[
				'isset(exit());',
				true,
			],
			[
				'$x ? "abc" : exit();',
				false,
			],
			[
				'$x ? exit() : "abc";',
				false,
			],
			[
				'fn() => yield (exit());',
				false,
			],
			[
				'(fn() => exit())();', // immediately invoked function expression
				true,
			],
			[
				'register_shutdown_function(fn() => exit());',
				false,
			],
			[
				'@exit();',
				true,
			],
			[
				'$x && exit();',
				false,
			],
			[
				'exit() && $x;',
				true,
			],
			[
				'exit() || $x;',
				true,
			],
			[
				'exit() ?? $x;',
				true,
			],
			[
				'call_user_func(fn() => exit());',
				false,
			],
			[
				'(function() { exit(); })();',
				true,
			],
			[
				'function () {};',
				false,
			],
			[
				'call_user_func(function() { exit(); });',
				false,
			],
			[
				'usort($arr, static function($a, $b):int { return $a <=> $b; });',
				false,
			],
			[
				'var_dump(1+exit());',
				true,
			],
			[
				'var_dump(1-exit());',
				true,
			],
			[
				'var_dump(1*exit());',
				true,
			],
			[
				'var_dump(1**exit());',
				true,
			],
			[
				'var_dump(1/exit());',
				true,
			],
			[
				'var_dump("a".exit());',
				true,
			],
			[
				'var_dump(exit()."a");',
				true,
			],
			[
				'array_push($arr, fn() => "exit");',
				false,
			],
			[
				'array_push($arr, function() { exit(); });',
				false,
			],
			[
				'array_push($arr, "exit");',
				false,
			],
			[
				'array_unshift($arr, "exit");',
				false,
			],
		];
	}

	#[DataProvider('dataIsAlwaysTerminating')]
	public function testIsAlwaysTerminating(
		string $code,
		bool $expectedIsAlwaysTerminating,
	): void
	{
		/** @var Parser $parser */
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');

		/** @var Stmt[] $stmts */
		$stmts = $parser->parseString(sprintf('<?php %s', $code));
		if (count($stmts) !== 1) {
			throw new ShouldNotHappenException('Expecting code which evaluates to a single statement, got: ' . count($stmts));
		}
		if (!$stmts[0] instanceof Stmt\Expression) {
			throw new ShouldNotHappenException('Expecting code contains a single statement expression, got: ' . get_class($stmts[0]));
		}
		$this->assertSame($expectedIsAlwaysTerminating, $this->processExpressionStatement($stmts[0])->isAlwaysTerminating());
	}

	public function testClosureTypeIsNotReusedForClosureWithRecycledObjectId(): void
	{
		/** @var Parser $parser */
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');

		/** @var Stmt\Expression $generatorStmt */
		$generatorStmt = $parser->parseString('<?php fn() => yield (exit());')[0];
		$generatorArrowFunction = $generatorStmt->expr;
		$this->assertInstanceOf(ArrowFunction::class, $generatorArrowFunction);
		$this->assertFalse($this->processExpressionStatement($generatorStmt)->isAlwaysTerminating());

		// PHP hands the most recently freed object id to the next allocation - drop the
		// generator arrow function last, and build the next arrow function right after,
		// so it gets the same spl_object_id() unless something still holds the first one
		$exit = new Exit_();
		unset($generatorStmt);
		unset($generatorArrowFunction);
		$arrowFunction = new ArrowFunction(['expr' => $exit], ['isImmediatelyInvokedClosure' => true, 'immediatelyInvokedClosureArgs' => []]);

		$this->assertTrue($this->processExpressionStatement(new Stmt\Expression(new FuncCall($arrowFunction)))->isAlwaysTerminating());
	}

	private function processExpressionStatement(Stmt\Expression $stmt): ExpressionResult
	{
		/** @var NodeScopeResolver $nodeScopeResolver */
		$nodeScopeResolver = self::getContainer()->getByType(NodeScopeResolver::class);
		/** @var ScopeFactory $scopeFactory */
		$scopeFactory = self::getContainer()->getByType(ScopeFactory::class);
		$scope = $scopeFactory->create(ScopeContext::create('test.php'))
			->assignVariable('x', new IntegerType(), new IntegerType(), TrinaryLogic::createYes())
			->assignVariable('arr', new ArrayType(new MixedType(), new MixedType()), new ArrayType(new MixedType(), new MixedType()), TrinaryLogic::createYes());

		return $nodeScopeResolver->processExprNode(
			$stmt,
			$stmt->expr,
			$scope,
			new ExpressionResultStorage(),
			static function (): void {
			},
			ExpressionContext::createTopLevel(),
		);
	}

	public function testScopeAfterCallKeepsTypesRememberedInArgument(): void
	{
		/** @var Parser $parser */
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		$stmt = $parser->parseString('<?php strtoupper(strtolower("A"));')[0];
		$this->assertInstanceOf(Stmt\Expression::class, $stmt);

		// the return type extension of strtolower() asks the scope for the type of "A"
		$this->assertArrayHasKey('"A"', $this->processExpressionStatement($stmt)->getScope()->resolvedTypes);
	}

	public function testFinalizePreservesPreliminaryResult(): void
	{
		$scope = self::getContainer()->getByType(ScopeFactory::class)->create(ScopeContext::create('test.php'));
		$expr = new Variable('value');
		$type = new IntegerType();
		$result = self::getContainer()->getByType(ExpressionResultFactory::class)->create(
			$scope,
			$scope,
			$expr,
			false,
			false,
			[],
			[],
			static fn (): IntegerType => $type,
			SpecifiedTypes::emptySpecifyCallback(),
		);
		$finalScope = $scope->assignVariable('value', $type, $type, TrinaryLogic::createYes());
		$throwPoints = [InternalThrowPoint::createImplicit($finalScope, $expr)];
		$flow = VariableFlow::read('value');
		$impurePoints = [new ImpurePoint($finalScope, $expr, 'echo', 'echo', true)];
		$dependencies = Dependencies::create('test.php', [], ['stdClass']);
		$this->assertNotNull($dependencies);
		$final = $result->finalize($finalScope, true, true, $throwPoints, $impurePoints, $flow, $dependencies);

		$this->assertNotSame($result, $final);
		$this->assertSame($scope, $result->getScope());
		$this->assertFalse($result->hasYield());
		$this->assertFalse($result->isAlwaysTerminating());
		$this->assertSame([], $result->getThrowPoints());
		$this->assertSame([], $result->getImpurePoints());
		$this->assertNull($result->getVariableFlow());
		$this->assertNull($result->getDependencies());
		$this->assertSame($finalScope, $final->getScope());
		$this->assertTrue($final->hasYield());
		$this->assertTrue($final->isAlwaysTerminating());
		$this->assertSame($throwPoints, $final->getThrowPoints());
		$this->assertSame($impurePoints, $final->getImpurePoints());
		$this->assertSame($flow, $final->getVariableFlow());
		$this->assertSame($dependencies, $final->getDependencies());
		$this->assertSame($type, $final->getType());
	}

	/** @return iterable<array{Type, Type}> */
	public static function dataKeepVoidType(): iterable
	{
		yield [new VoidType(), new NullType()];
		yield [TypeCombinator::union(new IntegerType(), new VoidType()), TypeCombinator::union(new IntegerType(), new NullType())];
		yield [TypeCombinator::union(new IntegerType(), new StringType()), TypeCombinator::union(new IntegerType(), new StringType())];
		yield [new MixedType(), new MixedType()];
	}

	#[DataProvider('dataKeepVoidType')]
	public function testKeepVoidType(Type $rawType, Type $projectedType): void
	{
		$scope = self::getContainer()->getByType(ScopeFactory::class)->create(ScopeContext::create('test.php'));
		$result = self::getContainer()->getByType(ExpressionResultFactory::class)->create(
			$scope,
			$scope,
			new FuncCall(new Name('gettype')),
			false,
			false,
			[],
			[],
			static fn (): Type => $rawType,
			SpecifiedTypes::emptySpecifyCallback(),
		);

		$this->assertTrue($rawType->equals($result->getKeepVoidType(false)));
		$this->assertTrue($projectedType->equals($result->getType()));
		$this->assertTrue($rawType->equals($result->getKeepVoidType(true)));
	}

	/** @return iterable<array{string, int}> */
	public static function dataCopiesPreserveMemoizedAnswers(): iterable
	{
		foreach (['finalize', 'withScope', 'atAskPosition', 'onNonNullabilityDevicedScopes'] as $method) {
			foreach ([0, 1, 2, 3] as $resolved) {
				yield [$method, $resolved];
			}
		}
	}

	#[DataProvider('dataCopiesPreserveMemoizedAnswers')]
	public function testCopiesPreserveMemoizedAnswers(string $method, int $resolved): void
	{
		$scope = self::getContainer()->getByType(ScopeFactory::class)->create(ScopeContext::create('test.php'));
		$type = new IntegerType();
		$nativeType = new MixedType();
		$calls = new class {

			public int $types = 0;

			public int $narrowing = 0;

		};
		$result = self::getContainer()->getByType(ExpressionResultFactory::class)->create(
			$scope,
			$scope,
			new Int_(1),
			false,
			false,
			[],
			[],
			static function (bool $native) use ($calls, $type, $nativeType): Type {
				$calls->types++;
				return $native ? $nativeType : $type;
			},
			static function () use ($calls): SpecifiedTypes {
				$calls->narrowing++;
				return new SpecifiedTypes([], []);
			},
		);
		if (($resolved & 1) !== 0) {
			$this->assertSame($type, $result->getType());
		}
		if (($resolved & 2) !== 0) {
			$this->assertSame($nativeType, $result->getNativeType());
		}
		$context = TypeSpecifierContext::createTruthy();
		$specifiedTypes = $result->getSpecifiedTypes($context);
		$newScope = $scope->assignVariable('other', $type, $type, TrinaryLogic::createYes());
		switch ($method) {
			case 'finalize':
				$copy = $result->finalize($newScope, false, false, [], [], null, null);
				break;
			case 'withScope':
				$copy = $result->withScope($newScope);
				break;
			case 'atAskPosition':
				$copy = $result->atAskPosition($newScope);
				break;
			case 'onNonNullabilityDevicedScopes':
				$copy = $result->onNonNullabilityDevicedScopes($newScope, $newScope);
				break;
			default:
				throw new ShouldNotHappenException();
		}

		$this->assertNotSame($result, $copy);
		$this->assertSame($scope, $result->getScope());
		$this->assertSame($newScope, $copy->getScope());
		$this->assertSame($type, $copy->getType());
		$this->assertSame($nativeType, $copy->getNativeType());
		$this->assertSame($type, $copy->getKeepVoidType(false));
		$this->assertSame($nativeType, $copy->getKeepVoidType(true));
		$this->assertSame($specifiedTypes, $copy->getSpecifiedTypes($context));
		$this->assertSame(2, $calls->types);
		$this->assertSame(1, $calls->narrowing);
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function dataCopiesForgetAnswersOfReplacedScopes(): iterable
	{
		foreach (['finalize', 'withScope', 'onNonNullabilityDevicedScopes'] as $method) {
			yield $method => [$method];
		}
	}

	#[DataProvider('dataCopiesForgetAnswersOfReplacedScopes')]
	public function testCopiesForgetAnswersOfReplacedScopes(string $method): void
	{
		$scope = self::getContainer()->getByType(ScopeFactory::class)->create(ScopeContext::create('test.php'));
		$expr = new PropertyFetch(new Variable('object'), 'property');
		$result = self::getContainer()->getByType(ExpressionResultFactory::class)->create(
			$scope,
			$scope,
			$expr,
			false,
			false,
			[],
			[],
			static fn (bool $native): Type => $native ? new MixedType() : new IntegerType(),
			static fn (): SpecifiedTypes => new SpecifiedTypes([], []),
		);
		$this->assertInstanceOf(IntegerType::class, $result->getType());
		$this->assertInstanceOf(MixedType::class, $result->getNativeType());
		$this->assertFalse($result->getTruthyScope()->hasVariableType('other')->yes());
		$this->assertFalse($result->getFalseyScope()->hasVariableType('other')->yes());

		$newScope = $scope
			->assignVariable('other', new IntegerType(), new IntegerType(), TrinaryLogic::createYes())
			->specifyExpressionType($expr, new StringType(), new NullType(), TrinaryLogic::createYes());
		switch ($method) {
			case 'finalize':
				$copy = $result->finalize($newScope, false, false, [], [], null, null);
				break;
			case 'withScope':
				$copy = $result->withScope($newScope);
				break;
			case 'onNonNullabilityDevicedScopes':
				$copy = $result->onNonNullabilityDevicedScopes($newScope, $newScope);
				$this->assertInstanceOf(StringType::class, $copy->getType());
				$this->assertInstanceOf(NullType::class, $copy->getNativeType());
				break;
			default:
				throw new ShouldNotHappenException();
		}

		$this->assertTrue($copy->getTruthyScope()->hasVariableType('other')->yes());
		$this->assertTrue($copy->getFalseyScope()->hasVariableType('other')->yes());
	}

}
