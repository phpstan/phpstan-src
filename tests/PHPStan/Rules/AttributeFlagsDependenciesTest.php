<?php declare(strict_types = 1);

namespace PHPStan\Rules;

use Nette\Utils\FileSystem;
use Override;
use PHPStan\Analyser\Analyser;
use PHPStan\DependencyInjection\ContainerFactory;
use PHPStan\File\FileHelper;
use PHPStan\Testing\PHPStanTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;
use function array_map;
use function sys_get_temp_dir;
use function uniqid;

/**
 * Runs with the container of a real run: the reflection provider of the other tests
 * does not record the symbols found during the analysis.
 */
class AttributeFlagsDependenciesTest extends PHPStanTestCase
{

	private string $tempDirectory;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();

		$this->tempDirectory = sys_get_temp_dir() . '/' . uniqid('phpstan-dependencies-', true);
		FileSystem::createDir($this->tempDirectory);
	}

	#[Override]
	protected function tearDown(): void
	{
		parent::tearDown();

		// back to the container of the other tests
		self::getContainer();
		FileSystem::delete($this->tempDirectory);
	}

	/**
	 * The flags of the attribute come from a constant of a class neither of the files mentions.
	 * Both files have to be analysed again after it changes, not only the first one.
	 */
	#[RequiresPhp('>= 8.0.0')]
	public function testEveryFileUsingAttributeDependsOnItsFlags(): void
	{
		$directory = __DIR__ . '/data/attribute-flags-dependencies';
		$containerFactory = new ContainerFactory(__DIR__);
		$container = $containerFactory->create($this->tempDirectory, [
			$containerFactory->getConfigDirectory() . '/config.level5.neon',
		], [$directory]);
		$fileHelper = $container->getByType(FileHelper::class);
		$path = static fn (string $name): string => $fileHelper->normalizePath($directory . '/' . $name . '.php');

		$dependencies = $container->getByType(Analyser::class)
			->analyse(array_map($path, ['Flags', 'FlaggedAttribute', 'First', 'Second']))
			->getDependencies();

		$this->assertNotNull($dependencies);
		foreach (['First', 'Second'] as $name) {
			$this->assertArrayHasKey($path($name), $dependencies);
			$this->assertContains($path('Flags'), $dependencies[$path($name)], $name);
		}
	}

}
