<?php declare(strict_types = 1);

namespace PHPStan\PhpDoc\Tag;

use PHPStan\ShouldNotHappenException;
use PHPStan\Turbo\ReferencedByTurboExtension;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_map;
use function count;

/** @api */
#[ReferencedByTurboExtension(key: 'assertTag')]
final class AssertTag implements TypedTag
{

	public const NULL = '';
	public const IF_TRUE = 'true';
	public const IF_FALSE = 'false';

	private ?Type $originalType = null;

	/**
	 * @param self::NULL|self::IF_TRUE|self::IF_FALSE $if
	 */
	public function __construct(private string $if, private Type $type, private AssertTagParameter $parameter, private bool $negated, private bool $equality, private bool $isExplicit)
	{
	}

	/**
	 * @return self::NULL|self::IF_TRUE|self::IF_FALSE
	 */
	public function getIf(): string
	{
		return $this->if;
	}

	public function getType(): Type
	{
		return $this->type;
	}

	public function getOriginalType(): Type
	{
		return $this->originalType ??= $this->type;
	}

	public function getParameter(): AssertTagParameter
	{
		return $this->parameter;
	}

	public function isNegated(): bool
	{
		return $this->negated;
	}

	public function isEquality(): bool
	{
		return $this->equality;
	}

	/**
	 * @return static
	 */
	public function withType(Type $type): TypedTag
	{
		$tag = new self($this->if, $type, $this->parameter, $this->negated, $this->equality, $this->isExplicit);
		$tag->originalType = $this->getOriginalType();
		return $tag;
	}

	public function withParameter(AssertTagParameter $parameter): self
	{
		$tag = new self($this->if, $this->type, $parameter, $this->negated, $this->equality, $this->isExplicit);
		$tag->originalType = $this->getOriginalType();
		return $tag;
	}

	public function negate(): self
	{
		if ($this->isEquality()) {
			throw new ShouldNotHappenException();
		}

		$tag = new self($this->if, $this->type, $this->parameter, !$this->negated, $this->equality, $this->isExplicit);
		$tag->originalType = $this->getOriginalType();
		return $tag;
	}

	/**
	 * What the other branch of a conditional assert says: the tags hold
	 * together, so when they don't, at least one of them is false.
	 * `-if-true A $x` with `-if-true B $y` means that a false result says
	 * $x is not A *or* $y is not B, which narrows neither of them.
	 *
	 * @param list<self> $tags
	 * @return list<self>
	 */
	public static function negateConjunction(array $tags): array
	{
		if (count($tags) <= 1) {
			return array_map(static fn (self $tag): self => $tag->negate(), $tags);
		}

		$subject = $tags[0]->parameter->describe();
		$types = [];
		$originalTypes = [];
		foreach ($tags as $tag) {
			if ($tag->negated !== $tags[0]->negated || $tag->parameter->describe() !== $subject) {
				return [];
			}

			$types[] = $tag->type;
			$originalTypes[] = $tag->getOriginalType();
		}

		// not (A and B) is "not A&B"; not (not A and not B) is "A|B"
		if ($tags[0]->negated) {
			$type = TypeCombinator::union(...$types);
			$originalType = TypeCombinator::union(...$originalTypes);
		} else {
			$type = TypeCombinator::intersect(...$types);
			$originalType = TypeCombinator::intersect(...$originalTypes);
		}

		$tag = new self($tags[0]->if, $type, $tags[0]->parameter, !$tags[0]->negated, false, $tags[0]->isExplicit);
		$tag->originalType = $originalType;

		return [$tag];
	}

	public function isExplicit(): bool
	{
		return $this->isExplicit;
	}

	public function toImplicit(): self
	{
		return new self($this->if, $this->type, $this->parameter, $this->negated, $this->equality, false);
	}

}
