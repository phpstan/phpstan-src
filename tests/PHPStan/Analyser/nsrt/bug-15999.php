<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug15999;

use function PHPStan\Testing\assertType;

/** @template-covariant M of string|null */
abstract class MemberRef
{
	/** @param M $name */
	public function __construct(private ?string $name) {}

	/** @return M */
	public function getName(): ?string { return $this->name; }
}

/**
 * @template-covariant M of string|null
 * @extends MemberRef<M>
 */
final class MethodRef extends MemberRef {}

/**
 * @param MemberRef<string> $member
 * @param array<string, int> $map
 */
function f(MemberRef $member, array $map): void
{
	if ($member instanceof MethodRef) {
		assertType('string', $member->getName());
		array_key_exists($member->getName(), $map);
	}
}

/**
 * @param MemberRef<string>&MethodRef $generalFirst
 * @param MethodRef&MemberRef<string> $subclassFirst
 */
function intersections($generalFirst, $subclassFirst): void
{
	assertType('string', $generalFirst->getName());
	assertType('string', $subclassFirst->getName());
}
