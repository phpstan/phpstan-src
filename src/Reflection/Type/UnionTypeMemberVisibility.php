<?php declare(strict_types = 1);

namespace PHPStan\Reflection\Type;

use PHPStan\Reflection\ClassMemberReflection;
use PHPStan\Reflection\ExtendedPropertyReflection;

final class UnionTypeMemberVisibility
{

	/**
	 * The member of a union whose visibility stands for the whole union:
	 * an access has to be allowed for every member, so the most restrictive
	 * one decides, together with its declaring class. Private outranks
	 * protected, protected outranks public; between properties of the same
	 * visibility, private(set) and then protected(set) decide.
	 *
	 * @template T of ClassMemberReflection
	 * @param non-empty-list<T> $members
	 * @return T
	 */
	public static function getMostRestrictive(array $members): ClassMemberReflection
	{
		$mostRestrictive = $members[0];
		$highestRank = self::rank($mostRestrictive);
		foreach ($members as $member) {
			$rank = self::rank($member);
			if ($rank <= $highestRank) {
				continue;
			}

			$mostRestrictive = $member;
			$highestRank = $rank;
		}

		return $mostRestrictive;
	}

	private static function rank(ClassMemberReflection $member): int
	{
		if ($member->isPrivate()) {
			$rank = 6;
		} elseif ($member->isPublic()) {
			$rank = 0;
		} else {
			$rank = 3;
		}

		if ($member instanceof ExtendedPropertyReflection) {
			if ($member->isPrivateSet()) {
				$rank += 2;
			} elseif ($member->isProtectedSet()) {
				$rank++;
			}
		}

		return $rank;
	}

}
