<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug10714Nullsafe;

class NullsafeOnMultiLineLeftSide
{

	public string $p = '';

	public function get(self $o): string
	{
		return $o
			?->p ?? 'x';
	}

}

class NullsafeNeverNullOnMultiLineLeftSide
{

	public ?string $p = null;

	public function named(self $o): string
	{
		return $o
			?->p ?? 'x';
	}

	public function dynamic(self $o, string $name): string
	{
		return $o
			?->{$name} ?? 'x';
	}

}
