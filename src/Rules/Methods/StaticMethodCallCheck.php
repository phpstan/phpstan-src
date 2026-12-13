<?php declare(strict_types = 1);

namespace PHPStan\Rules\Methods;

use DOMDocument;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\NullsafeOperatorHelper;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Internal\SprintfHelper;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\Dummy\DummyMethodReflection;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\Native\NativeMethodReflection;
use PHPStan\Reflection\Php\PhpMethodReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\ClassNameCheck;
use PHPStan\Rules\ClassNameNodePair;
use PHPStan\Rules\ClassNameUsageLocation;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\InaccessibleClassMemberFinder;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\ShouldNotHappenException;
use PHPStan\TrinaryLogic;
use PHPStan\Type\ErrorType;
use PHPStan\Type\Generic\GenericClassStringType;
use PHPStan\Type\StaticType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\VerbosityLevel;
use function array_merge;
use function in_array;
use function sprintf;
use function strtolower;

#[AutowiredService]
final class StaticMethodCallCheck
{

	public function __construct(
		private ReflectionProvider $reflectionProvider,
		private RuleLevelHelper $ruleLevelHelper,
		private ClassNameCheck $classCheck,
		#[AutowiredParameter]
		private bool $checkFunctionNameCase,
		#[AutowiredParameter(ref: '%tips.discoveringSymbols%')]
		private bool $discoveringSymbolsTip,
		#[AutowiredParameter]
		private bool $reportMagicMethods,
	)
	{
	}

	/**
	 * @param Name|Expr $class
	 * @return array{list<IdentifierRuleError>, ExtendedMethodReflection|null}
	 */
	public function check(
		Scope $scope,
		string $methodName,
		$class,
		Identifier|Expr $astName,
	): array
	{
		$errors = [];
		$isAbstract = false;
		$calledClassReflection = null;
		if ($class instanceof Name) {
			$classStringType = $scope->getType(new Expr\ClassConstFetch($class, 'class'));
			if ($classStringType->hasMethod($methodName)->yes()) {
				return [[], null];
			}

			$className = (string) $class;
			$lowercasedClassName = strtolower($className);
			if (in_array($lowercasedClassName, ['self', 'static'], true)) {
				if (!$scope->isInClass()) {
					return [
						[
							RuleErrorBuilder::message(sprintf(
								'Calling %s::%s() outside of class scope.',
								$className,
								$methodName,
							))
								->line($astName->getStartLine())
								->identifier(sprintf('outOfClass.%s', $lowercasedClassName))->build(),
						],
						null,
					];
				}
				$classType = $scope->resolveTypeByName($class);
			} elseif ($lowercasedClassName === 'parent') {
				if (!$scope->isInClass()) {
					return [
						[
							RuleErrorBuilder::message(sprintf(
								'Calling %s::%s() outside of class scope.',
								$className,
								$methodName,
							))
								->line($astName->getStartLine())
								->identifier(sprintf('outOfClass.parent'))
								->build(),
						],
						null,
					];
				}
				$currentClassReflection = $scope->getClassReflection();
				if ($currentClassReflection->getParentClass() === null) {
					return [
						[
							RuleErrorBuilder::message(sprintf(
								'%s::%s() calls parent::%s() but %s does not extend any class.',
								$scope->getClassReflection()->getDisplayName(),
								$scope->getFunctionName(),
								$methodName,
								$scope->getClassReflection()->getDisplayName(),
							))
								->line($astName->getStartLine())
								->identifier('class.noParent')
								->build(),
						],
						null,
					];
				}

				if ($scope->getFunctionName() === null) {
					throw new ShouldNotHappenException();
				}

				$classType = $scope->resolveTypeByName($class);
			} else {
				if (!$this->reflectionProvider->hasClass($className)) {
					if ($scope->isInClassExists($className)) {
						return [[], null];
					}

					$errorBuilder = RuleErrorBuilder::message(sprintf(
						'Call to static method %s() on an unknown class %s.',
						$methodName,
						$className,
					))
						->line($astName->getStartLine())
						->identifier('class.notFound');

					if ($this->discoveringSymbolsTip) {
						$errorBuilder->discoveringSymbolsTip();
					}

					return [
						[
							$errorBuilder->build(),
						],
						null,
					];
				}

				$locationData = [];
				$locationClassReflection = $this->reflectionProvider->getClass($className);
				$calledClassReflection = $locationClassReflection;
				if ($locationClassReflection->hasMethod($methodName)) {
					$locationData['method'] = $locationClassReflection->getMethod($methodName, $scope);
				}

				$errors = $this->classCheck->checkClassNames(
					$scope,
					[new ClassNameNodePair($className, $class)],
					ClassNameUsageLocation::from(ClassNameUsageLocation::STATIC_METHOD_CALL, $locationData),
				);

				$classType = $scope->resolveTypeByName($class);
			}

			$classReflection = $classType->getClassReflection();
			if ($classReflection !== null && $classReflection->hasNativeMethod($methodName) && $lowercasedClassName !== 'static') {
				$nativeMethodReflection = $classReflection->getNativeMethod($methodName);
				if ($nativeMethodReflection instanceof PhpMethodReflection || $nativeMethodReflection instanceof NativeMethodReflection) {
					$isAbstract = $nativeMethodReflection->isAbstract();
					if ($isAbstract instanceof TrinaryLogic) {
						$isAbstract = $isAbstract->yes();
					}
				}
			}
		} else {
			$classTypeResult = $this->ruleLevelHelper->findTypeToCheck(
				$scope,
				NullsafeOperatorHelper::getNullsafeShortcircuitedExprRespectingScope($scope, $class),
				sprintf('Call to static method %s() on an unknown class %%s.', SprintfHelper::escapeFormatString($methodName)),
				static function (Type $type) use ($methodName): bool {
					if ($type->isString()->yes()) {
						$type = $type->getObjectTypeOrClassStringObjectType();
					}
					return $type->canCallMethods()->yes() && $type->hasMethod($methodName)->yes();
				},
			);
			$classType = $classTypeResult->getType();
			if ($classType instanceof ErrorType) {
				return [$classTypeResult->getUnknownClassErrors(), null];
			}
		}

		if ($classType instanceof GenericClassStringType) {
			$classType = $classType->getGenericType();
			if (!$classType->isObject()->yes()) {
				return [[], null];
			}
		} elseif ($classType->isString()->yes()) {
			foreach ($classType->getConstantStrings() as $constantString) {
				if (!$this->reflectionProvider->hasClass($constantString->getValue())) {
					continue;
				}

				$stringClassReflection = $this->reflectionProvider->getClass($constantString->getValue());
				if (!$stringClassReflection->hasMethod($methodName)) {
					continue;
				}

				$errors = array_merge($errors, $this->checkCallOnAbstractClass(
					$stringClassReflection,
					$stringClassReflection->getMethod($methodName, $scope),
					$astName,
				));
			}

			$classType = $classType->getObjectTypeOrClassStringObjectType();
			if (!$classType->isObject()->yes() || $classType->getObjectClassNames() === []) {
				return [$errors, null];
			}
		}

		$typeForDescribe = $classType;
		if ($classType instanceof StaticType) {
			$typeForDescribe = $classType->getStaticObjectType();
		}
		$classType = TypeCombinator::remove($classType, new StringType());

		if (!$classType->canCallMethods()->yes()) {
			return [
				array_merge($errors, [
					RuleErrorBuilder::message(sprintf(
						'Cannot call static method %s() on %s.',
						$methodName,
						$typeForDescribe->describe(VerbosityLevel::typeOnly()),
					))
						->line($astName->getStartLine())
						->identifier('staticMethod.nonObject')
						->build(),
				]),
				null,
			];
		}

		if (!$classType->hasMethod($methodName)->yes()) {
			if (!$this->reportMagicMethods) {
				foreach ($classType->getObjectClassNames() as $className) {
					if (!$this->reflectionProvider->hasClass($className)) {
						continue;
					}

					$classReflection = $this->reflectionProvider->getClass($className);
					if ($classReflection->hasNativeMethod('__callStatic')) {
						return [[], null];
					}
				}
			}

			return [
				array_merge($errors, [
					RuleErrorBuilder::message(sprintf(
						'Call to an undefined static method %s::%s().',
						$typeForDescribe->describe(VerbosityLevel::typeOnly()),
						$methodName,
					))
						->line($astName->getStartLine())
						->identifier('staticMethod.notFound')
						->build(),
				]),
				null,
			];
		}

		$method = $classType->getMethod($methodName, $scope);
		$instanceMethod = $this->findDeclaredInstanceMethod($classType, $methodName, $scope);
		if ($instanceMethod !== null) {
			$function = $scope->getFunction();

			$scopeIsInMethodClassOrSubClass = TrinaryLogic::createFromBoolean($scope->isInClass())->lazyAnd(
				$classType->getObjectClassNames(),
				static fn (string $objectClassName) => TrinaryLogic::createFromBoolean(
					$scope->isInClass()
					&& $scope->getClassReflection()->is($objectClassName),
				),
			);
			if (
				!$function instanceof MethodReflection
				|| $function->isStatic()
				|| $scopeIsInMethodClassOrSubClass->no()
			) {
				// per php-src docs, this method can be called statically, even if declared non-static
				if (strtolower($instanceMethod->getName()) === 'loadhtml' && $instanceMethod->getDeclaringClass()->getName() === DOMDocument::class) {
					return [[], null];
				}

				return [
					array_merge($errors, [
						RuleErrorBuilder::message(sprintf(
							'Static call to instance method %s::%s().',
							$instanceMethod->getDeclaringClass()->getDisplayName(),
							$instanceMethod->getName(),
						))
							->line($astName->getStartLine())
							->identifier('method.staticCall')
							->build(),
					]),
					$method,
				];
			}
		}

		if (!$scope->canCallMethod($method)) {
			$inaccessibleMethod = InaccessibleClassMemberFinder::findMethod($scope, $method);
			$errors = array_merge($errors, [
				RuleErrorBuilder::message(sprintf(
					'Call to %s %s %s() of class %s.',
					$inaccessibleMethod->isPrivate() ? 'private' : 'protected',
					$inaccessibleMethod->isStatic() ? 'static method' : 'method',
					$inaccessibleMethod->getName(),
					$inaccessibleMethod->getDeclaringClass()->getDisplayName(),
				))
					->line($astName->getStartLine())
					->identifier(sprintf('staticMethod.%s', $inaccessibleMethod->isPrivate() ? 'private' : 'protected'))
					->build(),
			]);
		}

		if ($isAbstract) {
			return [
				[
					RuleErrorBuilder::message(sprintf(
						'Cannot call abstract%s method %s::%s().',
						$method->isStatic() ? ' static' : '',
						$method->getDeclaringClass()->getDisplayName(),
						$method->getName(),
					))
						->line($astName->getStartLine())
						->identifier(sprintf(
							'%s.callToAbstract',
							$method->isStatic() ? 'staticMethod' : 'method',
						))->build(),
				],
				$method,
			];
		}

		if ($calledClassReflection !== null) {
			$errors = array_merge($errors, $this->checkCallOnAbstractClass($calledClassReflection, $method, $astName));
		}

		$lowercasedMethodName = SprintfHelper::escapeFormatString(sprintf(
			'%s %s',
			$method->isStatic() ? 'static method' : 'method',
			$method->getDeclaringClass()->getDisplayName() . '::' . $method->getName() . '()',
		));

		if (
			$this->checkFunctionNameCase
			&& $method->getName() !== $methodName
		) {
			$errors[] = RuleErrorBuilder::message(sprintf(
				'Call to %s with incorrect case: %s',
				$lowercasedMethodName,
				$methodName,
			))
				->line($astName->getStartLine())
				->identifier('staticMethod.nameCase')
				->build();
		}

		return [$errors, $method];
	}

	/**
	 * The instance method a member of $classType declares. method_exists() gives a member
	 * a placeholder method, which does not tell whether the method is static.
	 */
	private function findDeclaredInstanceMethod(Type $classType, string $methodName, Scope $scope): ?ExtendedMethodReflection
	{
		foreach (TypeUtils::flattenTypes($classType) as $memberType) {
			if (!$memberType->hasMethod($methodName)->yes()) {
				continue;
			}

			$prototype = $memberType->getUnresolvedMethodPrototype($methodName, $scope);
			if ($prototype->getNakedMethod() instanceof DummyMethodReflection) {
				continue;
			}

			$memberMethod = $prototype->getTransformedMethod();
			if (!$memberMethod->isStatic()) {
				return $memberMethod;
			}
		}

		return null;
	}

	/**
	 * @return list<IdentifierRuleError>
	 */
	private function checkCallOnAbstractClass(ClassReflection $calledClassReflection, ExtendedMethodReflection $method, Identifier|Expr $astName): array
	{
		if (!$calledClassReflection->isAbstract() || !$method->isStatic()) {
			return [];
		}

		$resolvedPhpDoc = $method->getResolvedPhpDoc();
		if ($resolvedPhpDoc === null || !$resolvedPhpDoc->isCallOnConcreteClass()) {
			return [];
		}

		return [
			RuleErrorBuilder::message(sprintf(
				'Call to static method %s::%s() on abstract class %s.',
				$method->getDeclaringClass()->getDisplayName(),
				$method->getName(),
				$calledClassReflection->getDisplayName(),
			))
				->line($astName->getStartLine())
				->identifier('staticMethod.callOnAbstractClass')
				->tip('The method is tagged @phpstan-call-on-concrete-class. Call it on a concrete subclass.')
				->build(),
		];
	}

}
