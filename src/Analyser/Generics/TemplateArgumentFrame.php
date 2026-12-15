<?php declare(strict_types = 1);

namespace PHPStan\Analyser\Generics;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\ConditionalExpressionHolder;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ResolvedFunctionVariant;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\UnresolvedTemplateArgumentType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;
use function array_keys;
use function spl_object_id;
use function sprintf;

/**
 * Immutable template inference context carried by a scope. The observation walk
 * and the resolved walk use distinct instances, including in saved callbacks.
 */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/TemplateArgumentFrame.cpp')]
final class TemplateArgumentFrame
{

	/**
	 * Set on the synthetic nodes handlers build for an on-demand pricing (the
	 * parent constructor's `new`, a fabricated offsetGet()/__toString() call):
	 * a fresh node every walk, so it can never be a site the second pass finds
	 * again. Markers keyed by such a node are re-keyed by the handler that
	 * built it or stay unobserved.
	 */
	public const SYNTHETIC_SITE_ATTRIBUTE = 'templateArgumentSyntheticSite';

	/**
	 * Set on a node a handler builds in place of the real one (the nullsafe
	 * call's plain twin) to the real node, which is the site.
	 */
	public const ORIGINAL_SITE_ATTRIBUTE = 'templateArgumentOriginalSite';

	/**
	 * The return type of a call the analyser walks: the variant's return type
	 * with the inferred template arguments unresolved/resolved under the
	 * scope's frame, the legacy (generalizing) one otherwise.
	 */
	public static function returnTypeOfCall(ParametersAcceptor $acceptor, MutatingScope $scope, Expr $site, ?bool $allowUnresolved = null): Type
	{
		$frame = $scope->getCurrentTemplateArgumentFrame();
		if ($frame === null || !$acceptor instanceof ResolvedFunctionVariant) {
			return $acceptor->getReturnType();
		}
		$originalSite = $site->getAttribute(self::ORIGINAL_SITE_ATTRIBUTE);

		return $acceptor->getReturnTypeWithUnresolvedTemplateArguments(
			$originalSite instanceof Expr ? $originalSite : $site,
			$frame,
			$allowUnresolved ?? !$scope->nativeTypesPromoted,
		);
	}

	/**
	 * @param array<string, Type>|null $resolutions null during collection
	 * @param array<int, true> $siteStatementIndexes
	 * @param Node\Stmt[] $closureSignatureStmts the statements of $closureSignatureBody
	 * @param array<int, true> $settledClosureSites spl_object_id() of the closure nodes
	 * @param bool $observingClosures the template arguments are resolved, the closure signatures observed again
	 * @param array<int, array{Expr\Closure, int, bool}> $byRefSites spl_object_id() of the closure node => the node, its statement index, whether every invocation was seen
	 * @param array<int, array{Expr\Variable, Type, Type}> $staticVariableTypes spl_object_id() of a `static` variable node => the node, its phpdoc and native type - see StaticVariableInference
	 * @param array<int, array{Node\Stmt\Static_, array<string, ConditionalExpressionHolder[]>}> $staticVariableConditionalExpressions spl_object_id() of the last statement of a run of `static` statements => the statement, the conditional expressions between the run's variables - see StaticVariableInference::getRuns()
	 * @param array<string, Type> $sentResolutions the resolutions decided by where the values are sent - see resolveSent()
	 * @param array<string, Type> $initialTypes while observing: the types the body's sites start their template arguments from instead of what they are inferred from - see observedInitialType()
	 * @param array<string, array{Expr, TemplateType, int}> $widenedTemplateArguments resolved: the template arguments of the body's sites resolved to more than what was read out of their objects - the site, its template and its statement index, see getWidenedTemplateArguments()
	 * @param FlowSensitiveReads|null $flowSensitiveReads while observing: where the reads outside of loops are recorded
	 * @param array<int, array{Expr, Type}> $flowReadTypes resolved: spl_object_id() of a call => the call, what it reads - see getFlowReadType()
	 */
	public function __construct(
		private readonly ?self $parent,
		private readonly ?array $resolutions = null,
		private readonly array $siteStatementIndexes = [],
		private readonly ?Node $closureSignatureBody = null,
		private readonly array $closureSignatureStmts = [],
		private readonly array $settledClosureSites = [],
		private readonly bool $observingClosures = false,
		private readonly array $byRefSites = [],
		private readonly array $staticVariableTypes = [],
		private readonly array $staticVariableConditionalExpressions = [],
		private readonly bool $resolvesTemplateArguments = true,
		private readonly array $sentResolutions = [],
		private readonly array $initialTypes = [],
		private readonly array $widenedTemplateArguments = [],
		private readonly ?FlowSensitiveReads $flowSensitiveReads = null,
		private readonly array $flowReadTypes = [],
	)
	{
	}

	/**
	 * Whether the body's template arguments are inferred from their usages
	 * (bidirectional type narrowing, the unresolvedTemplateArguments toggle).
	 * Every body is walked in two passes; without the toggle its frame is not
	 * visible as a template argument frame - see
	 * MutatingScope::getCurrentTemplateArgumentFrame().
	 */
	public function resolvesTemplateArguments(): bool
	{
		return $this->resolvesTemplateArguments;
	}

	/**
	 * @return array{Type, Type}|null
	 */
	public function getStaticVariableTypes(Expr\Variable $var): ?array
	{
		$types = $this->staticVariableTypes[spl_object_id($var)] ?? null;
		if ($types === null || $types[0] !== $var) {
			return null;
		}

		return [$types[1], $types[2]];
	}

	/**
	 * @return array<string, ConditionalExpressionHolder[]>
	 */
	public function getStaticVariableConditionalExpressions(Node\Stmt\Static_ $stmt): array
	{
		$conditionalExpressions = $this->staticVariableConditionalExpressions[spl_object_id($stmt)] ?? null;
		if ($conditionalExpressions === null || $conditionalExpressions[0] !== $stmt) {
			return [];
		}

		return $conditionalExpressions[1];
	}

	/**
	 * The frame with the inferred types of the body's `static` variables; the
	 * statements holding them are walked again in the second pass.
	 *
	 * @param array<int, array{Expr\Variable, Type, Type}> $staticVariableTypes
	 * @param array<int, true> $statementIndexes
	 * @param array<int, array{Node\Stmt\Static_, array<string, ConditionalExpressionHolder[]>}> $conditionalExpressions
	 */
	public function withStaticVariableTypes(array $staticVariableTypes, array $statementIndexes, array $conditionalExpressions = []): self
	{
		return new self(
			$this->parent,
			$this->resolutions,
			$this->siteStatementIndexes + $statementIndexes,
			$this->closureSignatureBody,
			$this->closureSignatureStmts,
			$this->settledClosureSites,
			$this->observingClosures,
			$this->byRefSites,
			$staticVariableTypes,
			$conditionalExpressions,
			$this->resolvesTemplateArguments,
			$this->sentResolutions,
			$this->initialTypes,
			$this->widenedTemplateArguments,
			$this->flowSensitiveReads,
			$this->flowReadTypes,
		);
	}

	/**
	 * The type the site's template argument starts from while observing,
	 * instead of what it is inferred from: what it resolved to in an earlier
	 * walk, when that was more than was read out of the object (see
	 * StatementsHandler::reobserveWidenedTemplateArguments()). Null for the
	 * inferred type.
	 */
	public function observedInitialType(Expr $site, string $templateName): ?Type
	{
		if ($this->initialTypes === []) {
			return null;
		}

		return $this->initialTypes[self::key($site, $templateName)] ?? null;
	}

	public function getFlowSensitiveReads(): ?FlowSensitiveReads
	{
		return $this->flowSensitiveReads;
	}

	/**
	 * The resolved frame with what the reads outside of loops saw, with the
	 * template arguments in it resolved.
	 *
	 * @param array<int, array{Expr, Type, int}> $reads
	 */
	public function withFlowReadTypes(array $reads): self
	{
		$flowReadTypes = [];
		foreach ($reads as $id => [$call, $type]) {
			$flowReadTypes[$id] = [$call, $this->substituteResolutions($type)];
		}

		return new self(
			$this->parent,
			$this->resolutions,
			$this->siteStatementIndexes,
			$this->closureSignatureBody,
			$this->closureSignatureStmts,
			$this->settledClosureSites,
			$this->observingClosures,
			$this->byRefSites,
			$this->staticVariableTypes,
			$this->staticVariableConditionalExpressions,
			$this->resolvesTemplateArguments,
			$this->sentResolutions,
			$this->initialTypes,
			$this->widenedTemplateArguments,
			$this->flowSensitiveReads,
			$flowReadTypes,
		);
	}

	/**
	 * What the call read out of an object while observing, when no write after
	 * it reaches it - see FlowSensitiveReads. Null for a call that read the whole
	 * template argument.
	 */
	public function getFlowReadType(Expr $call): ?Type
	{
		$read = $this->flowReadTypes[spl_object_id($call)] ?? null;
		if ($read === null || $read[0] !== $call) {
			return null;
		}

		return $read[1];
	}

	/**
	 * The template arguments of the body's own sites the resolutions put more
	 * into than the observation pass read out of their objects, by key - see
	 * TemplateArgumentSolver::getWidenedKeys().
	 *
	 * @return array<string, array{Expr, TemplateType, int}> the site, its template and the index of its statement
	 */
	public function getWidenedTemplateArguments(): array
	{
		return $this->widenedTemplateArguments;
	}

	/**
	 * How the second pass treats the by-ref uses of a closure created in this
	 * frame's body - see ClosureSignatureInference::getByRefSiteMode().
	 *
	 * @return 'local'|'escaped'|null
	 */
	public function getByRefSiteMode(Expr $site): ?string
	{
		$byRefSite = $this->byRefSites[spl_object_id($site)] ?? null;
		if ($byRefSite !== null && $byRefSite[0] === $site) {
			return $byRefSite[2] ? 'local' : 'escaped';
		}

		return $this->parent?->getByRefSiteMode($site);
	}

	/**
	 * The closures of this frame's body whose every invocation was seen, with
	 * the index of the statement creating them.
	 *
	 * @return list<array{Expr\Closure, int}>
	 */
	public function getLocalByRefSites(): array
	{
		$sites = [];
		foreach ($this->byRefSites as [$site, $statementIndex, $local]) {
			if (!$local) {
				continue;
			}
			$sites[] = [$site, $statementIndex];
		}

		return $sites;
	}

	/**
	 * The resolved frame with the closure signatures observed in the closure
	 * observation pass (see TemplateArgumentResolver::resolveObservedClosures()).
	 *
	 * @param array<string, Type> $closureResolutions
	 * @param array<int, true> $closureSiteStatementIndexes
	 * @param array<int, true> $settledClosureSites
	 * @param array<int, array{Expr\Closure, int, bool}> $byRefSites
	 */
	public function withObservedClosures(array $closureResolutions, array $closureSiteStatementIndexes, array $settledClosureSites, array $byRefSites = []): self
	{
		return new self(
			$this->parent,
			($this->resolutions ?? []) + $closureResolutions,
			$this->siteStatementIndexes + $closureSiteStatementIndexes,
			$this->closureSignatureBody,
			$this->closureSignatureStmts,
			$settledClosureSites,
			byRefSites: $byRefSites,
			staticVariableTypes: $this->staticVariableTypes,
			staticVariableConditionalExpressions: $this->staticVariableConditionalExpressions,
			resolvesTemplateArguments: $this->resolvesTemplateArguments,
			sentResolutions: $this->sentResolutions,
			flowReadTypes: $this->flowReadTypes,
		);
	}

	/**
	 * Whether the closure's signature resolved to exactly what its markers stood
	 * for while observing - its ClosureType keeps them, see
	 * TemplateArgumentResolver::resolve().
	 */
	public function isSettledClosureSite(Expr $site): bool
	{
		if (isset($this->settledClosureSites[spl_object_id($site)])) {
			return true;
		}

		return $this->parent !== null && $this->parent->isSettledClosureSite($site);
	}

	/** The frame of the body this frame's body is written in. */
	public function getParent(): ?self
	{
		return $this->parent;
	}

	/**
	 * The function-like body the frame observes, asked only when a closure in
	 * it has its signature inferred (see ClosureSignatureInference::isClosedBody()).
	 */
	public function getClosureSignatureBody(): ?Node
	{
		return $this->closureSignatureBody;
	}

	/** @return Node\Stmt[] */
	public function getClosureSignatureStmts(): array
	{
		return $this->closureSignatureStmts;
	}

	public function isObserving(): bool
	{
		return $this->resolutions === null;
	}

	/**
	 * Whether closures get signature markers and their sends are collected:
	 * in the observation pass, and in the closure observation pass that walks
	 * with the template arguments already resolved.
	 */
	public function isObservingClosures(): bool
	{
		return $this->resolutions === null || $this->observingClosures;
	}

	public function firstSiteStatementIndex(): ?int
	{
		$first = null;
		foreach (array_keys($this->siteStatementIndexes) as $index) {
			if ($first !== null && $index >= $first) {
				continue;
			}

			$first = $index;
		}

		return $first;
	}

	public function ownsSiteInStatement(int $statementIndex): bool
	{
		return isset($this->siteStatementIndexes[$statementIndex]);
	}

	public function hasSiteAtOrAfter(int $statementIndex): bool
	{
		foreach (array_keys($this->siteStatementIndexes) as $index) {
			if ($index >= $statementIndex) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The resolution of the site's template argument, or - for a site this
	 * frame never observed (never asked during the observation pass, a native
	 * flavour) - what an unconstrained argument resolves to.
	 */
	public function resolveOrUnconstrained(Expr $site, TemplateType $template): Type
	{
		return $this->resolve($site, $template->getName()) ?? self::resolveUnconstrained($site, $template, fn (Expr $site, string $templateName): ?Type => $this->resolve($site, $templateName));
	}

	/**
	 * Nothing was inferred, sent or passed in: use the template's default or
	 * bound, resolving sibling arguments in dependent bounds (`U of T`).
	 * An unknown argument does not imply that the object holds nothing.
	 *
	 * @param callable(Expr, string): ?Type $resolve
	 */
	public static function resolveUnconstrained(Expr $site, TemplateType $template, callable $resolve): Type
	{
		$default = $template->getDefault();
		if ($default !== null) {
			return $default;
		}

		$bound = $template->getBound();
		if (!$bound->hasTemplateOrLateResolvableType()) {
			return $bound;
		}

		$scope = $template->getScope();

		return TypeTraverser::map($bound, static function (Type $type, callable $traverse) use ($site, $scope, $resolve): Type {
			if ($type instanceof TemplateType && $type->getScope()->equals($scope)) {
				return $resolve($site, $type->getName()) ?? $type->getDefault() ?? $traverse($type->getBound());
			}

			return $traverse($type);
		});
	}

	/**
	 * The resolved type of a template argument of the site, or null for a site
	 * this frame and its parents never observed.
	 */
	public function resolve(Expr $site, string $templateName): ?Type
	{
		$key = self::key($site, $templateName);
		if (isset($this->resolutions[$key])) {
			return $this->resolutions[$key];
		}

		if ($this->parent !== null) {
			return $this->parent->resolve($site, $templateName);
		}

		return null;
	}

	/**
	 * The resolution of the site's template argument when where its values are
	 * sent decided it, or null. A body nested in this frame's body (a closure's)
	 * resolves the sites written in it once more, with the types it is walked
	 * with, but sees only the sends in its own body; this one also saw where
	 * the values it returns go.
	 */
	public function resolveSent(Expr $site, string $templateName): ?Type
	{
		$key = self::key($site, $templateName);
		if (isset($this->sentResolutions[$key])) {
			return $this->sentResolutions[$key];
		}

		return $this->parent?->resolveSent($site, $templateName);
	}

	/**
	 * Replaces the markers of the template arguments this frame and its parents
	 * resolved by their resolutions, in a type inferred while observing.
	 */
	public function substituteResolutions(Type $type): Type
	{
		if (!$type->hasUnresolvedTemplateArgumentType()) {
			return $type;
		}

		return TypeTraverser::map($type, function (Type $type, callable $traverse): Type {
			if ($type instanceof UnresolvedTemplateArgumentType && !$type->isClosureSignature()) {
				return $this->resolve($type->getSite(), $type->getTemplateName()) ?? $type;
			}

			return $traverse($type);
		});
	}

	/**
	 * Distinguishes cache entries computed while observing from those computed
	 * with the resolutions installed (the closure type cache keys on scope state
	 * that does not change between the two passes).
	 */
	public function getResolutionCacheKeySuffix(): string
	{
		$frame = $this;
		while ($frame !== null) {
			if (!$frame->isObserving()) {
				return sprintf('|templateArguments:%d', spl_object_id($frame));
			}

			$frame = $frame->parent;
		}

		return '';
	}

	private static function key(Expr $site, string $templateName): string
	{
		return spl_object_id($site) . '#' . $templateName;
	}

}
