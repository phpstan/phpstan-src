<?php declare(strict_types = 1);

namespace PHPStan\Reflection;

use PHPStan\PhpDoc\ResolvedPhpDocBlock;
use PHPStan\PhpDoc\Tag\AssertTag;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_filter;
use function array_map;
use function array_merge;
use function array_reduce;
use function count;
use function sprintf;
use function str_ends_with;

/**
 * Collection of @phpstan-assert annotations on a function or method.
 *
 * PHPStan supports type assertions via PHPDoc annotations:
 * - `@phpstan-assert Type $param` — narrows the parameter type unconditionally
 * - `@phpstan-assert-if-true Type $param` — narrows when the method returns true
 * - `@phpstan-assert-if-false Type $param` — narrows when the method returns false
 *
 * This class collects all such assertions and provides methods to retrieve them
 * by condition type. It also handles negation: an `@phpstan-assert-if-true` assertion
 * is automatically negated and included in the `getAssertsIfFalse()` result
 * (several of them only when they are all about the same expression, see
 * AssertTag::negateConjunction()).
 *
 * Returned by ExtendedMethodReflection::getAsserts() and FunctionReflection::getAsserts().
 *
 * @api
 */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/Assertions.cpp')]
final class Assertions
{

	private static ?self $empty = null;

	/**
	 * @param AssertTag[] $asserts
	 * @param array{AssertTag[], AssertTag[], AssertTag[]}|null $branches what holds after
	 *     the call, after it returned true, and after it returned false, when that is
	 *     not derived from $asserts (see intersect())
	 */
	private function __construct(private array $asserts, private ?array $branches = null)
	{
	}

	/** @return AssertTag[] */
	public function getAll(): array
	{
		return $this->asserts;
	}

	/**
	 * Unconditional assertions — narrow parameter types regardless of the method's return value.
	 *
	 * @return AssertTag[]
	 */
	public function getAsserts(): array
	{
		if ($this->branches !== null) {
			return $this->branches[0];
		}

		return array_filter($this->asserts, static fn (AssertTag $assert) => $assert->getIf() === AssertTag::NULL);
	}

	/**
	 * Includes @phpstan-assert-if-true tags and the negation of the @phpstan-assert-if-false tags.
	 *
	 * @return AssertTag[]
	 */
	public function getAssertsIfTrue(): array
	{
		if ($this->branches !== null) {
			return $this->branches[1];
		}

		$asserts = [];
		$oppositeAsserts = [];
		foreach ($this->asserts as $assert) {
			if ($assert->getIf() === AssertTag::IF_TRUE) {
				$asserts[] = $assert;
			} elseif ($assert->getIf() === AssertTag::IF_FALSE && !$assert->isEquality()) {
				$oppositeAsserts[] = $assert;
			}
		}

		return array_merge($asserts, self::negateOppositeAsserts($oppositeAsserts));
	}

	/**
	 * Includes @phpstan-assert-if-false tags and the negation of the @phpstan-assert-if-true tags.
	 *
	 * @return AssertTag[]
	 */
	public function getAssertsIfFalse(): array
	{
		if ($this->branches !== null) {
			return $this->branches[2];
		}

		$asserts = [];
		$oppositeAsserts = [];
		foreach ($this->asserts as $assert) {
			if ($assert->getIf() === AssertTag::IF_FALSE) {
				$asserts[] = $assert;
			} elseif ($assert->getIf() === AssertTag::IF_TRUE && !$assert->isEquality()) {
				$oppositeAsserts[] = $assert;
			}
		}

		return array_merge($asserts, self::negateOppositeAsserts($oppositeAsserts));
	}

	/**
	 * @param list<AssertTag> $oppositeAsserts
	 * @return list<AssertTag>
	 */
	private static function negateOppositeAsserts(array $oppositeAsserts): array
	{
		if ($oppositeAsserts === []) {
			return [];
		}

		/** @var array<string, list<AssertTag>> $groups */
		$groups = [];
		foreach ($oppositeAsserts as $assert) {
			$groups[self::getAssertKey($assert)][] = $assert;
		}

		if (
			count($groups) > 1
			&& !array_reduce(
				$oppositeAsserts,
				static fn (bool $isMethodSubject, AssertTag $assert): bool => $isMethodSubject && self::isMethodAssertSubject($assert),
				true,
			)
		) {
			return [];
		}

		$negated = [];
		foreach ($groups as $group) {
			$negated = array_merge($negated, AssertTag::negateConjunction($group));
		}

		return $negated;
	}

	private static function isMethodAssertSubject(AssertTag $assert): bool
	{
		return str_ends_with($assert->getParameter()->describe(), '()');
	}

	/** @param callable(Type): Type $callable */
	public function mapTypes(callable $callable): self
	{
		$assertTagsCallback = static fn (AssertTag $tag): AssertTag => $tag->withType($callable($tag->getType()));

		if ($this->branches !== null) {
			return self::createFromBranches(
				array_map($assertTagsCallback, $this->branches[0]),
				array_map($assertTagsCallback, $this->branches[1]),
				array_map($assertTagsCallback, $this->branches[2]),
			);
		}

		return self::create(array_map($assertTagsCallback, $this->asserts));
	}

	/**
	 * @deprecated use union() or intersect() instead
	 */
	public function intersectWith(Assertions $other): self
	{
		return $this->union($other);
	}

	/**
	 * Combines assertions that all hold, such as those of the methods of an intersection's members.
	 */
	public function union(Assertions $other): self
	{
		if ($this === self::$empty) {
			return $other;
		}
		if ($other === self::$empty) {
			return $this;
		}

		if ($this->branches === null && $other->branches === null) {
			return self::create(array_merge($this->getAll(), $other->getAll()));
		}

		$thisBranches = $this->getBranches();
		$otherBranches = $other->getBranches();

		return self::createFromBranches(
			array_merge($thisBranches[0], $otherBranches[0]),
			array_merge($thisBranches[1], $otherBranches[1]),
			array_merge($thisBranches[2], $otherBranches[2]),
		);
	}

	/**
	 * Combines the assertions of a union's members, such as of a method called on Foo|Bar:
	 * the call ran one of them, so after it a subject is one of the types they assert,
	 * the way the call returns one of their return types. A member that asserts nothing
	 * about a subject leaves it as it was.
	 *
	 * Each branch is combined on its own, because negating the combined if-true
	 * types does not describe what holds when every member returned false.
	 */
	public function intersect(Assertions $other): self
	{
		if ($this === self::$empty || $other === self::$empty) {
			return self::createEmpty();
		}

		$thisBranches = $this->getBranches();
		$otherBranches = $other->getBranches();

		return self::createFromBranches(
			self::intersectBranch($thisBranches[0], $otherBranches[0]),
			self::intersectBranch($thisBranches[1], $otherBranches[1]),
			self::intersectBranch($thisBranches[2], $otherBranches[2]),
		);
	}

	/**
	 * The unconditional asserts also hold after the call returned true or false, where
	 * they meet the conditional asserts of another member.
	 *
	 * @return array{AssertTag[], AssertTag[], AssertTag[]}
	 */
	private function getBranches(): array
	{
		if ($this->branches !== null) {
			return $this->branches;
		}

		$asserts = $this->getAsserts();

		return [
			$asserts,
			array_merge($asserts, $this->getAssertsIfTrue()),
			array_merge($asserts, $this->getAssertsIfFalse()),
		];
	}

	/**
	 * @param AssertTag[] $thisAsserts
	 * @param AssertTag[] $otherAsserts
	 * @return list<AssertTag>
	 */
	private static function intersectBranch(array $thisAsserts, array $otherAsserts): array
	{
		$merged = [];
		foreach ($thisAsserts as $thisAssert) {
			$key = self::getAssertKey($thisAssert);

			foreach ($otherAsserts as $otherAssert) {
				if (self::getAssertKey($otherAssert) !== $key) {
					continue;
				}

				if (!$thisAssert->isNegated()) {
					// the subject is either type
					$merged[] = $thisAssert->withType(TypeCombinator::union($thisAssert->getType(), $otherAssert->getType()));
					continue;
				}

				// the subject is not a type both of them rule out - when there is none, nothing
				$type = TypeCombinator::intersect($thisAssert->getType(), $otherAssert->getType());
				if ($type instanceof NeverType) {
					continue;
				}

				$merged[] = $thisAssert->withType($type);
			}
		}

		return $merged;
	}

	private static function getAssertKey(AssertTag $assert): string
	{
		return sprintf(
			'%s-%s',
			$assert->getParameter()->describe(),
			$assert->isNegated() ? '1' : '0',
		);
	}

	/**
	 * @param AssertTag[] $asserts
	 * @param AssertTag[] $assertsIfTrue
	 * @param AssertTag[] $assertsIfFalse
	 */
	private static function createFromBranches(array $asserts, array $assertsIfTrue, array $assertsIfFalse): self
	{
		if (count($asserts) === 0 && count($assertsIfTrue) === 0 && count($assertsIfFalse) === 0) {
			return self::createEmpty();
		}

		return new self(array_merge($asserts, $assertsIfTrue, $assertsIfFalse), [$asserts, $assertsIfTrue, $assertsIfFalse]);
	}

	/**
	 * @param AssertTag[] $asserts
	 */
	private static function create(array $asserts): self
	{
		if (count($asserts) === 0) {
			return self::createEmpty();
		}
		return new self($asserts);
	}

	public static function createEmpty(): self
	{
		$empty = self::$empty;

		if ($empty !== null) {
			return $empty;
		}

		$empty = new self([]);
		self::$empty = $empty;

		return $empty;
	}

	public static function createFromResolvedPhpDocBlock(ResolvedPhpDocBlock $phpDocBlock): self
	{
		$tags = $phpDocBlock->getAssertTags();

		return self::create($tags);
	}

	/**
	 * @param AssertTag[] $assertTags
	 */
	public static function createFromAssertTags(array $assertTags): self
	{
		return self::create($assertTags);
	}

}
