<?php declare(strict_types = 1);

namespace PHPStan\Analyser\Generics;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Parser\ParentStmtTypesVisitor;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\ErrorType;
use PHPStan\Type\Generic\UnresolvedTemplateArgumentType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeTraverser;
use function array_key_exists;
use function get_class;
use function in_array;
use function is_array;
use function spl_object_id;

/**
 * The values read out of an object whose template argument is being inferred,
 * like `$box->get()` on `new Box(0)`, as they are where the read happens: the
 * type the site was inferred from and what the body put into the object on
 * the way there. A read that no write after it can reach - one outside of a
 * loop and a closure - returns exactly that, so the second pass checks
 * `$box->set($box->get() + 1)` with `$box->get()` being `0`, and `Box<0|1>`
 * holds it. Reads in loops and closures still read the whole argument (see
 * StatementsHandler::reobserveWidenedTemplateArguments()).
 *
 * Mutable: one per body, through all of its observation walks. A later walk
 * replaces what an earlier one recorded for a read.
 */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/FlowSensitiveReads.cpp')]
final class FlowSensitiveReads
{

	private const LOOP_STATEMENTS = [
		Stmt\For_::class,
		Stmt\Foreach_::class,
		Stmt\While_::class,
		Stmt\Do_::class,
		Expr\Closure::class,
	];

	private int $walk = 0;

	/** @var array<int, array{Expr, Type, int}> spl_object_id() of the call => the call, what it read, the walk */
	private array $reads = [];

	/** @var array<string, Type|null> the type each site's template argument was inferred from in the first walk */
	private array $inferredInitialTypes = [];

	public function startWalk(): void
	{
		$this->walk++;
	}

	/** Whether no write after the read reaches it: the read is not in a loop or a closure. */
	public static function isStraightLine(Stmt $stmt, MutatingScope $scope): bool
	{
		if ($scope->isInAnonymousFunction() || in_array(get_class($stmt), self::LOOP_STATEMENTS, true)) {
			return false;
		}
		$parentTypes = $stmt->getAttribute(ParentStmtTypesVisitor::ATTRIBUTE_NAME);
		if (!is_array($parentTypes)) {
			return true;
		}
		foreach ($parentTypes as $parentType) {
			if (in_array($parentType, self::LOOP_STATEMENTS, true)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The object with its unresolved template arguments standing for what the
	 * read sees: the inferred type and the lower bounds the scope collected for
	 * them. The object itself when the body put nothing into it yet.
	 */
	public function withReachingWrites(Type $object, MutatingScope $scope): Type
	{
		if (!$object->hasUnresolvedTemplateArgumentType()) {
			return $object;
		}
		$constraints = $scope->getTemplateArgumentConstraints() ?? TemplateArgumentConstraints::createEmpty();

		$keys = [];
		TypeTraverser::map($object, static function (Type $type, callable $traverse) use (&$keys): Type {
			if ($type instanceof UnresolvedTemplateArgumentType) {
				if (!$type->isClosureSignature()) {
					$keys[self::key($type)] = true;
				}
				return $type;
			}

			return $traverse($type);
		});
		if ($keys === []) {
			return $object;
		}

		$writes = [];
		$sent = [];
		foreach ($constraints->getFacts() as [$marker, $type, $variance, $unconstraining]) {
			$key = self::key($marker);
			if (!isset($keys[$key])) {
				continue;
			}
			// sent to a parameter or a property, the object can be written to
			// where the read does not see it: the read sees the whole argument
			if ($variance !== null || $unconstraining) {
				$sent[$key] = true;
				continue;
			}
			// a value the body failed to compute is never stored - the solver
			// skips it too (TemplateArgumentSolver::containsErrorType())
			if ($type === null || self::containsErrorType($type)) {
				continue;
			}
			$writes[$key][] = $type;
		}

		// a later walk starts the argument from its earlier resolution (see
		// StatementsHandler::reobserveWidenedTemplateArguments()), which the
		// reads outside of loops do not see: they start from the inferred type
		return TypeTraverser::map($object, function (Type $type, callable $traverse) use ($writes, $sent): Type {
			if (!$type instanceof UnresolvedTemplateArgumentType) {
				return $traverse($type);
			}
			$key = self::key($type);
			if ($type->isClosureSignature() || isset($sent[$key])) {
				return $type;
			}
			if ($this->walk === 1 && !array_key_exists($key, $this->inferredInitialTypes)) {
				$this->inferredInitialTypes[$key] = $type->getInitialType();
			}
			if (!array_key_exists($key, $this->inferredInitialTypes)) {
				return $type;
			}
			$initial = $this->inferredInitialTypes[$key];
			$seen = [...($initial !== null ? [$initial] : []), ...($writes[$key] ?? [])];
			if ($seen === []) {
				return $type;
			}
			$seenType = UnresolvedTemplateArgumentType::unwrapBare(TypeCombinator::union(...$seen));
			if ($seenType instanceof UnresolvedTemplateArgumentType || $seenType->equals($type->getDelegate())) {
				return $type;
			}

			return $type->withInitialType($seenType);
		});
	}

	/**
	 * What the read returned, with the object's own markers in it - an object
	 * like `$this` carries the site - put back as they are on $object: what the
	 * read saw must not become what the site was inferred from. A value read
	 * out of the object holds no marker (see UnresolvedTemplateArgumentType::unwrapBare()).
	 */
	public static function withSiteArguments(Type $readType, Type $object): Type
	{
		if (!$readType->hasUnresolvedTemplateArgumentType()) {
			return $readType;
		}

		$markers = [];
		TypeTraverser::map($object, static function (Type $type, callable $traverse) use (&$markers): Type {
			if ($type instanceof UnresolvedTemplateArgumentType) {
				$markers[self::key($type)] = $type;
				return $type;
			}

			return $traverse($type);
		});

		return TypeTraverser::map($readType, static function (Type $type, callable $traverse) use ($markers): Type {
			if ($type instanceof UnresolvedTemplateArgumentType) {
				return $markers[self::key($type)] ?? $type;
			}

			return $traverse($type);
		});
	}

	public function record(Expr $call, Type $type): void
	{
		$id = spl_object_id($call);
		$recorded = $this->reads[$id] ?? null;
		if ($recorded !== null && $recorded[2] === $this->walk) {
			$type = TypeCombinator::union($recorded[1], $type);
		}
		$this->reads[$id] = [$call, $type, $this->walk];
	}

	/** Drops what an earlier walk recorded for a call that now reads the whole argument. */
	public function forget(Expr $call): void
	{
		$id = spl_object_id($call);
		if (!isset($this->reads[$id]) || $this->reads[$id][2] === $this->walk) {
			return;
		}

		unset($this->reads[$id]);
	}

	/** @return array<int, array{Expr, Type, int}> */
	public function getReads(): array
	{
		return $this->reads;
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

	private static function key(UnresolvedTemplateArgumentType $marker): string
	{
		return spl_object_id($marker->getSite()) . '#' . $marker->getTemplateName();
	}

}
