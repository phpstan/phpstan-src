<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
use PHPStan\Analyser\ExprHandler\BinaryOpHandler;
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
use PHPStan\Type\ConstantTypeHelper;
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
use function array_map;
use function array_slice;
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

	private const CONTAINS_SUPER_GLOBAL_ATTRIBUTE_NAME = 'containsSuperGlobal';

	/** Virtual-node key prefixes whose printers include all children verbatim. */
	// A prefix may be listed only when the printer emits every getSubNodeNames()
	// sub-node verbatim (or the node walks no sub-nodes at all). The foreach/
	// parameter original-value markers (__phpstanOriginalForeachKey etc.) hide a
	// synthesized Variable child on purpose - reassigning the variable must
	// invalidate them through containment - so they can never be listed here.
	private const COMPOSITIONAL_VIRTUAL_KEY_PREFIXES = ['__phpstanForeachValueByRef(', '__phpstanIntertwinedVariableByReference(', '__phpstanObjectAlias(', '__phpstanOffsetWriteBase(', '__phpstanPropertyInitialization(', '__phpstanRemembered('];

	private const LOOSELY_COMPARING_FUNCTIONS = ['in_array', 'array_search'];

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
	 * certainty Yes and is not an undecided comparison, returns the tracked type;
	 * null otherwise.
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

		$type = $holder->getType();

		return BinaryOpHandler::isUndecidedComparison($node, $type) ? null : $type;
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

		// Both isSuperTypeOf() results depend only on the guard (and its
		// their-branch type), not on the target the guard is paired with below.
		// Cache them per guard to avoid recomputing expensive supertype checks
		// on big union / constant-array types once per (target, guard) pair.
		$guardIsSuperTypeOfTheirExprCache = [];
		$theirExprIsSuperTypeOfGuardCache = [];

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

			// The part of our type the other branch cannot produce: observing it
			// later proves this branch was taken, even when the full branch types
			// overlap.
			$remainder = self::createGuardType($holder->getType(), $theirHolder->getType());
			if ($remainder instanceof NeverType) {
				continue;
			}
			$guardIsSuperTypeOfTheirExpr = $remainder->isSuperTypeOf($theirHolder->getType());
			$guardIsSuperTypeOfTheirExprCache[$exprString] = $guardIsSuperTypeOfTheirExpr;
			if (
				!$guardIsSuperTypeOfTheirExpr->no()
				// an object of both classes is possible, but not what the branches tell apart
				&& !($remainder->isObject()->yes() && $remainder->equals($holder->getType()))
			) {
				$provingRemainder = self::withoutOverlappingMembers($remainder, $theirHolder->getType());
				if ($provingRemainder instanceof NeverType) {
					continue;
				}
				if ($provingRemainder !== $remainder) {
					$remainder = $provingRemainder;
					unset($guardIsSuperTypeOfTheirExprCache[$exprString]);
				}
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
	 * The members of a guard type the other branch cannot produce. What
	 * createGuardType() could not subtract is still there: string|null without
	 * non-empty-string is string|null, and only the null proves anything.
	 * Constant arrays are settled by createGuardType().
	 */
	private static function withoutOverlappingMembers(Type $guardType, Type $theirType): Type
	{
		if (!$guardType instanceof UnionType || $guardType instanceof TemplateType) {
			return $guardType->isConstantArray()->yes() ? $guardType : new NeverType();
		}

		$members = $guardType->getTypes();
		$theirMembers = $theirType instanceof UnionType && !$theirType instanceof TemplateType ? $theirType->getTypes() : [$theirType];
		$provingMembers = [];
		foreach ($members as $member) {
			if (!$member->isConstantArray()->yes()) {
				foreach ($theirMembers as $theirMember) {
					if (!TypeCombinator::intersect($member, $theirMember) instanceof NeverType) {
						continue 2;
					}
				}
			}
			$provingMembers[] = $member;
		}
		if (count($provingMembers) === count($members)) {
			return $guardType;
		}
		if ($provingMembers === []) {
			return new NeverType();
		}

		return count($provingMembers) === 1 ? $provingMembers[0] : new UnionType($provingMembers);
	}

	/**
	 * The scan of MutatingScope::invalidateMethodsOnExpression(): drops tracked
	 * expressions that read the state of the object in the invalidated key, and the conditional
	 * expressions about them or conditioned on them, or returns null when nothing changed.
	 *
	 * @param list<string> $containerStrings keys of the values the invalidated object is held in, innermost first
	 * @param array<string, ExpressionTypeHolder> $expressionTypes
	 * @param array<string, ExpressionTypeHolder> $nativeExpressionTypes
	 * @param array<string, ConditionalExpressionHolder[]> $conditionalExpressions
	 * @return array{array<string, ExpressionTypeHolder>, array<string, ExpressionTypeHolder>, array<string, ConditionalExpressionHolder[]>}|null
	 */
	public static function invalidateMethodsOnExpression(
		ExprPrinter $exprPrinter,
		string $exprStringToInvalidate,
		array $containerStrings,
		array $expressionTypes,
		array $nativeExpressionTypes,
		array $conditionalExpressions,
	): ?array
	{
		$invalidated = false;

		// Same compositional-key shortcut as in invalidateExpressionEntries(): the key of
		// an expression embeds the keys of its receiver and operands verbatim, so when the
		// invalidated key does not occur in the entry's key, none of them can match and
		// the entry can be kept without printing them again. The key of the outermost
		// container is part of the keys of everything it holds.
		$sharedString = $containerStrings === [] ? $exprStringToInvalidate : $containerStrings[count($containerStrings) - 1];
		$canUseKeyPrefilter = !self::keyMayHideSubExpressions($exprStringToInvalidate)
			&& !str_contains($exprStringToInvalidate, '/*');

		foreach ($expressionTypes as $exprString => $exprTypeHolder) {
			$exprString = (string) $exprString; // @phpstan-ignore cast.useless
			if (
				$canUseKeyPrefilter
				&& !str_contains($exprString, $sharedString)
				&& !self::keyMayHideSubExpressions($exprString)
			) {
				continue;
			}
			if (!self::readsStateOf($exprTypeHolder->getExpr(), $exprPrinter, $exprStringToInvalidate, $containerStrings)) {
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
					&& !str_contains($conditionalExprString, $sharedString)
					&& !str_contains($key, $sharedString)
					&& !self::keyMayHideSubExpressions($conditionalExprString)
					&& !self::keyMayHideSubExpressions($key)
				) {
					continue;
				}
				$drop = self::readsStateOf($holder->getTypeHolder()->getExpr(), $exprPrinter, $exprStringToInvalidate, $containerStrings);
				foreach ($holder->getConditionExpressionTypeHolders() as $conditionTypeHolder) {
					if ($drop) {
						break;
					}
					$drop = self::readsStateOf($conditionTypeHolder->getExpr(), $exprPrinter, $exprStringToInvalidate, $containerStrings);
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
	 * Whether the value of the expression depends on what the invalidated object
	 * holds: a method call on it, a fetch or call on what such a call returned -
	 * like '$cache->current()->result' - or a comparison, function call or cast
	 * that is given the object. Strict comparisons only ask which object it is.
	 * Loose ones, also those of in_array(), compare what a value holds as well.
	 * Other functions, such as count(), are not assumed to look that far.
	 *
	 * @param list<string> $containerStrings
	 */
	private static function readsStateOf(Expr $expr, ExprPrinter $exprPrinter, string $exprStringToInvalidate, array $containerStrings): bool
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

		if ($expr instanceof Expr\BinaryOp) {
			$operands = [$expr->left, $expr->right];
		} elseif ($expr instanceof Expr\Cast) {
			$operands = [$expr->expr];
		} elseif ($expr instanceof Expr\FuncCall && !$expr->isPartialFunctionApplication()) {
			$operands = array_map(static fn (Node\Arg $arg): Expr => $arg->value, $expr->getArgs());
		} else {
			return false;
		}

		$isStrictComparison = $expr instanceof Expr\BinaryOp\Identical || $expr instanceof Expr\BinaryOp\NotIdentical;
		$readsHeldObjects = !$expr instanceof Expr\FuncCall
			|| ($expr->name instanceof Name && in_array($expr->name->toLowerString(), self::LOOSELY_COMPARING_FUNCTIONS, true));
		foreach ($operands as $operand) {
			if (!$isStrictComparison) {
				$operandString = self::nodeKey($operand, $exprPrinter);
				if ($operandString === $exprStringToInvalidate || ($readsHeldObjects && in_array($operandString, $containerStrings, true))) {
					return true;
				}
			}
			if (self::readsStateOf($operand, $exprPrinter, $exprStringToInvalidate, $containerStrings)) {
				return true;
			}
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
		?Type $writtenArrayKey = null,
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
			if (!self::shouldInvalidateExpression($scope, $exprPrinter, $exprStringToInvalidate, $expressionToInvalidate, $exprTypeHolder->getExpr(), $exprString, $requireMoreCharacters, $invalidatingClass, $keepPropertyFetches, $preservedPropertyNames, $writtenArrayKey)) {
				continue;
			}

			unset($expressionTypes[$exprString]);
			unset($nativeExpressionTypes[$exprString]);
			$invalidated = true;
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
				if (self::shouldInvalidateExpression($scope, $exprPrinter, $exprStringToInvalidate, $expressionToInvalidate, $firstHolder->getExpr(), self::nodeKey($firstHolder->getExpr(), $exprPrinter), $requireMoreCharacters, $invalidatingClass, $keepPropertyFetches, $preservedPropertyNames, $writtenArrayKey)) {
					$invalidated = true;
					continue;
				}
			}
			// Lazily materialized: stays null while every holder seen so far is kept (so far
			// always the first $keptCount ones), so the common no-drop case reuses the
			// original array instead of rebuilding it holder by holder.
			$filteredHolders = null;
			$keptCount = 0;
			foreach ($holders as $key => $holder) {
				// The holder's array key (ConditionalExpressionHolder::getKey()) embeds every
				// condition's expression key verbatim, so when the invalidated key does not
				// occur in it, none of the conditions can contain the invalidated expression
				// and the holder can be kept without inspecting its conditions.
				if (
					$canUseKeyPrefilter
					&& !str_contains((string) $key, $exprStringToInvalidate)
					&& !self::keyMayHideSubExpressions((string) $key)
				) {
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
					if (self::shouldInvalidateExpression($scope, $exprPrinter, $exprStringToInvalidate, $expressionToInvalidate, $conditionalTypeHolder->getExpr(), $conditionalTypeHolderExprString, invalidatingClass: $invalidatingClass, keepPropertyFetches: $keepPropertyFetches, preservedPropertyNames: $preservedPropertyNames, writtenArrayKey: $writtenArrayKey)) {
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
	private static function containsExpressionToInvalidate(Scope $scope, ExprPrinter $exprPrinter, Node $node, string $expressionToInvalidateClass, string $exprStringToInvalidate, ?Type $writtenArrayKey): bool
	{
		if (
			$writtenArrayKey !== null
			&& $node instanceof ArrayDimFetch
			&& $node->dim !== null
			&& $node->var instanceof $expressionToInvalidateClass
			&& self::nodeKey($node->var, $exprPrinter) === $exprStringToInvalidate
		) {
			// an offset the write left alone holds the same value as before
			$keyType = self::getLiteralArrayKeyType($node->dim);
			if ($keyType !== null && !$keyType->equals($writtenArrayKey)) {
				return false;
			}
		}

		if ($node instanceof VirtualNode) {
			// a virtual node can stand for more than the value of its sub-nodes,
			// like the whole container before an offset's first write
			$writtenArrayKey = null;
		}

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
				if (self::containsExpressionToInvalidate($scope, $exprPrinter, $subNode, $expressionToInvalidateClass, $exprStringToInvalidate, $writtenArrayKey)) {
					return true;
				}
			} elseif (is_array($subNode)) {
				foreach ($subNode as $subNodeItem) {
					if (
						$subNodeItem instanceof Node
						&& self::containsExpressionToInvalidate($scope, $exprPrinter, $subNodeItem, $expressionToInvalidateClass, $exprStringToInvalidate, $writtenArrayKey)
					) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * The array key a literal offset ends up as, so that offsets addressing the
	 * same element compare as equal - `$a[1]`, `$a['1']` and `$a[1.5]` all read
	 * the same one.
	 */
	public static function getLiteralArrayKeyType(Expr $expr): ?Type
	{
		if (
			$expr instanceof Node\Scalar\Int_
			|| $expr instanceof Node\Scalar\String_
			|| $expr instanceof Node\Scalar\Float_
		) {
			return ConstantTypeHelper::getTypeFromValue($expr->value)->toArrayKey();
		}

		return null;
	}

	/**
	 * Mirrors the former MutatingScope::shouldInvalidateExpression().
	 *
	 * @param array<string, true>|null $preservedPropertyNames
	 * @param Type|null $writtenArrayKey The only key of the array in $exprToInvalidate that changed:
	 *                                   reads of its other literal offsets stay valid.
	 */
	public static function shouldInvalidateExpression(MutatingScope $scope, ExprPrinter $exprPrinter, string $exprStringToInvalidate, Expr $exprToInvalidate, Expr $expr, string $exprString, bool $requireMoreCharacters = false, ?ClassReflection $invalidatingClass = null, bool $keepPropertyFetches = false, ?array $preservedPropertyNames = null, ?Type $writtenArrayKey = null): bool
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

		if ($writtenArrayKey !== null) {
			$offsetRoot = $expr;
			while ($offsetRoot instanceof ArrayDimFetch) {
				$offsetRoot = $offsetRoot->var;
			}
			if ($offsetRoot !== $expr && self::nodeKey($offsetRoot, $exprPrinter) === $exprStringToInvalidate) {
				// an element of the written array is answered by its new type - remembering it too only grows the scope
				$writtenArrayKey = null;
			}
		}

		if (!self::containsExpressionToInvalidate($scope, $exprPrinter, $expr, get_class($exprToInvalidate), $exprStringToInvalidate, $writtenArrayKey)) {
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
	 * @param array<string, ExpressionTypeHolder> $specifiedExpressions
	 * @return array{array<string, ConditionalExpressionHolder[]>, array<string, ExpressionTypeHolder>}
	 */
	public static function matchConditionalExpressions(array $conditionalExpressions, array $specifiedExpressions): array
	{
		$conditions = [];
		if ($specifiedExpressions === []) {
			// Every holder has at least one condition (enforced by the ConditionalExpressionHolder
			// constructor) and both matching passes require all of a holder's conditions to be
			// among the specified expressions, so nothing can ever match.
			return [$conditions, $specifiedExpressions];
		}
		$originallySpecifiedExprStrings = $specifiedExpressions;
		// After the first round, an unmatched expression can only start matching
		// once one of its guards gets matched: the rounds after the first only
		// revisit the expressions guarded by an expression matched since.
		$guardedBy = null;
		$candidates = null;
		$matchedInRound = [];
		$prevSpecifiedCount = -1;
		while (count($specifiedExpressions) !== $prevSpecifiedCount) {
			$prevSpecifiedCount = count($specifiedExpressions);
			if ($candidates !== null) {
				$candidates = [];
				foreach (array_keys($matchedInRound) as $matchedExprString) {
					$candidates += $guardedBy[$matchedExprString] ?? [];
				}
				if ($candidates === []) {
					break;
				}
			}
			$matchedInRound = [];
			foreach ($conditionalExpressions as $conditionalExprString => $conditionalExpressionHolders) {
				if (array_key_exists($conditionalExprString, $conditions)) {
					continue;
				}
				if ($candidates !== null && !array_key_exists($conditionalExprString, $candidates)) {
					continue;
				}

				// Pass 1: Prefer exact matches
				foreach ($conditionalExpressionHolders as $conditionalExpression) {
					foreach ($conditionalExpression->getConditionExpressionTypeHolders() as $holderExprString => $conditionalTypeHolder) {
						if (
							!array_key_exists($holderExprString, $specifiedExpressions)
							|| !$conditionalTypeHolder->equals($specifiedExpressions[$holderExprString])
						) {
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
						? self::addMatchedTypeHolder($specifiedExpressions, $conditionalExprString, $conditionalExpression)
						: $conditionalExpression->getTypeHolder();
				}

				// Pass 2: Supertype match. Only runs when Pass 1 found no exact match for this expression.
				if (!array_key_exists($conditionalExprString, $conditions)) {
					foreach ($conditionalExpressionHolders as $conditionalExpression) {
						foreach ($conditionalExpression->getConditionExpressionTypeHolders() as $holderExprString => $conditionalTypeHolder) {
							if (
								!array_key_exists($holderExprString, $specifiedExpressions)
								|| !$conditionalTypeHolder->getCertainty()->equals($specifiedExpressions[$holderExprString]->getCertainty())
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
							? self::addMatchedTypeHolder($specifiedExpressions, $conditionalExprString, $conditionalExpression)
							: $conditionalExpression->getTypeHolder();
					}
				}

				if ($candidates === null || !array_key_exists($conditionalExprString, $conditions)) {
					continue;
				}
				$matchedInRound[$conditionalExprString] = true;
				$candidates += $guardedBy[$conditionalExprString] ?? [];
			}

			if ($candidates !== null) {
				continue;
			}
			if (count($specifiedExpressions) === $prevSpecifiedCount) {
				break;
			}
			// after the first round, index the unmatched expressions by their guards
			$guardedBy = [];
			foreach ($conditionalExpressions as $conditionalExprString => $conditionalExpressionHolders) {
				if (array_key_exists($conditionalExprString, $conditions)) {
					continue;
				}
				foreach ($conditionalExpressionHolders as $conditionalExpression) {
					foreach (array_keys($conditionalExpression->getConditionExpressionTypeHolders()) as $holderExprString) {
						$guardedBy[$holderExprString][$conditionalExprString] = true;
					}
				}
			}
			$candidates = [];
			foreach (array_keys($conditions) as $matchedExprString) {
				$matchedInRound[$matchedExprString] = true;
			}
		}

		return [$conditions, $specifiedExpressions];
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
	 */
	private static function addMatchedTypeHolder(array $specifiedExpressions, string $exprString, ConditionalExpressionHolder $conditionalExpression): ExpressionTypeHolder
	{
		$typeHolder = $conditionalExpression->getTypeHolder();
		$hasNeverGuard = false;
		foreach (array_keys($conditionalExpression->getConditionExpressionTypeHolders()) as $guardExprString) {
			if ($specifiedExpressions[$guardExprString]->getType() instanceof NeverType) {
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
