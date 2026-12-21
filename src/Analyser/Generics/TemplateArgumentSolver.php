<?php declare(strict_types = 1);

namespace PHPStan\Analyser\Generics;

use PhpParser\Node\Expr;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Turbo\ReferencedByTurboExtension;
use PHPStan\Type\ErrorType;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\Generic\UnresolvedTemplateArgumentType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\UnionType;
use function array_filter;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_merge;
use function array_values;
use function count;
use function spl_object_id;

/** A single solve's memoization; never retained by a scope or a type callback. */
#[ReferencedByTurboExtension(key: 'templateArgumentSolver')]
final class TemplateArgumentSolver
{

	/** @var array<string, Type> */
	private array $resolutions = [];

	/** @param array<string, array{marker: UnresolvedTemplateArgumentType, initial: Type|null, sends: list<array{Type, TemplateTypeVariance}>, lowerBounds: list<Type>, unconstrainingSend: bool}> $observations */
	public function __construct(
		private array $observations,
		private ?TemplateArgumentFrame $parent,
	)
	{
	}

	/**
	 * What reading the argument out of its object (Foo<T>::get(): T) returned
	 * during the observation pass, by representative: the inferred initial
	 * types. A site without one (a generic call's own template linked to its
	 * argument's) reads what the sites it is linked to read; when none of them
	 * has one, every read returned the default or the bound.
	 *
	 * @var array<string, Type>
	 */
	private array $reads = [];

	/**
	 * The representatives whose resolution came from their lower bounds and
	 * is wider than what was read out of their objects - see getWidenedKeys().
	 *
	 * @var array<string, true>
	 */
	private array $widened = [];

	/** @return array<string, Type> */
	public function solve(): array
	{
		$reads = [];
		foreach ($this->observations as $key => $observation) {
			if ($observation['initial'] === null) {
				continue;
			}
			$reads[$key] = UnresolvedTemplateArgumentType::unwrapBare($observation['initial']);
		}
		$this->mergeEqualArguments();
		foreach ($reads as $key => $read) {
			$representative = $this->representative($key);
			$this->reads[$representative] = isset($this->reads[$representative]) ? TypeCombinator::union($this->reads[$representative], $read) : $read;
		}
		foreach (array_keys($this->observations) as $key) {
			$this->resolveKey($key);
		}
		foreach ($this->representatives as $key => $representative) {
			$this->resolutions[$key] = $this->resolveKey($representative);
			if (!isset($this->sent[$representative])) {
				continue;
			}
			$this->sent[$key] = true;
		}

		return $this->resolutions;
	}

	/**
	 * The resolutions solve() decided by where the values are sent - see
	 * TemplateArgumentFrame::resolveSent().
	 *
	 * @return array<string, Type>
	 */
	public function getSentResolutions(): array
	{
		return array_intersect_key($this->resolutions, $this->sent);
	}

	/** @var array<string, true> */
	private array $sent = [];

	/**
	 * The keys solve() resolved to more than the observation pass read out of
	 * their objects: a value derived from such a read and put back
	 * ($box->set($box->get() + 1)) was derived from a stale read, so the
	 * resolution holds only when the body puts nothing more into the object
	 * once the reads return it (see StatementsHandler::reobserveWidenedTemplateArguments()).
	 *
	 * @return array<string, true>
	 */
	public function getWidenedKeys(): array
	{
		$keys = [];
		foreach (array_keys($this->resolutions) as $key) {
			if (!isset($this->widened[$this->representative($key)])) {
				continue;
			}
			$keys[$key] = true;
		}

		return $keys;
	}

	/** @var array<string, string> */
	private array $representatives = [];

	private function representative(string $key): string
	{
		$representative = $this->representatives[$key] ?? $key;
		if ($representative === $key) {
			return $key;
		}
		return $this->representatives[$key] = $this->representative($representative);
	}

	/** Invariant arguments share one variable until all their bounds are known. */
	private function mergeEqualArguments(): void
	{
		$ranks = [];
		foreach ($this->observations as $key => $observation) {
			foreach ($observation['sends'] as [$sent, $variance]) {
				if (!$variance->invariant() || !$sent instanceof UnresolvedTemplateArgumentType) {
					continue;
				}
				$other = self::key($sent->getSite(), $sent->getTemplateName());
				if (!isset($this->observations[$other])) {
					continue;
				}
				$left = $this->representative($key);
				$right = $this->representative($other);
				if ($left === $right) {
					continue;
				}
				$leftRank = $ranks[$left] ?? 0;
				$rightRank = $ranks[$right] ?? 0;
				if ($leftRank < $rightRank) {
					$this->representatives[$left] = $right;
				} else {
					$this->representatives[$right] = $left;
					if ($leftRank === $rightRank) {
						$ranks[$left] = $leftRank + 1;
					}
				}
			}
		}
		if ($this->representatives === []) {
			return;
		}
		$observations = [];
		foreach ($this->observations as $key => $observation) {
			$representative = $this->representative($key);
			$this->representatives[$key] = $representative;
			$initial = $observation['initial'];
			$observation['initial'] = $initial !== null ? $this->removeSelfBounds($initial, $representative) : null;
			$observation['sends'] = array_values(array_filter($observation['sends'], fn (array $send): bool => !$send[0] instanceof UnresolvedTemplateArgumentType
					|| $this->representative(self::key($send[0]->getSite(), $send[0]->getTemplateName())) !== $representative));
			if (!isset($observations[$representative])) {
				$observations[$representative] = $observation;
				continue;
			}
			$merged = $observations[$representative];
			if ($observation['initial'] !== null) {
				$merged['initial'] = $merged['initial'] !== null ? TypeCombinator::union($merged['initial'], $observation['initial']) : $observation['initial'];
			}
			$merged['sends'] = array_merge($merged['sends'], $observation['sends']);
			$merged['lowerBounds'] = array_merge($merged['lowerBounds'], $observation['lowerBounds']);
			$merged['unconstrainingSend'] = $merged['unconstrainingSend'] || $observation['unconstrainingSend'];
			$observations[$representative] = $merged;
		}
		$this->observations = $observations;
	}

	private function removeSelfBounds(Type $type, string $key): Type
	{
		if ($type instanceof UnresolvedTemplateArgumentType && $this->representative(self::key($type->getSite(), $type->getTemplateName())) === $key) {
			return new NeverType();
		}
		if ($type instanceof UnionType) {
			return $type->traverse(fn (Type $member): Type => $this->removeSelfBounds($member, $key));
		}
		return $type;
	}

	/** @var array<string, true> */
	private array $resolving = [];

	private function resolveKey(string $key): Type
	{
		$key = $this->representative($key);
		if (array_key_exists($key, $this->resolutions)) {
			return $this->resolutions[$key];
		}
		$observation = $this->observations[$key];
		if (isset($this->resolving[$key])) {
			// a site whose inferred argument refers back to itself through another
			// site (wrap($x = new Foo($x))): the inferred type stands
			return $observation['marker']->getDelegate();
		}

		$this->resolving[$key] = true;
		try {
			return $this->resolutions[$key] = $this->resolveObservation($key, $observation);
		} finally {
			unset($this->resolving[$key]);
		}
	}

	/**
	 * Replaces the markers of observed sites inside a type by their
	 * resolutions - a resolution never contains a marker, and a send must be
	 * checked against what the inferred argument resolves to, not against the
	 * opaque marker (wrap(new Foo(1)) sent to Bar<Foo<int>> resolves the outer
	 * site to Foo<int> only once the inner one is int).
	 */
	private function substituteResolutions(Type $type): Type
	{
		if ($type instanceof UnresolvedTemplateArgumentType) {
			return $this->substituteMarker($type);
		}

		return TypeTraverser::map($type, function (Type $type, callable $traverse): Type {
			if ($type instanceof UnresolvedTemplateArgumentType) {
				return $this->substituteMarker($type);
			}

			return $traverse($type);
		});
	}

	private function substituteMarker(UnresolvedTemplateArgumentType $marker): Type
	{
		$key = $this->representative(self::key($marker->getSite(), $marker->getTemplateName()));
		if (array_key_exists($key, $this->observations)) {
			return $this->resolveKey($key);
		}

		$resolved = $this->parent?->resolve($marker->getSite(), $marker->getTemplateName());

		return $resolved ?? $this->substituteResolutions($marker->getDelegate());
	}

	/**
	 * @param array{
	 *     marker: UnresolvedTemplateArgumentType,
	 *     initial: Type|null,
	 *     sends: list<array{Type, TemplateTypeVariance}>,
	 *     lowerBounds: list<Type>,
	 *     unconstrainingSend: bool,
	 * } $observation
	 */
	private function resolveObservation(string $key, array $observation): Type
	{
		$marker = $observation['marker'];
		if (ClosureSignatureInference::isClosureSignatureMarker($marker)) {
			return $this->resolveClosureSignatureObservation($observation);
		}

		// a site in a closure body: the enclosing body also saw where the values
		// the closure returns go
		$parentSent = $this->parent?->resolveSent($marker->getSite(), $marker->getTemplateName());
		if ($parentSent !== null) {
			$observation['sends'][] = [$parentSent, TemplateTypeVariance::createInvariant()];
		}

		$initial = $observation['initial'] !== null ? $this->substituteResolutions($observation['initial']) : null;
		$template = $observation['marker']->getTemplate();
		$lowerBounds = [];
		foreach ($observation['lowerBounds'] as $lowerBound) {
			$inferred = $template->inferTemplateTypes($this->substituteResolutions($lowerBound))->getType($template->getName());
			// a value the body failed to compute ($box->set($box->get() + 1) once the
			// read includes a string) would absorb the other bounds; the second pass
			// reports the expression against the argument the rest resolve to
			if ($inferred === null || self::containsErrorType($inferred)) {
				continue;
			}
			$lowerBounds[] = $inferred;
		}
		$templateVariance = $template->getVariance();

		// nothing inferred, or never (an empty array): every send accepts it
		$acceptsAnything = $initial === null || $initial instanceof NeverType;
		// a covariant template already accepts every subtype - a known initial
		// type is never clamped
		if (!$templateVariance->covariant() || $acceptsAnything) {
			$upperBounds = [];
			$markerFallback = null;
			foreach ($observation['sends'] as [$sent, $variance]) {
				if ($variance->covariant()) {
					// an upper bound; with nothing inferred it is the best information there is
					if (!$acceptsAnything) {
						continue;
					}
					// another site's variable is an edge (passing the object to
					// join(Box<U>, Box<U>) makes it a lower bound of the call's U),
					// not information - it only counts when nothing else bounds this one
					if ($sent instanceof UnresolvedTemplateArgumentType) {
						$markerFallback ??= $sent;
						continue;
					}
					$upperBounds[] = $this->substituteResolutions($sent);
					continue;
				}
				$sent = $this->substituteResolutions($sent);
				if ($variance->contravariant()) {
					// Foo<contravariant int> accepts Foo<X> for every X wider than int
					$lowerBounds[] = $sent;
					continue;
				}
				if (!$variance->invariant()) {
					continue;
				}
				// invariant: the first send that accepts what was inferred resolves the
				// argument; a later incompatible send is reported by the second pass
				if (!$acceptsAnything && !$sent->isSuperTypeOf($initial)->yes()) {
					continue;
				}

				if (TemplateArgumentStats::$enabled) {
					TemplateArgumentStats::increment('resolvedBySend');
				}
				$this->sent[$key] = true;
				return $sent;
			}

			// like JLS 18.4: lower bounds are the most precise answer; failing
			// them, the argument must satisfy every upper bound - their
			// intersection, unless they contradict each other, in which case
			// the first one stands and the second pass reports the others
			$covariantFallback = null;
			if ($lowerBounds === [] && $upperBounds !== []) {
				$covariantFallback = TypeCombinator::intersect(...$upperBounds);
				if ($covariantFallback instanceof NeverType) {
					$covariantFallback = $upperBounds[0];
				}
			} elseif ($lowerBounds === [] && $markerFallback !== null) {
				$covariantFallback = $this->substituteResolutions($markerFallback);
			}
			if ($covariantFallback !== null) {
				if (TemplateArgumentStats::$enabled) {
					TemplateArgumentStats::increment('resolvedBySend');
				}
				$this->sent[$key] = true;
				return $covariantFallback;
			}
		}

		$parts = $lowerBounds;
		// a never initial adds nothing to a union and would otherwise hide the
		// "nothing was inferred" case below
		if ($initial !== null && !$initial instanceof NeverType) {
			$parts[] = $initial;
		}
		if (count($parts) === 0) {
			if ($observation['unconstrainingSend']) {
				// sent to a target that accepts anything: the object is in use, so
				// the template's default or bound describes the argument - never
				// would make every later read of it an error
				return $template->getDefault() ?? $template->getBound();
			}
			if ($initial instanceof NeverType) {
				return $initial;
			}
			if (TemplateArgumentStats::$enabled) {
				TemplateArgumentStats::increment('resolvedUnconstrained');
			}

			return TemplateArgumentFrame::resolveUnconstrained($observation['marker']->getSite(), $observation['marker']->getTemplate(), fn (Expr $site, string $templateName): ?Type => $this->resolve($site, $templateName));
		}

		if (TemplateArgumentStats::$enabled) {
			TemplateArgumentStats::increment(count($lowerBounds) > 0 ? 'resolvedWithLowerBounds' : 'resolvedToInitial');
		}
		$resolved = TypeCombinator::union(...$parts);
		if (isset($this->reads[$key]) && !$this->substituteResolutions($this->reads[$key])->isSuperTypeOf($resolved)->yes()) {
			$this->widened[$key] = true;
		}

		return $resolved;
	}

	/**
	 * A closure parameter is contravariant: everything it is invoked with, and
	 * the parameter types of the callables it is sent to, flow into it - their
	 * union, narrowed to the declared type. A send to a target that describes no
	 * parameters (mixed, callable, Closure) lets anything flow in.
	 *
	 * The return is covariant: the return types of the callables the closure is
	 * sent to bound it from above; their intersection is the type its returned
	 * expressions are expected to have - mixed when nothing bounds it, or when
	 * the closure is also invoked here or escapes, so that what it returns is
	 * used by something the bounds do not describe.
	 *
	 * @param array{
	 *     marker: UnresolvedTemplateArgumentType,
	 *     initial: Type|null,
	 *     sends: list<array{Type, TemplateTypeVariance}>,
	 *     lowerBounds: list<Type>,
	 *     unconstrainingSend: bool,
	 * } $observation
	 */
	private function resolveClosureSignatureObservation(array $observation): Type
	{
		$marker = $observation['marker'];
		if (ClosureSignatureInference::isByRefMarker($marker)) {
			// the entry of an escaped closure's fixpoint: the state it was created
			// in and every state it was invoked from
			$parts = [$marker->getDelegate()];
			foreach ($observation['lowerBounds'] as $lowerBound) {
				$parts[] = $this->substituteResolutions($lowerBound);
			}

			return TypeCombinator::union(...$parts);
		}
		if (ClosureSignatureInference::isThisMarker($marker)) {
			// bound only - run any other way, it has the `$this` it was created with
			if ($observation['unconstrainingSend'] || $observation['lowerBounds'] === []) {
				return $marker->getDelegate();
			}
			$lowerBounds = [];
			foreach ($observation['lowerBounds'] as $lowerBound) {
				$lowerBounds[] = $this->substituteResolutions($lowerBound);
			}

			return TypeCombinator::union(...$lowerBounds);
		}
		if (ClosureSignatureInference::isThisScopeMarker($marker)) {
			$lowerBounds = [];
			foreach ($observation['lowerBounds'] as $lowerBound) {
				$lowerBounds[] = $this->substituteResolutions($lowerBound);
			}

			return $lowerBounds === [] ? new MixedType() : TypeCombinator::union(...$lowerBounds);
		}
		if (ClosureSignatureInference::isReturnMarker($marker)) {
			if ($observation['unconstrainingSend']) {
				// the returned value also goes where nothing types it
				return new MixedType();
			}
			$upperBounds = [];
			foreach ($observation['sends'] as [$sent]) {
				$upperBounds[] = $this->substituteResolutions($sent);
			}
			if ($upperBounds === []) {
				return new MixedType();
			}
			$upperBound = TypeCombinator::intersect(...$upperBounds);
			if ($upperBound instanceof NeverType) {
				return new MixedType();
			}

			return $upperBound;
		}

		$declared = $marker->getDelegate();
		if ($observation['unconstrainingSend']) {
			if (TemplateArgumentStats::$enabled) {
				TemplateArgumentStats::increment('closureParametersEscaped');
			}
			return $declared;
		}
		$lowerBounds = [];
		foreach ($observation['lowerBounds'] as $lowerBound) {
			$lowerBounds[] = $this->substituteResolutions($lowerBound);
		}
		if ($lowerBounds === []) {
			if (TemplateArgumentStats::$enabled) {
				TemplateArgumentStats::increment('closureParametersUnobserved');
			}
			return $declared;
		}

		// the default value of an optional parameter
		foreach ($observation['sends'] as [$sent]) {
			$lowerBounds[] = $sent;
		}
		// a lower bound per invocation, so the join grows with the calls: a
		// closure building each row of a data provider from a literal array
		// would otherwise take a union of a shape per row
		$inferred = TypeCombinator::widen(TypeCombinator::union(...$lowerBounds));
		if (!$declared->isSuperTypeOf($inferred)->yes()) {
			// an invocation the declared type rejects is reported against the
			// declared type, which is also all the body can rely on
			if (TemplateArgumentStats::$enabled) {
				TemplateArgumentStats::increment('closureParametersDeclared');
			}
			return $declared;
		}

		$resolved = MutatingScope::intersectButNotNever($declared, $inferred);
		if (TemplateArgumentStats::$enabled) {
			TemplateArgumentStats::increment($resolved->equals($declared) ? 'closureParametersDeclared' : 'closureParametersInferred');
		}

		return $resolved;
	}

	/**
	 * The resolved type of a template argument of the site, or null for a site
	 * this solve and its parent context never observed.
	 */
	private function resolve(Expr $site, string $templateName): ?Type
	{
		$key = self::key($site, $templateName);
		if (array_key_exists($key, $this->resolutions)) {
			return $this->resolutions[$key];
		}

		if ($this->parent !== null) {
			return $this->parent->resolve($site, $templateName);
		}

		return null;
	}

	private static function key(Expr $site, string $templateName): string
	{
		return spl_object_id($site) . '#' . $templateName;
	}

	private static function containsErrorType(Type $type): bool
	{
		$contains = false;
		TypeTraverser::map($type, static function (Type $type, callable $traverse) use (&$contains): Type {
			if ($contains || $type instanceof ErrorType) {
				$contains = true;
				return $type;
			}

			return $traverse($type);
		});

		return $contains;
	}

}
