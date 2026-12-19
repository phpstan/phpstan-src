<?php declare(strict_types = 1);

namespace TraitUseClassAlias;

trait UsesAlias
{

	use AliasOfTrait;

}

final class ThroughTrait
{

	use UsesAlias;

}

final class Direct
{

	use AliasOfTrait;

}
