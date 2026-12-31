<?php declare(strict_types = 1);

namespace PHPStan\Benchmark;

use PHPStan\DependencyInjection\Container;
use PHPStan\Testing\PHPStanTestCaseTrait;
use Tally\Attribute\Before;
use function dirname;

final class PHPStanTestCaseBench
{

	use PHPStanTestCaseTrait;

	private static string $configFile;

	/** @return string[] */
	public static function getAdditionalConfigFiles(): array
	{
		return [self::$configFile];
	}

	#[Before]
	public function boot(): void
	{
		self::$configFile = __DIR__ . '/../../conf/bleedingEdge.neon';
		self::getContainer();
		self::$configFile = dirname(__DIR__, 2) . '/conf/bleedingEdge.neon';
	}

	public function benchGetContainerForEquivalentPath(): Container
	{
		return self::getContainer();
	}

}
