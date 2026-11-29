<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PHPStan\Php\PhpVersion;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\ShouldNotHappenException;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ReferencedByTurboExtension;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\Traits\DelegatingTypeTrait;
use function array_key_exists;
use function array_pop;
use function spl_object_id;
use function sprintf;
use const PHP_INT_MAX;

/**
 * A type that contains itself, like `@phpstan-type Selection = array<string, true|Selection>`
 * or `__recursive<array<string, true|__recursion>>` in a stub.
 *
 * The body holds a RecursiveTypeReference wherever the type contains itself. The methods
 * that answer questions about the values of the type ask the body with those references
 * replaced by this type, which is one level deeper and contains this type, never more.
 * describe(), equals(), traverse() and the other methods that walk the structure of a
 * type stay on the body, so they end at the references.
 *
 * Comparing two recursive types with each other comes back to the same two types once
 * their bodies are compared one level deeper. The comparison then assumes it holds,
 * because nothing it has compared so far says otherwise.
 *
 * The id tells apart the references to nested recursive types. An alias uses its name
 * in the declaring class, a `__recursive<…>` the depth of its nesting.
 */
#[ReferencedByTurboExtension(key: 'recursiveType')]
final class RecursiveType implements CompoundType
{

	use DelegatingTypeTrait;

	/**
	 * The comparisons being computed, by the operation and this type: the other types.
	 * They are matched by equals(), because code between two levels of the same
	 * comparison often builds the other type anew, like a union of what is left.
	 *
	 * @var array<string, list<array{Type, int}>>
	 */
	private static array $assumptions = [];

	private static int $depth = 0;

	/** The depth of the outermost assumption the current comparison relied on. */
	private static int $shallowestAssumptionUsed = PHP_INT_MAX;

	/**
	 * The comparisons finished during the outermost one, so that the paths through
	 * a type that meet the same pair again do not compute it again, which would take
	 * time exponential in how often the types nest each other.
	 *
	 * @var array<string, mixed>
	 */
	private static array $finished = [];

	/**
	 * The recursive types whose bodies describe() or toPhpDocNode() is in, innermost last,
	 * so that a reference in them tells which one it refers to, like `__recursion<2>`.
	 *
	 * @var list<self>
	 */
	private static array $describing = [];

	/** How many create() calls the current one is in, for the ids of their references. */
	private static int $creating = 0;

	private ?Type $unfolded = null;

	private bool $unfolding = false;

	public function __construct(
		private Type $body,
		private string $id,
		private ?string $name,
	)
	{
		// the bound references answer like this type while the body is rebuilt with them
		$this->body = self::bindReferences($body, $id, $this);
		$this->unfolded = null;
	}

	/**
	 * A body contains its references only below an array, an iterable, a generic object,
	 * a shape or a callable, because a union or an intersection of the type with something
	 * else, like `A = A|int`, would not be anything.
	 */
	public static function isGuarded(Type $body, string $id): bool
	{
		$guarded = true;
		TypeTraverser::map($body, static function (Type $type, callable $traverse) use ($id, &$guarded): Type {
			if (!$guarded) {
				return $type;
			}

			if ($type instanceof RecursiveTypeReference) {
				if ($type->getId() === $id) {
					$guarded = false;
				}

				return $type;
			}

			if ($type instanceof UnionType || $type instanceof IntersectionType || $type instanceof LateResolvableType) {
				return $traverse($type);
			}

			return $type;
		});

		return $guarded;
	}

	/**
	 * Whether the type contains a reference no recursive type in it binds, like the
	 * body of an alias that is being resolved.
	 *
	 * @param string|null $id only the references with this id
	 */
	public static function hasFreeReferences(Type $type, ?string $id = null): bool
	{
		$bound = [];
		$found = false;
		// a type outside every recursive type that has no free references has none anywhere,
		// so a type repeated in many places, like an alias in many offsets of a shape, is walked once;
		// the types are kept so that their ids are not reused during the walk
		$clean = [];
		TypeTraverser::map($type, static function (Type $type, callable $traverse) use ($id, &$bound, &$found, &$clean): Type {
			$objectId = spl_object_id($type);
			if (isset($clean[$objectId])) {
				return $type;
			}

			if ($type instanceof RecursiveTypeReference) {
				$referenceId = $type->getId();
				if (($id === null || $referenceId === $id) && !array_key_exists($referenceId, $bound)) {
					$found = true;
				}

				return $type;
			}

			if ($type instanceof self) {
				$typeId = $type->id;
				if (array_key_exists($typeId, $bound)) {
					// a nested recursive type with the same id binds its own references
					return $type;
				}

				$bound[$typeId] = true;
				$traverse($type);
				unset($bound[$typeId]);
			} else {
				$traverse($type);
			}

			if (!$found && $bound === []) {
				$clean[$objectId] = $type;
			}

			return $type;
		});

		return $found;
	}

	private static function bindReferences(Type $body, string $id, self $binder): Type
	{
		return TypeTraverser::map($body, static function (Type $type, callable $traverse) use ($id, $binder): Type {
			if ($type instanceof RecursiveTypeReference) {
				if ($type->getId() !== $id) {
					return $type;
				}

				return $type->bindTo($binder);
			}

			if ($type instanceof self && $type->id === $id) {
				return $type;
			}

			return $traverse($type);
		});
	}

	public function getBody(): Type
	{
		return $this->body;
	}

	/**
	 * One level deeper: the body with this type in place of its references, so that
	 * what a question takes out of the body, like the value of an offset, is this type
	 * and not a reference. While that is being built, the body answers instead, because
	 * its references are bound to this type and answer like it.
	 */
	public function unfold(): Type
	{
		if ($this->unfolded !== null) {
			return $this->unfolded;
		}
		if ($this->unfolding) {
			return $this->body;
		}

		$this->unfolding = true;
		try {
			return $this->unfolded = TypeTraverser::map($this->body, function (Type $type, callable $traverse): Type {
				if ($type instanceof RecursiveTypeReference) {
					return $type->getBinder() === $this ? $this : $type;
				}

				return $traverse($type);
			});
		} finally {
			$this->unfolding = false;
		}
	}

	protected function getDelegate(): Type
	{
		return $this->unfold();
	}

	/**
	 * @template T
	 * @param callable(): T $compute
	 * @param T $assumed
	 * @return T
	 */
	private function assuming(string $operation, Type $other, callable $compute, $assumed)
	{
		$key = sprintf('%s:%d:%d', $operation, spl_object_id($this), spl_object_id($other));
		if (array_key_exists($key, self::$finished)) {
			return self::$finished[$key];
		}

		$assumptionsKey = sprintf('%s:%d', $operation, spl_object_id($this));
		foreach (self::$assumptions[$assumptionsKey] ?? [] as [$assumedOther, $assumedDepth]) {
			if ($assumedOther !== $other && !$assumedOther->equals($other)) {
				continue;
			}

			if ($assumedDepth < self::$shallowestAssumptionUsed) {
				self::$shallowestAssumptionUsed = $assumedDepth;
			}
			return $assumed;
		}

		$outermost = self::$assumptions === [];
		$depth = ++self::$depth;
		$shallowestAssumptionUsedOutside = self::$shallowestAssumptionUsed;
		self::$shallowestAssumptionUsed = PHP_INT_MAX;
		self::$assumptions[$assumptionsKey][] = [$other, $depth];
		try {
			$result = $compute();
			// a result that relied on an assumption made further out holds only
			// if that assumption does, which is not known until it finishes
			if (self::$shallowestAssumptionUsed >= $depth) {
				self::$finished[$key] = $result;
			}

			return $result;
		} finally {
			self::$depth--;
			if (self::$shallowestAssumptionUsed >= $depth) {
				self::$shallowestAssumptionUsed = $shallowestAssumptionUsedOutside;
			} elseif ($shallowestAssumptionUsedOutside < self::$shallowestAssumptionUsed) {
				self::$shallowestAssumptionUsed = $shallowestAssumptionUsedOutside;
			}
			array_pop(self::$assumptions[$assumptionsKey]);
			if (self::$assumptions[$assumptionsKey] === []) {
				unset(self::$assumptions[$assumptionsKey]);
			}
			// object ids are reused once the objects are freed, so the results
			// are only remembered while the outermost comparison runs
			if ($outermost) {
				self::$finished = [];
			}
		}
	}

	private static function unfoldOther(Type $type): Type
	{
		if ($type instanceof RecursiveTypeReference) {
			$type = $type->getBinder() ?? $type;
		}

		if ($type instanceof self) {
			return $type->unfold();
		}

		return $type;
	}

	public function isSuperTypeOf(Type $type): IsSuperTypeOfResult
	{
		return $this->assuming(
			'isSuperTypeOf',
			$type,
			fn (): IsSuperTypeOfResult => $this->unfold()->isSuperTypeOf(self::unfoldOther($type)),
			IsSuperTypeOfResult::createYes(),
		);
	}

	public function isSubTypeOf(Type $otherType): IsSuperTypeOfResult
	{
		return $this->assuming(
			'isSubTypeOf',
			$otherType,
			fn (): IsSuperTypeOfResult => $otherType->isSuperTypeOf($this->unfold()),
			IsSuperTypeOfResult::createYes(),
		);
	}

	public function accepts(Type $type, bool $strictTypes): AcceptsResult
	{
		return $this->assuming(
			$strictTypes ? 'accepts:strict' : 'accepts',
			$type,
			fn (): AcceptsResult => $this->unfold()->accepts(self::unfoldOther($type), $strictTypes),
			AcceptsResult::createYes(),
		);
	}

	public function isAcceptedBy(Type $acceptingType, bool $strictTypes): AcceptsResult
	{
		return $this->assuming(
			$strictTypes ? 'isAcceptedBy:strict' : 'isAcceptedBy',
			$acceptingType,
			fn (): AcceptsResult => $acceptingType->accepts($this->unfold(), $strictTypes),
			AcceptsResult::createYes(),
		);
	}

	public function isGreaterThan(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		return $this->assuming(
			'isGreaterThan',
			$otherType,
			fn (): TrinaryLogic => $otherType->isSmallerThan($this->unfold(), $phpVersion),
			TrinaryLogic::createMaybe(),
		);
	}

	public function isGreaterThanOrEqual(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		return $this->assuming(
			'isGreaterThanOrEqual',
			$otherType,
			fn (): TrinaryLogic => $otherType->isSmallerThanOrEqual($this->unfold(), $phpVersion),
			TrinaryLogic::createMaybe(),
		);
	}

	public function inferTemplateTypes(Type $receivedType): TemplateTypeMap
	{
		return $this->assuming(
			'inferTemplateTypes',
			$receivedType,
			fn (): TemplateTypeMap => $this->unfold()->inferTemplateTypes(self::unfoldOther($receivedType)),
			TemplateTypeMap::createEmpty(),
		);
	}

	public function equals(Type $type): bool
	{
		if ($type === $this) {
			return true;
		}

		if (!$type instanceof self || $type->id !== $this->id) {
			return false;
		}

		return $this->assuming(
			'equals',
			$type,
			fn (): bool => $this->body->equals($type->body),
			true,
		);
	}

	public function describe(VerbosityLevel $level): string
	{
		if ($this->name !== null) {
			return $this->body->describe($level);
		}

		// error messages show only where the type repeats, like var_dump() and print_r() do,
		// a precise description and the cache keys which part repeats
		return $level->handle(
			fn (): string => $this->body->describe($level),
			fn (): string => $this->body->describe($level),
			fn (): string => sprintf('__recursive<%s>', $this->inBody(fn (): string => $this->body->describe($level))),
			fn (): string => sprintf('__recursive<%s>', $this->inBody(fn (): string => $this->body->describe($level))),
		);
	}

	/**
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	private function inBody(callable $callback)
	{
		self::$describing[] = $this;
		try {
			return $callback();
		} finally {
			array_pop(self::$describing);
		}
	}

	/**
	 * Which recursive type around the body being described the reference refers to:
	 * 1 for the innermost one, written `__recursion`, 2 for the one around that one,
	 * written `__recursion<2>`, or null when it is described outside of the type.
	 */
	public static function getReferenceLevel(self $binder): ?int
	{
		$level = 0;
		for ($i = count(self::$describing) - 1; $i >= 0; $i--) {
			$level++;
			if (self::$describing[$i] === $binder) {
				return $level;
			}
		}

		return null;
	}

	/**
	 * Builds a type that contains itself: $build gets the type and returns its body, which
	 * has to contain the type below an array, an iterable, a generic object, a shape or a callable.
	 *
	 * RecursiveType::create(static fn (Type $self): Type => new ArrayType(new StringType(), TypeCombinator::union(new StringType(), $self)))
	 * is `array<string, string|array<string, string|…>>`, written `__recursive<array<string, string|__recursion>>` in stubs.
	 *
	 * @api
	 * @param callable(Type): Type $build
	 */
	public static function create(callable $build): Type
	{
		self::$creating++;
		// the same for every type built at this depth, so that they are equal when their bodies are
		$id = '^' . self::$creating;
		try {
			$body = $build(new RecursiveTypeReference($id, null));
		} finally {
			self::$creating--;
		}

		if (!self::hasFreeReferences($body, $id)) {
			return $body;
		}

		if (!self::isGuarded($body, $id)) {
			throw new ShouldNotHappenException('The body of a recursive type contains it only next to something else, like `A = A|int`, so it is not anything.');
		}

		return new self($body, $id, null);
	}

	public function getReferencedClasses(): array
	{
		return $this->body->getReferencedClasses();
	}

	public function getReferencedTemplateTypes(TemplateTypeVariance $positionVariance): array
	{
		return $this->body->getReferencedTemplateTypes($positionVariance);
	}

	public function hasTemplateOrLateResolvableType(): bool
	{
		return $this->body->hasTemplateOrLateResolvableType();
	}

	public function hasUnresolvedTemplateArgumentType(): bool
	{
		return $this->body->hasUnresolvedTemplateArgumentType();
	}

	/** A type that contains itself has infinitely many values. */
	public function getFiniteTypes(): array
	{
		return [];
	}

	public function generalize(GeneralizePrecision $precision): Type
	{
		return $this->withBody($this->body->generalize($precision));
	}

	/**
	 * @param callable(Type): Type $cb
	 */
	public function traverse(callable $cb): Type
	{
		return $this->withBody($cb($this->body));
	}

	public function traverseSimultaneously(Type $right, callable $cb): Type
	{
		if (!$right instanceof self) {
			return $this;
		}

		return $this->withBody($cb($this->body, $right->body));
	}

	private function withBody(Type $body): Type
	{
		if ($body === $this->body) {
			return $this;
		}

		if (!self::hasFreeReferences($body, $this->id)) {
			return $body;
		}

		return new self($body, $this->id, $this->name);
	}

	public function toPhpDocNode(): TypeNode
	{
		return new GenericTypeNode(new IdentifierTypeNode('__recursive'), [$this->inBody(fn (): TypeNode => $this->body->toPhpDocNode())]);
	}

}
