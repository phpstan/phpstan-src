<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
use PHPStan\Node\Expr\IntertwinedVariableByReferenceWithExpr;
use PHPStan\Node\Expr\ObjectAliasExpr;
use PHPStan\Node\Printer\ExprPrinter;
use PHPStan\Node\VirtualNode;
use PHPStan\Parser\ArrayMapArgVisitor;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\ErrorType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\UnionType;
use PHPStan\Type\VerbosityLevel;
use function array_filter;
use function array_key_exists;
use function array_key_first;
use function array_keys;
use function array_pop;
use function array_slice;
use function array_unshift;
use function count;
use function get_class;
use function in_array;
use function is_array;
use function is_string;
use function str_contains;
use function strlen;
use function strpos;
use function substr_compare;

/**
 * Hot scope-table operations extracted from MutatingScope.
 */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/ScopeOps.cpp')]
final class ScopeOps
{

	private const CONDITIONAL_EXPRESSION_GUARDS_LIMIT = 4;

	/** How many holder tables keep their guard index - see getGuardIndex(). */
	private const GUARD_INDEX_CACHE_LIMIT = 4;

	private const CONTAINS_SUPER_GLOBAL_ATTRIBUTE_NAME = 'containsSuperGlobal';

	/** @var list<array{array<string, ConditionalExpressionHolder[]>, array<string, array<string, array<array-key, true>>>}> */
	private static array $guardIndexes = [];

	/** Virtual-node key prefixes whose printers include all children verbatim. */
	// A prefix may be listed only when the printer emits every getSubNodeNames()
	// sub-node verbatim (or the node walks no sub-nodes at all). The foreach/
	// parameter original-value markers (__phpstanOriginalForeachKey etc.) hide a
	// synthesized Variable child on purpose - reassigning the variable must
	// invalidate them through containment - so they can never be listed here.
	private const COMPOSITIONAL_VIRTUAL_KEY_PREFIXES = ['__phpstanForeachValueByRef(', '__phpstanIntertwinedVariableByReference(', '__phpstanObjectAlias(', '__phpstanOffsetWriteBase(', '__phpstanPropertyInitialization(', '__phpstanRemembered('];

	/**
	 * Mirrors MutatingScope::getNodeKey().
	 */
	public static function nodeKey(Expr $node, ExprPrinter $exprPrinter): string
	{
		// perf optimize for the most common path
		if ($node instanceof Variable && !$node->name instanceof Expr) {
			return '$' . $node->name;
		}

		$key = $exprPrinter->printExpr($node);
		$attributes = $node->getAttributes();
		if (
			$node instanceof Node\FunctionLike
			&& (($attributes[ArrayMapArgVisitor::ATTRIBUTE_NAME] ?? null) !== null)
			&& (($attributes['startFilePos'] ?? null) !== null)
		) {
			$key .= '/*' . $attributes['startFilePos'];
			foreach ($attributes[ArrayMapArgVisitor::ATTRIBUTE_NAME] as $arg) {
				$key .= ':' . $exprPrinter->printExpr($arg->value);
			}
			$key .= '*/';
		}

		return $key;
	}

	/**
	 * The memo-hit fast path of MutatingScope::getType(). Returns the resolved
	 * type on a cache hit; on a miss returns null and assigns the computed
	 * node key to $key so the caller can continue without recomputing it.
	 *
	 * @param-out string $key
	 */
	public static function getTypeFromCache(MutatingScope $scope, Expr $node, ?string &$key): ?Type
	{
		$key = self::nodeKey($node, $scope->getExprPrinter());

		return $scope->resolvedTypes[$key] ?? null;
	}

	/**
	 * The tracked-expression fast path of MutatingScope::resolveType(): for
	 * non-Variable/Closure/ArrowFunction nodes whose expressionTypes entry has
	 * certainty Yes, returns the tracked type; null otherwise.
	 */
	public static function expressionTypeByKey(MutatingScope $scope, Expr $node, string $exprString): ?Type
	{
		if (
			$node instanceof Variable
			|| $node instanceof Expr\Closure
			|| $node instanceof Expr\ArrowFunction
		) {
			return null;
		}

		$holder = $scope->expressionTypes[$exprString] ?? null;
		if ($holder === null || !$holder->getCertainty()->yes()) {
			return null;
		}

		return $holder->getType();
	}

	/**
	 * Mirrors MutatingScope::hasExpressionType().
	 */
	public static function hasExpressionType(MutatingScope $scope, Expr $node, ExprPrinter $exprPrinter): TrinaryLogic
	{
		if ($node instanceof Variable && is_string($node->name)) {
			return self::hasVariableType($scope, $node->name);
		}

		$exprString = self::nodeKey($node, $exprPrinter);
		if (!isset($scope->expressionTypes[$exprString])) {
			return TrinaryLogic::createNo();
		}
		return $scope->expressionTypes[$exprString]->getCertainty();
	}

	/**
	 * Mirrors MutatingScope::hasVariableType().
	 */
	public static function hasVariableType(MutatingScope $scope, string $variableName): TrinaryLogic
	{
		if (in_array($variableName, Scope::SUPERGLOBAL_VARIABLES, true)) {
			return TrinaryLogic::createYes();
		}

		$varExprString = '$' . $variableName;
		if (!isset($scope->expressionTypes[$varExprString])) {
			if ($scope->canAnyVariableExist()) {
				return TrinaryLogic::createMaybe();
			}

			return TrinaryLogic::createNo();
		}

		return $scope->expressionTypes[$varExprString]->getCertainty();
	}

	/**
	 * Clone-like scope creation with unchanged context; only the expression
	 * tables and a couple of flags differ from the given scope.
	 *
	 * @param array<string, ExpressionTypeHolder> $expressionTypes
	 * @param array<string, ExpressionTypeHolder> $nativeExpressionTypes
	 * @param array<string, ConditionalExpressionHolder[]> $conditionalExpressions
	 * @param array<string, bool> $currentlyAssignedExpressions
	 * @param array<string, true> $currentlyAllowedUndefinedExpressions
	 * @param list<array{FunctionReflection|MethodReflection|null, ParameterReflection|null}> $inFunctionCallsStack
	 */
	public static function scopeWith(
		MutatingScope $scope,
		array $expressionTypes,
		array $nativeExpressionTypes,
		array $conditionalExpressions,
		array $currentlyAssignedExpressions,
		array $currentlyAllowedUndefinedExpressions,
		array $inFunctionCallsStack,
		bool $inFirstLevelStatement,
		bool $afterExtractCall,
	): MutatingScope
	{
		return $scope->duplicateWith(
			$expressionTypes,
			$nativeExpressionTypes,
			$conditionalExpressions,
			$currentlyAssignedExpressions,
			$currentlyAllowedUndefinedExpressions,
			$inFunctionCallsStack,
			$inFirstLevelStatement,
			$afterExtractCall,
		);
	}

	/**
	 * Mirrors the former MutatingScope::mergeVariableHolders().
	 *
	 * @param array<string, ExpressionTypeHolder> $ourVariableTypeHolders
	 * @param array<string, ExpressionTypeHolder> $theirVariableTypeHolders
	 * @param array<string, true> $differingKeys
	 * @return array<string, ExpressionTypeHolder>
	 */
	public static function mergeVariableHolders(array $ourVariableTypeHolders, array $theirVariableTypeHolders, array &$differingKeys = []): array
	{
		$intersectedVariableTypeHolders = [];
		$globalVariableCallback = static fn (Node $node) => $node instanceof Variable && is_string($node->name) && in_array($node->name, Scope::SUPERGLOBAL_VARIABLES, true);
		$nodeFinder = new NodeFinder();
		foreach ($ourVariableTypeHolders as $exprString => $variableTypeHolder) {
			if (isset($theirVariableTypeHolders[$exprString])) {
				if ($variableTypeHolder === $theirVariableTypeHolders[$exprString]) {
					$intersectedVariableTypeHolders[$exprString] = $variableTypeHolder;
					continue;
				}

				$differingKeys[$exprString] = true;
				$intersectedVariableTypeHolders[$exprString] = $variableTypeHolder->and($theirVariableTypeHolders[$exprString]);
			} else {
				$differingKeys[$exprString] = true;
				$expr = $variableTypeHolder->getExpr();

				$containsSuperGlobal = $expr->getAttribute(self::CONTAINS_SUPER_GLOBAL_ATTRIBUTE_NAME);
				if ($containsSuperGlobal === null) {
					$containsSuperGlobal = $nodeFinder->findFirst($expr, $globalVariableCallback) !== null;
					$expr->setAttribute(self::CONTAINS_SUPER_GLOBAL_ATTRIBUTE_NAME, $containsSuperGlobal);
				}
				if ($containsSuperGlobal === true) {
					continue;
				}

				$intersectedVariableTypeHolders[$exprString] = ExpressionTypeHolder::createMaybe($expr, $variableTypeHolder->getType());
			}
		}

		foreach ($theirVariableTypeHolders as $exprString => $variableTypeHolder) {
			if (isset($intersectedVariableTypeHolders[$exprString])) {
				continue;
			}

			$differingKeys[$exprString] = true;
			$expr = $variableTypeHolder->getExpr();

			$containsSuperGlobal = $expr->getAttribute(self::CONTAINS_SUPER_GLOBAL_ATTRIBUTE_NAME);
			if ($containsSuperGlobal === null) {
				$containsSuperGlobal = $nodeFinder->findFirst($expr, $globalVariableCallback) !== null;
				$expr->setAttribute(self::CONTAINS_SUPER_GLOBAL_ATTRIBUTE_NAME, $containsSuperGlobal);
			}
			if ($containsSuperGlobal === true) {
				continue;
			}

			$intersectedVariableTypeHolders[$exprString] = ExpressionTypeHolder::createMaybe($expr, $variableTypeHolder->getType());
		}

		return $intersectedVariableTypeHolders;
	}

	/**
	 * The tail of MutatingScope::mergeWith() after conditional expressions were
	 * handled: filters the merged expression types and computes the merged
	 * native expression types.
	 *
	 * @param array<string, ExpressionTypeHolder> $mergedExpressionTypes
	 * @param array<string, ExpressionTypeHolder> $ourExpressionTypes
	 * @param array<string, ExpressionTypeHolder> $theirExpressionTypes
	 * @param array<string, ExpressionTypeHolder> $ourNativeExpressionTypes
	 * @param array<string, ExpressionTypeHolder> $theirNativeExpressionTypes
	 * @return array{array<string, ExpressionTypeHolder>, array<string, ExpressionTypeHolder>}
	 */
	public static function finishMerge(
		array $mergedExpressionTypes,
		array $ourExpressionTypes,
		array $theirExpressionTypes,
		array $ourNativeExpressionTypes,
		array $theirNativeExpressionTypes,
	): array
	{
		$filter = static function (ExpressionTypeHolder $expressionTypeHolder) {
			if ($expressionTypeHolder->getCertainty()->yes()) {
				return true;
			}

			$expr = $expressionTypeHolder->getExpr();

			return $expr instanceof Variable
				|| $expr instanceof FuncCall
				|| $expr instanceof VirtualNode;
		};

		$mergedExpressionTypes = array_filter($mergedExpressionTypes, $filter);

		$mergedNativeExpressionTypes = [];
		foreach ($ourNativeExpressionTypes as $exprString => $expressionTypeHolder) {
			if (!array_key_exists($exprString, $theirNativeExpressionTypes)) {
				continue;
			}
			if (!array_key_exists($exprString, $ourExpressionTypes)) {
				continue;
			}
			if (!array_key_exists($exprString, $theirExpressionTypes)) {
				continue;
			}
			if (!$expressionTypeHolder->equals($ourExpressionTypes[$exprString])) {
				continue;
			}
			if (!$theirNativeExpressionTypes[$exprString]->equals($theirExpressionTypes[$exprString])) {
				continue;
			}
			if (!array_key_exists($exprString, $mergedExpressionTypes)) {
				continue;
			}
			$mergedNativeExpressionTypes[$exprString] = $mergedExpressionTypes[$exprString];
			unset($ourNativeExpressionTypes[$exprString]);
			unset($theirNativeExpressionTypes[$exprString]);
		}

		return [
			$mergedExpressionTypes,
			// + instead of array_merge: the key sets are disjoint (matching entries were
			// unset from both native maps above), and array_merge would renumber
			// integer-coerced expression keys (an expression printing as '5' is stored
			// under int key 5), corrupting them. The native implementation preserves keys.
			$mergedNativeExpressionTypes + array_filter(self::mergeVariableHolders($ourNativeExpressionTypes, $theirNativeExpressionTypes), $filter),
		];
	}

	/**
	 * Mirrors the former MutatingScope::intersectConditionalExpressions().
	 *
	 * @param array<string, ConditionalExpressionHolder[]> $ourConditionalExpressions
	 * @param array<string, ConditionalExpressionHolder[]> $theirConditionalExpressions
	 * @return array<string, ConditionalExpressionHolder[]>
	 */
	public static function intersectConditionalExpressions(array $ourConditionalExpressions, array $theirConditionalExpressions): array
	{
		$newConditionalExpressions = [];
		foreach ($ourConditionalExpressions as $exprString => $holders) {
			if (!array_key_exists($exprString, $theirConditionalExpressions)) {
				continue;
			}

			$otherHolders = $theirConditionalExpressions[$exprString];
			$intersectedHolders = [];
			foreach ($holders as $key => $holder) {
				if (!array_key_exists($key, $otherHolders)) {
					continue;
				}
				$intersectedHolders[$key] = $holder;
			}

			if (count($intersectedHolders) === 0) {
				continue;
			}

			$newConditionalExpressions[$exprString] = $intersectedHolders;
		}

		return $newConditionalExpressions;
	}

	/**
	 * Keeps the holders only one branch of a merge has: each gets guards only
	 * that branch satisfies as additional conditions, so it applies only to
	 * the merged paths that came from that branch.
	 *
	 * When no single expression tells the branches apart, a set of them can:
	 * the branch's types of the guards and the target of an other-branch holder
	 * whose consequent the branch's type of that target contradicts. The
	 * branch's state of the differing expressions holds under such a set too.
	 *
	 * @param array<string, ConditionalExpressionHolder[]> $conditionalExpressions
	 * @param array<string, ConditionalExpressionHolder[]> $branchConditionalExpressions
	 * @param array<string, ConditionalExpressionHolder[]> $otherConditionalExpressions
	 * @param array<string, ExpressionTypeHolder> $branchExpressionTypes
	 * @param array<string, ExpressionTypeHolder> $otherExpressionTypes
	 * @param array<string, ExpressionTypeHolder> $mergedExpressionTypes
	 * @param array<string, true> $differingKeys
	 * @return array<string, ConditionalExpressionHolder[]>
	 */
	public static function conjoinBranchGuards(
		array $conditionalExpressions,
		array $branchConditionalExpressions,
		array $otherConditionalExpressions,
		array $branchExpressionTypes,
		array $otherExpressionTypes,
		array $mergedExpressionTypes,
		array $differingKeys,
	): array
	{
		$hasLiftable = false;
		foreach ($branchConditionalExpressions as $exprString => $holders) {
			foreach ($holders as $key => $holder) {
				if (!isset($conditionalExpressions[$exprString][$key]) && $holder->getTypeHolder()->getExpr() instanceof Variable) {
					$hasLiftable = true;
					break 2;
				}
			}
		}

		// a single guard usually tells the branches apart at once; scanning the
		// other branch's holders for a guard set is the costly step
		$branchGuards = self::createBranchGuards($branchExpressionTypes, $otherExpressionTypes, $differingKeys);
		if ($branchGuards === []) {
			$branchGuards = self::createBranchGuardSet($branchExpressionTypes, $otherConditionalExpressions, $differingKeys);
			foreach ($branchGuards as $guardSet) {
				foreach (array_keys($differingKeys) as $exprString) {
					// the set already narrows its own expressions
					if (array_key_exists($exprString, $guardSet)) {
						continue;
					}
					if (array_key_exists($exprString, $branchExpressionTypes)) {
						$typeHolder = $branchExpressionTypes[$exprString];
					} elseif (array_key_exists($exprString, $mergedExpressionTypes) && self::canBeUndefined($mergedExpressionTypes[$exprString]->getExpr())) {
						$typeHolder = new ExpressionTypeHolder($mergedExpressionTypes[$exprString]->getExpr(), new ErrorType(), TrinaryLogic::createNo());
					} else {
						continue;
					}

					$holder = new ConditionalExpressionHolder($guardSet, $typeHolder);
					$conditionalExpressions[$exprString][$holder->getKey()] = $holder;
				}
			}
		}
		if (!$hasLiftable) {
			return $conditionalExpressions;
		}

		foreach ($branchConditionalExpressions as $exprString => $holders) {
			foreach ($holders as $key => $holder) {
				// already kept, by the intersection or the rescues before
				if (isset($conditionalExpressions[$exprString][$key])) {
					continue;
				}
				// holders about other expressions are many and seldom matched with more guards - not worth their cost
				if (!$holder->getTypeHolder()->getExpr() instanceof Variable) {
					continue;
				}

				// a consequent the branch's own state of the target contradicts means the
				// guards cannot hold in the branch - the holder tells nothing about its paths
				$typeHolder = $holder->getTypeHolder();
				if (array_key_exists($exprString, $branchExpressionTypes)) {
					$branchTargetHolder = $branchExpressionTypes[$exprString];
					if ($typeHolder->getCertainty()->no()
						? $branchTargetHolder->getCertainty()->yes()
						: $typeHolder->getType()->isSuperTypeOf($branchTargetHolder->getType())->no()
					) {
						continue;
					}
				}

				$guards = $holder->getConditionExpressionTypeHolders();
				foreach ($guards as $guardHolder) {
					// matches only in unreachable code, where it would decide what is reported there
					if ($guardHolder->getType() instanceof NeverType) {
						continue 2;
					}
				}

				foreach ($branchGuards as $guardSet) {
					// each merge a holder survives this way adds guards - past the limit it is dropped
					if (count($guards) + count($guardSet) > self::CONDITIONAL_EXPRESSION_GUARDS_LIMIT) {
						continue;
					}
					// a guard on the target narrows it already
					if (array_key_exists($exprString, $guardSet)) {
						continue;
					}
					foreach (array_keys($guardSet) as $guardExprString) {
						// a guard replacing the holder's own guard on the same expression would widen it
						if (array_key_exists($guardExprString, $guards)) {
							continue 2;
						}
					}

					$conjoined = new ConditionalExpressionHolder($guards + $guardSet, $holder->getTypeHolder());
					$conditionalExpressions[$exprString][$conjoined->getKey()] = $conjoined;
				}
			}
		}

		return $conditionalExpressions;
	}

	/**
	 * When no single expression tells the branches apart, a set of them can: the
	 * branch's types of the guards and the target of an other-branch holder
	 * whose consequent the branch's type of that target contradicts.
	 *
	 * @param array<string, ExpressionTypeHolder> $branchExpressionTypes
	 * @param array<string, ConditionalExpressionHolder[]> $otherConditionalExpressions
	 * @param array<string, true> $differingKeys
	 * @return list<array<string, ExpressionTypeHolder>>
	 */
	private static function createBranchGuardSet(array $branchExpressionTypes, array $otherConditionalExpressions, array $differingKeys): array
	{
		foreach ($otherConditionalExpressions as $targetExprString => $holders) {
			$targetExprString = (string) $targetExprString; // @phpstan-ignore cast.useless
			if (!array_key_exists($targetExprString, $differingKeys) || !array_key_exists($targetExprString, $branchExpressionTypes)) {
				continue;
			}
			$branchTargetType = $branchExpressionTypes[$targetExprString]->getType();

			foreach ($holders as $holder) {
				$guards = $holder->getConditionExpressionTypeHolders();
				// the cheap lookups before comparing any types
				foreach (array_keys($guards) as $guardExprString) {
					if (!array_key_exists($guardExprString, $differingKeys) || !array_key_exists($guardExprString, $branchExpressionTypes)) {
						continue 2;
					}
				}

				$typeHolder = $holder->getTypeHolder();
				// the consequent holds on the other branch, so the branch's type of the target must contradict it
				if (!$typeHolder->getCertainty()->no() && !$typeHolder->getType()->isSuperTypeOf($branchTargetType)->no()) {
					continue;
				}

				$guardSet = [];
				foreach ($guards as $guardExprString => $guardHolder) {
					// the guards must hold on every other-branch path the set matches, for the consequent to rule them out
					if (!$guardHolder->getType()->isSuperTypeOf($branchExpressionTypes[$guardExprString]->getType())->yes()) {
						continue 2;
					}
					$guardSet[$guardExprString] = ExpressionTypeHolder::createYes($guardHolder->getExpr(), $branchExpressionTypes[$guardExprString]->getType());
				}
				$guardSet[$targetExprString] = ExpressionTypeHolder::createYes($typeHolder->getExpr(), $branchTargetType);

				// one set keeps the holders from multiplying with every merge
				return [$guardSet];
			}
		}

		return [];
	}

	/**
	 * An expression with a type the other branch cannot produce, narrowed to
	 * that type - a variable when there is one, as conditions narrow those.
	 *
	 * @param array<string, ExpressionTypeHolder> $branchExpressionTypes
	 * @param array<string, ExpressionTypeHolder> $otherExpressionTypes
	 * @param array<string, true> $differingKeys
	 * @return list<array<string, ExpressionTypeHolder>>
	 */
	private static function createBranchGuards(array $branchExpressionTypes, array $otherExpressionTypes, array $differingKeys): array
	{
		$variables = [];
		$others = [];
		foreach (array_keys($differingKeys) as $exprString) {
			if (!array_key_exists($exprString, $branchExpressionTypes) || !array_key_exists($exprString, $otherExpressionTypes)) {
				continue;
			}
			$expr = $branchExpressionTypes[$exprString]->getExpr();
			// no condition narrows it
			if ($expr instanceof VirtualNode) {
				continue;
			}
			if ($expr instanceof Variable) {
				$variables[] = $exprString;
			} else {
				$others[] = $exprString;
			}
		}

		foreach ([...$variables, ...$others] as $exprString) {
			$otherType = $otherExpressionTypes[$exprString]->getType();
			$remainder = self::createGuardType($branchExpressionTypes[$exprString]->getType(), $otherType);
			// createGuardType() keeps the whole branch type when the difference is not
			// representable - only a remainder the other branch cannot produce tells them apart
			if (!$otherType->isSuperTypeOf($remainder)->no()) {
				continue;
			}

			// one guard keeps the holders from multiplying with every merge
			return [[$exprString => ExpressionTypeHolder::createYes($branchExpressionTypes[$exprString]->getExpr(), $remainder)]];
		}

		return [];
	}

	/**
	 * Only a variable can be undefined. Any other expression missing from a
	 * branch is just untracked there - a certainty-No conditional for it would,
	 * once its guard matches, discard a narrowing made after the merge.
	 */
	private static function canBeUndefined(Expr $expr): bool
	{
		return $expr instanceof Variable && is_string($expr->name);
	}

	/**
	 * Mirrors the former MutatingScope::createConditionalExpressions().
	 *
	 * @param array<string, ConditionalExpressionHolder[]> $conditionalExpressions
	 * @param array<string, ExpressionTypeHolder> $ourExpressionTypes
	 * @param array<string, ExpressionTypeHolder> $theirExpressionTypes
	 * @param array<string, ExpressionTypeHolder> $mergedExpressionTypes
	 * @param array<string, true> $differingKeys
	 * @return array<string, ConditionalExpressionHolder[]>
	 */
	public static function createConditionalExpressions(
		array $conditionalExpressions,
		array $ourExpressionTypes,
		array $theirExpressionTypes,
		array $mergedExpressionTypes,
		array $differingKeys,
	): array
	{
		$newVariableTypes = $ourExpressionTypes;
		$differingExprStrings = array_keys($differingKeys);

		// A guard needs its expression certainly defined in both branches. Collect
		// those keys once - the guard loop below walks only them, and without any
		// neither target loop can add a holder, which skips the passes over every key.
		$guardCandidates = [];
		foreach ($differingExprStrings as $exprString) {
			if (
				!array_key_exists($exprString, $newVariableTypes)
				|| !array_key_exists($exprString, $theirExpressionTypes)
				|| !$newVariableTypes[$exprString]->getCertainty()->yes()
				|| !$theirExpressionTypes[$exprString]->getCertainty()->yes()
			) {
				continue;
			}
			$guardCandidates[] = $exprString;
		}
		if ($guardCandidates === []) {
			return $conditionalExpressions;
		}

		// A guard is only ever consumed paired with a target: a *different* key in
		// the first target loop below, any key in the second one. Deriving a guard
		// costs a TypeCombinator::remove() of the two branch types - the most
		// expensive step of the merge - so settle which keys can be targets with
		// the cheap checks first, bail out when none can, and skip the subtraction
		// for a guard no target can pair with. The first target loop reuses this
		// set instead of repeating the checks.
		$targets = [];
		$hasUndefinedTarget = false;
		foreach ($differingExprStrings as $exprString) {
			if (!array_key_exists($exprString, $newVariableTypes)) {
				if (
					array_key_exists($exprString, $mergedExpressionTypes)
					&& self::canBeUndefined($mergedExpressionTypes[$exprString]->getExpr())
				) {
					$hasUndefinedTarget = true;
				}
				continue;
			}
			$targetHolder = $newVariableTypes[$exprString];
			if ($targetHolder->getExpr() instanceof VirtualNode) {
				continue;
			}
			if (
				array_key_exists($exprString, $mergedExpressionTypes)
				&& $mergedExpressionTypes[$exprString]->equals($targetHolder)
			) {
				continue;
			}
			$targets[$exprString] = true;
		}
		if (!$hasUndefinedTarget && count($targets) === 0) {
			return $conditionalExpressions;
		}
		$onlySelfIsTarget = !$hasUndefinedTarget && count($targets) === 1;

		// When our-branch type is a subtype of their-branch type, the union
		// absorbs it (merged === their). Such a variable cannot be a *guard* —
		// its branch set difference below comes out empty — but it remains a
		// valid conditional *target*; the flag also lets the target loop skip
		// pairing these absorbed targets with constant-array guards.
		$guardsToExclude = [];
		foreach ($differingExprStrings as $exprString) {
			if (!array_key_exists($exprString, $theirExpressionTypes)) {
				continue;
			}
			$holder = $theirExpressionTypes[$exprString];
			if (!array_key_exists($exprString, $mergedExpressionTypes)) {
				continue;
			}

			if (!$mergedExpressionTypes[$exprString]->equalTypes($holder)) {
				continue;
			}

			if (
				array_key_exists($exprString, $newVariableTypes)
				&& !$newVariableTypes[$exprString]->getCertainty()->equals($holder->getCertainty())
				&& $newVariableTypes[$exprString]->equalTypes($holder)
			) {
				continue;
			}

			$guardsToExclude[$exprString] = true;
		}

		$typeGuards = [];
		// with no their-branch entry the merged holder keeps our type with lowered
		// certainty, so no later type assertion can tell the branches apart - the
		// candidates are certain in both branches
		foreach ($guardCandidates as $exprString) {
			$holder = $newVariableTypes[$exprString];
			if ($holder->getExpr() instanceof VirtualNode) {
				continue;
			}
			if (!array_key_exists($exprString, $mergedExpressionTypes)) {
				continue;
			}
			if (array_key_exists($exprString, $guardsToExclude)) {
				continue;
			}

			$theirHolder = $theirExpressionTypes[$exprString];
			if ($holder->equalTypes($theirHolder)) {
				continue;
			}

			if ($onlySelfIsTarget && array_key_exists($exprString, $targets)) {
				// the sole target is this very key, which the target loop unsets from
				// its own guard set - no pairing can use this guard
				continue;
			}

			// The set difference between the branch types is the part of our type
			// the other branch cannot produce: observing it later proves this
			// branch was taken, even when the full branch types overlap - so a
			// representable remainder makes a sound guard where the full type
			// would not (the full our-branch type may even equal the merged
			// type). When the subtraction is not representable, createGuardType()
			// keeps our full type and the merged-type comparison below restores
			// the long-standing behavior for such guards.
			$remainder = self::createGuardType($holder->getType(), $theirHolder->getType());
			if ($remainder instanceof NeverType) {
				continue;
			}
			if ($mergedExpressionTypes[$exprString]->getType()->equals($remainder)) {
				// matching this guard later would not discriminate the branches -
				// the merged scope already guarantees it
				continue;
			}

			$typeGuards[$exprString] = $remainder === $holder->getType()
				? $holder
				: ExpressionTypeHolder::createYes($holder->getExpr(), $remainder);
		}

		if (count($typeGuards) === 0) {
			return $conditionalExpressions;
		}

		// Both isSuperTypeOf() checks below depend only on the guard (and its
		// their-branch type), not on the target $exprString, so their results are
		// invariant across the target loop. Cache them per guard to avoid
		// recomputing expensive supertype checks on big union / constant-array
		// types once per (target, guard) pair.
		$guardIsSuperTypeOfTheirExprCache = [];
		$theirExprIsSuperTypeOfGuardCache = [];

		// The holders below are keyed by ConditionalExpressionHolder::getKey(),
		// which describes both the guard and the target type of each pair. Build
		// the same key from the guard part described once per guard and the
		// target part described once per target instead of once per pair - the
		// descriptions of big constant arrays dominate the merge otherwise.
		$guardKeyPrefixes = [];

		foreach (array_keys($targets) as $exprString) {
			$holder = $newVariableTypes[$exprString];

			$variableTypeGuards = $typeGuards;
			unset($variableTypeGuards[$exprString]);

			if (count($variableTypeGuards) === 0) {
				continue;
			}

			$targetKeySuffix = null;

			$exprIsGuardExcluded = array_key_exists($exprString, $guardsToExclude);
			foreach ($variableTypeGuards as $guardExprString => $guardHolder) {
				// A subtype-absorbed target (kept only for re-narrowing) paired with a
				// constant-array guard never helps: such a guard represents a unique
				// literal value that is not re-asserted as a condition later, yet the
				// downstream isSuperTypeOf() guard machinery pays to compare these
				// (potentially huge) constant arrays on every branch merge. Skip them.
				if ($exprIsGuardExcluded && $guardHolder->getType()->isConstantArray()->yes()) {
					continue;
				}

				if (
					array_key_exists($guardExprString, $theirExpressionTypes)
					&& $theirExpressionTypes[$guardExprString]->getCertainty()->yes()
				) {
					$guardIsSuperTypeOfTheirExpr = $guardIsSuperTypeOfTheirExprCache[$guardExprString] ??= $guardHolder->getType()->isSuperTypeOf($theirExpressionTypes[$guardExprString]->getType());

					// The reverse isSuperTypeOf() check is expensive on big union /
					// constant-array types, so it is evaluated last and only when the
					// cheaper forward-based conditions did not already decide.
					if (
						$guardIsSuperTypeOfTheirExpr->yes()
						|| (
							array_key_exists($exprString, $theirExpressionTypes)
							&& $theirExpressionTypes[$exprString]->getCertainty()->yes()
							&& !$guardIsSuperTypeOfTheirExpr->no()
						)
						|| (
							!array_key_exists($exprString, $theirExpressionTypes)
							&& $holder->getType()->equals($guardHolder->getType())
							&& !$guardIsSuperTypeOfTheirExpr->no()
						)
						|| ($theirExprIsSuperTypeOfGuardCache[$guardExprString] ??= $theirExpressionTypes[$guardExprString]->getType()->isSuperTypeOf($guardHolder->getType()))->yes()
					) {
						continue;
					}
				}

				$targetKeySuffix ??= self::conditionalExpressionKeySuffix($holder);
				$guardKeyPrefixes[$guardExprString] ??= self::conditionalExpressionKeyPrefix($guardExprString, $guardHolder);
				$conditionalExpressions[$exprString][$guardKeyPrefixes[$guardExprString] . $targetKeySuffix] = new ConditionalExpressionHolder([$guardExprString => $guardHolder], $holder);
			}
		}

		foreach ($differingExprStrings as $exprString) {
			if (!array_key_exists($exprString, $mergedExpressionTypes)) {
				continue;
			}
			$mergedExprTypeHolder = $mergedExpressionTypes[$exprString];
			if (array_key_exists($exprString, $ourExpressionTypes)) {
				continue;
			}
			if (!self::canBeUndefined($mergedExprTypeHolder->getExpr())) {
				continue;
			}

			$undefinedHolder = new ExpressionTypeHolder($mergedExprTypeHolder->getExpr(), new ErrorType(), TrinaryLogic::createNo());
			$targetKeySuffix = self::conditionalExpressionKeySuffix($undefinedHolder);
			foreach ($typeGuards as $guardExprString => $guardHolder) {
				$guardKeyPrefixes[$guardExprString] ??= self::conditionalExpressionKeyPrefix($guardExprString, $guardHolder);
				$conditionalExpressions[$exprString][$guardKeyPrefixes[$guardExprString] . $targetKeySuffix] = new ConditionalExpressionHolder([$guardExprString => $guardHolder], $undefinedHolder);
			}
		}

		return $conditionalExpressions;
	}

	/** The part of ConditionalExpressionHolder::getKey() a single-guard holder's guard contributes. */
	private static function conditionalExpressionKeyPrefix(string $guardExprString, ExpressionTypeHolder $guardHolder): string
	{
		return $guardExprString . '=' . $guardHolder->getType()->describe(VerbosityLevel::precise());
	}

	/** The part of ConditionalExpressionHolder::getKey() the target holder contributes. */
	private static function conditionalExpressionKeySuffix(ExpressionTypeHolder $typeHolder): string
	{
		return ' => ' . $typeHolder->getType()->describe(VerbosityLevel::precise()) . ' (' . $typeHolder->getCertainty()->describe() . ')';
	}

	/**
	 * The part of our branch type the other branch cannot produce.
	 *
	 * Constant-array members are subtracted whole: one the other branch can
	 * produce some values of is left out instead of being subtracted, because
	 * TypeCombinator::remove() can express what remains of it only by
	 * enumerating its finite values - up to CALCULATE_SCALARS_LIMIT concrete
	 * arrays per member, which every later merge then compares, keys and
	 * carries. Leaving it out keeps the guard sound: it stays a subset of the
	 * set difference.
	 */
	private static function createGuardType(Type $ourType, Type $theirType): Type
	{
		$ourMembers = $ourType instanceof UnionType && !$ourType instanceof TemplateType ? $ourType->getTypes() : [$ourType];
		$guardMembers = [];
		$otherMembers = [];
		foreach ($ourMembers as $ourMember) {
			if (!$ourMember->isConstantArray()->yes()) {
				$otherMembers[] = $ourMember;
				continue;
			}
			if (!$theirType->isSuperTypeOf($ourMember)->no()) {
				continue;
			}
			$guardMembers[] = $ourMember;
		}

		if (count($otherMembers) === count($ourMembers)) {
			return TypeCombinator::remove($ourType, $theirType);
		}
		if ($otherMembers !== []) {
			$otherRemainder = TypeCombinator::remove(count($otherMembers) === 1 ? $otherMembers[0] : new UnionType($otherMembers), $theirType);
			if ($otherRemainder instanceof UnionType && !$otherRemainder instanceof TemplateType) {
				foreach ($otherRemainder->getTypes() as $otherRemainderMember) {
					$guardMembers[] = $otherRemainderMember;
				}
			} elseif (!$otherRemainder instanceof NeverType) {
				$guardMembers[] = $otherRemainder;
			}
		} elseif (count($guardMembers) === count($ourMembers)) {
			return $ourType;
		}

		if ($guardMembers === []) {
			return new NeverType();
		}
		if (count($guardMembers) === 1) {
			return $guardMembers[0];
		}

		return new UnionType($guardMembers);
	}

	/**
	 * The scan of MutatingScope::invalidateMethodsOnExpression(): drops tracked
	 * expressions that read a method call on the invalidated key, and the conditional
	 * expressions about them or conditioned on them, or returns null when nothing changed.
	 *
	 * @param array<string, ExpressionTypeHolder> $expressionTypes
	 * @param array<string, ExpressionTypeHolder> $nativeExpressionTypes
	 * @param array<string, ConditionalExpressionHolder[]> $conditionalExpressions
	 * @return array{array<string, ExpressionTypeHolder>, array<string, ExpressionTypeHolder>, array<string, ConditionalExpressionHolder[]>}|null
	 */
	public static function invalidateMethodsOnExpression(
		ExprPrinter $exprPrinter,
		string $exprStringToInvalidate,
		array $expressionTypes,
		array $nativeExpressionTypes,
		array $conditionalExpressions,
	): ?array
	{
		$invalidated = false;

		// Same compositional-key shortcut as in invalidateExpressionEntries(): a method
		// call's key embeds its receiver's key verbatim, so when the invalidated key
		// does not occur in the entry's key, the receiver cannot match and the entry
		// can be kept without re-printing the receiver.
		$canUseKeyPrefilter = !self::keyMayHideSubExpressions($exprStringToInvalidate)
			&& !str_contains($exprStringToInvalidate, '/*');

		foreach ($expressionTypes as $exprString => $exprTypeHolder) {
			$exprString = (string) $exprString; // @phpstan-ignore cast.useless
			if (
				$canUseKeyPrefilter
				&& !str_contains($exprString, $exprStringToInvalidate)
				&& !self::keyMayHideSubExpressions($exprString)
			) {
				continue;
			}
			if (!self::readsMethodCallOn($exprTypeHolder->getExpr(), $exprPrinter, $exprStringToInvalidate)) {
				continue;
			}

			unset($expressionTypes[$exprString]);
			unset($nativeExpressionTypes[$exprString]);
			$invalidated = true;
		}

		foreach ($conditionalExpressions as $conditionalExprString => $holders) {
			$conditionalExprString = (string) $conditionalExprString; // @phpstan-ignore cast.useless
			foreach ($holders as $key => $holder) {
				$key = (string) $key;
				if (
					$canUseKeyPrefilter
					&& !str_contains($conditionalExprString, $exprStringToInvalidate)
					&& !str_contains($key, $exprStringToInvalidate)
					&& !self::keyMayHideSubExpressions($conditionalExprString)
					&& !self::keyMayHideSubExpressions($key)
				) {
					continue;
				}
				$drop = self::readsMethodCallOn($holder->getTypeHolder()->getExpr(), $exprPrinter, $exprStringToInvalidate);
				foreach ($holder->getConditionExpressionTypeHolders() as $conditionTypeHolder) {
					if ($drop) {
						break;
					}
					$drop = self::readsMethodCallOn($conditionTypeHolder->getExpr(), $exprPrinter, $exprStringToInvalidate);
				}
				if (!$drop) {
					continue;
				}

				unset($conditionalExpressions[$conditionalExprString][$key]);
				if (count($conditionalExpressions[$conditionalExprString]) === 0) {
					unset($conditionalExpressions[$conditionalExprString]);
				}
				$invalidated = true;
			}
		}

		if (!$invalidated) {
			return null;
		}

		return [$expressionTypes, $nativeExpressionTypes, $conditionalExpressions];
	}

	/**
	 * Whether the expression is a method call on the invalidated receiver, or a fetch
	 * or call on what such a call returned - like '$cache->current()->result'.
	 */
	private static function readsMethodCallOn(Expr $expr, ExprPrinter $exprPrinter, string $exprStringToInvalidate): bool
	{
		while (
			$expr instanceof MethodCall
			|| $expr instanceof Expr\NullsafeMethodCall
			|| $expr instanceof PropertyFetch
			|| $expr instanceof NullsafePropertyFetch
			|| $expr instanceof Expr\ArrayDimFetch
		) {
			if ($expr instanceof MethodCall && self::nodeKey($expr->var, $exprPrinter) === $exprStringToInvalidate) {
				return true;
			}
			$expr = $expr->var;
		}

		return false;
	}

	/**
	 * Whether the compositional-key prefilter cannot be trusted for this key: a
	 * `__phpstan...` virtual-node key outside the known compositional prefixes
	 * may hide sub-expressions whose printed form does not occur in the key.
	 */
	private static function keyMayHideSubExpressions(string $exprString): bool
	{
		$offset = 0;
		while (($pos = strpos($exprString, '__phpstan', $offset)) !== false) {
			foreach (self::COMPOSITIONAL_VIRTUAL_KEY_PREFIXES as $prefix) {
				if (substr_compare($exprString, $prefix, $pos, strlen($prefix)) === 0) {
					$offset = $pos + strlen($prefix);
					continue 2;
				}
			}

			return true;
		}

		return false;
	}

	public static function getIntertwinedRefRootVariableName(Expr $expr): ?string
	{
		if ($expr instanceof Variable && is_string($expr->name)) {
			return $expr->name;
		}
		if ($expr instanceof Expr\ArrayDimFetch) {
			return self::getIntertwinedRefRootVariableName($expr->var);
		}
		return null;
	}

	/**
	 * The scan of MutatingScope::invalidateExpression(): computes the tables
	 * with the invalidated entries removed, or null when nothing changed.
	 *
	 * @param array<string, ExpressionTypeHolder> $expressionTypes
	 * @param array<string, ExpressionTypeHolder> $nativeExpressionTypes
	 * @param array<string, ConditionalExpressionHolder[]> $conditionalExpressions
	 * @param array<string, true>|null $preservedPropertyNames
	 * @return array{array<string, ExpressionTypeHolder>, array<string, ExpressionTypeHolder>, array<string, ConditionalExpressionHolder[]>}|null
	 */
	public static function invalidateExpressionEntries(
		MutatingScope $scope,
		ExprPrinter $exprPrinter,
		string $exprStringToInvalidate,
		Expr $expressionToInvalidate,
		bool $requireMoreCharacters,
		?ClassReflection $invalidatingClass,
		array $expressionTypes,
		array $nativeExpressionTypes,
		array $conditionalExpressions,
		bool $keepPropertyFetches = false,
		?array $preservedPropertyNames = null,
	): ?array
	{
		$invalidated = false;

		// Compositional-key shortcut mirroring shouldInvalidateExpression(): outside
		// the carve-outs, a key that does not contain the invalidated key as a
		// substring cannot belong to an expression containing the invalidated one,
		// so the per-expression check can be skipped without being called.
		$canUseKeyPrefilter = $exprStringToInvalidate !== '$this'
			&& !self::keyMayHideSubExpressions($exprStringToInvalidate)
			&& !str_contains($exprStringToInvalidate, '/*');

		foreach ($expressionTypes as $exprString => $exprTypeHolder) {
			$exprString = (string) $exprString; // @phpstan-ignore cast.useless
			if (
				$canUseKeyPrefilter
				&& !str_contains($exprString, $exprStringToInvalidate)
				&& !self::keyMayHideSubExpressions($exprString)
			) {
				continue;
			}
			if (!self::shouldInvalidateExpression($scope, $exprPrinter, $exprStringToInvalidate, $expressionToInvalidate, $exprTypeHolder->getExpr(), $exprString, $requireMoreCharacters, $invalidatingClass, $keepPropertyFetches, $preservedPropertyNames)) {
				continue;
			}

			unset($expressionTypes[$exprString]);
			unset($nativeExpressionTypes[$exprString]);
			$invalidated = true;
		}

		// With the same shortcut, only a holder with a guard whose key contains the
		// invalidated key can lose it - found through the distinct guards instead of
		// through every holder.
		$suspectHolders = null;
		if ($canUseKeyPrefilter) {
			$suspectHolders = [];
			foreach (self::getGuardIndex($conditionalExpressions) as $guardExprString => $guardedHolders) {
				$guardExprString = (string) $guardExprString; // @phpstan-ignore cast.useless
				if (!str_contains($guardExprString, $exprStringToInvalidate) && !self::keyMayHideSubExpressions($guardExprString)) {
					continue;
				}
				foreach ($guardedHolders as $guardedExprString => $holderKeys) {
					$suspectHolders[$guardedExprString] = ($suspectHolders[$guardedExprString] ?? []) + $holderKeys;
				}
			}
		}

		$newConditionalExpressions = [];
		foreach ($conditionalExpressions as $conditionalExprString => $holders) {
			if (count($holders) === 0) {
				continue;
			}
			$conditionalExprString = (string) $conditionalExprString; // @phpstan-ignore cast.useless
			if (
				!$canUseKeyPrefilter
				|| str_contains($conditionalExprString, $exprStringToInvalidate)
				|| self::keyMayHideSubExpressions($conditionalExprString)
			) {
				$firstHolder = $holders[array_key_first($holders)]->getTypeHolder();
				if (self::shouldInvalidateExpression($scope, $exprPrinter, $exprStringToInvalidate, $expressionToInvalidate, $firstHolder->getExpr(), self::nodeKey($firstHolder->getExpr(), $exprPrinter), $requireMoreCharacters, $invalidatingClass, $keepPropertyFetches, $preservedPropertyNames)) {
					$invalidated = true;
					continue;
				}
			}
			if ($suspectHolders !== null && !array_key_exists($conditionalExprString, $suspectHolders)) {
				$newConditionalExpressions[$conditionalExprString] = $holders;
				continue;
			}
			// Lazily materialized: stays null while every holder seen so far is kept (so far
			// always the first $keptCount ones), so the common no-drop case reuses the
			// original array instead of rebuilding it holder by holder.
			$filteredHolders = null;
			$keptCount = 0;
			foreach ($holders as $key => $holder) {
				// none of the holder's conditions can contain the invalidated expression
				if ($suspectHolders !== null && !isset($suspectHolders[$conditionalExprString][$key])) {
					if ($filteredHolders !== null) {
						$filteredHolders[$key] = $holder;
					} else {
						$keptCount++;
					}
					continue;
				}
				$shouldKeep = true;
				$conditionalTypeHolders = $holder->getConditionExpressionTypeHolders();
				foreach ($conditionalTypeHolders as $conditionalTypeHolderExprString => $conditionalTypeHolder) {
					if (self::shouldInvalidateExpression($scope, $exprPrinter, $exprStringToInvalidate, $expressionToInvalidate, $conditionalTypeHolder->getExpr(), $conditionalTypeHolderExprString, invalidatingClass: $invalidatingClass, keepPropertyFetches: $keepPropertyFetches, preservedPropertyNames: $preservedPropertyNames)) {
						$invalidated = true;
						$shouldKeep = false;
						break;
					}
				}
				if ($shouldKeep) {
					if ($filteredHolders !== null) {
						$filteredHolders[$key] = $holder;
					} else {
						$keptCount++;
					}
					continue;
				}

				$filteredHolders ??= array_slice($holders, 0, $keptCount, true);
			}
			if ($filteredHolders === null) {
				$newConditionalExpressions[$conditionalExprString] = $holders;
				continue;
			}
			if (count($filteredHolders) <= 0) {
				continue;
			}

			$newConditionalExpressions[$conditionalExprString] = $filteredHolders;
		}

		if (!$invalidated) {
			return null;
		}

		return [$expressionTypes, $nativeExpressionTypes, $newConditionalExpressions];
	}

	/**
	 * Depth-first pre-order search for the invalidated expression, replacing a
	 * NodeFinder::findFirst() call - this runs for every (stored expression,
	 * invalidated expression) pair whose keys pass the substring pre-filter,
	 * so the traverser/visitor machinery overhead was significant.
	 *
	 * @param class-string<Expr> $expressionToInvalidateClass
	 */
	private static function containsExpressionToInvalidate(Scope $scope, ExprPrinter $exprPrinter, Node $node, string $expressionToInvalidateClass, string $exprStringToInvalidate): bool
	{
		if (
			$exprStringToInvalidate === '$this'
			&& $node instanceof Name
			&& (
				in_array($node->toLowerString(), ['self', 'static', 'parent'], true)
				|| ($scope->getClassReflection() !== null && $scope->getClassReflection()->is($scope->resolveName($node)))
			)
		) {
			return true;
		}

		if (
			$node instanceof $expressionToInvalidateClass
			&& self::nodeKey($node, $exprPrinter) === $exprStringToInvalidate
		) {
			return true;
		}

		foreach ($node->getSubNodeNames() as $subNodeName) {
			$subNode = $node->$subNodeName;
			if ($subNode instanceof Node) {
				if (self::containsExpressionToInvalidate($scope, $exprPrinter, $subNode, $expressionToInvalidateClass, $exprStringToInvalidate)) {
					return true;
				}
			} elseif (is_array($subNode)) {
				foreach ($subNode as $subNodeItem) {
					if (
						$subNodeItem instanceof Node
						&& self::containsExpressionToInvalidate($scope, $exprPrinter, $subNodeItem, $expressionToInvalidateClass, $exprStringToInvalidate)
					) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * Mirrors the former MutatingScope::shouldInvalidateExpression().
	 *
	 * @param array<string, true>|null $preservedPropertyNames
	 */
	public static function shouldInvalidateExpression(MutatingScope $scope, ExprPrinter $exprPrinter, string $exprStringToInvalidate, Expr $exprToInvalidate, Expr $expr, string $exprString, bool $requireMoreCharacters = false, ?ClassReflection $invalidatingClass = null, bool $keepPropertyFetches = false, ?array $preservedPropertyNames = null): bool
	{
		if (
			$expr instanceof IntertwinedVariableByReferenceWithExpr
			&& $exprToInvalidate instanceof Variable
			&& is_string($exprToInvalidate->name)
			&& (
				$expr->getVariableName() === $exprToInvalidate->name
				|| self::getIntertwinedRefRootVariableName($expr->getExpr()) === $exprToInvalidate->name
				|| self::getIntertwinedRefRootVariableName($expr->getAssignedExpr()) === $exprToInvalidate->name
			)
		) {
			return false;
		}

		if ($requireMoreCharacters && $exprStringToInvalidate === $exprString) {
			return false;
		}

		if (
			$requireMoreCharacters
			&& $expr instanceof ObjectAliasExpr
			&& (
				self::nodeKey($expr->getExpr(), $exprPrinter) === $exprStringToInvalidate
				|| self::nodeKey($expr->getAliasedExpr(), $exprPrinter) === $exprStringToInvalidate
			)
		) {
			// the object both sides hold may change, but they still hold the same one
			return false;
		}

		// Variables will not contain traversable expressions. skip the NodeFinder overhead
		if ($expr instanceof Variable && is_string($expr->name)) {
			if ($requireMoreCharacters) {
				// a variable cannot contain more than itself, and the exact match
				// was already rejected above - this also covers the '$this'
				// invalidation run for every impure method call, where the substring
				// gate below cannot be used
				return false;
			}

			return $exprStringToInvalidate === $exprString;
		}

		if ($keepPropertyFetches && self::isPropertyFetchChainOn($expr, $exprStringToInvalidate, $exprPrinter)) {
			return false;
		}

		if (
			$preservedPropertyNames !== null
			&& ($expr instanceof PropertyFetch || $expr instanceof NullsafePropertyFetch)
			&& $expr->name instanceof Node\Identifier
			&& isset($preservedPropertyNames[$expr->name->toString()])
			&& self::nodeKey($expr->var, $exprPrinter) === $exprStringToInvalidate
		) {
			// a property the called method cannot write, fetched directly on the receiver
			return false;
		}

		// nodeKey() is the pretty-printed expression, and the standard printer is
		// compositional: the key of any sub-expression appears verbatim as a substring of
		// the key of the expression containing it. So if the invalidated expression's key
		// does not appear anywhere in this expression's key, this expression cannot contain
		// it and we can skip the containment check below.
		// Carve-outs where that invariant does not hold:
		// - '$this' is special-cased in the visitor to also match self/static/parent,
		// - PHPStan's virtual nodes (printed as '__phpstan…') use non-compositional printers
		//   (e.g. a wrapped variable is printed by name, not as '$name'),
		// - keys carrying a nodeKey() suffix ('/*…*/') are not plain substrings.
		if (
			$exprStringToInvalidate !== '$this'
			&& !self::keyMayHideSubExpressions($exprStringToInvalidate)
			&& !str_contains($exprStringToInvalidate, '/*')
			&& !str_contains($exprString, $exprStringToInvalidate)
			&& !self::keyMayHideSubExpressions($exprString)
		) {
			return false;
		}

		if (!self::containsExpressionToInvalidate($scope, $exprPrinter, $expr, get_class($exprToInvalidate), $exprStringToInvalidate)) {
			return false;
		}

		if (
			$expr instanceof PropertyFetch
			&& $requireMoreCharacters
			&& $scope->isReadonlyPropertyFetch($expr, false)
		) {
			return false;
		}

		if (
			$invalidatingClass !== null
			&& $requireMoreCharacters
			&& $scope->isPrivatePropertyOfDifferentClass($expr, $invalidatingClass)
		) {
			return false;
		}

		return true;
	}

	/**
	 * Whether $expr is a chain of property fetches rooted at the invalidated
	 * expression, like '$this->foo', '$this->foo?->bar' or '$this->$name' for '$this'.
	 *
	 * Such an expression only reads state reachable through the object itself, so a
	 * callee that never receives the object - a static method, a static closure -
	 * cannot change it and it survives the invalidation. Anything else rooted at the
	 * object (a method call, an offset access) can observe static state and keeps
	 * being invalidated. A property name computed from anything but a plain variable
	 * could do the same, so it is not accepted either.
	 *
	 * Callers must still invalidate the object when they hand it to the callee as an
	 * argument. Reaching it through static state ('self::$instance = $this;' and then
	 * a static method writing through 'self::$instance') is not tracked - the same
	 * limitation every receiver other than '$this' has always had.
	 */
	private static function isPropertyFetchChainOn(Expr $expr, string $exprStringToInvalidate, ExprPrinter $exprPrinter): bool
	{
		if (!$expr instanceof PropertyFetch && !$expr instanceof NullsafePropertyFetch) {
			return false;
		}

		while ($expr instanceof PropertyFetch || $expr instanceof NullsafePropertyFetch) {
			if (
				!$expr->name instanceof Node\Identifier
				&& !($expr->name instanceof Variable && is_string($expr->name->name))
			) {
				return false;
			}

			$expr = $expr->var;
		}

		return self::nodeKey($expr, $exprPrinter) === $exprStringToInvalidate;
	}

	/**
	 * The conditional-expressions fixed-point matching of
	 * MutatingScope::applySpecifiedTypes().
	 *
	 * @param array<string, ConditionalExpressionHolder[]> $conditionalExpressions
	 * A holder with several guards also matches when the specification narrows
	 * some of them and the scope's state already satisfies the rest.
	 *
	 * @param array<string, ExpressionTypeHolder> $specifiedExpressions
	 * @param array<string, ExpressionTypeHolder> $scopeExpressionTypes
	 * @return array{array<string, ConditionalExpressionHolder[]>, array<string, ExpressionTypeHolder>}
	 */
	public static function matchConditionalExpressions(array $conditionalExpressions, array $specifiedExpressions, array $scopeExpressionTypes): array
	{
		$conditions = [];
		if ($specifiedExpressions === []) {
			// Every holder has at least one condition (enforced by the ConditionalExpressionHolder
			// constructor) and both matching passes require all of a holder's conditions to be
			// among the specified expressions, so nothing can ever match.
			return [$conditions, $specifiedExpressions];
		}
		$originallySpecifiedExprStrings = $specifiedExpressions;
		// A holder matches only with a guard among the specified expressions, so
		// only the expressions guarded by a specified one are candidates, and
		// after the first round only those guarded by an expression matched since.
		$guardedBy = self::getGuardIndex($conditionalExpressions);
		$candidates = [];
		foreach (array_keys($specifiedExpressions) as $specifiedExprString) {
			$candidates += $guardedBy[$specifiedExprString] ?? [];
		}
		$firstRound = true;
		$matchedInRound = [];
		$prevSpecifiedCount = -1;
		while (count($specifiedExpressions) !== $prevSpecifiedCount) {
			$prevSpecifiedCount = count($specifiedExpressions);
			if (!$firstRound) {
				$candidates = [];
				foreach (array_keys($matchedInRound) as $matchedExprString) {
					$candidates += $guardedBy[$matchedExprString] ?? [];
				}
			}
			$firstRound = false;
			if ($candidates === []) {
				break;
			}
			$matchedInRound = [];
			// in the table's order, as an expression matched earlier in a round
			// specifies a guard of the ones after it
			foreach ($conditionalExpressions as $conditionalExprString => $conditionalExpressionHolders) {
				if (array_key_exists($conditionalExprString, $conditions)) {
					continue;
				}
				if (!array_key_exists($conditionalExprString, $candidates)) {
					continue;
				}

				// Pass 1: Prefer exact matches
				foreach ($conditionalExpressionHolders as $conditionalExpression) {
					$conditionTypeHolders = $conditionalExpression->getConditionExpressionTypeHolders();
					// a holder no guard of which this specification narrows matched before, or never will -
					// inline, as it runs for every holder of the scope on every specification
					$hasSpecifiedGuard = false;
					foreach (array_keys($conditionTypeHolders) as $guardExprString) {
						if (array_key_exists($guardExprString, $specifiedExpressions)) {
							$hasSpecifiedGuard = true;
							break;
						}
						// a guard the scope does not have is not satisfied by it either
						if (!array_key_exists($guardExprString, $scopeExpressionTypes)) {
							break;
						}
					}
					if (!$hasSpecifiedGuard) {
						continue;
					}
					foreach ($conditionTypeHolders as $holderExprString => $conditionalTypeHolder) {
						if (!array_key_exists($holderExprString, $specifiedExpressions)) {
							if (!self::isGuardSatisfiedByScope($holderExprString, $conditionalTypeHolder, $scopeExpressionTypes)) {
								continue 2;
							}
							continue;
						}
						if (!$conditionalTypeHolder->equals($specifiedExpressions[$holderExprString])) {
							continue 2;
						}
					}
					if (
						$conditionalExpression->getTypeHolder()->getCertainty()->no()
						&& array_key_exists($conditionalExprString, $originallySpecifiedExprStrings)
					) {
						continue;
					}

					$conditions[$conditionalExprString][] = $conditionalExpression;
					// a holder narrows what the specification already established,
					// so the later holders keep matching against the specification
					if (array_key_exists($conditionalExprString, $originallySpecifiedExprStrings)) {
						continue;
					}
					$specifiedExpressions[$conditionalExprString] = array_key_exists($conditionalExprString, $specifiedExpressions)
						? self::addMatchedTypeHolder($specifiedExpressions, $scopeExpressionTypes, $conditionalExprString, $conditionalExpression)
						: $conditionalExpression->getTypeHolder();
				}

				// Pass 2: Supertype match. Only runs when Pass 1 found no exact match for this expression.
				if (!array_key_exists($conditionalExprString, $conditions)) {
					foreach ($conditionalExpressionHolders as $conditionalExpression) {
						$conditionTypeHolders = $conditionalExpression->getConditionExpressionTypeHolders();
						$hasSpecifiedGuard = false;
						foreach (array_keys($conditionTypeHolders) as $guardExprString) {
							if (array_key_exists($guardExprString, $specifiedExpressions)) {
								$hasSpecifiedGuard = true;
								break;
							}
							if (!array_key_exists($guardExprString, $scopeExpressionTypes)) {
								break;
							}
						}
						if (!$hasSpecifiedGuard) {
							continue;
						}
						foreach ($conditionTypeHolders as $holderExprString => $conditionalTypeHolder) {
							if (!array_key_exists($holderExprString, $specifiedExpressions)) {
								if (!self::isGuardSatisfiedByScope($holderExprString, $conditionalTypeHolder, $scopeExpressionTypes)) {
									continue 2;
								}
								continue;
							}
							if (
								!$conditionalTypeHolder->getCertainty()->equals($specifiedExpressions[$holderExprString]->getCertainty())
								|| !$conditionalTypeHolder->getType()->isSuperTypeOf($specifiedExpressions[$holderExprString]->getType())->yes()
							) {
								continue 2;
							}
						}
						if ($conditionalExpression->getTypeHolder()->getCertainty()->no()) {
							continue;
						}

						$conditions[$conditionalExprString][] = $conditionalExpression;
						if (array_key_exists($conditionalExprString, $originallySpecifiedExprStrings)) {
							continue;
						}
						$specifiedExpressions[$conditionalExprString] = array_key_exists($conditionalExprString, $specifiedExpressions)
							? self::addMatchedTypeHolder($specifiedExpressions, $scopeExpressionTypes, $conditionalExprString, $conditionalExpression)
							: $conditionalExpression->getTypeHolder();
					}
				}

				if (!array_key_exists($conditionalExprString, $conditions)) {
					continue;
				}
				$matchedInRound[$conditionalExprString] = true;
				$candidates += $guardedBy[$conditionalExprString] ?? [];
			}
		}

		return [$conditions, $specifiedExpressions];
	}

	/**
	 * Guard expression => expression it guards => holder key => true.
	 *
	 * A scope's holder table is matched and invalidated many times before it
	 * changes, so the index of the last few tables is kept. `===` finds a table
	 * that is the same array without comparing its contents.
	 *
	 * @param array<string, ConditionalExpressionHolder[]> $conditionalExpressions
	 * @return array<string, array<string, array<array-key, true>>>
	 */
	private static function getGuardIndex(array $conditionalExpressions): array
	{
		foreach (self::$guardIndexes as [$indexedConditionalExpressions, $guardIndex]) {
			if ($indexedConditionalExpressions === $conditionalExpressions) {
				return $guardIndex;
			}
		}

		$guardIndex = [];
		foreach ($conditionalExpressions as $exprString => $holders) {
			foreach ($holders as $key => $holder) {
				foreach (array_keys($holder->getConditionExpressionTypeHolders()) as $guardExprString) {
					$guardIndex[$guardExprString][$exprString][$key] = true;
				}
			}
		}

		array_unshift(self::$guardIndexes, [$conditionalExpressions, $guardIndex]);
		if (count(self::$guardIndexes) > self::GUARD_INDEX_CACHE_LIMIT) {
			array_pop(self::$guardIndexes);
		}

		return $guardIndex;
	}

	/** @param array<string, ExpressionTypeHolder> $scopeExpressionTypes */
	private static function isGuardSatisfiedByScope(string $exprString, ExpressionTypeHolder $guardHolder, array $scopeExpressionTypes): bool
	{
		return array_key_exists($exprString, $scopeExpressionTypes)
			&& $scopeExpressionTypes[$exprString]->getCertainty()->yes()
			&& $guardHolder->getType()->isSuperTypeOf($scopeExpressionTypes[$exprString]->getType())->yes();
	}

	/**
	 * A later holder matched for the same expression replaces the earlier one as its
	 * specification for the following rounds, unless the two consequents contradict
	 * each other. That happens only where the guards cannot all hold: a guard
	 * narrowed to never, in an unreachable branch, matches the guards of mutually
	 * exclusive holders at once. The expression is never there, so the expressions
	 * guarded by it do not follow whichever consequent matched last. Holders with no
	 * never guard are not checked, since their consequents cannot contradict.
	 *
	 * @param array<string, ExpressionTypeHolder> $specifiedExpressions
	 * @param array<string, ExpressionTypeHolder> $scopeExpressionTypes
	 */
	private static function addMatchedTypeHolder(array $specifiedExpressions, array $scopeExpressionTypes, string $exprString, ConditionalExpressionHolder $conditionalExpression): ExpressionTypeHolder
	{
		$typeHolder = $conditionalExpression->getTypeHolder();
		$hasNeverGuard = false;
		foreach (array_keys($conditionalExpression->getConditionExpressionTypeHolders()) as $guardExprString) {
			// a guard the specification does not narrow matched through the scope's state
			if (($specifiedExpressions[$guardExprString] ?? $scopeExpressionTypes[$guardExprString])->getType() instanceof NeverType) {
				$hasNeverGuard = true;
				break;
			}
		}
		if (!$hasNeverGuard) {
			return $typeHolder;
		}

		$previous = $specifiedExpressions[$exprString];
		$intersected = TypeCombinator::intersect($previous->getType(), $typeHolder->getType());
		if (!$intersected instanceof NeverType) {
			return $typeHolder;
		}

		return new ExpressionTypeHolder($previous->getExpr(), $intersected, $previous->getCertainty());
	}

}
