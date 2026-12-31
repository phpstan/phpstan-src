<?php declare(strict_types = 1);

namespace PHPStan\Dependency;

use PHPStan\File\FileHelper;
use PHPStan\Testing\PHPStanTestCase;
use function dirname;
use function rtrim;
use const DIRECTORY_SEPARATOR;

final class DependencyResolverTest extends PHPStanTestCase
{

	public function testIncludedFilePathsAreNormalizedBeforeDeduplication(): void
	{
		$resolver = self::getContainer()->getByType(DependencyResolver::class);
		$dependencies = Dependencies::create(__FILE__, filePaths: [
			__DIR__ . '/./CountingReflectionProvider.php',
			__DIR__ . '/data/../CountingReflectionProvider.php',
		]);

		$expected = __DIR__ . DIRECTORY_SEPARATOR . 'CountingReflectionProvider.php';
		$this->assertSame([$expected], $resolver->resolveFileDependencies($dependencies, [])->getFileDependencies());
	}

	public function testRelativeIncludePathIsResolvedBeforeNormalizing(): void
	{
		$resolver = self::getContainer()->getByType(DependencyResolver::class);
		$workingDirectory = self::getContainer()->getByType(FileHelper::class)->getWorkingDirectory();
		$dependencies = Dependencies::create(__FILE__, filePaths: ['src/../../shared.php']);

		$expected = rtrim(dirname($workingDirectory), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'shared.php';
		$this->assertSame([$expected], $resolver->resolveFileDependencies($dependencies, [])->getFileDependencies());
	}

}
