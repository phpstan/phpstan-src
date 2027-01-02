<?php declare(strict_types = 1);

namespace PHPStan\Testing;

use Override;
use PHPStan\DependencyInjection\BleedingEdgeToggle;
use function dirname;

/**
 * @see BleedingEdgeContainerStateTest for the same guarantee with a non-base container
 */
class ContainerStateTest extends PHPStanTestCase
{

	public function testContainerIsReusedForEquivalentPaths(): void
	{
		$testCase = new class (__FUNCTION__) extends PHPStanTestCase {

			public static string $configFile;

			public static string $projectPath;

			#[Override]
			public static function getAdditionalConfigFiles(): array
			{
				return [self::$configFile];
			}

			#[Override]
			public static function getComposerAutoloaderProjectPaths(): array
			{
				return [self::$projectPath];
			}

		};

		$testCase::$configFile = __DIR__ . '/../../../conf/bleedingEdge.neon';
		$testCase::$projectPath = __DIR__ . '/../Analyser/data/ext-ds-v1-platform';
		$container = $testCase::getContainer();

		$testCase::$configFile = dirname(__DIR__, 3) . '/conf/bleedingEdge.neon';
		$this->assertSame($container, $testCase::getContainer());

		$testCase::$projectPath = dirname(__DIR__) . '/Analyser/data/ext-ds-v1-platform';
		$this->assertSame($container, $testCase::getContainer());

		$testCase::$projectPath = dirname(__DIR__) . '/Analyser/data/ext-ds-v2-platform';
		$otherProjectContainer = $testCase::getContainer();
		$this->assertNotSame($container, $otherProjectContainer);

		$testCase::$configFile = dirname(__DIR__) . '/Analyser/dynamic-constants.neon';
		$this->assertNotSame($otherProjectContainer, $testCase::getContainer());
	}

	public function testThisClassesContainerOwnsTheGlobalState(): void
	{
		$this->assertFalse(BleedingEdgeToggle::isBleedingEdge());
	}

}
