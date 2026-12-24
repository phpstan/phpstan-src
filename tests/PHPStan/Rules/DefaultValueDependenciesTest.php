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
class DefaultValueDependenciesTest extends PHPStanTestCase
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
	 * The file leaves out an argument, its default value is a constant of a class the file does not
	 * mention. It has to be analysed again after the file of the class changes.
	 */
	#[RequiresPhp('>= 8.0.0')]
	public function testCallDependsOnDefaultValueOfOmittedArgument(): void
	{
		$directory = __DIR__ . '/data/default-value-dependencies';
		$containerFactory = new ContainerFactory(__DIR__);
		$container = $containerFactory->create($this->tempDirectory, [
			$containerFactory->getConfigDirectory() . '/config.level5.neon',
		], [$directory]);
		$fileHelper = $container->getByType(FileHelper::class);
		$path = static fn (string $name): string => $fileHelper->normalizePath($directory . '/' . $name . '.php');

		$dependencies = $container->getByType(Analyser::class)
			->analyse(array_map($path, ['InAttribute', 'Defaults', 'WithDefault']))
			->getDependencies();

		$this->assertNotNull($dependencies);
		$this->assertArrayHasKey($path('InAttribute'), $dependencies);
		$this->assertContains($path('Defaults'), $dependencies[$path('InAttribute')]);
	}

}
