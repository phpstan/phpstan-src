<?php declare(strict_types = 1);

namespace PHPStan\Rules\TooWideTypehints;

use PhpParser\Node\Expr\Variable;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Node\ExecutionEndNode;
use PHPStan\Node\ReturnStatement;
use PHPStan\Reflection\ExtendedParameterReflection;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Type\Type;
use function lcfirst;
use function sprintf;

/**
 * @phpstan-import-type MemberError from TooWideTypeCheck
 */
#[AutowiredService]
final class TooWideParameterOutTypeCheck
{

	public function __construct(
		private TooWideTypeCheck $tooWideTypeCheck,
	)
	{
	}

	/**
	 * @param list<ExecutionEndNode> $executionEnds
	 * @param list<ReturnStatement> $returnStatements
	 * @param ExtendedParameterReflection[] $parameters
	 * @return list<IdentifierRuleError>
	 */
	public function check(
		int $startLine,
		array $executionEnds,
		array $returnStatements,
		array $parameters,
		string $functionDescription,
	): array
	{
		if (!self::hasOutParameter($parameters)) {
			return [];
		}

		$finalScope = $this->getFinalScope($executionEnds, $returnStatements);
		if ($finalScope === null) {
			return [];
		}

		$errors = [];
		foreach ($parameters as $parameter) {
			if (!$parameter->passedByReference()->createsNewVariable()) {
				continue;
			}

			$assignedType = $this->getAssignedType($finalScope, $parameter);
			if ($assignedType === null) {
				continue;
			}

			[$outType, $isParamOutType] = $this->getOutType($parameter);
			[$unionMessagePattern, $boolMessagePattern] = $this->getMessagePatterns($functionDescription, $parameter, $isParamOutType);
			foreach ($this->tooWideTypeCheck->checkParameterOutType(
				$outType,
				$assignedType,
				$unionMessagePattern,
				$boolMessagePattern,
				sprintf(
					'%s %%s of %s can be narrowed to %%s.',
					$isParamOutType ? 'PHPDoc tag @param-out type' : 'By-ref type',
					lcfirst($functionDescription),
				),
				$finalScope,
				$startLine,
				$isParamOutType ? 'paramOut' : 'parameterByRef',
				$this->getTip($isParamOutType),
			) as $error) {
				$errors[] = $error;
			}
		}

		return $errors;
	}

	/**
	 * Like TooWideTypeCheck::createOverridableReturnTypeErrors(), for each parameter passed by reference,
	 * by its position.
	 *
	 * @param list<ExecutionEndNode> $executionEnds
	 * @param list<ReturnStatement> $returnStatements
	 * @param list<ExtendedParameterReflection> $parameters
	 * @return array<int, array{list<int>, list<MemberError>}>
	 */
	public function createOverridableErrors(
		array $executionEnds,
		array $returnStatements,
		array $parameters,
		string $functionDescription,
	): array
	{
		if (!self::hasOutParameter($parameters)) {
			return [];
		}

		$finalScope = $this->getFinalScope($executionEnds, $returnStatements);
		if ($finalScope === null) {
			return [];
		}

		$result = [];
		foreach ($parameters as $i => $parameter) {
			if (!$parameter->passedByReference()->createsNewVariable()) {
				continue;
			}

			$assignedType = $this->getAssignedType($finalScope, $parameter);
			if ($assignedType === null) {
				continue;
			}

			[$outType, $isParamOutType] = $this->getOutType($parameter);
			[$unionMessagePattern, $boolMessagePattern] = $this->getMessagePatterns($functionDescription, $parameter, $isParamOutType);
			$parameterResult = $this->tooWideTypeCheck->createOverridableParameterOutTypeErrors(
				$outType,
				$assignedType,
				$unionMessagePattern,
				$boolMessagePattern,
				$finalScope,
				$isParamOutType ? 'paramOut' : 'parameterByRef',
				$this->getTip($isParamOutType),
			);
			if ($parameterResult === null) {
				continue;
			}

			$result[$i] = $parameterResult;
		}

		return $result;
	}

	/**
	 * Like TooWideTypeCheck::getUsedOverriddenReturnTypeMembers(), for each parameter
	 * of the overridden method passed by reference, by its position.
	 *
	 * @param list<ExecutionEndNode> $executionEnds
	 * @param list<ReturnStatement> $returnStatements
	 * @param list<ExtendedParameterReflection> $parameters
	 * @param list<ExtendedParameterReflection> $overriddenParameters
	 * @return array<int, list<int>>
	 */
	public function getUsedOverriddenMembers(
		array $executionEnds,
		array $returnStatements,
		array $parameters,
		array $overriddenParameters,
		Scope $scope,
	): array
	{
		if (!self::hasOutParameter($overriddenParameters)) {
			return [];
		}

		$finalScope = $this->getFinalScope($executionEnds, $returnStatements);

		$result = [];
		foreach ($overriddenParameters as $i => $overriddenParameter) {
			if (!$overriddenParameter->passedByReference()->createsNewVariable()) {
				continue;
			}

			$assignedType = null;
			if ($finalScope !== null && isset($parameters[$i])) {
				$assignedType = $this->getAssignedType($finalScope, $parameters[$i]);
			}

			[$outType] = $this->getOutType($overriddenParameter);
			$usedMembers = $this->tooWideTypeCheck->getUsedOverriddenParameterOutTypeMembers($outType, $assignedType, $scope);
			if ($usedMembers === null) {
				continue;
			}

			$result[$i] = $usedMembers;
		}

		return $result;
	}

	/**
	 * Merging the scopes the function ends in is costly, and most functions have no parameter to check.
	 *
	 * @param ExtendedParameterReflection[] $parameters
	 */
	private static function hasOutParameter(array $parameters): bool
	{
		foreach ($parameters as $parameter) {
			if ($parameter->passedByReference()->createsNewVariable()) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<ExecutionEndNode> $executionEnds
	 * @param list<ReturnStatement> $returnStatements
	 */
	private function getFinalScope(array $executionEnds, array $returnStatements): ?Scope
	{
		$finalScope = null;
		foreach ($executionEnds as $executionEnd) {
			$endScope = $executionEnd->getStatementResult()->getScope()->toWalkScope();
			if ($finalScope === null) {
				$finalScope = $endScope;
				continue;
			}

			$finalScope = $finalScope->mergeWith($endScope);
		}

		foreach ($returnStatements as $statement) {
			if ($finalScope === null) {
				$finalScope = $statement->getScope()->toWalkScope();
				continue;
			}

			$finalScope = $finalScope->mergeWith($statement->getScope()->toWalkScope());
		}

		return $finalScope;
	}

	/**
	 * Null when it is not known.
	 */
	private function getAssignedType(Scope $finalScope, ExtendedParameterReflection $parameter): ?Type
	{
		$variableType = $finalScope->getType(new Variable($parameter->getName()));

		// a variadic out type describes one argument - see ParameterOutTypeCheck
		if ($parameter->isVariadic()) {
			if (!$variableType->isArray()->yes()) {
				return null;
			}

			return $variableType->getIterableValueType();
		}

		return $variableType;
	}

	/**
	 * @return array{Type, bool} the type and whether it is a @param-out type
	 */
	private function getOutType(ExtendedParameterReflection $parameter): array
	{
		$outType = $parameter->getOutType();
		if ($outType === null) {
			return [$parameter->getType(), false];
		}

		return [$outType, true];
	}

	/**
	 * @return array{string, string}
	 */
	private function getMessagePatterns(string $functionDescription, ExtendedParameterReflection $parameter, bool $isParamOutType): array
	{
		return [
			sprintf(
				'%s never assigns %%s to &$%s so it can be removed from the %s.',
				$functionDescription,
				$parameter->getName(),
				$isParamOutType ? '@param-out type' : 'by-ref type',
			),
			sprintf(
				'%s never assigns %%s to &$%s so the %s can be changed to %%s.',
				$functionDescription,
				$parameter->getName(),
				$isParamOutType ? '@param-out type' : 'by-ref type',
			),
		];
	}

	private function getTip(bool $isParamOutType): ?string
	{
		return $isParamOutType ? null : 'You can narrow the parameter out type with @param-out PHPDoc tag.';
	}

}
