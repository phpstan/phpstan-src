<?php declare(strict_types = 1);

namespace PHPStan\DependencyInjection\Nette;

use Iterator;
use Nette\DI\Compiler;
use Nette\DI\Container;
use Nette\DI\DependencyChecker;
use Nette\Utils\FileSystem;
use Nette\Utils\Reflection;
use Override;
use PhpParser\Lexer;
use PhpParser\Node\Stmt\Class_;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\TypeSpecifier;
use PHPStan\Parser\RichParser;
use PHPStan\Rules\Registry;
use PHPStan\ShouldNotHappenException;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\Type\ObjectType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use stdClass;
use function array_keys;
use function array_map;
use function class_exists;
use function dirname;
use function exec;
use function file_get_contents;
use function implode;
use function interface_exists;
use function md5;
use function sprintf;
use function strlen;
use function sys_get_temp_dir;
use function trait_exists;
use function uniqid;
use function unserialize;
use function var_export;
use const PHP_BINARY;

class ContainerDependencyCheckerTest extends PHPStanTestCase
{

	private string $tempDirectory;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();

		$this->tempDirectory = sys_get_temp_dir() . '/' . uniqid('phpstan-container-dependencies-', true);
	}

	#[Override]
	protected function tearDown(): void
	{
		parent::tearDown();

		FileSystem::delete($this->tempDirectory);
	}

	public static function dataExport(): Iterator
	{
		require_once __DIR__ . '/data/container-dependencies-attribute.php';
		require_once __DIR__ . '/data/container-dependencies-braces.php';

		yield 'nothing' => [[]];
		yield 'files' => [[__FILE__, __FILE__, __DIR__ . '/missing.neon']];
		yield 'classes of PHPStan' => [[
			new ReflectionClass(NodeScopeResolver::class),
			new ReflectionClass(TypeSpecifier::class),
			new ReflectionClass(ObjectType::class),
			new ReflectionClass(Registry::class),
			new ReflectionClass(self::class),
		]];
		yield 'functions and methods' => [[
			new ReflectionMethod(RichParser::class, '__construct'),
			new ReflectionMethod(self::class, 'assertSame'),
			new ReflectionClass(RichParser::class),
			new ReflectionFunction('PHPStan\Testing\assertType'),
			new ReflectionFunction('strlen'),
		]];
		yield 'inherited public properties' => [[new ReflectionClass(Class_::class)]];
		yield 'internal class' => [[new ReflectionClass(ReflectionClass::class)]];
		yield 'names of the keywords in an attribute' => [[self::reflectDataClass('ContainerDependencies\\Attribute\\NamespaceInAttribute')]];
		yield 'namespaces with braces' => [[
			self::reflectDataClass('ContainerDependencies\\Braces\\InBraces'),
			self::reflectDataClass('ContainerDependenciesGlobal'),
		]];
	}

	/**
	 * @param array<ReflectionClass<covariant object>|ReflectionFunction|ReflectionMethod|string> $dependencies
	 */
	#[DataProvider('dataExport')]
	public function testExportSameAsNette(array $dependencies): void
	{
		$this->assertExportSameAsNette($dependencies);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testExportSameAsNetteWithNewSyntax(): void
	{
		require_once __DIR__ . '/data/container-dependencies.php';

		$this->assertExportSameAsNette([
			self::reflectDataClass('ContainerDependencies\\Plain'),
			self::reflectDataClass('ContainerDependencies\\Second'),
			self::reflectDataClass('ContainerDependencies\\Used'),
			self::reflectDataClass('ContainerDependencies\\Suit'),
			new ReflectionFunction('ContainerDependencies\doFoo'),
		]);
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function dataKeywordUsedAsName(): iterable
	{
		yield 'constant called namespace' => ['$keyword::NAMESPACE'];
		yield 'constant called use' => ['$keyword::USE'];
		yield 'static method called namespace' => ['$keyword::namespace()'];
		yield 'static method called use' => ['$keyword::use()'];
		yield 'property called namespace' => ['$keyword->namespace'];
		yield 'property called use' => ['$keyword->use'];
		yield 'property called class' => ['$keyword->class'];
	}

	#[DataProvider('dataKeywordUsedAsName')]
	public function testExportSameAsNetteWithKeywordUsedAsName(string $expression): void
	{
		$this->assertExportOfClassAfterExpressionSameAsNette($expression);
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function dataKeywordUsedAsNameInNewSyntax(): iterable
	{
		yield 'class name' => ['$keyword::CLASS'];
		yield 'nullsafe property called namespace' => ['$keyword?->namespace'];
		yield 'nullsafe property called use' => ['$keyword?->use'];
		yield 'named argument called namespace' => ['$keyword::named(namespace: 1)'];
		yield 'named argument called use' => ['$keyword::named(use: 1)'];
		yield 'named argument called class' => ['$keyword::named(class: 1)'];
	}

	#[RequiresPhp('>= 8.0.0')]
	#[DataProvider('dataKeywordUsedAsNameInNewSyntax')]
	public function testExportSameAsNetteWithKeywordUsedAsNameInNewSyntax(string $expression): void
	{
		$this->assertExportOfClassAfterExpressionSameAsNette($expression);
	}

	/**
	 * @return iterable<string, array{string, string, array<string, string>}>
	 */
	public static function dataOtherDeclarationsBeforeClass(): iterable
	{
		yield 'another namespace' => [
			"namespace ContainerDependencies\\First;\n\nuse ContainerDependencies\\Imported;\n\nconst FOO = 1;\n\nnamespace ContainerDependencies\\Last;\n\nuse ContainerDependencies\\Keyword;\n\nclass AfterNamespace\n{\n}\n",
			'ContainerDependencies\\Last\\AfterNamespace',
			['Keyword' => 'ContainerDependencies\\Keyword'],
		];
		yield 'class using a trait' => [
			"namespace ContainerDependencies\\Traits;\n\nuse ContainerDependencies\\Imported;\n\ntrait UsedTrait\n{\n}\n\nclass UsingTrait\n{\n\n\tuse UsedTrait;\n\n}\n\nclass AfterTraitUse\n{\n}\n",
			'ContainerDependencies\\Traits\\AfterTraitUse',
			['Imported' => 'ContainerDependencies\\Imported'],
		];
	}

	/**
	 * @param array<string, string> $useStatements
	 */
	#[DataProvider('dataOtherDeclarationsBeforeClass')]
	public function testExportSameAsNetteWithOtherDeclarationsBeforeClass(string $code, string $className, array $useStatements): void
	{
		$file = $this->tempDirectory . '/' . md5($className) . '.php';
		FileSystem::write($file, "<?php\n\n" . $code);
		require_once $file;

		$class = self::reflectDataClass($className);
		$this->assertSame($useStatements, Reflection::getUseStatements($class));
		$this->assertExportSameAsNette([$class]);
	}

	private function assertExportOfClassAfterExpressionSameAsNette(string $expression): void
	{
		$className = 'ContainerDependenciesKeyword' . md5($expression);
		$file = $this->tempDirectory . '/' . $className . '.php';
		FileSystem::write($file, sprintf(
			"<?php\n\nuse ContainerDependencies\\Imported;\n\n\$keyword = new \\ContainerDependencies\\Keyword();\n%s;\n\nclass %s\n{\n\n\tpublic function doFoo(Imported \$a): void\n\t{\n\t}\n\n}\n",
			$expression,
			$className,
		));
		require_once __DIR__ . '/data/container-dependencies-keyword.php';
		require_once $file;

		$class = self::reflectDataClass($className);
		$this->assertSame(['Imported' => 'ContainerDependencies\\Imported'], Reflection::getUseStatements($class));
		$this->assertExportSameAsNette([$class]);
	}

	/**
	 * @param array<ReflectionClass<covariant object>|ReflectionFunction|ReflectionMethod|string> $dependencies
	 */
	private function assertExportSameAsNette(array $dependencies): void
	{
		$expected = (new DependencyChecker())->add($dependencies)->export();
		$actual = (new ContainerDependencyChecker())->add($dependencies)->export();
		$this->assertSame($expected, $actual);
		$this->assertFalse(DependencyChecker::isExpired(...$actual));

		// the use statements are remembered from the first export
		$this->assertSame($expected, (new ContainerDependencyChecker())->add($dependencies)->export());

		// a changed modification time makes Nette compare the hash
		foreach (array_keys($actual[2]) as $file) {
			$actual[2][$file] = 1;
		}
		$this->assertFalse(DependencyChecker::isExpired(...$actual));
	}

	public function testContainerLoader(): void
	{
		$loader = new ContainerLoader($this->tempDirectory, true);
		$class = $loader->load(static function (Compiler $compiler): void {
			$compiler->addConfig(['services' => ['foo' => ['factory' => stdClass::class]]]);
			$compiler->addDependencies([new ReflectionClass(ObjectType::class)]);
		}, __METHOD__);

		$container = new $class();
		$this->assertInstanceOf(Container::class, $container);
		$this->assertTrue($container->hasService('foo'));
		$meta = file_get_contents($this->tempDirectory . '/' . $class . '.php.meta');
		$this->assertNotFalse($meta);
		$this->assertGreaterThan(0, strlen($meta));
		$meta = unserialize($meta);
		$this->assertContains(ObjectType::class, $meta[3]);
		$this->assertFalse(DependencyChecker::isExpired(...$meta));
	}

	/**
	 * @return ReflectionClass<covariant object>
	 */
	private static function reflectDataClass(string $className): ReflectionClass
	{
		if (!class_exists($className, false) && !interface_exists($className, false) && !trait_exists($className, false)) {
			throw new ShouldNotHappenException($className);
		}

		return new ReflectionClass($className);
	}

	/**
	 * The older PHP versions do not have constants of all the tokens, PhpParser defines them
	 */
	public function testCompatibilityTokensAreLoaded(): void
	{
		$code = sprintf(
			'<?php require %s; $loaded = class_exists(%2$s, false); %3$s::calculateHash([%3$s::class], []); echo $loaded ? "loaded before" : "", class_exists(%2$s, false) ? "yes" : "no";',
			var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true),
			var_export(Lexer::class, true),
			'\\' . ContainerDependencyChecker::class,
		);
		$file = $this->tempDirectory . '/tokens.php';
		FileSystem::write($file, $code);
		exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, $file])), $output, $exitCode);
		$this->assertSame(['yes'], $output);
		$this->assertSame(0, $exitCode);
	}

}
