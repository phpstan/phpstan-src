<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use LogicException;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\Expression;
use PHPStan\Analyser\ExprHandler\Helper\MethodCallReturnTypeHelper;
use PHPStan\Parser\Parser;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\TrinaryLogic;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StringType;
use PHPUnit\Framework\Attributes\DataProvider;

class ThrowingExtensionTest extends PHPStanTestCase
{

	/**
	 * @return iterable<string, array{string, string, bool}>
	 */
	public static function dataStorageIsPoppedAfterException(): iterable
	{
		yield 'type of a function call' => ['levenshtein($s, $s)', 'levenshtein', false];
		yield 'type of a method call' => ['$target->type($s)', 'type', false];
		yield 'type of a static method call' => ['\PHPStan\Analyser\ThrowingExtensionTarget::typeStatic($s)', 'typeStatic', false];
		yield 'type of new' => ['new \PHPStan\Analyser\ThrowingExtensionTarget($s)', '__construct', false];
		yield 'narrowing by a function call' => ['similar_text($s, $s)', 'similar_text', true];
		yield 'narrowing by a method call' => ['$target->narrow($s)', 'narrow', true];
		yield 'narrowing by a static method call' => ['\PHPStan\Analyser\ThrowingExtensionTarget::narrowStatic($s)', 'narrowStatic', true];
	}

	#[DataProvider('dataStorageIsPoppedAfterException')]
	public function testStorageIsPoppedAfterException(string $code, string $expectedMessage, bool $narrow): void
	{
		$container = self::getContainer();
		/** @var Parser $parser */
		$parser = $container->getService('currentPhpVersionRichParser');
		$stmt = $parser->parseString('<?php ' . $code . ';')[0];
		$this->assertInstanceOf(Expression::class, $stmt);

		$scope = $container->getByType(ScopeFactory::class)->create(ScopeContext::create(__FILE__))
			->assignVariable('s', new StringType(), new StringType(), TrinaryLogic::createYes())
			->assignVariable('target', new ObjectType(ThrowingExtensionTarget::class), new ObjectType(ThrowingExtensionTarget::class), TrinaryLogic::createYes());
		$storage = new ExpressionResultStorage();
		$scope->pushExpressionResultStorage($storage);

		try {
			if ($narrow) {
				$container->getByType(TypeSpecifier::class)->specifyTypesInCondition($scope, $stmt->expr, TypeSpecifierContext::createTruthy());
			} else {
				$scope->getType($stmt->expr);
			}
			$this->fail('The extension was not asked.');
		} catch (LogicException $e) {
			$this->assertSame($expectedMessage, $e->getMessage());
			$this->assertSame($storage, $scope->getCurrentExpressionResultStorage());
		} finally {
			$scope->popExpressionResultStorage();
		}
	}

	/**
	 * @param non-empty-string $methodName
	 */
	#[DataProvider('dataReturnTypeAskedAfterWalk')]
	public function testReturnTypeAskedAfterWalk(string $methodName, bool $static): void
	{
		$container = self::getContainer();
		/** @var Parser $parser */
		$parser = $container->getService('currentPhpVersionRichParser');
		$stmt = $parser->parseString('<?php $target->narrow($s);')[0];
		$this->assertInstanceOf(Expression::class, $stmt);
		$this->assertInstanceOf(MethodCall::class, $stmt->expr);

		$targetType = new ObjectType(ThrowingExtensionTarget::class);
		$scope = $container->getByType(ScopeFactory::class)->create(ScopeContext::create(__FILE__))
			->assignVariable('s', new StringType(), new StringType(), TrinaryLogic::createYes())
			->assignVariable('target', $targetType, $targetType, TrinaryLogic::createYes());
		$argsResult = $container->getByType(NodeScopeResolver::class)->processExprOnDemand($stmt->expr, $scope, new ExpressionResultStorage())->getArgsResult();
		$this->assertNotNull($argsResult);
		$call = $static
			? new StaticCall(new FullyQualified(ThrowingExtensionTarget::class), new Identifier($methodName), $stmt->expr->args)
			: new MethodCall($stmt->expr->var, new Identifier($methodName), $stmt->expr->args);

		// the storage of the walk is no longer the current one
		$storage = new ExpressionResultStorage();
		$scope->pushExpressionResultStorage($storage);
		try {
			$container->getByType(MethodCallReturnTypeHelper::class)->methodCallReturnType($scope, $targetType, $methodName, $call, null, $argsResult);
			$this->fail('The extension was not asked.');
		} catch (LogicException $e) {
			$this->assertSame($methodName, $e->getMessage());
			$this->assertSame($storage, $scope->getCurrentExpressionResultStorage());
		} finally {
			$scope->popExpressionResultStorage();
		}
	}

	/**
	 * @return iterable<string, array{non-empty-string, bool}>
	 */
	public static function dataReturnTypeAskedAfterWalk(): iterable
	{
		yield 'method call' => ['type', false];
		yield 'static method call' => ['typeStatic', true];
	}

	/**
	 * The extensions are asked with the results of the arguments in the current storage.
	 */
	public static function createException(string $message, CallLike $call, Scope $scope): LogicException
	{
		$storage = $scope instanceof MutatingScope ? $scope->getCurrentExpressionResultStorage() : null;
		if ($storage === null || $storage->findExpressionResult($call->getArgs()[0]->value) === null) {
			$message .= ' was asked without the results of the arguments';
		}

		return new LogicException($message);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [
			__DIR__ . '/throwing-extensions.neon',
		];
	}

}
