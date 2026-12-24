<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

final class ThrowingExtensionTarget
{

	public function __construct(string $s)
	{
	}

	public function type(string $s): bool
	{
		return true;
	}

	public function narrow(string $s): bool
	{
		return true;
	}

	public static function typeStatic(string $s): bool
	{
		return true;
	}

	public static function narrowStatic(string $s): bool
	{
		return true;
	}

}
