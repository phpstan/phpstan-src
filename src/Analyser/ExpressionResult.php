<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\ExprHandler\BinaryOpHandler;
use PHPStan\Analyser\ExprHandler\Helper\DefaultNarrowingHelper;
use PHPStan\Analyser\Traverser\VoidToNullTraverser;
use PHPStan\Dependency\Dependencies;
use PHPStan\DependencyInjection\AutowiredExtensions;
use PHPStan\DependencyInjection\ExtensionsCollection;
use PHPStan\DependencyInjection\GenerateFactory;
use PHPStan\ShouldNotHappenException;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\ExpressionTypeResolverExtension;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\UnionType;
use function array_keys;
use function is_array;
use function is_string;
use function spl_object_id;

#[GenerateFactory(interface: ExpressionResultFactory::class)]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/ExpressionResult.cpp')]
final class ExpressionResult
{

	/** @var (callable(bool): Type)|null */
	private $typeCallback;

	/** @var callable(TypeSpecifierContext, bool): SpecifiedTypes */
	private $specifyTypesCallback;

	/** @var (callable(Type, TypeSpecifierContext, bool): SpecifiedTypes)|null */
	private $createTypesCallback;

	private ?MutatingScope $truthyScope = null;

	private ?MutatingScope $falseyScope = null;

	/**
	 * Whether every ExpressionTypeResolverExtension declined this expression.
	 * One full-null round settles it: a decline is (in practice) a structural
	 * decision about the expression, and re-running an expensive extension
	 * (phpstan-doctrine resolves the receiver's method reflection every time)
	 * on every read of every call-typed result is what it costs to re-ask.
	 */
	private bool $extensionsDeclined = false;

	/**
	 * @param InternalThrowPoint[] $throwPoints
	 * @param ImpurePoint[] $impurePoints
	 * @param (callable(bool): Type)|null $typeCallback
	 * @param callable(TypeSpecifierContext, bool): SpecifiedTypes $specifyTypesCallback
	 * @param (callable(Type, TypeSpecifierContext, bool): SpecifiedTypes)|null $createTypesCallback
	 * @param ExtensionsCollection<ExpressionTypeResolverExtension> $expressionTypeResolverExtensions
	 * @param array<int, SpecifiedTypes> $specifiedTypes
	 * @param list<string>|null $readVariableNames
	 */
	public function __construct(
		#[AutowiredExtensions(of: ExpressionTypeResolverExtension::class)]
		private ExtensionsCollection $expressionTypeResolverExtensions,
		private DefaultNarrowingHelper $defaultNarrowingHelper,
		private MutatingScope $scope,
		private MutatingScope $beforeScope,
		private Expr $expr,
		private bool $hasYield,
		private bool $isAlwaysTerminating,
		private array $throwPoints,
		private array $impurePoints,
		?callable $typeCallback,
		callable $specifyTypesCallback,
		private bool $containsNullsafe = false,
		private ?IssetabilityDescriptor $issetabilityDescriptor = null,
		private ?ExpressionResult $truthyScopeOverrideResult = null,
		private ?ExpressionResult $falseyScopeOverrideResult = null,
		?callable $createTypesCallback = null,
		private ?Type $type = null,
		private ?Type $nativeType = null,
		private ?ArgsResult $argsResult = null,
		private ?VariableFlow $variableFlow = null,
		private array $specifiedTypes = [],
		private ?Type $cachedType = null,
		bool $extensionsDeclined = false,
		private ?Type $cachedNativeType = null,
		private ?Type $resolvedType = null,
		private ?Type $resolvedNativeType = null,
		private ?Type $projectedType = null,
		private ?Type $projectedNativeType = null,
		private ?array $readVariableNames = null,
		private ?Dependencies $dependencies = null,
	)
	{
		// A precomputed type and a lazy typeCallback are mutually exclusive, but
		// one must be set unless both callback results have already been memoized.
		// PHPDoc and native types are precomputed together or not at all.
		if ($typeCallback !== null && $type !== null) {
			throw new ShouldNotHappenException('ExpressionResult cannot have both a typeCallback and a precomputed type.');
		}
		if ($typeCallback === null && $type === null && ($resolvedType === null || $resolvedNativeType === null)) {
			throw new ShouldNotHappenException('ExpressionResult must have precomputed types, a typeCallback, or both resolved types.');
		}
		if (($type === null) !== ($nativeType === null)) {
			throw new ShouldNotHappenException('ExpressionResult type and nativeType must both be set or both be null.');
		}

		$this->typeCallback = $typeCallback;
		$this->specifyTypesCallback = $specifyTypesCallback;
		$this->createTypesCallback = $createTypesCallback;
		$this->extensionsDeclined = $extensionsDeclined;
	}

	/**
	 * Preserve the preliminary result's cached types in a final result carrying
	 * the resolved scope, effects, and variable flow.
	 *
	 * @param InternalThrowPoint[] $throwPoints
	 * @param ImpurePoint[] $impurePoints
	 */
	public function finalize(MutatingScope $scope, bool $hasYield, bool $isAlwaysTerminating, array $throwPoints, array $impurePoints, ?VariableFlow $variableFlow, ?Dependencies $dependencies): self
	{
		return new self(
			expressionTypeResolverExtensions: $this->expressionTypeResolverExtensions,
			defaultNarrowingHelper: $this->defaultNarrowingHelper,
			scope: $scope,
			beforeScope: $this->beforeScope,
			expr: $this->expr,
			hasYield: $hasYield,
			isAlwaysTerminating: $isAlwaysTerminating,
			throwPoints: $throwPoints,
			impurePoints: $impurePoints,
			typeCallback: $this->typeCallback,
			specifyTypesCallback: $this->specifyTypesCallback,
			containsNullsafe: $this->containsNullsafe,
			issetabilityDescriptor: $this->issetabilityDescriptor,
			truthyScopeOverrideResult: $this->truthyScopeOverrideResult,
			falseyScopeOverrideResult: $this->falseyScopeOverrideResult,
			createTypesCallback: $this->createTypesCallback,
			type: $this->type,
			nativeType: $this->nativeType,
			argsResult: $this->argsResult,
			variableFlow: $variableFlow,
			specifiedTypes: $this->specifiedTypes,
			cachedType: $this->cachedType,
			extensionsDeclined: $this->extensionsDeclined,
			cachedNativeType: $this->cachedNativeType,
			resolvedType: $this->resolvedType,
			resolvedNativeType: $this->resolvedNativeType,
			projectedType: $this->projectedType,
			projectedNativeType: $this->projectedNativeType,
			readVariableNames: $this->readVariableNames,
			dependencies: $dependencies,
		);
	}

	public function getScope(): MutatingScope
	{
		return $this->scope;
	}

	public function getVariableFlow(): ?VariableFlow
	{
		return $this->variableFlow;
	}

	public function withScope(MutatingScope $scope): self
	{
		if ($scope === $this->scope) {
			return $this;
		}

		return $this->finalize($scope, $this->hasYield, $this->isAlwaysTerminating, $this->throwPoints, $this->impurePoints, $this->variableFlow, $this->dependencies);
	}

	/**
	 * What the expression and its parts depend on - see Dependencies.
	 */
	public function getDependencies(): ?Dependencies
	{
		return $this->dependencies;
	}

	/**
	 * The same result with what the expression depends on - for a handler that reads what it depends
	 * on from the result itself, like the type of the expression.
	 */
	public function withDependencies(?Dependencies $dependencies): self
	{
		if ($dependencies === $this->dependencies) {
			return $this;
		}

		$clone = clone $this;
		$clone->dependencies = $dependencies;

		return $clone;
	}

	public function getBeforeScope(): MutatingScope
	{
		return $this->beforeScope;
	}

	public function getExpr(): Expr
	{
		return $this->expr;
	}

	/**
	 * The processed arguments of a call result, carried so the rules fired on
	 * the call read an argument's type from its own result. Null for any
	 * result that is not a call with processed arguments.
	 */
	public function getArgsResult(): ?ArgsResult
	{
		return $this->argsResult;
	}

	public function hasYield(): bool
	{
		return $this->hasYield;
	}

	/**
	 * Whether this expression's chain contains a nullsafe operator (?->). A
	 * fetch/call on a receiver whose chain short-circuits propagates null,
	 * which a plain nullable receiver (e.g. a nullable variable) does not -
	 * this flag is what tells them apart.
	 */
	public function containsNullsafe(): bool
	{
		return $this->containsNullsafe;
	}

	/** Null for an expression that is not a link of an isset/empty/?? chain. */
	public function getIssetabilityDescriptor(): ?IssetabilityDescriptor
	{
		return $this->issetabilityDescriptor;
	}

	/**
	 * The fully-resolved isset/empty/?? view of this expression on the asking
	 * scope: folds the chain descriptor, or builds a leaf resolution from the
	 * expression's own type when it is not a chain link (e.g. a method-call-rooted
	 * base like $this->getFoo()['x']). $useNativeTypes selects native vs phpdoc.
	 */
	public function getIssetabilityResolution(MutatingScope $scope, bool $useNativeTypes, bool $reprocessUntrackedLinks = false): IssetabilityResolution
	{
		if ($this->issetabilityDescriptor !== null) {
			return $this->issetabilityDescriptor->resolve($scope, $useNativeTypes, $this, $reprocessUntrackedLinks);
		}

		$type = $reprocessUntrackedLinks && !$scope->hasExpressionType($this->expr)->yes()
			? ($useNativeTypes ? $scope->doNotTreatPhpDocTypesAsCertain()->getNativeType($this->expr) : $scope->getType($this->expr))
			: $this->getTypeOnScope($scope, $useNativeTypes);

		return new IssetabilityResolution(
			IssetabilityLinkInfo::leaf($type, $this->expr, $this->expr instanceof Expr\NullsafePropertyFetch),
			null,
		);
	}

	/**
	 * @return InternalThrowPoint[]
	 */
	public function getThrowPoints(): array
	{
		return $this->throwPoints;
	}

	/**
	 * @return ImpurePoint[]
	 */
	public function getImpurePoints(): array
	{
		return $this->impurePoints;
	}

	public function getTruthyScope(): MutatingScope
	{
		if ($this->truthyScope !== null) {
			return $this->truthyScope;
		}

		// && is truthy only when the right operand was evaluated (on the left-truthy
		// scope) and is itself truthy - that is exactly the right operand result's
		// truthy scope, which the handler passes as $truthyScopeOverrideResult. It
		// already carries the left operand's narrowing and the right operand's
		// by-ref/side-effect definitions, and crucially does NOT re-apply the left
		// narrowing on top of a scope where the right operand reassigned the narrowed
		// variable (see bug-9400). Held as the RESULT, not the derived scope: a
		// census showed most overrides are never read, so the derivation
		// (applySpecifiedTypes) runs only on first use.
		if ($this->truthyScopeOverrideResult !== null) {
			return $this->truthyScope = $this->truthyScopeOverrideResult->getTruthyScope();
		}

		return $this->truthyScope = $this->scope->applySpecifiedTypes(
			$this->withEqualityCheckResult(
				$this->getSpecifiedTypes(TypeSpecifierContext::createTruthy(), $this->scope->nativeTypesPromoted),
				true,
			),
		);
	}

	public function getFalseyScope(): MutatingScope
	{
		if ($this->falseyScope !== null) {
			return $this->falseyScope;
		}

		// || is falsey only when the right operand was evaluated (on the left-falsey
		// scope) and is itself falsey - that is exactly the right operand result's
		// falsey scope, derived lazily on first use (see getTruthyScope()).
		if ($this->falseyScopeOverrideResult !== null) {
			return $this->falseyScope = $this->falseyScopeOverrideResult->getFalseyScope();
		}

		return $this->falseyScope = $this->scope->applySpecifiedTypes(
			$this->withEqualityCheckResult(
				$this->getSpecifiedTypes(TypeSpecifierContext::createFalsey(), $this->scope->nativeTypesPromoted),
				false,
			),
		);
	}

	/**
	 * An equality check narrows its operands as a side effect of running, without
	 * its outcome being determined by them (`@phpstan-assert-if-true =Type`, the
	 * str_contains()/array_key_exists() extensions). Nothing in such a narrowing
	 * records what the check itself returned, so the branch scope stores it here -
	 * that is what makes a duplicate check in the branch report as always-true.
	 */
	private function withEqualityCheckResult(SpecifiedTypes $specifiedTypes, bool $value): SpecifiedTypes
	{
		if (!$specifiedTypes->isEquality() || !$this->getType()->isBoolean()->yes()) {
			return $specifiedTypes;
		}

		return $specifiedTypes->unionWith($this->defaultNarrowingHelper->createSubjectTypes(
			$this->scope,
			$this->expr,
			$this,
			new ConstantBooleanType($value),
			TypeSpecifierContext::createTrue(),
		));
	}

	public function isAlwaysTerminating(): bool
	{
		return $this->isAlwaysTerminating;
	}

	public function getType(): Type
	{
		if ($this->cachedType !== null) {
			return $this->cachedType;
		}

		$extensionType = $this->consultExpressionTypeResolverExtensions($this->beforeScope);
		if ($extensionType !== null) {
			return $this->cachedType = $extensionType;
		}

		if ($this->type !== null) {
			return $this->type;
		}

		if ($this->hasOwnLazyResolution() && !$this->hasTrackedExpressionType($this->beforeScope)) {
			return $this->cachedType = $this->resolveOwnType(false);
		}

		// The guard above leaves only one way here: the expression is tracked on
		// beforeScope (typeCallback is set but a holder wins). Read the holder
		// directly instead of re-entering MutatingScope::getType() - resolving
		// its late-resolvable types the way that method would have.
		return $this->cachedType = TypeUtils::resolveLateResolvableTypes($this->beforeScope->getTrackedExpressionType($this->expr));
	}

	public function getNativeType(): Type
	{
		if ($this->cachedNativeType !== null) {
			return $this->cachedNativeType;
		}

		// old-world getNativeType() promoted the scope and re-entered
		// resolveType(), extension hook included
		$extensionType = $this->extensionsDeclined ? null : $this->consultExpressionTypeResolverExtensions($this->beforeScope->doNotTreatPhpDocTypesAsCertain());
		if ($extensionType !== null) {
			return $this->cachedNativeType = $extensionType;
		}

		if ($this->nativeType !== null) {
			return $this->nativeType;
		}

		if ($this->hasOwnLazyResolution() && !$this->hasTrackedExpressionType($this->beforeScope->doNotTreatPhpDocTypesAsCertain())) {
			return $this->cachedNativeType = $this->resolveOwnType(true);
		}

		// Tracked native holder (getNativeType() promotes the scope, so its
		// expressionTypes are the native ones) - read it directly, resolving its
		// late-resolvable types the way MutatingScope::getType() would have.
		return $this->cachedNativeType = TypeUtils::resolveLateResolvableTypes($this->beforeScope->doNotTreatPhpDocTypesAsCertain()->getTrackedExpressionType($this->expr));
	}

	private function consultExpressionTypeResolverExtensions(MutatingScope $readScope): ?Type
	{
		if ($this->extensionsDeclined) {
			return null;
		}

		foreach ($this->expressionTypeResolverExtensions->getAll() as $extension) {
			$type = $extension->getType($this->expr, $readScope);
			if ($type !== null) {
				return $type;
			}
		}

		$this->extensionsDeclined = true;

		return null;
	}

	/**
	 * The result's own raw type - the eager value or the memoized typeCallback,
	 * with no tracked-holder interference. The callback is a pure function of
	 * the flavour flag, so one memo slot per flavour is exact.
	 *
	 * A void-returning call keeps `void` here; the void->null projection every
	 * value read applies happens in resolveOwnType(). getKeepVoidType() reads
	 * this raw type so a void call used as a value (assigned, passed as an
	 * argument, a void match arm) is still seen as void by the rules that
	 * flag that misuse.
	 */
	private function resolveOwnRawType(bool $nativeTypesPromoted): Type
	{
		if ($nativeTypesPromoted) {
			if ($this->nativeType !== null) {
				return $this->nativeType;
			}
			if ($this->resolvedNativeType !== null) {
				return $this->resolvedNativeType;
			}
			if ($this->typeCallback === null) {
				throw new ShouldNotHappenException();
			}

			$resolvedNativeType = TypeUtils::resolveLateResolvableTypes(($this->typeCallback)(true));
			$this->resolvedNativeType = $resolvedNativeType;
			$this->releaseTypeCallbackIfResolved();

			return $resolvedNativeType;
		}

		if ($this->type !== null) {
			return $this->type;
		}
		if ($this->resolvedType !== null) {
			return $this->resolvedType;
		}
		if ($this->typeCallback === null) {
			throw new ShouldNotHappenException();
		}

		$resolvedType = TypeUtils::resolveLateResolvableTypes(($this->typeCallback)(false));
		$this->resolvedType = $resolvedType;
		$this->releaseTypeCallbackIfResolved();

		return $resolvedType;
	}

	/**
	 * Once both flavours are memoized the callback can never be invoked again -
	 * dropping it releases its captured environment (child results, intermediate
	 * scopes) for refcount collection while the file is still being analysed.
	 */
	private function releaseTypeCallbackIfResolved(): void
	{
		if ($this->resolvedType === null || $this->resolvedNativeType === null) {
			return;
		}

		$this->typeCallback = null;
	}

	/**
	 * The result's own type as a value: the raw type with `void` projected to
	 * `null` (a void expression evaluates to null). The projection used to live
	 * in the call handlers' return-type resolution; keeping it at this single
	 * read boundary lets one raw type serve both value reads and
	 * getKeepVoidType().
	 */
	private function resolveOwnType(bool $nativeTypesPromoted): Type
	{
		if ($nativeTypesPromoted) {
			return $this->projectedNativeType ??= $this->projectVoidToNull($this->resolveOwnRawType(true), true);
		}

		return $this->projectedType ??= $this->projectVoidToNull($this->resolveOwnRawType(false), false);
	}

	private function projectVoidToNull(Type $type, bool $nativeTypesPromoted): Type
	{
		// the overwhelmingly common non-void, non-union result skips the
		// traverser entirely
		if ($type->isVoid()->no() && !$type instanceof UnionType) {
			return $type;
		}

		if (!$this->projectsVoidToNull($nativeTypesPromoted)) {
			return $type;
		}

		return TypeTraverser::map($type, new VoidToNullTraverser());
	}

	/**
	 * Whether a value read of this expression turns `void` into `null`. Only the
	 * return type of a call to a resolved function or method does - a call through
	 * a callable value (`$f()`), and every expression that is not a call at all (a
	 * `void`-typed parameter), keep `void`, so the rules that flag a void value
	 * being used still see it.
	 */
	private function projectsVoidToNull(bool $nativeTypesPromoted): bool
	{
		if ($nativeTypesPromoted) {
			return false;
		}

		$expr = $this->expr;
		if ($expr instanceof Expr\FuncCall) {
			return $expr->name instanceof Node\Name && !$expr->isPartialFunctionApplication();
		}

		return ($expr instanceof Expr\MethodCall
			|| $expr instanceof Expr\NullsafeMethodCall
			|| $expr instanceof Expr\StaticCall)
			&& !$expr->isPartialFunctionApplication();
	}

	/**
	 * The own type with `void` kept (not projected to null) - answers
	 * Scope::getKeepVoidType() from the stored result instead of re-processing
	 * the node with a keep-void marker.
	 */
	public function getKeepVoidType(bool $nativeTypesPromoted): Type
	{
		// Only a call's value read can project void to null. Other expressions
		// must honour their narrowed holder even when the raw type is mixed
		// (whose isVoid() is maybe, not evidence of an actual void arm).
		if (!$this->projectsVoidToNull($nativeTypesPromoted)) {
			return $nativeTypesPromoted ? $this->getNativeType() : $this->getType();
		}

		$rawType = $this->resolveOwnRawType($nativeTypesPromoted);
		$projectedType = $this->projectVoidToNull($rawType, $nativeTypesPromoted);
		if ($projectedType !== $rawType && !$projectedType->equals($rawType)) {
			// Keep the raw type only when projection removes an actual void arm.
			// mixed::isVoid() is maybe, but its projection leaves it unchanged.
			return $rawType;
		}

		// nothing to keep, so this is an ordinary value read: it must honour a
		// holder tracked for the expression (a match arm body narrowed by its own
		// condition) and the extensions, exactly like getType() does
		return $nativeTypesPromoted ? $this->getNativeType() : $this->getType();
	}

	/**
	 * A narrowed or ensured type tracked for the whole expression (e.g. the
	 * nullsafe handlers ensure `($x ?? null)` is not null before processing
	 * the chain) wins over recomputing the type - mirrors the tracked-holder
	 * early return in MutatingScope::resolveType(). Asking the scope is safe:
	 * its own early return answers from the holder without dispatching back.
	 */
	private function hasTrackedExpressionType(MutatingScope $scope): bool
	{
		return !$this->expr instanceof Expr\Variable
			&& !$this->expr instanceof Expr\Closure
			&& !$this->expr instanceof Expr\ArrowFunction
			&& $this->isAnsweredByTrackedType($scope);
	}

	private function isAnsweredByTrackedType(MutatingScope $scope): bool
	{
		return $scope->hasExpressionType($this->expr)->yes()
			&& !BinaryOpHandler::isUndecidedComparison($this->expr, $scope->getTrackedExpressionType($this->expr));
	}

	/**
	 * Whether this result can answer its own type without asking the scope -
	 * either an eagerly computed value (e.g. a closure's ClosureType) or a
	 * typeCallback. The new-world resolution in MutatingScope gates on this.
	 */
	public function canResolveOwnType(): bool
	{
		return $this->type !== null || $this->hasOwnLazyResolution();
	}

	/**
	 * True while the typeCallback is alive or after it was released because both
	 * flavour memos are filled - either way the result answers its own type.
	 */
	private function hasOwnLazyResolution(): bool
	{
		return $this->typeCallback !== null || $this->resolvedType !== null;
	}

	/** Evaluates this expression's narrowing on the given scope. */
	public function getSpecifiedTypesForScope(MutatingScope $scope, TypeSpecifierContext $context): SpecifiedTypes
	{
		return $this->getSpecifiedTypes($context, $scope->nativeTypesPromoted);
	}

	/**
	 * The expression's narrowing for the given context, computed at its own
	 * evaluation point (the flavour-mapped beforeScope) and memoized per
	 * (context, flavour). All state-dependent math lives in the symbolic
	 * SpecifiedTypes (alternative terms, holder recipes, deferred augments)
	 * and is evaluated by applySpecifiedTypes() against whichever scope the
	 * narrowing is applied to - so one memoized SpecifiedTypes serves every
	 * asking position.
	 */
	public function getSpecifiedTypes(TypeSpecifierContext $context, bool $nativeTypesPromoted = false): SpecifiedTypes
	{
		$key = (spl_object_id($context) << 1) | ($nativeTypesPromoted ? 1 : 0);

		return $this->specifiedTypes[$key] ??= ($this->specifyTypesCallback)($context, $nativeTypesPromoted);
	}

	/**
	 * How a type constraint on this expression translates into narrowing
	 * entries - the inside-out counterpart of TypeSpecifier::create(). The
	 * handler that produced this result knows the structure: an assignment
	 * fans out to the assigned variable and the assigned expression
	 * (recursing through the assigned expression's own result), a coalesce
	 * delegates to its left side when the type rules the right side in or
	 * out. Returns null when the handler wired no createTypesCallback - the
	 * caller emits a single entry for the expression itself.
	 */
	public function getCreatedTypesForScope(MutatingScope $scope, Type $type, TypeSpecifierContext $context): ?SpecifiedTypes
	{
		return $this->getCreatedTypes($type, $context, $scope->nativeTypesPromoted);
	}

	/**
	 * The narrowing entries a type constraint on this expression fans out to,
	 * computed at the expression's own evaluation point - the asking scope
	 * reduces to its flavour bit, like getSpecifiedTypes().
	 */
	public function getCreatedTypes(Type $type, TypeSpecifierContext $context, bool $nativeTypesPromoted = false): ?SpecifiedTypes
	{
		if ($this->createTypesCallback === null) {
			return null;
		}

		return ($this->createTypesCallback)($type, $context, $nativeTypesPromoted);
	}

	/**
	 * The type of this expression as the given scope sees it: a narrowed or
	 * ensured type the scope tracks for the whole expression wins over the
	 * result's own (position-time) type. For the deliberately scope-sensitive
	 * consumers - isset/empty/?? chain folding and the stored-result read in
	 * NodeScopeResolver - everything else reads getType()/getNativeType().
	 */
	public function getTypeOnScope(MutatingScope $scope, bool $useNativeTypes): Type
	{
		// An already-promoted asking scope selects native types on its own - a
		// caller that promotes the scope instead of passing the flag (the
		// isset/empty/?? folds) must not fall through to the phpdoc flavour of
		// the result's own type.
		$useNativeTypes = $useNativeTypes || $scope->nativeTypesPromoted;
		$readScope = $useNativeTypes ? $scope->doNotTreatPhpDocTypesAsCertain() : $scope;
		// old-world resolveType() consulted these on every ask, both flavours -
		// a consumer reading a call's type here (an assign filling the target's
		// holder) must see the override or it never enters the scope state
		$extensionType = $this->consultExpressionTypeResolverExtensions($readScope);
		if ($extensionType !== null) {
			return $extensionType;
		}

		if ($this->type === null && $this->isScopeAuthoritative($readScope)) {
			// the state read is a value read: resolve late-resolvable types and
			// project void to null exactly like resolveOwnType() does
			return $this->projectVoidToNull(TypeUtils::resolveLateResolvableTypes($readScope->getStateType($this->expr)), $useNativeTypes);
		}

		return $this->resolveOwnType($useNativeTypes);
	}

	/**
	 * Whether getTypeOnScope() gives the correct answer at the given (foreign)
	 * position without re-pricing the expression there: the answer is
	 * position-independent (eager type), the scope owns it (tracked variable or
	 * expression - including narrowing and invalidation of this very
	 * expression), the walk itself changed what the expression reads, so
	 * repricing it would apply its side effects again, or nothing the
	 * expression reads changed since the walk.
	 * When this is false, the caller must reprocess the expression on the
	 * asking scope.
	 */
	public function answersOnScope(MutatingScope $scope, bool $useNativeTypes): bool
	{
		if ($this->type !== null) {
			return true;
		}

		$useNativeTypes = $useNativeTypes || $scope->nativeTypesPromoted;
		$readScope = $useNativeTypes ? $scope->doNotTreatPhpDocTypesAsCertain() : $scope;

		return $this->isScopeAuthoritative($readScope)
			|| $this->askScopeVariableStateMatches($scope, $useNativeTypes)
			|| $this->changedReadState();
	}

	/**
	 * Whether the given scope, not this result, owns the answer to "what is
	 * this expression here": narrowable expressions the scope knows (variables
	 * including $this and parameters, tracked fetches) and any expression the
	 * scope tracks a holder for (ensured non-nullability, remembered values).
	 * Evaluating this result's expression at a foreign position must read
	 * those from that position's state - the memoized walk-position type
	 * predates whatever narrowing or invalidation the scope carries.
	 */
	public function isScopeAuthoritative(MutatingScope $scope): bool
	{
		if ($this->expr instanceof Expr\Variable) {
			return is_string($this->expr->name) && !$scope->hasVariableType($this->expr->name)->no();
		}

		return !$this->expr instanceof Expr\Closure
			&& !$this->expr instanceof Expr\ArrowFunction
			&& $this->isAnsweredByTrackedType($scope);
	}

	/**
	 * Whether the asking scope agrees with this result's evaluation position - the
	 * scope before or after the walk, which differ for `$i++` - on everything
	 * the expression reads. A counterfactual ask - an extension
	 * re-binding a variable (e.g. array_filter evaluating its callback body per
	 * constant element) and pricing a real node - must not be answered from the
	 * memoized walk-position type; the caller re-prices the node on the asking
	 * scope instead.
	 */
	/**
	 * $ruleFacingAsk: a NodeCallbackScope ask tolerates walk-side divergence - a
	 * variable the asking scope has no opinion on (born inside the asked node,
	 * past the ask position) and a variable NARROWER at the evaluation
	 * position (the coalesce right side priced on the left's falsey branch)
	 * both leave the walk answer standing; only an asker-side refinement (a
	 * callback pinning a call-site literal onto a parameter) re-prices.
	 * Engine-side consumers keep the strict direction: any state divergence -
	 * including a variable removed since the walk - forces re-pricing.
	 */
	public function askScopeVariableStateMatches(MutatingScope $scope, bool $useNativeTypes, bool $ruleFacingAsk = false): bool
	{
		// same unpromoted position implies same promoted position - skip the
		// flavour derivation for the common same-position ask
		if ($scope === $this->beforeScope) {
			return true;
		}
		// a closure's stored result IS its (by-ref converged) walk; re-walking
		// it at a foreign position would re-run the whole convergence loop. Its
		// body variables are not reads of the asking position, and the
		// position-sensitive TYPE is computed by getClosureType at ask sites.
		// An ask in a different callable-parameter context re-prices it.
		if ($this->expr instanceof Expr\Closure || $this->expr instanceof Expr\ArrowFunction) {
			return ClosureCallContextMatcher::matches($scope->inFunctionCallsStack, $this->beforeScope->inFunctionCallsStack);
		}
		if ($ruleFacingAsk) {
			return self::variableStatesMatch($this->getReadVariableNames(), $scope, $this->beforeScope, $useNativeTypes, true);
		}

		return $this->readStateMatches($scope, $this->beforeScope, $useNativeTypes)
			|| ($this->scope !== $this->beforeScope && $this->readStateMatches($scope, $this->scope, $useNativeTypes));
	}

	/**
	 * Whether the walk itself changed something the expression reads, like
	 * `$i++`, `array_shift($a)` and `$a = $a + 1` do.
	 */
	private function changedReadState(): bool
	{
		return $this->scope !== $this->beforeScope
			&& !$this->readStateMatches($this->scope, $this->beforeScope, false);
	}

	/**
	 * Whether the two scopes agree on everything the expression reads: its
	 * variables and the types tracked for the properties, offsets and calls in
	 * it. A type the scope tracks for the whole expression answers instead of them.
	 */
	private function readStateMatches(MutatingScope $scope, MutatingScope $positionScope, bool $useNativeTypes): bool
	{
		$names = $this->getReadVariableNames();
		if ($names === []) {
			if ($this->expr instanceof Node\Scalar || $this->expr instanceof Expr\ConstFetch) {
				return true;
			}
		} elseif (!self::variableStatesMatch($names, $scope, $positionScope, $useNativeTypes, false)) {
			return false;
		}

		return $scope->tracksSameTypesIn($this->expr, $positionScope, $useNativeTypes)
			|| $this->isScopeAuthoritative($useNativeTypes ? $scope->doNotTreatPhpDocTypesAsCertain() : $scope);
	}

	/**
	 * Whether a walk of the expression on the given scope can be answered by this
	 * result: the scope agrees on what the expression reads and already contains
	 * what the walk changed. atAskPosition() hands the given scope on as the scope
	 * after the expression, so any other change would be lost.
	 */
	public function replacesWalkOnScope(MutatingScope $scope): bool
	{
		return $scope === $this->beforeScope
			|| (
				$this->askScopeVariableStateMatches($scope, $scope->nativeTypesPromoted)
				&& $scope->containsChangesBetween($this->beforeScope, $this->scope)
			);
	}

	/**
	 * Whether another walk of the expression on the given scope evaluates to the
	 * same and changes nothing: neither the expression itself, like `$i++`, nor
	 * anything after it changed what it reads.
	 */
	public function isRepeatableOnScope(MutatingScope $scope): bool
	{
		return $this->readStateMatches($scope, $this->beforeScope, $scope->nativeTypesPromoted)
			&& !$this->scope->changesTypesTrackedBy($this->beforeScope);
	}

	/**
	 * @param list<string> $names
	 */
	private static function variableStatesMatch(array $names, MutatingScope $scope, MutatingScope $positionScope, bool $useNativeTypes, bool $ruleFacingAsk): bool
	{
		$readScope = $useNativeTypes ? $scope->doNotTreatPhpDocTypesAsCertain() : $scope;
		$positionScope = $useNativeTypes ? $positionScope->doNotTreatPhpDocTypesAsCertain() : $positionScope;
		if ($readScope === $positionScope) {
			return true;
		}

		foreach ($names as $name) {
			$askKnows = $readScope->hasVariableType($name);
			$positionKnows = $positionScope->hasVariableType($name);
			if ($ruleFacingAsk) {
				if ($askKnows->no()) {
					continue;
				}
				if ($positionKnows->no()) {
					return false;
				}
				$askType = $readScope->getVariableType($name);
				$positionType = $positionScope->getVariableType($name);
				// identity and equality short-circuit the O(keys^2) constant-array
				// isSuperTypeOf() - unchanged variables are the common ask case
				if ($askType === $positionType || $askType->equals($positionType)) {
					continue;
				}
				if ($askType->isSuperTypeOf($positionType)->yes()) {
					continue;
				}

				return false;
			}
			if ($askKnows->no() && $positionKnows->no()) {
				continue;
			}
			if (!$askKnows->equals($positionKnows)) {
				return false;
			}
			$askType = $readScope->getVariableType($name);
			$positionType = $positionScope->getVariableType($name);
			if ($askType !== $positionType && !$askType->equals($positionType)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A copy of this result answering at a foreign ask position: the scopes are
	 * re-anchored to the asking scope so an on-demand walk consuming this
	 * answer threads ITS position onward, not the original walk's. The
	 * position-dependent branch-scope memos and overrides are dropped - they
	 * belong to the original position and derive from the ask scope on demand.
	 */
	public function atAskPosition(MutatingScope $scope): self
	{
		// Scope-authoritative types must come from the asking position: the
		// original callback captures the original scope.
		$fromScope = $this->type === null && $this->isScopeAuthoritative($scope);

		return new self(
			expressionTypeResolverExtensions: $this->expressionTypeResolverExtensions,
			defaultNarrowingHelper: $this->defaultNarrowingHelper,
			scope: $scope,
			beforeScope: $scope,
			expr: $this->expr,
			hasYield: $this->hasYield,
			isAlwaysTerminating: $this->isAlwaysTerminating,
			throwPoints: $this->throwPoints,
			impurePoints: $this->impurePoints,
			typeCallback: $fromScope ? null : $this->typeCallback,
			specifyTypesCallback: $this->specifyTypesCallback,
			containsNullsafe: $this->containsNullsafe,
			issetabilityDescriptor: $this->issetabilityDescriptor,
			createTypesCallback: $this->createTypesCallback,
			type: $this->type,
			nativeType: $this->nativeType,
			argsResult: $this->argsResult,
			variableFlow: $this->variableFlow,
			specifiedTypes: $this->specifiedTypes,
			extensionsDeclined: $this->extensionsDeclined,
			resolvedType: $fromScope ? $scope->getStateType($this->expr) : $this->resolvedType,
			resolvedNativeType: $fromScope ? $scope->doNotTreatPhpDocTypesAsCertain()->getStateType($this->expr) : $this->resolvedNativeType,
			projectedType: $fromScope ? null : $this->projectedType,
			projectedNativeType: $fromScope ? null : $this->projectedNativeType,
			readVariableNames: $this->readVariableNames,
			dependencies: $this->dependencies,
		);
	}

	/**
	 * This result as if its walk had run on the given deviced scopes - the
	 * ones a non-nullability ensure applied at the walk's completion tracks
	 * the expression non-null on. The own type stays untouched: a read on the
	 * deviced before-scope answers the tracked (non-null) holder, exactly like
	 * a walk on an ensured-ahead scope did, while getTypeOnScope() on a scope
	 * without the device (a rule's) still answers the expression's real,
	 * nullable type. The scope memos derive from the deviced scopes on demand.
	 */
	public function onNonNullabilityDevicedScopes(MutatingScope $beforeScope, MutatingScope $scope): self
	{
		return new self(
			expressionTypeResolverExtensions: $this->expressionTypeResolverExtensions,
			defaultNarrowingHelper: $this->defaultNarrowingHelper,
			scope: $scope,
			beforeScope: $beforeScope,
			expr: $this->expr,
			hasYield: $this->hasYield,
			isAlwaysTerminating: $this->isAlwaysTerminating,
			throwPoints: $this->throwPoints,
			impurePoints: $this->impurePoints,
			typeCallback: $this->typeCallback,
			specifyTypesCallback: $this->specifyTypesCallback,
			containsNullsafe: $this->containsNullsafe,
			issetabilityDescriptor: $this->issetabilityDescriptor,
			truthyScopeOverrideResult: $this->truthyScopeOverrideResult,
			falseyScopeOverrideResult: $this->falseyScopeOverrideResult,
			createTypesCallback: $this->createTypesCallback,
			type: $this->type,
			nativeType: $this->nativeType,
			argsResult: $this->argsResult,
			variableFlow: $this->variableFlow,
			specifiedTypes: $this->specifiedTypes,
			extensionsDeclined: $this->extensionsDeclined,
			resolvedType: $this->resolvedType,
			resolvedNativeType: $this->resolvedNativeType,
			projectedType: $this->projectedType,
			projectedNativeType: $this->projectedNativeType,
			readVariableNames: $this->readVariableNames,
			dependencies: $this->dependencies,
		);
	}

	/**
	 * This result with the types it has now for an ask on the given scope, on
	 * which another walk would evaluate the expression differently: the right
	 * side of `$i++ + $i` for an ask on the scope before the left side.
	 */
	public function asEvaluatedFrom(MutatingScope $beforeScope): self
	{
		return new self(
			expressionTypeResolverExtensions: $this->expressionTypeResolverExtensions,
			defaultNarrowingHelper: $this->defaultNarrowingHelper,
			scope: $this->scope,
			beforeScope: $beforeScope,
			expr: $this->expr,
			hasYield: $this->hasYield,
			isAlwaysTerminating: $this->isAlwaysTerminating,
			throwPoints: $this->throwPoints,
			impurePoints: $this->impurePoints,
			typeCallback: null,
			specifyTypesCallback: $this->specifyTypesCallback,
			containsNullsafe: $this->containsNullsafe,
			issetabilityDescriptor: $this->issetabilityDescriptor,
			createTypesCallback: $this->createTypesCallback,
			type: $this->getType(),
			nativeType: $this->getNativeType(),
			argsResult: $this->argsResult,
			variableFlow: $this->variableFlow,
			specifiedTypes: $this->specifiedTypes,
			extensionsDeclined: $this->extensionsDeclined,
			readVariableNames: $this->readVariableNames,
			dependencies: $this->dependencies,
		);
	}

	/**
	 * @return list<string>
	 */
	private function getReadVariableNames(): array
	{
		return $this->readVariableNames ??= self::collectReadVariableNames($this->expr);
	}

	/**
	 * The names are pure syntax, so they cache on the AST node itself as an
	 * attribute (sharing the node's own lifetime) - a deep fetch/call chain
	 * composes each link's set from its child's cached set in O(1) amortized
	 * instead of re-traversing the whole subtree per link (and per
	 * loop-convergence pass, which recreates the results).
	 */
	private const READ_VARIABLE_NAMES_ATTRIBUTE = 'readVariableNames';

	/**
	 * @return list<string>
	 */
	private static function collectReadVariableNames(Node $node): array
	{
		if ($node instanceof Expr) {
			/** @var list<string>|null $cached */
			$cached = $node->getAttribute(self::READ_VARIABLE_NAMES_ATTRIBUTE);
			if ($cached !== null) {
				return $cached;
			}
		}

		$names = [];
		if ($node instanceof Expr\Variable && is_string($node->name) && $node->name !== 'this') {
			$names[$node->name] = true;
		}
		if ($node instanceof Expr\Closure) {
			// a closure body's variables live in its own scope - only the
			// use() clause reads the enclosing position. Arrow functions
			// capture implicitly and are traversed.
			foreach ($node->uses as $use) {
				if (!is_string($use->var->name)) {
					continue;
				}
				$names[$use->var->name] = true;
			}
		} else {
			foreach ($node->getSubNodeNames() as $subNodeName) {
				$subNode = $node->$subNodeName;
				if ($subNode instanceof Node) {
					foreach (self::collectReadVariableNames($subNode) as $name) {
						$names[$name] = true;
					}
				} elseif (is_array($subNode)) {
					foreach ($subNode as $item) {
						if (!$item instanceof Node) {
							continue;
						}
						foreach (self::collectReadVariableNames($item) as $name) {
							$names[$name] = true;
						}
					}
				}
			}
		}

		$result = array_keys($names);
		if ($node instanceof Expr) {
			$node->setAttribute(self::READ_VARIABLE_NAMES_ATTRIBUTE, $result);
		}

		return $result;
	}

}
