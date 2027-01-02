<?php declare(strict_types = 1);

namespace PHPStan\Rules\Methods;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name\FullyQualified;
use PHPStan\Analyser\NullsafeOperatorHelper;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Internal\SprintfHelper;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\InaccessibleClassMemberFinder;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Type\ErrorType;
use PHPStan\Type\StaticType;
use PHPStan\Type\Type;
use PHPStan\Type\VerbosityLevel;
use function count;
use function sprintf;
use function strtolower;

#[AutowiredService]
final class MethodCallCheck
{

	public function __construct(
		private ReflectionProvider $reflectionProvider,
		private RuleLevelHelper $ruleLevelHelper,
		#[AutowiredParameter]
		private bool $checkFunctionNameCase,
		#[AutowiredParameter]
		private bool $reportMagicMethods,
		#[AutowiredParameter(ref: '%featureToggles.checkUnionReceiverMembers%')]
		private bool $checkUnionReceiverMembers,
	)
	{
	}

	/**
	 * @return array{list<IdentifierRuleError>, ExtendedMethodReflection|null}
	 */
	public function check(
		Scope $scope,
		string $methodName,
		Expr $var,
		Identifier|Expr $astName,
	): array
	{
		$typeResult = $this->ruleLevelHelper->findTypeToCheck(
			$scope,
			NullsafeOperatorHelper::getNullsafeShortcircuitedExprRespectingScope($scope, $var),
			sprintf('Call to method %s() on an unknown class %%s.', SprintfHelper::escapeFormatString($methodName)),
			static fn (Type $type): bool => $type->canCallMethods()->yes() && $type->hasMethod($methodName)->yes(),
		);

		$type = $typeResult->getType();
		if ($type instanceof ErrorType) {
			return [$typeResult->getUnknownClassErrors(), null];
		}

		$typeForDescribe = $type;
		if ($type instanceof StaticType) {
			$typeForDescribe = $type->getStaticObjectType();
		}
		if (!$type->canCallMethods()->yes() || $type->isClassString()->yes()) {
			return [
				[
					RuleErrorBuilder::message(sprintf(
						'Cannot call method %s() on %s.',
						$methodName,
						$typeForDescribe->describe(VerbosityLevel::typeOnly()),
					))
						->line($astName->getStartLine())
						->identifier('method.nonObject')
						->build(),
				],
				null,
			];
		}

		if (!$type->hasMethod($methodName)->yes()) {
			$directClassNames = $typeResult->getReferencedClasses();
			if (!$this->reportMagicMethods) {
				foreach ($directClassNames as $className) {
					if (!$this->reflectionProvider->hasClass($className)) {
						continue;
					}

					$classReflection = $this->reflectionProvider->getClass($className);
					if ($classReflection->hasNativeMethod('__call')) {
						return [[], null];
					}
				}
			}

			if (count($directClassNames) === 1) {
				$referencedClass = $directClassNames[0];
				$methodClassReflection = $this->reflectionProvider->getClass($referencedClass);
				$parentClassReflection = $methodClassReflection->getParentClass();
				while ($parentClassReflection !== null) {
					if ($parentClassReflection->hasMethod($methodName)) {
						$methodReflection = $parentClassReflection->getMethod($methodName, $scope);
						return [
							[
								RuleErrorBuilder::message(sprintf(
									'Call to private method %s() of parent class %s.',
									$methodReflection->getName(),
									$parentClassReflection->getDisplayName(),
								))
									->line($astName->getStartLine())
									->identifier('method.private')
									->build(),
							],
							$methodReflection,
						];
					}

					$parentClassReflection = $parentClassReflection->getParentClass();
				}
			}

			if ($astName instanceof Expr) {
				$methodExistsExpr = new Expr\FuncCall(new FullyQualified('method_exists'), [
					new Arg($var),
					new Arg($astName),
				]);

				if ($scope->getType($methodExistsExpr)->isTrue()->yes()) {
					return [[], null];
				}
			}

			return [
				[
					RuleErrorBuilder::message(sprintf(
						'Call to an undefined method %s::%s().',
						$typeForDescribe->describe(VerbosityLevel::typeOnly()),
						$methodName,
					))
						->line($astName->getStartLine())
						->identifier('method.notFound')
						->build(),
				],
				null,
			];
		}

		$methodReflection = $type->getMethod($methodName, $scope);
		$declaringClass = $methodReflection->getDeclaringClass();
		$messagesMethodName = SprintfHelper::escapeFormatString($declaringClass->getDisplayName() . '::' . $methodReflection->getName() . '()');
		$errors = [];
		if (!$scope->canCallMethod($methodReflection)) {
			$inaccessibleMethod = $this->checkUnionReceiverMembers ? InaccessibleClassMemberFinder::findMethod($scope, $methodReflection) : $methodReflection;
			$errors[] = RuleErrorBuilder::message(sprintf(
				'Call to %s method %s() of class %s.',
				$inaccessibleMethod->isPrivate() ? 'private' : 'protected',
				$inaccessibleMethod->getName(),
				$inaccessibleMethod->getDeclaringClass()->getDisplayName(),
			))
				->line($astName->getStartLine())
				->identifier(sprintf('method.%s', $inaccessibleMethod->isPrivate() ? 'private' : 'protected'))
				->build();
		}

		if (
			$this->checkFunctionNameCase
			&& strtolower($methodReflection->getName()) === strtolower($methodName)
			&& $methodReflection->getName() !== $methodName
		) {
			$errorBuilder = RuleErrorBuilder::message(
				sprintf('Call to method %s with incorrect case: %s', $messagesMethodName, $methodName),
			)
				->line($astName->getStartLine())
				->identifier('method.nameCase');

			$correctName = $methodReflection->getName();
			// in a trait, the case can differ between the classes using it; an inaccessible method can be handled by __call()
			if ($astName instanceof Identifier && $correctName !== '' && !$scope->isInTrait() && $scope->canCallMethod($methodReflection)) {
				$errorBuilder->fixNode($astName, static fn () => new Identifier($correctName));
			}

			$errors[] = $errorBuilder->build();
		}

		return [$errors, $methodReflection];
	}

}
