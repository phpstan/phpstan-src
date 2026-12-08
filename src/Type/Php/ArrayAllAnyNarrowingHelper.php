<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\PostDec;
use PhpParser\Node\Expr\PostInc;
use PhpParser\Node\Expr\PreDec;
use PhpParser\Node\Expr\PreInc;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Analyser\SpecifiedTypes;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\ShouldNotHappenException;
use PHPStan\Type\ArrayType;
use PHPStan\Type\BooleanType;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantArrayTypeBuilder;
use PHPStan\Type\FloatType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\NeverType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\UnionType;
use function count;
use function in_array;
use function is_string;

/**
 * Builds the narrowed array type for `array_all` (truthy) and `array_any`
 * (falsey): every element is required to satisfy (array_all) or fail
 * (array_any) the predicate, so element value/key types are refined
 * accordingly.
 *
 * When narrowing rejects a general element, the member becomes `array{}`
 * (an empty array still makes `array_all` true / `array_any` false) rather than
 * `never` - the caller's scope intersection turns a genuinely non-empty array
 * into `never` on its own.
 */
#[AutowiredService]
final class ArrayAllAnyNarrowingHelper
{

	public function __construct(
		private ArrayPredicateCallbackResolver $predicateCallbackResolver,
		private ReflectionProvider $reflectionProvider,
	)
	{
	}

	/**
	 * @param bool $truthy true narrows elements by the predicate being truthy
	 *                     (array_all), false by the predicate being falsey
	 *                     (array_any).
	 */
	public function narrowArrayType(MutatingScope $scope, Type $arrayType, Type $callbackType, ArrayCallbackPredicate $predicate, bool $truthy): ?Type
	{
		$expr = $predicate->getExpr();
		if ($expr === null || $this->writesToPredicateVariables($scope, $predicate, $expr)) {
			return null;
		}

		// the narrowed array would replace the template type
		if ($this->isTemplate($arrayType)) {
			return null;
		}

		$arrays = $arrayType->getArrays();
		if (count($arrays) === 0) {
			return null;
		}

		$results = [];
		foreach ($arrays as $array) {
			$constantArrays = $array->getConstantArrays();
			if (count($constantArrays) > 0) {
				foreach ($constantArrays as $constantArray) {
					$results[] = $this->narrowConstantArray($scope, $constantArray, $callbackType, $predicate, $truthy);
				}
				continue;
			}

			[$newKey, $newValue, $rejected] = $this->narrowElement($scope, $array->getIterableKeyType(), $array->getIterableValueType(), $callbackType, $predicate, $truthy);
			if ($rejected) {
				$results[] = new ConstantArrayType([], []);
				continue;
			}

			$results[] = new ArrayType($newKey, $newValue);
		}

		$narrowedType = TypeCombinator::union(...$results);

		// The scope intersects the narrowed type with the argument's type. In a union
		// that can lose the empty array, which satisfies the result for any predicate:
		// array<string> and array<int> have no common type. Do not narrow then.
		$emptyArray = new ConstantArrayType([], []);
		if (
			!$arrayType->isSuperTypeOf($emptyArray)->no()
			&& TypeCombinator::intersect($arrayType, $narrowedType)->isSuperTypeOf($emptyArray)->no()
		) {
			return null;
		}

		return $narrowedType;
	}

	/**
	 * The narrowing is a consequence of the call's result, not proof of it: an
	 * unchanged array type does not make the result certain. Only a narrowed
	 * type that cannot coexist with the argument's type proves the specified
	 * result impossible, so that is the only verdict left for the
	 * impossible-check rules (also when an extension asks for the falsey
	 * narrowing of a nested call, as an assertFalse() would).
	 */
	public function leaveResultUndecided(SpecifiedTypes $specifiedTypes, FuncCall $node, Type $arrayType, Type $narrowedType): SpecifiedTypes
	{
		if (TypeCombinator::intersect($arrayType, $narrowedType) instanceof NeverType) {
			return $specifiedTypes;
		}

		return $specifiedTypes->setRootExpr($node);
	}

	private function narrowConstantArray(MutatingScope $scope, ConstantArrayType $constantArray, Type $callbackType, ArrayCallbackPredicate $predicate, bool $truthy): Type
	{
		$builder = ConstantArrayTypeBuilder::createEmpty();
		if ($constantArray->isKeyOrderKnown()) {
			$builder->makeKeyOrderKnown();
		}
		$optionalKeys = $constantArray->getOptionalKeys();

		foreach ($constantArray->getKeyTypes() as $i => $keyType) {
			$itemType = $constantArray->getValueTypes()[$i];
			$optional = in_array($i, $optionalKeys, true);

			[, $newValue, $rejected] = $this->narrowElement($scope, $keyType, $itemType, $callbackType, $predicate, $truthy);
			if ($rejected) {
				if ($optional) {
					// The predicate rejects this element, so satisfying the
					// whole array requires the optional offset to be absent.
					continue;
				}

				// A required offset that cannot satisfy the predicate makes
				// the whole shape impossible.
				return new NeverType();
			}

			$builder->setOffsetValueType($keyType, $newValue, $optional);
		}

		if ($constantArray->isUnsealed()->yes()) {
			$unsealedTypes = $constantArray->getUnsealedTypes();
			if ($unsealedTypes !== null) {
				[$newKey, $newValue, $rejected] = $this->narrowElement($scope, $unsealedTypes[0], $unsealedTypes[1], $callbackType, $predicate, $truthy);
				if (!$rejected) {
					$builder->makeUnsealed($newKey, $newValue);
				}
			}
		}

		return $builder->getArray();
	}

	/**
	 * @return array{Type, Type, bool} the narrowed key and value, plus whether
	 *                                 the element cannot satisfy the predicate.
	 */
	private function narrowElement(MutatingScope $scope, Type $keyType, Type $itemType, Type $callbackType, ArrayCallbackPredicate $predicate, bool $truthy): array
	{
		if (
			$this->isCoerced($scope, $callbackType, 0, $itemType)
			|| ($predicate->getKeyVar() !== null && $this->isCoerced($scope, $callbackType, 1, $keyType))
		) {
			return [$keyType, $itemType, false];
		}

		[$scope, $itemVarName, $keyVarName] = $this->predicateCallbackResolver->assignPredicateVariables($scope, $predicate, $itemType, $keyType);

		$expr = $predicate->getExpr();
		if ($expr === null) {
			throw new ShouldNotHappenException();
		}

		$booleanResult = $scope->getType($expr)->toBoolean();
		$impossible = $truthy ? $booleanResult->isFalse()->yes() : $booleanResult->isTrue()->yes();
		if ($impossible) {
			return [new NeverType(), new NeverType(), true];
		}

		$narrowedScope = $truthy ? $scope->filterByTruthyValue($expr) : $scope->filterByFalseyValue($expr);
		$newKey = $keyVarName !== null ? $narrowedScope->getVariableType($keyVarName) : $keyType;
		$newValue = $itemVarName !== null ? $narrowedScope->getVariableType($itemVarName) : $itemType;

		$rejected = $newKey instanceof NeverType || $newValue instanceof NeverType;

		return [$newKey, $newValue, $rejected];
	}

	/**
	 * An internal function calls its callback in coercive typing mode even with
	 * strict_types, so a parameter accepting scalars may receive a converted
	 * value and the predicate then says nothing about the element.
	 */
	private function isCoerced(MutatingScope $scope, Type $callbackType, int $position, Type $elementType): bool
	{
		if (!$callbackType->isCallable()->yes()) {
			return false;
		}

		$scalarType = TypeCombinator::union(new IntegerType(), new FloatType(), new StringType(), new BooleanType());
		foreach ($callbackType->getCallableParametersAcceptors($scope) as $acceptor) {
			$parameter = $acceptor->getParameters()[$position] ?? null;
			if ($parameter === null) {
				continue;
			}

			$parameterType = $parameter->getType();
			if (!$parameterType->isSuperTypeOf($elementType)->yes() && !$scalarType->isSuperTypeOf($parameterType)->no()) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A predicate assigning to its parameter, or passing it to a function by
	 * reference, does not test the element.
	 */
	private function writesToPredicateVariables(MutatingScope $scope, ArrayCallbackPredicate $predicate, Expr $expr): bool
	{
		$names = [];
		foreach ([$predicate->getItemVar(), $predicate->getKeyVar()] as $variable) {
			if ($variable === null || !is_string($variable->name)) {
				continue;
			}

			$names[] = $variable->name;
		}

		$nodeFinder = new NodeFinder();

		return $nodeFinder->findFirst($expr, function (Node $node) use ($scope, $names, $nodeFinder): bool {
			$writtenExprs = [];
			if ($node instanceof Assign || $node instanceof AssignOp || $node instanceof PreInc || $node instanceof PreDec || $node instanceof PostInc || $node instanceof PostDec) {
				$writtenExprs[] = $node->var;
			} elseif ($node instanceof AssignRef) {
				$writtenExprs[] = $node->var;
				$writtenExprs[] = $node->expr;
			} elseif ($node instanceof FuncCall && $node->name instanceof Name && !$node->isFirstClassCallable()) {
				$writtenExprs = $this->getArgumentsPassedByReference($scope, $node, $node->name);
			}

			return $nodeFinder->findFirst(
				$writtenExprs,
				static fn (Node $written): bool => $written instanceof Variable && in_array($written->name, $names, true),
			) !== null;
		}) !== null;
	}

	/**
	 * @return list<Expr>
	 */
	private function getArgumentsPassedByReference(MutatingScope $scope, FuncCall $funcCall, Name $name): array
	{
		if (!$this->reflectionProvider->hasFunction($name, $scope)) {
			return [];
		}

		$arguments = [];
		foreach ($this->reflectionProvider->getFunction($name, $scope)->getVariants() as $variant) {
			$parameters = $variant->getParameters();
			foreach ($funcCall->getArgs() as $i => $arg) {
				$parameter = $parameters[$i] ?? null;
				if ($parameter === null && $variant->isVariadic() && count($parameters) > 0) {
					$parameter = $parameters[count($parameters) - 1];
				}
				if ($parameter === null || $parameter->passedByReference()->no()) {
					continue;
				}

				$arguments[] = $arg->value;
			}
		}

		return $arguments;
	}

	private function isTemplate(Type $type): bool
	{
		$isTemplate = false;
		TypeTraverser::map($type, static function (Type $type, callable $traverse) use (&$isTemplate): Type {
			if ($type instanceof TemplateType) {
				$isTemplate = true;
				return $type;
			}
			if ($type instanceof UnionType || $type instanceof IntersectionType) {
				return $traverse($type);
			}

			return $type;
		});

		return $isTemplate;
	}

}
