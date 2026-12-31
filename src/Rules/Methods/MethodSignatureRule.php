<?php declare(strict_types = 1);

namespace PHPStan\Rules\Methods;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Node\InClassMethodNode;
use PHPStan\PhpDoc\InheritedPhpDocParameterMapping;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedParameterReflection;
use PHPStan\Reflection\ExtendedParametersAcceptor;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\PhpDoc\OverridingAssertsCheck;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleError;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\TrinaryLogic;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\ArrayType;
use PHPStan\Type\Generic\GenericStaticType;
use PHPStan\Type\Generic\TemplateTypeHelper;
use PHPStan\Type\IntegerRangeType;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\MixedType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StaticType;
use PHPStan\Type\Type;
use PHPStan\Type\TypehintHelper;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\VerbosityLevel;
use function array_key_exists;
use function array_merge;
use function count;
use function min;
use function sprintf;
use function strtolower;

/**
 * @implements Rule<InClassMethodNode>
 */
// autoTag: false - not registered as a rule, checked as part of OverridingMethodRule
#[AutowiredService(autoTag: false)]
final class MethodSignatureRule implements Rule
{

	public function __construct(
		private ParentMethodHelper $parentMethodHelper,
		#[AutowiredParameter(ref: '%reportMaybesInMethodSignatures%')]
		private bool $reportMaybes,
		#[AutowiredParameter(ref: '%reportStaticMethodSignatures%')]
		private bool $reportStatic,
		#[AutowiredParameter(ref: '%featureToggles.reportMethodPurityOverride%')]
		private bool $reportMethodPurityOverride,
		private OverridingAssertsCheck $overridingAssertsCheck,
		#[AutowiredParameter(ref: '%featureToggles.checkAssertTagsCompatibility%')]
		private bool $checkAssertTagsCompatibility,
	)
	{
	}

	public function getNodeType(): string
	{
		return InClassMethodNode::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$method = $node->getMethodReflection();
		$methodName = $method->getName();
		if ($methodName === '__construct') {
			return [];
		}
		if (!$this->reportStatic && $method->isStatic()) {
			return [];
		}
		if ($method->isPrivate()) {
			return [];
		}
		$errors = [];
		$declaringClass = $method->getDeclaringClass();
		foreach ($this->parentMethodHelper->collectParentMethods($methodName, $method->getDeclaringClass()) as [$parentMethod, $parentMethodDeclaringClass]) {
			if ($this->reportMethodPurityOverride && $method->isPure()->no() && $parentMethod->isPure()->yes()) {
				$errors[] = RuleErrorBuilder::message(sprintf(
					'Impure method %s::%s() overrides pure method %s::%s().',
					$method->getDeclaringClass()->getDisplayName(),
					$method->getName(),
					$parentMethodDeclaringClass->getDisplayName(),
					$parentMethod->getName(),
				))->identifier('method.impure')->build();
			} elseif (
				$this->reportMethodPurityOverride
				&& $method->isPure()->no()
				&& count($parentMethod->getPureUnlessCallableIsImpureParameters()) > 0
			) {
				$errors[] = RuleErrorBuilder::message(sprintf(
					'Impure method %s::%s() overrides method %s::%s() marked @pure-unless-callable-is-impure.',
					$method->getDeclaringClass()->getDisplayName(),
					$method->getName(),
					$parentMethodDeclaringClass->getDisplayName(),
					$parentMethod->getName(),
				))->identifier('method.impureOverridePureUnlessCallable')->build();
			} elseif (
				$this->reportMethodPurityOverride
				&& $method->isPure()->no()
				&& count($parentMethod->getPureUnlessParameterPassedParameters()) > 0
			) {
				$errors[] = RuleErrorBuilder::message(sprintf(
					'Impure method %s::%s() overrides method %s::%s() marked @pure-unless-parameter-passed.',
					$method->getDeclaringClass()->getDisplayName(),
					$method->getName(),
					$parentMethodDeclaringClass->getDisplayName(),
					$parentMethod->getName(),
				))->identifier('method.impureOverridePureUnlessParameterPassed')->build();
			}

			$parentVariants = $parentMethod->getVariants();
			if (count($parentVariants) !== 1) {
				continue;
			}
			$parentVariant = $parentVariants[0];
			if ($this->checkAssertTagsCompatibility) {
				$parameterNameMapping = ['this' => 'this'];
				$parameterTypes = [];
				foreach ($parentVariant->getParameters() as $i => $parentParameter) {
					$parameterTypes[$parentParameter->getName()] = $parentParameter->getType();
					if (!isset($method->getParameters()[$i])) {
						continue;
					}
					$parameterNameMapping[$parentParameter->getName()] = $method->getParameters()[$i]->getName();
				}
				$errors = array_merge($errors, $this->overridingAssertsCheck->check(
					$method->getAsserts(),
					$method->getReturnType(),
					sprintf('method %s::%s()', $declaringClass->getDisplayName(), $method->getName()),
					$declaringClass,
					$parentMethod->getAsserts(),
					sprintf('method %s::%s()', $parentMethodDeclaringClass->getDisplayName(), $parentMethod->getName()),
					$parentMethodDeclaringClass,
					$parameterNameMapping,
					$parameterTypes,
					'it returns',
					'method.childAssertType',
				));
			}
			[$returnTypeCompatibility, $returnType, $parentReturnType] = $this->checkReturnTypeCompatibility($declaringClass, $method, $parentVariant);
			if ($returnTypeCompatibility->no() || (!$returnTypeCompatibility->yes() && $this->reportMaybes)) {
				$builder = RuleErrorBuilder::message(sprintf(
					'Return type (%s) of method %s::%s() should be %s with return type (%s) of method %s::%s()',
					$returnType->describe(VerbosityLevel::value()),
					$method->getDeclaringClass()->getDisplayName(),
					$method->getName(),
					$returnTypeCompatibility->no() ? 'compatible' : 'covariant',
					$parentReturnType->describe(VerbosityLevel::value()),
					$parentMethodDeclaringClass->getDisplayName(),
					$parentMethod->getName(),
				))->identifier('method.childReturnType');
				if (
					$parentMethod->getDeclaringClass()->getName() === Rule::class
					&& strtolower($methodName) === 'processnode'
				) {
					$ruleErrorType = new ObjectType(RuleError::class);
					$identifierRuleErrorType = new ObjectType(IdentifierRuleError::class);
					$listOfIdentifierRuleErrors = new IntersectionType([
						new ArrayType(IntegerRangeType::fromInterval(0, null), $identifierRuleErrorType),
						new AccessoryArrayListType(),
					]);
					if ($listOfIdentifierRuleErrors->isSuperTypeOf($parentReturnType)->yes()) {
						$returnValueType = $returnType->getIterableValueType();
						if (!$returnValueType->isString()->no()) {
							$builder->tip('Rules can no longer return plain strings. See: https://phpstan.org/blog/using-rule-error-builder');
						} elseif (
							$ruleErrorType->isSuperTypeOf($returnValueType)->yes()
							&& !$identifierRuleErrorType->isSuperTypeOf($returnValueType)->yes()
						) {
							$builder->tip('Errors are missing identifiers. See: https://phpstan.org/blog/using-rule-error-builder');
						} elseif (!$returnType->isList()->yes()) {
							$builder->tip('Return type must be a list. See: https://phpstan.org/blog/using-rule-error-builder');
						}
					}
				}
				$errors[] = $builder->build();
			}

			$methodParameters = $method->getParameters();
			$parentVariantParameters = $parentVariant->getParameters();
			$parameterResults = $this->checkParameterTypeCompatibility($declaringClass, $methodParameters, $parentVariantParameters);
			foreach ($parameterResults as $parameterIndex => [$parameterResult, $parameterType, $parentParameterType]) {
				if ($parameterResult->yes()) {
					continue;
				}
				if (!$parameterResult->no() && !$this->reportMaybes) {
					continue;
				}
				$parameter = $methodParameters[$parameterIndex];
				$parentParameter = $parentVariantParameters[$parameterIndex];
				$errors[] = RuleErrorBuilder::message(sprintf(
					'Parameter #%d $%s (%s) of method %s::%s() should be %s with parameter $%s (%s) of method %s::%s()',
					$parameterIndex + 1,
					$parameter->getName(),
					$parameterType->describe(VerbosityLevel::value()),
					$method->getDeclaringClass()->getDisplayName(),
					$method->getName(),
					$parameterResult->no() ? 'compatible' : 'contravariant',
					$parentParameter->getName(),
					$parentParameterType->describe(VerbosityLevel::value()),
					$parentMethodDeclaringClass->getDisplayName(),
					$parentMethod->getName(),
				))->identifier('method.childParameterType')->build();
			}
		}

		return $errors;
	}

	/**
	 * @return array{TrinaryLogic, Type, Type}
	 */
	private function checkReturnTypeCompatibility(
		ClassReflection $declaringClass,
		ExtendedParametersAcceptor $currentVariant,
		ExtendedParametersAcceptor $parentVariant,
	): array
	{
		$returnType = TypehintHelper::decideType(
			$currentVariant->getNativeReturnType(),
			TemplateTypeHelper::resolveToBounds($currentVariant->getPhpDocReturnType()),
		);
		$originalParentReturnType = TypehintHelper::decideType(
			$parentVariant->getNativeReturnType(),
			TemplateTypeHelper::resolveToBounds($parentVariant->getPhpDocReturnType()),
		);
		$parentReturnType = $this->transformStaticType($declaringClass, $originalParentReturnType);

		// Conditional return types refer to parameters by name; match them to the child's names by position
		$parameterNameMapping = [];
		$currentParameters = $currentVariant->getParameters();
		foreach ($parentVariant->getParameters() as $i => $parentParameter) {
			if (!array_key_exists($i, $currentParameters)) {
				continue;
			}
			$parameterNameMapping[$parentParameter->getName()] = $currentParameters[$i]->getName();
		}
		$parentReturnType = (new InheritedPhpDocParameterMapping($parameterNameMapping))->transformConditionalReturnTypeWithParameterNameMapping($parentReturnType);

		// Allow adding `void` return type hints when the parent defines no return type
		if ($returnType->isVoid()->yes() && $parentReturnType instanceof MixedType) {
			return [TrinaryLogic::createYes(), $returnType, $parentReturnType];
		}

		// We can return anything
		if ($parentReturnType->isVoid()->yes()) {
			return [TrinaryLogic::createYes(), $returnType, $parentReturnType];
		}

		return [$parentReturnType->isSuperTypeOf($this->transformStaticType($declaringClass, $returnType))->result, TypehintHelper::decideType(
			$currentVariant->getNativeReturnType(),
			$currentVariant->getPhpDocReturnType(),
		), $originalParentReturnType];
	}

	/**
	 * @param ExtendedParameterReflection[] $parameters
	 * @param ExtendedParameterReflection[] $parentParameters
	 * @return array<int, array{TrinaryLogic, Type, Type}>
	 */
	private function checkParameterTypeCompatibility(
		ClassReflection $declaringClass,
		array $parameters,
		array $parentParameters,
	): array
	{
		$parameterResults = [];

		$numberOfParameters = min(count($parameters), count($parentParameters));
		for ($i = 0; $i < $numberOfParameters; $i++) {
			$parameter = $parameters[$i];
			$parentParameter = $parentParameters[$i];

			$parameterType = TypehintHelper::decideType(
				$parameter->getNativeType(),
				TemplateTypeHelper::resolveToBounds($parameter->getPhpDocType()),
			);
			$originalParameterType = TypehintHelper::decideType(
				$parentParameter->getNativeType(),
				TemplateTypeHelper::resolveToBounds($parentParameter->getPhpDocType()),
			);
			$parentParameterType = $this->transformStaticType($declaringClass, $originalParameterType);

			$parameterResults[] = [$this->transformStaticType($declaringClass, $parameterType)->isSuperTypeOf($parentParameterType)->result, TypehintHelper::decideType(
				$parameter->getNativeType(),
				$parameter->getPhpDocType(),
			), $originalParameterType];
		}

		return $parameterResults;
	}

	private function transformStaticType(ClassReflection $declaringClass, Type $type): Type
	{
		return TypeTraverser::map($type, static function (Type $type, callable $traverse) use ($declaringClass): Type {
			if ($type instanceof GenericStaticType) {
				if ($declaringClass->isFinal()) {
					$changedType = $type->changeBaseClass($declaringClass)->getStaticObjectType();
				} else {
					$changedType = $type->changeBaseClass($declaringClass);
				}
				return $traverse($changedType);
			}

			if ($type instanceof StaticType) {
				if ($declaringClass->isFinal()) {
					$changedType = new ObjectType($declaringClass->getName());
				} else {
					$changedType = $type->changeBaseClass($declaringClass);
				}
				return $traverse($changedType);
			}

			return $traverse($type);
		});
	}

}
