<?php declare(strict_types = 1);

namespace PHPStan\Analyser\ExprHandler\Helper;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\ArgsResult;
use PHPStan\Analyser\ArgumentsNormalizer;
use PHPStan\Analyser\Generics\TemplateArgumentFrame;
use PHPStan\Analyser\MutatingScope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\DynamicReturnTypeExtensionRegistry;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function count;

#[AutowiredService]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../../turbo-ext/src/MethodCallReturnTypeHelper.cpp')]
final class MethodCallReturnTypeHelper
{

	public function __construct(
		private DynamicReturnTypeExtensionRegistry $dynamicReturnTypeExtensionRegistry,
		private DynamicReturnTypeStoragePrimer $storagePrimer,
	)
	{
	}

	public function methodCallReturnType(
		MutatingScope $scope,
		Type $typeWithMethod,
		string $methodName,
		MethodCall|Expr\StaticCall $methodCall,
		?ParametersAcceptor $preResolvedAcceptor = null,
		?ArgsResult $argsResult = null,
	): ?Type
	{
		$typeWithMethod = $scope->filterTypeWithMethod($typeWithMethod, $methodName);
		if ($typeWithMethod === null) {
			return null;
		}

		$methodReflection = $typeWithMethod->getMethod($methodName, $scope);
		$parametersAcceptor = $preResolvedAcceptor ?? ParametersAcceptorSelector::selectFromArgs(
			$scope,
			$methodCall->getArgs(),
			$methodReflection->getVariants(),
			$methodReflection->getNamedArgumentsVariants(),
		);
		if ($methodCall instanceof MethodCall) {
			$normalizedMethodCall = ArgumentsNormalizer::reorderMethodArguments($parametersAcceptor, $methodCall);
		} else {
			$normalizedMethodCall = ArgumentsNormalizer::reorderStaticCallArguments($parametersAcceptor, $methodCall);
		}
		if ($normalizedMethodCall === null) {
			return TemplateArgumentFrame::returnTypeOfCall($parametersAcceptor, $scope, $methodCall);
		}

		// re-expose the already-processed arguments so an extension's
		// Scope::getType($arg->value) reads the stored result instead of re-walking
		// the argument on demand (the call's argument storage frame is no longer
		// current when the return type is asked lazily) - once there is an
		// extension to ask, for most calls there is none
		$popPrimedStorage = null;
		try {
			$resolvedTypes = [];
			$allClassNames = $typeWithMethod->getObjectClassNames();
			$handledClassNames = [];
			foreach ($allClassNames as $className) {
				if ($normalizedMethodCall instanceof MethodCall) {
					foreach ($this->dynamicReturnTypeExtensionRegistry->getDynamicMethodReturnTypeExtensionsForClass($className) as $dynamicMethodReturnTypeExtension) {
						if (!$dynamicMethodReturnTypeExtension->isMethodSupported($methodReflection)) {
							continue;
						}

						$popPrimedStorage ??= $this->storagePrimer->pushPrimedStorage($scope, $argsResult);
						$resolvedType = $dynamicMethodReturnTypeExtension->getTypeFromMethodCall($methodReflection, $normalizedMethodCall, $scope);
						if ($resolvedType === null) {
							continue;
						}

						$resolvedTypes[] = $resolvedType;
						$handledClassNames[] = $className;
					}
				} else {
					foreach ($this->dynamicReturnTypeExtensionRegistry->getDynamicStaticMethodReturnTypeExtensionsForClass($className) as $dynamicStaticMethodReturnTypeExtension) {
						if (!$dynamicStaticMethodReturnTypeExtension->isStaticMethodSupported($methodReflection)) {
							continue;
						}

						$popPrimedStorage ??= $this->storagePrimer->pushPrimedStorage($scope, $argsResult);
						$resolvedType = $dynamicStaticMethodReturnTypeExtension->getTypeFromStaticMethodCall(
							$methodReflection,
							$normalizedMethodCall,
							$scope,
						);
						if ($resolvedType === null) {
							continue;
						}

						$resolvedTypes[] = $resolvedType;
						$handledClassNames[] = $className;
					}
				}
			}

			if (count($resolvedTypes) > 0) {
				if (count($allClassNames) !== count($handledClassNames)) {
					$remainingType = $typeWithMethod;
					foreach ($handledClassNames as $handledClassName) {
						$remainingType = TypeCombinator::remove($remainingType, new ObjectType($handledClassName));
					}
					if ($remainingType->hasMethod($methodName)->yes()) {
						$remainingMethod = $remainingType->getMethod($methodName, $scope);
						$remainingParametersAcceptor = ParametersAcceptorSelector::selectFromArgs(
							$scope,
							$methodCall->getArgs(),
							$remainingMethod->getVariants(),
							$remainingMethod->getNamedArgumentsVariants(),
						);
						$resolvedTypes[] = TemplateArgumentFrame::returnTypeOfCall($remainingParametersAcceptor, $scope, $methodCall);
					}
				}

				return TypeCombinator::union(...$resolvedTypes);
			}
		} finally {
			if ($popPrimedStorage !== null) {
				$popPrimedStorage();
			}
		}

		return TemplateArgumentFrame::returnTypeOfCall($parametersAcceptor, $scope, $methodCall);
	}

}
