<?php // lint >= 8.3

declare(strict_types = 1);

namespace UnusedPrivateConstantInTrait;

trait UsedByNoClass
{

	private const FIRST = 1, SECOND = 2;

	public const PUBLIC_ONE = 3;

}

class UserOne
{

	use UsedByNoClass;

	public function run(): int
	{
		return self::FIRST;
	}

}

class UserTwo
{

	use UsedByNoClass;

}

trait FetchedByItself
{

	private const FETCHED = 1;

	public function fetch(): int
	{
		return self::FETCHED;
	}

}

class UsesFetchedByItself
{

	use FetchedByItself;

}

trait Inner
{

	private const INNER_UNUSED = 1;

	private const INNER_USED = 2;

}

trait Outer
{

	use Inner;

	private const OUTER_UNUSED = 3;

}

class UsesOuter
{

	use Outer;

	public function run(): int
	{
		return self::INNER_USED;
	}

}

trait FetchedDynamically
{

	private const DYNAMIC = 1;

}

class FetchesDynamically
{

	use FetchedDynamically;

	public function run(string $name): mixed
	{
		return self::{$name};
	}

}

trait UsedByEnum
{

	private const IN_ENUM = 1;

	private const NOT_IN_ENUM = 2;

}

enum EnumUser
{

	use UsedByEnum;

	public function run(): int
	{
		return self::IN_ENUM;
	}

}

trait UsedByAnonymousClass
{

	private const IN_ANONYMOUS_CLASS = 1;

}

class NamedUser
{

	use UsedByAnonymousClass;

}

function (): object {
	return new class () {

		use UsedByAnonymousClass;

		public function run(): int
		{
			return self::IN_ANONYMOUS_CLASS;
		}

	};
};

trait AlwaysUsed
{

	private const ALWAYS_USED = 1;

}

class UsesAlwaysUsed
{

	use AlwaysUsed;

}

class ParentUser
{

	use UsedThroughParent;

}

class ChildUser extends ParentUser
{

	private const PARENT_ONLY = 2;

	public function run(): int
	{
		return self::PARENT_ONLY;
	}

}

trait UsedThroughParent
{

	private const PARENT_ONLY = 1;

}
