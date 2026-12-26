<?php declare(strict_types = 1);

namespace PHPStan\Parser;

use Nette\Utils\FileSystem;
use Override;
use PhpParser\Parser as PhpParser;
use PHPStan\Analyser\Analyser;
use PHPStan\Analyser\AnalyserResultFinalizer;
use PHPStan\DependencyInjection\Container;
use PHPStan\DependencyInjection\ContainerFactory;
use PHPStan\File\FileHelper;
use PHPStan\Testing\PHPStanTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;
use function implode;
use function sprintf;
use function sys_get_temp_dir;
use function uniqid;
use const PHP_VERSION_ID;

/**
 * Files outside of the analysed paths, read by the parsers of a real run.
 * TestCase.neon replaces them, so no other test gets to BodySkippingLexer from a container.
 */
class BodySkippingAnalysisTest extends PHPStanTestCase
{

	private string $tempDirectory;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();

		$this->tempDirectory = sys_get_temp_dir() . '/' . uniqid('phpstan-body-skipping-', true);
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

	#[RequiresPhp('>= 8.4.0')]
	public function testAnalyse(): void
	{
		$file = __DIR__ . '/data/body-skipping/analysed.php';
		$container = $this->createRealContainer([$file]);

		// the errors are the ones reported when PhpParser gets all tokens of the files
		$this->assertSame([
			'19: Property BodiesOutsideOfAnalysis\Hooked::$virtual is not writable.',
			'27: Function BodiesOutsideOfAnalysis\notVariadic invoked with 2 parameters, 1 required.',
			'32: Dumped type: BodiesOutsideOfAnalysis\UsesTrait',
			'33: Dumped type: string',
			'34: Dumped type: mixed',
			'35: Dumped type: int',
			'38: Parameter $a of function BodiesOutsideOfAnalysis\invalid() has invalid type BodiesOutsideOfAnalysis\WithInvalidName.',
			'40: Call to method doFoo() on an unknown class BodiesOutsideOfAnalysis\WithInvalidName.',
		], $this->analyse($container, $file));
	}

	public function testBodiesAreSkipped(): void
	{
		if (!BodySkippingLexer::canParseNatively(PHP_VERSION_ID, PHP_VERSION_ID)) {
			self::markTestSkipped('The bodies are not skipped on this PHP version.');
		}

		$container = $this->createRealContainer([]);
		$this->assertInstanceOf(CleaningParser::class, $container->getService('currentPhpVersionSimpleParser'));

		$parser = $container->getService('defaultAnalysisParser');
		$this->assertInstanceOf(PathRoutingParser::class, $parser);
		$parser->parseString('<?php function foo() { echo 1; }');

		$phpParser = $container->getService('bodySkippingPhpParser');
		$this->assertInstanceOf(PhpParser::class, $phpParser);
		$this->assertSame("<?php function foo() {}\0", implode('', $phpParser->getTokens()));
	}

	/**
	 * @param string[] $analysedPaths
	 */
	private function createRealContainer(array $analysedPaths): Container
	{
		$containerFactory = new ContainerFactory(__DIR__);

		return $containerFactory->create($this->tempDirectory, [
			$containerFactory->getConfigDirectory() . '/config.level8.neon',
			__DIR__ . '/data/body-skipping/scan-files.neon',
		], $analysedPaths);
	}

	/**
	 * @return list<string>
	 */
	private function analyse(Container $container, string $file): array
	{
		$file = $container->getByType(FileHelper::class)->normalizePath($file);
		$parser = $container->getService('pathRoutingParser');
		$this->assertInstanceOf(PathRoutingParser::class, $parser);
		$parser->setAnalysedFiles([$file]);

		$result = $container->getByType(AnalyserResultFinalizer::class)->finalize(
			$container->getByType(Analyser::class)->analyse([$file], null, null, true),
			false,
			true,
		);

		$errors = [];
		foreach ($result->getErrors() as $error) {
			$errors[] = sprintf('%d: %s', $error->getLine() ?? 0, $error->getMessage());
		}

		return $errors;
	}

}
