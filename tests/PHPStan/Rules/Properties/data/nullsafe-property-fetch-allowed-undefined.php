<?php // lint >= 8.0

declare(strict_types = 1);

namespace NullsafePropertyFetchAllowedUndefined;

class User
{

	private string $name = 'x';

	public ?User $parent = null;

	public function getName(): string
	{
		return $this->name;
	}

}

final class FinalUser
{

	private string $name = 'x';

	public function getName(): string
	{
		return $this->name;
	}

}

interface HasMeta
{

}

function privateProperty(User $user, ?User $nullable): void
{
	echo isset($user->name) ? 1 : 0;
	echo isset($nullable?->name) ? 1 : 0;
	echo $nullable?->name ?? 'none';
	echo empty($nullable?->name) ? 1 : 0;
}

function privatePropertyOfFinalClass(FinalUser $user, ?FinalUser $nullable): void
{
	echo isset($user->name) ? 1 : 0;
	echo isset($nullable?->name) ? 1 : 0;
}

function unknownProperty(HasMeta $meta, ?HasMeta $nullable): void
{
	echo $meta->meta ?? 'none';
	echo $nullable?->meta ?? 'none';
	echo isset($nullable?->meta) ? 1 : 0;
	echo empty($nullable?->meta) ? 1 : 0;
}

function chains(User $user, ?HasMeta $nullable): void
{
	echo $user->parent?->name ?? 'none';
	echo $user->parent?->parent?->name ?? 'none';
	echo $nullable?->meta->foo ?? 'none';
	echo $nullable?->meta?->foo ?? 'none';
	echo $nullable?->meta['foo'] ?? 'none';
}

/** @param object{k?: int}|null $shape */
function objects(?object $shape, ?object $object): void
{
	echo $shape?->k ?? 0;
	echo empty($shape?->k) ? 1 : 0;
	echo $object?->foo ?? 0;
}

function onlyInsideCoalesce(HasMeta $meta, ?HasMeta $nullable, ?User $user): void
{
	echo $nullable?->meta ?? 'none', $nullable?->meta;
	echo $meta?->meta ?? 'none', $meta->meta;
	echo isset($user?->name) ? 1 : 0, $user?->name;
	echo 'none' ?? $nullable?->meta;
}

/** @param array<string> $array */
function insideOffset(?HasMeta $nullable, array $array): void
{
	echo $array[$nullable?->meta] ?? 'none';
}
