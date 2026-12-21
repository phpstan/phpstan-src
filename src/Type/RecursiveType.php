<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PHPStan\Php\PhpVersion;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\ShouldNotHappenException;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ReferencedByTurboExtension;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\Traits\DelegatingTypeTrait;
use function array_filter;
use function array_key_exists;
use function array_pop;
use function array_values;
use function count;
use function in_array;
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
	 * The comparisons being computed, by the operation and the id of this type: this type
	 * and the other one. Both are matched by equals(), because code between two levels of
	 * the same comparison often builds them anew, like a union of what is left, or a walk
	 * through the body that rebuilds the recursive types it passes.
	 *
	 * @var array<string, list<array{self, Type, int}>>
	 */
	private static array $assumptions = [];

	private static int $depth = 0;

	/** The depth of the outermost assumption the current comparison relied on. */
	private static int $shallowestAssumptionUsed = PHP_INT_MAX;

	/**
	 * The comparisons finished during the outermost one, so that the paths through
	 * a type that meet the same pair again do not compute it again, which would take
	 * time exponential in how often the types nest each other. The compared types are
	 * kept with the result, so that their object ids are not reused until it is forgotten.
	 *
	 * @var array<string, array{mixed, self, Type}>
	 */
	private static array $finished = [];

	/**
	 * The recursive types whose bodies describe() or toPhpDocNode() is in, innermost last,
	 * so that a reference in them tells which one it refers to, like `__recursion<2>`.
	 *
	 * @var list<self>
	 */
	private static array $describing = [];

	/**
	 * How many constructors are binding the references in their bodies. The comparisons
	 * they make answer from the bodies passed in, so they are not remembered as finished.
	 */
	private static int $binding = 0;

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
		// the bound references answer like this type while the body is rebuilt with them,
		// from the body passed in, so what that unfolds and compares is not kept
		self::$binding++;
		try {
			$this->body = self::bindReferences($body, $id, $this);
		} finally {
			self::$binding--;
		}
		$this->unfolded = null;
	}

	/**
	 * A body contains its references only below an array, an iterable, a generic object,
	 * a shape or a callable, because a union or an intersection of the type with something
	 * else, like `A = A|int`, would not be anything. The witness type of mixed is what
	 * a union with mixed absorbed, like the `array{a: 1}` of `mixed~null+array{a: 1}`,
	 * so it is not below anything either.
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

			if ($type instanceof UnionType || $type instanceof IntersectionType || $type instanceof LateResolvableType || $type instanceof MixedType) {
				return $traverse($type);
			}

			return $type;
		});

		return $guarded;
	}

	/**
	 * The body with the references that are not guarded, like the one in `int|__recursion`,
	 * replaced by never: such a type holds only what the other types next to the reference
	 * hold, like `int`, since the reference adds nothing to them that they do not hold already.
	 */
	private static function withoutUnguardedReferences(Type $body, string $id): Type
	{
		return TypeTraverser::map($body, static function (Type $type, callable $traverse) use ($id): Type {
			if ($type instanceof RecursiveTypeReference) {
				return $type->getId() === $id ? new NeverType() : $type;
			}

			// the types isGuarded() looks through
			if ($type instanceof UnionType || $type instanceof IntersectionType || $type instanceof LateResolvableType || $type instanceof MixedType) {
				return $traverse($type);
			}

			return $type;
		});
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

	/**
	 * The type of a value a loop nests in itself on every pass, like `$node = ['next' => $node]`:
	 * where $next holds $previous, it holds itself instead, if that is below an array or another
	 * type that is not a union, and the type that contains itself holds both of them.
	 */
	public static function fromRepetition(Type $previous, Type $next): ?self
	{
		// an empty array or a scalar below the next value, like the `[]` of `$runs[] = [0, 0, []]`
		// after `$runs = []`, is a value of its own, not the previous one nested in it
		if (!$previous->isIterableAtLeastOnce()->yes()) {
			return null;
		}

		// most passes nest nothing, so the id of the references is picked only once there is one
		$found = false;
		self::mapNested($next, static function (Type $type) use ($previous, &$found): ?Type {
			if (!$found && !$type->equals($previous)) {
				return null;
			}

			$found = true;
			return $type;
		});
		if (!$found) {
			return null;
		}

		$id = self::freeId($next);
		$reference = new RecursiveTypeReference($id, null);
		$body = self::mapNested($next, static fn (Type $type): ?Type => $type->equals($previous) ? $reference : null);

		return self::holdingBoth($body, $id, $previous, $next);
	}

	/**
	 * The type of a value nested loops nest in itself, each loop in its own shape, like
	 * `$x = [$x]` in three loops: a shape below another one, with the keys of a shape
	 * the value is at the top, is the whole value there. Unlike fromRepetition(), this
	 * holds the value of every pass of every loop, so the loops meet at a fixpoint.
	 */
	public static function fromNestedShapes(Type $previous, Type $next): ?self
	{
		// the loops nest the value of the pass before, not only shapes with the same keys
		// like the pairs a list collects
		$previousMembers = $previous instanceof UnionType ? $previous->getTypes() : [$previous];
		$nestsPrevious = false;
		self::mapNested($next, static function (Type $type) use ($previousMembers, &$nestsPrevious): ?Type {
			if (!$type instanceof self && !$type->isConstantArray()->yes()) {
				return null;
			}
			foreach ($previousMembers as $previousMember) {
				// an empty array is where every nesting ends, not a sign of one
				if (!$previousMember->isIterableAtLeastOnce()->yes() || !$type->isSuperTypeOf($previousMember)->yes()) {
					continue;
				}

				$nestsPrevious = true;
			}

			return null;
		});
		if (!$nestsPrevious) {
			return null;
		}

		$id = self::freeId($next);
		$union = TypeCombinator::union($previous, $next);
		$members = [];
		foreach ($union instanceof UnionType ? $union->getTypes() : [$union] as $member) {
			// what an earlier pass folded is its shapes at the top, which hold it again below
			if ($member instanceof self) {
				$unfolded = $member->unfold();
				foreach ($unfolded instanceof UnionType ? $unfolded->getTypes() : [$unfolded] as $unfoldedMember) {
					$members[] = $unfoldedMember;
				}
				continue;
			}
			$members[] = $member;
		}
		$keySets = [];
		foreach ($members as $member) {
			$keySet = NestedShapeFolder::getKeySet($member);
			if ($keySet === null) {
				// a general array is what the shapes were widened to, which they would not hold
				if ($member->isArray()->yes()) {
					return null;
				}
				continue;
			}
			$keySets[$keySet] = true;
		}
		if ($keySets === []) {
			return null;
		}

		$folder = new NestedShapeFolder($keySets);
		foreach ($members as $member) {
			$folder->collectNestingKeys($member);
		}

		// the shapes below are in the body too, because the reference stands for them
		foreach ($members as $member) {
			foreach ($folder->getNestedShapes($member) as $shape) {
				if (in_array($shape, $members, true)) {
					continue;
				}
				$members[] = $shape;
			}
		}

		$reference = new RecursiveTypeReference($id, null);
		$found = false;
		$body = self::mapNested(count($members) === 1 ? $members[0] : new UnionType($members), static function (Type $type) use ($folder, $reference, &$found): ?Type {
			if (!$folder->folds($type)) {
				return null;
			}

			$found = true;
			// the values where the shapes end, like 0 in `array{array{0}}`, are still there
			return TypeCombinator::union($reference, ...$folder->getEnds($type));
		});

		return $found ? self::holdingBoth($body, $id, $previous, $next) : null;
	}

	/**
	 * The type of a value written back wrapped in a generic object around what was read
	 * out, like `$box->set(new Node($box->get()))`: where a type argument is $read, the
	 * type holds itself instead. The members that do not hold it, like the null of
	 * `__recursive<Node<__recursion|null>>|null`, stay outside of the type that contains
	 * itself, as in the types loops nest values in, so that removing null finds them.
	 * Null when no type argument is $read.
	 */
	public static function fromNestedRead(Type $type, Type $read): ?Type
	{
		$id = self::freeId($type);
		$reference = new RecursiveTypeReference($id, null);
		$found = false;
		$replaced = TypeTraverser::map($type, static function (Type $type, callable $traverse) use ($read, $reference, &$found): Type {
			if ($type instanceof GenericObjectType) {
				$type = $type->traverse(static function (Type $argument) use ($read, $reference, &$found): Type {
					if (!$argument->equals($read)) {
						return $argument;
					}

					$found = true;
					return $reference;
				});
			}

			return $traverse($type);
		});
		if (!$found) {
			return null;
		}

		$holding = [];
		$holdingClasses = [];
		$ends = [];
		foreach ($replaced instanceof UnionType ? $replaced->getTypes() : [$replaced] as $member) {
			if (!self::hasFreeReferences($member, $id)) {
				$ends[] = $member;
				continue;
			}
			$holding[] = $member;
			foreach ($member->getObjectClassNames() as $className) {
				$holdingClasses[$className] = true;
			}
		}
		// a generic object the type holds itself in stands for the ones of the same class
		// nested around a value read earlier, like the `Node<null>` next to `Node<__recursion>`
		$ends = array_values(array_filter($ends, static function (Type $end) use ($holdingClasses): bool {
			$classNames = $end->getObjectClassNames();
			return count($classNames) !== 1 || !isset($holdingClasses[$classNames[0]]);
		}));
		if ($holding === []) {
			return null;
		}

		$body = TypeCombinator::union(...$holding);
		if ($ends !== []) {
			$body = TypeTraverser::map($body, static function (Type $type, callable $traverse) use ($id, $ends): Type {
				if ($type instanceof RecursiveTypeReference && $type->getId() === $id) {
					return TypeCombinator::union($type, ...$ends);
				}

				return $traverse($type);
			});
		}
		if (!self::isGuarded($body, $id)) {
			return null;
		}

		return TypeCombinator::union(new self($body, $id, null), ...$ends);
	}

	/** An id no recursive type in the type has, which would bind the new references. */
	private static function freeId(Type $type): string
	{
		$ids = [];
		TypeTraverser::map($type, static function (Type $type, callable $traverse) use (&$ids): Type {
			if ($type instanceof self) {
				$ids[$type->id] = true;
			}

			return $traverse($type);
		});
		$i = 1;
		while (array_key_exists('~' . $i, $ids)) {
			$i++;
		}

		return '~' . $i;
	}

	/**
	 * The type with the parts below an array or another type that is not a union replaced
	 * where $replace returns a type; the members of a union at the top stay.
	 *
	 * @param callable(Type): ?Type $replace
	 */
	private static function mapNested(Type $type, callable $replace, bool $nested = false): Type
	{
		return TypeTraverser::map($type, static function (Type $type, callable $traverse) use ($replace, $nested): Type {
			if ($type instanceof UnionType || $type instanceof IntersectionType) {
				return $traverse($type);
			}

			if (!$nested) {
				return $type->traverse(static fn (Type $inner): Type => self::mapNested($inner, $replace, true));
			}

			return $replace($type) ?? $traverse($type);
		});
	}

	private static function holdingBoth(Type $body, string $id, Type $previous, Type $next): ?self
	{
		if (!self::isGuarded($body, $id)) {
			return null;
		}

		$recursiveType = new self($body, $id, null);
		if (!$recursiveType->isSuperTypeOf($previous)->yes() || !$recursiveType->isSuperTypeOf($next)->yes()) {
			return null;
		}

		return $recursiveType;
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
			return self::$finished[$key][0];
		}

		$assumptionsKey = sprintf('%s:%s', $operation, $this->id);
		foreach (self::$assumptions[$assumptionsKey] ?? [] as [$assumedType, $assumedOther, $assumedDepth]) {
			// equals() matches both types by identity: asking equals() here would look up
			// the same assumptions again, and the comparison ends anyway, at the references in the bodies
			if ($operation === 'equals') {
				if ($assumedType !== $this || $assumedOther !== $other) {
					continue;
				}
			} elseif (
				($assumedOther !== $other && !$assumedOther->equals($other))
				|| ($assumedType !== $this && !$assumedType->equals($this))
			) {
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
		self::$assumptions[$assumptionsKey][] = [$this, $other, $depth];
		try {
			$result = $compute();
			// a result that relied on an assumption made further out holds only
			// if that assumption does, which is not known until it finishes
			if (self::$shallowestAssumptionUsed >= $depth && self::$binding === 0) {
				self::$finished[$key] = [$result, $this, $other];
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

		// a walk that takes a type out of what holds it, like the value type out of a list,
		// leaves the references in it next to other types, like `int|__recursion`
		if (!self::isGuarded($body, $this->id)) {
			$body = self::withoutUnguardedReferences($body, $this->id);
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
