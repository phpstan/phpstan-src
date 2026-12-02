<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PHPStan\Analyser\NameScope;

interface TypeAliasResolver
{

	public function hasTypeAlias(string $aliasName, ?string $classNameScope): bool;

	public function resolveTypeAlias(string $aliasName, NameScope $nameScope): ?Type;

	/**
	 * A generic alias with its arguments, like `Foo<int>`; null when $aliasName
	 * is not an alias that takes them.
	 *
	 * @param list<Type> $arguments
	 */
	public function resolveTypeAliasWithArguments(string $aliasName, array $arguments, NameScope $nameScope): ?Type;

}
