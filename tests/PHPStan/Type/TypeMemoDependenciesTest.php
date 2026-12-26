<?php declare(strict_types = 1);

namespace PHPStan\Type;

use Closure;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Exception;
use Nette\Utils\FileSystem;
use Override;
use PHPStan\Analyser\Analyser;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\ScopeContext;
use PHPStan\Analyser\ScopeFactory;
use PHPStan\Analyser\ValueDependencyCollector;
use PHPStan\DependencyInjection\ContainerFactory;
use PHPStan\File\FileHelper;
use PHPStan\Parser\PathRoutingParser;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\Type\Accessory\HasMethodType;
use PHPUnit\Framework\Attributes\DataProvider;
use function array_map;
use function sys_get_temp_dir;
use function uniqid;

/**
 * Runs with the container of a real run: the reflection provider of the other tests
 * does not record the symbols found during the analysis.
 */
class TypeMemoDependenciesTest extends PHPStanTestCase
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
	 * The type of the property is one object for the whole process, and the default value deciding
	 * what the method returns comes from a class none of the files mentions. All of them have to be
	 * analysed again after it changes, not only the first one that asked for the method.
	 */
	public function testEveryFileCallingMethodDependsOnItsDefaultValue(): void
	{
		$directory = __DIR__ . '/data/type-memo-dependencies';
		$containerFactory = new ContainerFactory(__DIR__);
		$container = $containerFactory->create($this->tempDirectory, [
			$containerFactory->getConfigDirectory() . '/config.level5.neon',
		], [$directory]);
		$fileHelper = $container->getByType(FileHelper::class);
		$path = static fn (string $name): string => $fileHelper->normalizePath($directory . '/' . $name . '.php');

		$files = array_map($path, ['Defaults', 'WithInt', 'WithString', 'Foo', 'Bar', 'Holder', 'First', 'Second', 'Third']);
		// without this the function bodies are not parsed
		$parser = $container->getService('pathRoutingParser');
		$this->assertInstanceOf(PathRoutingParser::class, $parser);
		$parser->setAnalysedFiles($files);

		$dependencies = $container->getByType(Analyser::class)
			->analyse($files)
			->getDependencies();

		$this->assertNotNull($dependencies);
		foreach (['First', 'Second', 'Third'] as $name) {
			$this->assertArrayHasKey($path($name), $dependencies);
			$this->assertContains($path('Defaults'), $dependencies[$path($name)], $name);
		}
	}

	/** @return iterable<string, array{Closure(ClassReflection): Type, Closure(Type, Scope): object}> */
	public static function dataMembersAreNotRememberedForAnotherFile(): iterable
	{
		$getMethod = static fn (Type $type, Scope $scope): object => $type->getMethod('format', $scope);
		yield 'union' => [
			static fn (): Type => new UnionType([new ObjectType(DateTime::class), new ObjectType(DateTimeImmutable::class)]),
			$getMethod,
		];
		yield 'intersection' => [
			static fn (): Type => new IntersectionType([new ObjectType(DateTimeInterface::class), new HasMethodType('foo')]),
			$getMethod,
		];
		yield 'static' => [
			static fn (ClassReflection $classReflection): Type => new StaticType($classReflection),
			static fn (Type $type, Scope $scope): object => $type->getInstanceProperty('message', $scope),
		];
	}

	/**
	 * @param Closure(ClassReflection): Type $createType
	 * @param Closure(Type, Scope): object $getMember
	 */
	#[DataProvider('dataMembersAreNotRememberedForAnotherFile')]
	public function testMembersAreNotRememberedForAnotherFile(Closure $createType, Closure $getMember): void
	{
		$type = $createType(self::createReflectionProvider()->getClass(Exception::class));
		$scope = self::getContainer()->getByType(ScopeFactory::class)->create(ScopeContext::create('file.php'));
		$collector = self::getContainer()->getByType(ValueDependencyCollector::class);

		// what the member needs is resolved, which would change the context too
		$getMember($type, $scope);

		$collector->startFile('first.php');
		$first = $getMember($type, $scope);
		$collector->finishFile();

		$collector->startFile('second.php');
		$second = $getMember($type, $scope);
		$collector->finishFile();

		$this->assertNotSame($first, $second);
	}

}
