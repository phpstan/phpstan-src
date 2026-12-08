<?php declare(strict_types = 1);

namespace PHPStan\Reflection\SignatureMap;

use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Php8StubsMap;

#[AutowiredService]
final class Php8StubsMapFactory
{

	/** @var array<int, Php8StubsMap> */
	private array $maps = [];

	public function create(int $phpVersionId): Php8StubsMap
	{
		return $this->maps[$phpVersionId] ??= new Php8StubsMap($phpVersionId);
	}

}
