<?php declare(strict_types = 1);

namespace PHPStan\Rules\TooWideTypehints;

use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Node\ClassPropertyNode;
use PHPStan\Node\FunctionReturnStatementsNode;
use PHPStan\Node\MethodReturnStatementsNode;
use PHPStan\Node\Property\PropertyAssign;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedParametersAcceptor;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Properties\PropertyReflectionFinder;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NullType;
use PHPStan\Type\SimultaneousTypeTraverser;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypehintHelper;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\UnionType;
use PHPStan\Type\VerbosityLevel;
use PHPStan\Type\VoidType;
use function array_keys;
use function array_unique;
use function array_values;
use function count;
use function in_array;
use function lcfirst;
use function sprintf;
use function strtolower;

/**
 * @phpstan-import-type Plan from TooWideReturnTypeFixer
 * @phpstan-type MemberError array{string, 'return.tooWideBool'|'return.unusedType'|'paramOut.tooWideBool'|'paramOut.unusedType'|'parameterByRef.tooWideBool'|'parameterByRef.unusedType'|'throws.unusedType', string|null}
 */
#[AutowiredService]
final class TooWideTypeCheck
{

	public function __construct(
		private PropertyReflectionFinder $propertyReflectionFinder,
		#[AutowiredParameter(ref: '%featureToggles.reportTooWideBool%')]
		private bool $reportTooWideBool,
		#[AutowiredParameter(ref: '%featureToggles.reportNestedTooWideType%')]
		private bool $reportNestedTooWideType,
		private ?TooWideReturnTypeFixer $returnTypeFixer = null,
	)
	{
	}

	/**
	 * @param PropertyAssign[] $propertyAssigns
	 * @return list<IdentifierRuleError>
	 */
	public function checkProperty(
		ClassPropertyNode $node,
		ClassReflection $declaringClass,
		array $propertyAssigns,
		Type $nativePropertyType,
		Type $phpDocPropertyType,
		string $propertyDescription,
		Scope $scope,
	): array
	{
		$errors = [];

		$assignedTypes = [];
		foreach ($propertyAssigns as $assign) {
			$assignNode = $assign->getAssign();
			$assignPropertyReflections = $this->propertyReflectionFinder->findPropertyReflectionsFromNode($assignNode->getPropertyFetch(), $assign->getScope());
			if (count($assignPropertyReflections) === 0) {
				return [];
			}
			foreach ($assignPropertyReflections as $assignPropertyReflection) {
				if ($node->getName() !== $assignPropertyReflection->getName()) {
					continue;
				}
				if ($declaringClass->getName() !== $assignPropertyReflection->getDeclaringClass()->getName()) {
					continue;
				}

				$assignedTypes[] = $assignPropertyReflection->getScope()->getType($assignNode->getAssignedExpr());
			}
		}

		if ($node->getDefault() !== null) {
			$assignedTypes[] = $scope->getType($node->getDefault());
		}

		if ($node->getNativeType() === null && $node->getDefault() === null) {
			$assignedTypes[] = new NullType();
		}

		if (count($assignedTypes) === 0) {
			return [];
		}

		$assignedType = TypeCombinator::union(...$assignedTypes);

		$unionMessagePattern = '%s (%s) is never assigned %%s so it can be removed from the property type.';
		$boolMessagePattern = '%s (%s) is never assigned %%s so the property type can be changed to %%s.';

		if (!$phpDocPropertyType instanceof MixedType || $phpDocPropertyType->isExplicitMixed()) {
			$phpDocPropertyType = TypeUtils::resolveLateResolvableTypes(TypehintHelper::decideType($nativePropertyType, $phpDocPropertyType));
			$narrowedPhpDocType = $this->narrowType($phpDocPropertyType, $assignedType, $scope, false, false);
			if (!$narrowedPhpDocType->equals($phpDocPropertyType)) {
				$phpDocPropertyTypeDescription = $phpDocPropertyType->describe(VerbosityLevel::getRecommendedLevelByType($phpDocPropertyType));
				return $this->createErrors(
					$narrowedPhpDocType,
					$phpDocPropertyType,
					sprintf($unionMessagePattern, $propertyDescription, $phpDocPropertyTypeDescription),
					sprintf($boolMessagePattern, $propertyDescription, $phpDocPropertyTypeDescription),
					$node->getStartLine(),
					'property',
					null,
				);
			}

			if (!$this->reportNestedTooWideType) {
				return [];
			}

			$narrowedPhpDocType = SimultaneousTypeTraverser::map($phpDocPropertyType, $assignedType, function (Type $declaredType, Type $actualType, callable $traverse) use ($scope) {
				$narrowed = $this->narrowType($declaredType, $actualType, $scope, false, false);
				if (!$narrowed->equals($declaredType)) {
					return $narrowed;
				}
				return $traverse($declaredType, $actualType);
			});
			if ($narrowedPhpDocType->equals($phpDocPropertyType)) {
				return [];
			}

			return [
				RuleErrorBuilder::message(sprintf(
					'Type %s of %s can be narrowed to %s.',
					$phpDocPropertyType->describe(VerbosityLevel::getRecommendedLevelByType($phpDocPropertyType)),
					lcfirst($propertyDescription),
					$narrowedPhpDocType->describe(VerbosityLevel::getRecommendedLevelByType($narrowedPhpDocType)),
				))->identifier('property.nestedUnusedType')
					->line($node->getStartLine())
					->acceptsReasonsTip($narrowedPhpDocType->accepts($phpDocPropertyType, true)->reasons)
					->build(),
			];
		}

		$narrowedNativeType = $this->narrowType($nativePropertyType, $assignedType, $scope, false, true);
		if (!$narrowedNativeType->equals($nativePropertyType)) {
			$propertyTypeDescription = $nativePropertyType->describe(VerbosityLevel::getRecommendedLevelByType($nativePropertyType));
			return $this->createErrors(
				$narrowedNativeType,
				$nativePropertyType,
				sprintf($unionMessagePattern, $propertyDescription, $propertyTypeDescription),
				sprintf($boolMessagePattern, $propertyDescription, $propertyTypeDescription),
				$node->getStartLine(),
				'property',
				null,
			);
		}

		return $errors;
	}

	/**
	 * @return list<IdentifierRuleError>
	 */
	public function checkFunctionReturnType(
		MethodReturnStatementsNode|FunctionReturnStatementsNode $node,
		Type $nativeFunctionReturnType,
		Type $phpDocFunctionReturnType,
		string $functionDescription,
		bool $checkDescendantClass,
		Scope $scope,
	): array
	{
		$returnType = $this->getReturnedType($node);
		if (
			$returnType === null
			|| $this->keepsWholeReturnType($node, $nativeFunctionReturnType, $phpDocFunctionReturnType, $returnType, $checkDescendantClass)
		) {
			return [];
		}

		[$unionMessagePattern, $boolMessagePattern] = $this->getReturnTypeMessagePatterns($functionDescription);

		if (!$phpDocFunctionReturnType instanceof MixedType || $phpDocFunctionReturnType->isExplicitMixed()) {
			$phpDocFunctionReturnType = TypeUtils::resolveLateResolvableTypes(TypehintHelper::decideType($nativeFunctionReturnType, $phpDocFunctionReturnType));

			$narrowedPhpDocType = $this->narrowType($phpDocFunctionReturnType, $returnType, $scope, false, false);
			if (!$narrowedPhpDocType->equals($phpDocFunctionReturnType)) {
				return $this->createErrors(
					$narrowedPhpDocType,
					$phpDocFunctionReturnType,
					$unionMessagePattern,
					$boolMessagePattern,
					$node->getStartLine(),
					'return',
					null,
					$this->createReturnTypeFix($node, $nativeFunctionReturnType, $phpDocFunctionReturnType, $returnType, $scope),
				);
			}

			if (!$this->reportNestedTooWideType) {
				return [];
			}

			$narrowedPhpDocType = SimultaneousTypeTraverser::map($phpDocFunctionReturnType, $returnType, function (Type $declaredType, Type $actualReturnType, callable $traverse) use ($scope, $checkDescendantClass) {
				$narrowed = $this->narrowType($declaredType, $actualReturnType, $scope, $checkDescendantClass, false);
				if (!$narrowed->equals($declaredType)) {
					return $narrowed;
				}
				return $traverse($declaredType, $actualReturnType);
			});
			if ($narrowedPhpDocType->equals($phpDocFunctionReturnType)) {
				return [];
			}

			return [
				RuleErrorBuilder::message(sprintf(
					'Return type %s of %s can be narrowed to %s.',
					$phpDocFunctionReturnType->describe(VerbosityLevel::getRecommendedLevelByType($phpDocFunctionReturnType)),
					lcfirst($functionDescription),
					$narrowedPhpDocType->describe(VerbosityLevel::getRecommendedLevelByType($narrowedPhpDocType)),
				))->identifier('return.nestedUnusedType')
					->line($node->getStartLine())
					->acceptsReasonsTip($narrowedPhpDocType->accepts($phpDocFunctionReturnType, true)->reasons)
					->build(),
			];
		}

		$narrowedNativeType = $this->narrowType($nativeFunctionReturnType, $returnType, $scope, false, true);
		if (!$narrowedNativeType->equals($nativeFunctionReturnType)) {
			return $this->createErrors(
				$narrowedNativeType,
				$nativeFunctionReturnType,
				$unionMessagePattern,
				$boolMessagePattern,
				$node->getStartLine(),
				'return',
				null,
				$this->createReturnTypeFix($node, $nativeFunctionReturnType, $phpDocFunctionReturnType, $returnType, $scope),
			);
		}

		return [];
	}

	public function isReturnTypeFixEnabled(): bool
	{
		return $this->returnTypeFixer !== null && $this->returnTypeFixer->isEnabled();
	}

	/**
	 * The plan of the fix of the too-wide return type of the function, see TooWideReturnTypeFixer.
	 * The native type of a method that can be overridden is not narrowed before PHP 7.4, the overriding methods
	 * have to declare the same one. Null when the fix is not enabled or the function cannot be fixed.
	 *
	 * @return Plan|null
	 */
	public function createReturnTypeFixPlan(
		MethodReturnStatementsNode|FunctionReturnStatementsNode $node,
		Type $nativeFunctionReturnType,
		Type $phpDocFunctionReturnType,
		bool $overridable,
		Scope $scope,
	): ?array
	{
		if ($this->returnTypeFixer === null || !$this->returnTypeFixer->isEnabled()) {
			return null;
		}

		[$declaredType, $native] = $this->getCheckedType($nativeFunctionReturnType, $phpDocFunctionReturnType);
		$members = $this->getRemovableMembers($declaredType, $scope, $native);
		if ($members === null) {
			return null;
		}

		$returnType = $this->getReturnedType($node);
		if ($returnType !== null) {
			$returnedNull = !(new VoidType())->isSuperTypeOf($returnType)->no();
			$returnType = TypeCombinator::remove($returnType, new VoidType());
			if ($returnedNull) {
				$returnType = TypeCombinator::addNull($returnType);
			}
			// when the declared type accepts a returned value only by coercion, like int by float, or does not accept it at all,
			// it is not known which member the value belongs to and removing members could break the function
			$functionReturnType = TypeUtils::resolveLateResolvableTypes(TypehintHelper::decideType($nativeFunctionReturnType, $phpDocFunctionReturnType));
			if (!$functionReturnType->isSuperTypeOf($returnType)->yes()) {
				return null;
			}
		}

		if ($node instanceof MethodReturnStatementsNode) {
			$functionNode = $node->getClassMethod();
			$classReflection = $node->getClassReflection();
			$functionName = $functionNode->name->toString();
			if ($returnType !== null && !$this->returnTypeFixer->isCompatibleWithParentMethods($classReflection, $functionName, $returnType)) {
				return null;
			}
		} else {
			$functionNode = $node->getFunction();
			$classReflection = null;
			$functionName = $node->getFunctionReflection()->getName();
		}

		$narrowsNative = $this->returnTypeFixer->canNarrowNativeReturnType($classReflection, $functionName)
			&& (!$overridable || $this->returnTypeFixer->supportsReturnCovariance());

		return $this->returnTypeFixer->createPlan(
			$functionNode,
			$members,
			!$native,
			$narrowsNative,
			$classReflection,
			$scope->getFile(),
			$functionName,
		);
	}

	/**
	 * Fixes the return type of a function or a method that cannot be overridden, by keeping the returned members.
	 *
	 * @return array{ClassMethod|Function_, callable(ClassMethod|Function_): (ClassMethod|Function_)}|null
	 */
	private function createReturnTypeFix(
		MethodReturnStatementsNode|FunctionReturnStatementsNode $node,
		Type $nativeFunctionReturnType,
		Type $phpDocFunctionReturnType,
		Type $returnType,
		Scope $scope,
	): ?array
	{
		if ($this->returnTypeFixer === null) {
			return null;
		}

		// the fix of a method that can be overridden is coordinated with the methods overriding it, see TooWideTypeInOverridableMemberRule
		if (
			$node instanceof MethodReturnStatementsNode
			&& !$node->getMethodReflection()->isPrivate()
			&& !$node->getClassReflection()->isFinal()
			&& !$node->getMethodReflection()->isFinal()->yes()
		) {
			return null;
		}

		$plan = $this->createReturnTypeFixPlan($node, $nativeFunctionReturnType, $phpDocFunctionReturnType, false, $scope);
		if ($plan === null) {
			return null;
		}

		[$declaredType, $native] = $this->getCheckedType($nativeFunctionReturnType, $phpDocFunctionReturnType);
		$members = $this->getRemovableMembers($declaredType, $scope, $native);
		if ($members === null) {
			return null;
		}

		$usedMembers = $this->getUsedMembers($declaredType, $members, $returnType, false);
		$fix = $this->returnTypeFixer->createFix($plan, $usedMembers, $this->getNativelyUsedMembers($node, $declaredType, $members, $usedMembers));
		if ($fix === null) {
			return null;
		}

		return [$node instanceof MethodReturnStatementsNode ? $node->getClassMethod() : $node->getFunction(), $fix];
	}

	/**
	 * The members of the return type of a method that can be overridden, which TooWideTypeInOverridableMemberRule
	 * reports when neither the method nor the methods overriding it return them: the members the method returns
	 * itself and the error for each member. Null when the method has nothing to report.
	 *
	 * @return array{list<int>, list<MemberError>}|null
	 */
	public function createOverridableReturnTypeErrors(
		MethodReturnStatementsNode $node,
		ExtendedParametersAcceptor $methodVariant,
		string $functionDescription,
		bool $checkDescendantClass,
		Scope $scope,
		?bool $usedMembersCheckDescendantClass = null,
	): ?array
	{
		$returnType = $this->getReturnedType($node);
		if (
			$returnType === null
			|| $this->keepsWholeReturnType($node, $methodVariant->getNativeReturnType(), $methodVariant->getPhpDocReturnType(), $returnType, $checkDescendantClass)
		) {
			return null;
		}

		[$declaredType, $native] = $this->getCheckedReturnType($methodVariant);
		$members = $this->getRemovableMembers($declaredType, $scope, $native);
		if ($members === null) {
			return null;
		}

		[$unionMessagePattern, $boolMessagePattern] = $this->getReturnTypeMessagePatterns($functionDescription);

		return [
			$this->getUsedMembers($declaredType, $members, $returnType, $usedMembersCheckDescendantClass ?? $checkDescendantClass),
			$this->createMemberErrors($declaredType, $members, $unionMessagePattern, $boolMessagePattern, 'return', null),
		];
	}

	/**
	 * The members of the return type of an overridden method, as createOverridableReturnTypeErrors() lists them,
	 * that the overriding method returns. All of them when it is not known what it returns,
	 * null when no member of the return type can be reported.
	 *
	 * @return list<int>|null
	 */
	public function getUsedOverriddenReturnTypeMembers(
		MethodReturnStatementsNode $node,
		ExtendedParametersAcceptor $overriddenMethodVariant,
		Scope $scope,
	): ?array
	{
		[$declaredType, $native] = $this->getCheckedReturnType($overriddenMethodVariant);
		$members = $this->getRemovableMembers($declaredType, $scope, $native);
		if ($members === null) {
			return null;
		}

		$returnType = $this->getReturnedType($node);
		if ($returnType === null) {
			return array_keys($members);
		}

		return $this->getUsedMembers($declaredType, $members, $returnType, false);
	}

	/**
	 * The members of the return type of an overridden method, as createOverridableReturnTypeErrors() lists them,
	 * that the declared return types of the overriding method overlap: the PHPDoc one and the native one.
	 * The fix of the overridden method keeps them, so that the overriding method stays covariant.
	 * Null when no member of the return type can be reported. The last item is the number of members,
	 * the indexes are valid only for a declaration with the same number of them.
	 *
	 * @return array{list<int>, list<int>, int}|null
	 */
	public function getDeclaredOverriddenReturnTypeMembers(
		ExtendedParametersAcceptor $overriddenMethodVariant,
		ExtendedParametersAcceptor $overridingMethodVariant,
		bool $hasOwnReturnTag,
		Scope $scope,
	): ?array
	{
		[$declaredType, $native] = $this->getCheckedReturnType($overriddenMethodVariant);
		$members = $this->getRemovableMembers($declaredType, $scope, $native);
		if ($members === null) {
			return null;
		}

		// without a @return tag of its own, the overriding method inherits the narrowed PHPDoc type
		[$overridingType] = $this->getCheckedReturnType($overridingMethodVariant);

		return [
			$hasOwnReturnTag ? self::getOverlappingMembers($members, $overridingType) : [],
			self::getOverlappingMembers($members, $overridingMethodVariant->getNativeReturnType()),
			count($members),
		];
	}

	/**
	 * @param list<Type> $members
	 * @return list<int>
	 */
	private static function getOverlappingMembers(array $members, Type $type): array
	{
		// a method without a return type does not declare anything, what it returns is in its usage
		if ($type instanceof MixedType && !$type->isExplicitMixed()) {
			return [];
		}

		$type = TypeUtils::resolveLateResolvableTypes($type);
		$overlapping = [];
		foreach ($members as $i => $member) {
			if ($member->isSuperTypeOf($type)->no()) {
				continue;
			}

			$overlapping[] = $i;
		}

		return $overlapping;
	}

	/**
	 * getNativelyUsedMembers() of a method whose errors createOverridableReturnTypeErrors() returned.
	 *
	 * @param list<int> $usedMembers
	 * @return list<int>
	 */
	public function getNativelyUsedReturnTypeMembers(MethodReturnStatementsNode $node, ExtendedParametersAcceptor $methodVariant, array $usedMembers, Scope $scope): array
	{
		[$declaredType, $native] = $this->getCheckedReturnType($methodVariant);
		$members = $this->getRemovableMembers($declaredType, $scope, $native);
		if ($members === null) {
			return $usedMembers;
		}

		return $this->getNativelyUsedMembers($node, $declaredType, $members, $usedMembers);
	}

	/**
	 * The members of the return type the native type of the function has to keep: those the native types
	 * of the returned values overlap, like null of a property documented as string, and $usedMembers.
	 * A PHPDoc type is not checked at runtime, a native return type narrowed by it could throw a TypeError.
	 *
	 * @param list<Type> $members
	 * @param list<int> $usedMembers
	 * @return list<int>
	 */
	private function getNativelyUsedMembers(
		MethodReturnStatementsNode|FunctionReturnStatementsNode $node,
		Type $declaredType,
		array $members,
		array $usedMembers,
	): array
	{
		$nativeReturnType = $this->getReturnedType($node, true);
		if ($nativeReturnType === null) {
			return $usedMembers;
		}

		return array_values(array_unique([...$usedMembers, ...$this->getUsedMembers($declaredType, $members, $nativeReturnType, false)]));
	}

	/**
	 * Null when the function is a generator or it does not return anything.
	 */
	private function getReturnedType(MethodReturnStatementsNode|FunctionReturnStatementsNode $node, bool $native = false): ?Type
	{
		$statementResult = $node->getStatementResult();
		if ($statementResult->hasYield()) {
			return null;
		}

		$returnStatements = $node->getReturnStatements();
		if (count($returnStatements) === 0) {
			return null;
		}

		$returnTypes = [];
		foreach ($returnStatements as $returnStatement) {
			$returnNode = $returnStatement->getReturnNode();
			if ($returnNode->expr === null) {
				$returnTypes[] = new VoidType();
				continue;
			}

			$returnTypes[] = $native ? $returnStatement->getScope()->getNativeType($returnNode->expr) : $returnStatement->getScope()->getType($returnNode->expr);
		}

		if (!$statementResult->isAlwaysTerminating()) {
			$returnTypes[] = new VoidType();
		}

		if (!$node->hasNativeReturnTypehint()) {
			foreach ($node->getExecutionEnds() as $executionEnd) {
				if ($executionEnd->getStatementResult()->isAlwaysTerminating()) {
					continue;
				}

				$returnTypes[] = new NullType();
				break;
			}
		}

		return TypeCombinator::union(...$returnTypes);
	}

	private function keepsWholeReturnType(
		MethodReturnStatementsNode|FunctionReturnStatementsNode $node,
		Type $nativeFunctionReturnType,
		Type $phpDocFunctionReturnType,
		Type $returnType,
		bool $checkDescendantClass,
	): bool
	{
		$returnStatements = $node->getReturnStatements();
		if (
			count($returnStatements) === 1
			&& $returnStatements[0]->getReturnNode()->expr instanceof ConstFetch
			&& in_array(strtolower($returnStatements[0]->getReturnNode()->expr->name->toString()), ['true', 'false'], true)
			&& (
				$nativeFunctionReturnType->isBoolean()->yes()
				|| $phpDocFunctionReturnType->isBoolean()->yes()
			)
		) {
			return true;
		}

		// Do not require to have @return null/true/false in descendant classes
		return $checkDescendantClass
			&& ($returnType->isNull()->yes() || $returnType->isTrue()->yes() || $returnType->isFalse()->yes());
	}

	/**
	 * The declared return type checkFunctionReturnType() narrows, and whether it is the native one.
	 *
	 * @return array{Type, bool}
	 */
	private function getCheckedReturnType(ExtendedParametersAcceptor $variant): array
	{
		return $this->getCheckedType($variant->getNativeReturnType(), $variant->getPhpDocReturnType());
	}

	/**
	 * @return array{Type, bool}
	 */
	private function getCheckedType(Type $nativeType, Type $phpDocType): array
	{
		if (!$phpDocType instanceof MixedType || $phpDocType->isExplicitMixed()) {
			return [TypeUtils::resolveLateResolvableTypes(TypehintHelper::decideType($nativeType, $phpDocType)), false];
		}

		return [$nativeType, true];
	}

	/**
	 * @return array{string, string}
	 */
	private function getReturnTypeMessagePatterns(string $functionDescription): array
	{
		return [
			sprintf('%s never returns %%s so it can be removed from the return type.', $functionDescription),
			sprintf('%s never returns %%s so the return type can be changed to %%s.', $functionDescription),
		];
	}

	/**
	 * @param 'paramOut'|'parameterByRef' $identifierPart
	 * @return list<IdentifierRuleError>
	 */
	public function checkParameterOutType(
		Type $parameterOutType,
		Type $actualVariableType,
		string $unionMessagePattern,
		string $boolMessagePattern,
		string $nestedTooWideTypePattern,
		Scope $scope,
		int $startLine,
		string $identifierPart,
		?string $tip,
	): array
	{
		$parameterOutType = TypeUtils::resolveLateResolvableTypes($parameterOutType);
		$narrowedType = $this->narrowType($parameterOutType, $actualVariableType, $scope, false, false);
		if ($narrowedType->equals($parameterOutType)) {
			if (!$this->reportNestedTooWideType) {
				return [];
			}

			$narrowedType = SimultaneousTypeTraverser::map($parameterOutType, $actualVariableType, function (Type $declaredType, Type $actualType, callable $traverse) use ($scope) {
				$narrowed = $this->narrowType($declaredType, $actualType, $scope, false, false);
				if (!$narrowed->equals($declaredType)) {
					return $narrowed;
				}
				return $traverse($declaredType, $actualType);
			});
			if ($narrowedType->equals($parameterOutType)) {
				return [];
			}

			return [
				RuleErrorBuilder::message(sprintf(
					$nestedTooWideTypePattern,
					$parameterOutType->describe(VerbosityLevel::getRecommendedLevelByType($parameterOutType)),
					$narrowedType->describe(VerbosityLevel::getRecommendedLevelByType($narrowedType)),
				))->identifier(sprintf('%s.nestedUnusedType', $identifierPart))
					->line($startLine)
					->acceptsReasonsTip($narrowedType->accepts($parameterOutType, true)->reasons)
					->build(),
			];
		}

		return $this->createErrors(
			$narrowedType,
			$parameterOutType,
			$unionMessagePattern,
			$boolMessagePattern,
			$startLine,
			$identifierPart,
			$tip,
		);
	}

	/**
	 * Like createOverridableReturnTypeErrors(), for the type of a parameter passed by reference after the call.
	 *
	 * @param 'paramOut'|'parameterByRef' $identifierPart
	 * @return array{list<int>, list<MemberError>}|null
	 */
	public function createOverridableParameterOutTypeErrors(
		Type $parameterOutType,
		Type $actualVariableType,
		string $unionMessagePattern,
		string $boolMessagePattern,
		Scope $scope,
		string $identifierPart,
		?string $tip,
	): ?array
	{
		$parameterOutType = TypeUtils::resolveLateResolvableTypes($parameterOutType);
		$members = $this->getRemovableMembers($parameterOutType, $scope, false);
		if ($members === null) {
			return null;
		}

		return [
			$this->getUsedMembers($parameterOutType, $members, $actualVariableType, false),
			$this->createMemberErrors($parameterOutType, $members, $unionMessagePattern, $boolMessagePattern, $identifierPart, $tip),
		];
	}

	/**
	 * Like getUsedOverriddenReturnTypeMembers(), for the type of a parameter passed by reference after the call.
	 * All members when the type the overriding method assigns is not known.
	 *
	 * @return list<int>|null
	 */
	public function getUsedOverriddenParameterOutTypeMembers(Type $parameterOutType, ?Type $actualVariableType, Scope $scope): ?array
	{
		$parameterOutType = TypeUtils::resolveLateResolvableTypes($parameterOutType);
		$members = $this->getRemovableMembers($parameterOutType, $scope, false);
		if ($members === null) {
			return null;
		}

		if ($actualVariableType === null) {
			return array_keys($members);
		}

		return $this->getUsedMembers($parameterOutType, $members, $actualVariableType, false);
	}

	/**
	 * @param 'return'|'property'|'paramOut'|'parameterByRef' $identifierPart
	 * @param array{ClassMethod|Function_, callable(ClassMethod|Function_): (ClassMethod|Function_)}|null $fix
	 * @return list<IdentifierRuleError>
	 */
	private function createErrors(
		Type $narrowedType,
		Type $originalType,
		string $unionMessagePattern,
		string $boolMessagePattern,
		int $startLine,
		string $identifierPart,
		?string $tip,
		?array $fix = null,
	): array
	{
		if ($originalType->isBoolean()->yes()) {
			$neverReturns = $narrowedType->isTrue()->yes() ? new ConstantBooleanType(false) : new ConstantBooleanType(true);

			$errorBuilder = RuleErrorBuilder::message(sprintf(
				$boolMessagePattern,
				$neverReturns->describe(VerbosityLevel::getRecommendedLevelByType($neverReturns)),
				$narrowedType->describe(VerbosityLevel::getRecommendedLevelByType($narrowedType)),
			))->identifier(sprintf('%s.tooWideBool', $identifierPart))->line($startLine);
			if ($tip !== null) {
				$errorBuilder->tip($tip);
			}
			if ($fix !== null) {
				$errorBuilder->fixNode($fix[0], $fix[1]);
			}

			return [$errorBuilder->build()];
		}

		if (!$originalType instanceof UnionType) {
			return [];
		}

		$messages = [];
		foreach ($originalType->getTypes() as $innerType) {
			if (!$narrowedType->isSuperTypeOf($innerType)->no()) {
				continue;
			}

			$errorBuilder = RuleErrorBuilder::message(sprintf(
				$unionMessagePattern,
				$innerType->describe(VerbosityLevel::getRecommendedLevelByType($innerType)),
			))->identifier(sprintf('%s.unusedType', $identifierPart))->line($startLine);
			if ($tip !== null) {
				$errorBuilder->tip($tip);
			}
			if ($fix !== null) {
				$errorBuilder->fixNode($fix[0], $fix[1]);
			}

			$messages[] = $errorBuilder->build();
		}

		return $messages;
	}

	/**
	 * @return list<IdentifierRuleError>
	 */
	public function checkAnonymousFunction(
		Type $returnType,
		UnionType $functionReturnType,
	): array
	{
		if ($returnType->isNull()->yes()) {
			return [];
		}
		$messages = [];
		foreach ($functionReturnType->getTypes() as $type) {
			if (!$type->isSuperTypeOf($returnType)->no()) {
				continue;
			}

			$messages[] = RuleErrorBuilder::message(sprintf(
				'Anonymous function never returns %s so it can be removed from the return type.',
				$type->describe(VerbosityLevel::getRecommendedLevelByType($type)),
			))->identifier('return.unusedType')->build();
		}

		return $messages;
	}

	private function narrowType(
		Type $declaredType,
		Type $actualReturnType,
		Scope $scope,
		bool $checkDescendantClass,
		bool $native,
	): Type
	{
		$members = $this->getRemovableMembers($declaredType, $scope, $native);
		if ($members === null) {
			return $declaredType;
		}

		$usedMembers = $this->getUsedMembers($declaredType, $members, $actualReturnType, $checkDescendantClass);
		if (count($usedMembers) === count($members)) {
			return $declaredType;
		}

		$usedTypes = [];
		foreach ($usedMembers as $i) {
			$usedTypes[] = $members[$i];
		}

		return TypeCombinator::union(...$usedTypes);
	}

	/**
	 * The members of the declared type that can be removed from it when they are not used,
	 * null when the type cannot be narrowed this way.
	 *
	 * @return list<Type>|null
	 */
	private function getRemovableMembers(Type $declaredType, Scope $scope, bool $native): ?array
	{
		if ($declaredType instanceof UnionType) {
			return $declaredType->getTypes();
		}

		if (!$this->reportTooWideBool) {
			return null;
		}

		if ($native && !$scope->getPhpVersion()->supportsTrueAndFalseStandaloneType()->yes()) {
			return null;
		}

		if (!$declaredType->isBoolean()->yes()) {
			return null;
		}

		if (
			$declaredType->isTrue()->yes()
			|| $declaredType->isFalse()->yes()
		) {
			return null;
		}

		return $declaredType->getFiniteTypes();
	}

	/**
	 * @param list<Type> $members
	 * @return list<int>
	 */
	private function getUsedMembers(Type $declaredType, array $members, Type $actualType, bool $checkDescendantClass): array
	{
		if (
			$declaredType instanceof UnionType
			&& $declaredType->isConstantScalarValue()->yes()
			&& $actualType->isConstantScalarValue()->yes()
		) {
			return array_keys($members);
		}

		$usedMembers = [];
		foreach ($members as $i => $member) {
			if ($member->isSuperTypeOf($actualType)->no()) {
				if (!$checkDescendantClass) {
					continue;
				}
				if (
					!$member->isNull()->yes()
					&& !$actualType->isTrue()->yes()
					&& !$actualType->isFalse()->yes()
					&& !$actualType->isNull()->yes()
				) {
					continue;
				}
			}

			$usedMembers[] = $i;
		}

		return $usedMembers;
	}

	/**
	 * The error createErrors() reports for each member when only that member is not used.
	 *
	 * @param list<Type> $members
	 * @param 'return'|'paramOut'|'parameterByRef' $identifierPart
	 * @return list<MemberError>
	 */
	private function createMemberErrors(
		Type $declaredType,
		array $members,
		string $unionMessagePattern,
		string $boolMessagePattern,
		string $identifierPart,
		?string $tip,
	): array
	{
		$errors = [];
		foreach ($members as $i => $member) {
			if ($declaredType->isBoolean()->yes()) {
				$usedMember = $members[1 - $i];
				$errors[] = [
					sprintf(
						$boolMessagePattern,
						$member->describe(VerbosityLevel::getRecommendedLevelByType($member)),
						$usedMember->describe(VerbosityLevel::getRecommendedLevelByType($usedMember)),
					),
					sprintf('%s.tooWideBool', $identifierPart),
					$tip,
				];
				continue;
			}

			$errors[] = [
				sprintf($unionMessagePattern, $member->describe(VerbosityLevel::getRecommendedLevelByType($member))),
				sprintf('%s.unusedType', $identifierPart),
				$tip,
			];
		}

		return $errors;
	}

}
