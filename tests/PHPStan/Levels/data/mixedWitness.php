<?php declare(strict_types = 1);

namespace Levels\MixedWitness;

class Foo
{

	public string $string = '';

	public function returnExplicit(bool $c, mixed $explicit): string
	{
		return $c ? $explicit : 1;
	}

	public function returnImplicit(bool $c, $implicit): string
	{
		return $c ? $implicit : 1;
	}

	public function returnExplicitOrNull(bool $c, mixed $explicit): string
	{
		return $c ? $explicit : null;
	}

	public function returnExplicitOrNullableString(bool $c, mixed $explicit, ?string $nullableString): string
	{
		return $c ? $explicit : $nullableString;
	}

	public function returnImplicitOrUnion(bool $c, bool $d, $implicit): string
	{
		return $c ? $implicit : ($d ? 1 : null);
	}

	public function argumentExplicit(bool $c, mixed $explicit): void
	{
		$this->doString($c ? $explicit : 1);
	}

	public function argumentImplicit(bool $c, $implicit): void
	{
		$this->doString($c ? $implicit : 1);
	}

	public function propertyExplicit(bool $c, mixed $explicit): void
	{
		$this->string = $c ? $explicit : 1;
	}

	public function propertyImplicit(bool $c, $implicit): void
	{
		$this->string = $c ? $implicit : 1;
	}

	public function accepted(bool $c, mixed $explicit): string
	{
		return $c ? $explicit : 'foo';
	}

	public function doString(string $s): void
	{
	}

}
