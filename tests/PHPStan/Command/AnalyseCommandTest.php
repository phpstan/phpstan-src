<?php declare(strict_types = 1);

namespace PHPStan\Command;

use PHPStan\ShouldNotHappenException;
use PHPStan\Testing\PHPStanTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;
use function chdir;
use function getcwd;
use function microtime;
use function realpath;
use function sprintf;
use const DIRECTORY_SEPARATOR;
use const PHP_EOL;

#[Group('exec')]
#[CoversNothing]
class AnalyseCommandTest extends PHPStanTestCase
{

	#[DataProvider('autoDiscoveryPathsProvider')]
	public function testConfigurationAutoDiscovery(string $dir, string $file): void
	{
		$originalDir = getcwd();
		if ($originalDir === false) {
			throw new ShouldNotHappenException();
		}
		chdir($dir);

		try {
			$output = $this->runCommand(1);
			$this->assertStringContainsString('Note: Using configuration file ' . $file . '.', $output);
		} catch (Throwable $e) {
			chdir($originalDir);
			throw $e;
		}
	}

	public function testInvalidAutoloadFile(): void
	{
		$dir = realpath(__DIR__ . '/../../../');
		$autoloadFile = $dir . DIRECTORY_SEPARATOR . 'phpstan.123456789.php';

		$output = $this->runCommand(1, ['--autoload-file' => $autoloadFile]);
		$this->assertSame(sprintf(PHP_EOL . ' [ERROR] Autoload file does not exist.' . PHP_EOL . '         %s' . PHP_EOL . PHP_EOL, $autoloadFile), $output);
	}

	/**
	 * @param array<string, string|bool> $parameters
	 */
	#[DataProvider('dataErrorStream')]
	public function testErrorStream(array $parameters, string $expectedStdOutput, string $expectedErrorOutput): void
	{
		$commandTester = new CommandTester(new AnalyseCommand([], microtime(true)));
		$commandTester->execute([
			'paths' => [__DIR__ . DIRECTORY_SEPARATOR . 'test'],
			'--configuration' => __DIR__ . '/data/includePhp.neon',
			'--debug' => true,
		] + $parameters, ['capture_stderr_separately' => true]);

		$this->assertSame(1, $commandTester->getStatusCode());
		$this->assertSame($expectedStdOutput, $commandTester->getDisplay(true));
		$this->assertSame($expectedErrorOutput, $commandTester->getErrorOutput(true));
	}

	/**
	 * @return iterable<string, array{array<string, string|bool>, string, string}>
	 */
	public static function dataErrorStream(): iterable
	{
		yield 'options that do not go together' => [
			['--allow-empty-baseline' => true],
			"\n [ERROR] Option --allow-empty-baseline needs --generate-baseline.\n\n",
			'',
		];
		yield 'wrong baseline extension' => [
			['--generate-baseline' => 'baseline.json'],
			"\n [ERROR] Baseline filename extension must be .neon or .php, .json was used instead.\n\n",
			'',
		];
		yield 'wrong level' => [
			['--level' => '42'],
			'',
			"\n [ERROR] Rule level 42 does not exist.\n         💡 Pick a level from 0 to 10, or max for the highest one.\n\n",
		];
	}

	public function testValidAutoloadFile(): void
	{
		$originalDir = getcwd();
		if ($originalDir === false) {
			throw new ShouldNotHappenException();
		}

		$autoloadFile = __DIR__ . DIRECTORY_SEPARATOR . 'data/autoload-file.php';

		chdir(__DIR__);

		try {
			$output = $this->runCommand(0, ['--autoload-file' => $autoloadFile]);
			$this->assertStringContainsString('[OK] No errors', $output);
			$this->assertStringNotContainsString('Autoload file does not exist.', $output);
			$this->assertSame('magic value', SOME_CONSTANT_IN_AUTOLOAD_FILE);
		} catch (Throwable $e) {
			chdir($originalDir);
			throw $e;
		}
	}

	/**
	 * @return string[][]
	 */
	public static function autoDiscoveryPathsProvider(): array
	{
		return [
			[
				__DIR__ . '/test-autodiscover-dot',
				__DIR__ . DIRECTORY_SEPARATOR . 'test-autodiscover-dot' . DIRECTORY_SEPARATOR . '.phpstan.neon',
			],
			[
				__DIR__ . '/test-autodiscover-dot-dist',
				__DIR__ . DIRECTORY_SEPARATOR . 'test-autodiscover-dot-dist' . DIRECTORY_SEPARATOR . '.phpstan.neon.dist',
			],
			[
				__DIR__ . '/test-autodiscover-dot-dist-dot-neon',
				__DIR__ . DIRECTORY_SEPARATOR . 'test-autodiscover-dot-dist-dot-neon' . DIRECTORY_SEPARATOR . '.phpstan.dist.neon',
			],
			[
				__DIR__ . '/test-autodiscover-no-dot',
				__DIR__ . DIRECTORY_SEPARATOR . 'test-autodiscover-no-dot' . DIRECTORY_SEPARATOR . 'phpstan.neon',
			],
			[
				__DIR__ . '/test-autodiscover-no-dot-dist',
				__DIR__ . DIRECTORY_SEPARATOR . 'test-autodiscover-no-dot-dist' . DIRECTORY_SEPARATOR . 'phpstan.neon.dist',
			],
			[
				__DIR__ . '/test-autodiscover-no-dot-dist-dot-neon',
				__DIR__ . DIRECTORY_SEPARATOR . 'test-autodiscover-no-dot-dist-dot-neon' . DIRECTORY_SEPARATOR . 'phpstan.dist.neon',
			],
			[
				__DIR__ . '/test-autodiscover-priority',
				__DIR__ . DIRECTORY_SEPARATOR . 'test-autodiscover-priority' . DIRECTORY_SEPARATOR . 'phpstan.neon',
			],
			[
				__DIR__ . '/test-autodiscover-priority-dist-dot-neon',
				__DIR__ . DIRECTORY_SEPARATOR . 'test-autodiscover-priority-dist-dot-neon' . DIRECTORY_SEPARATOR . 'phpstan.neon',
			],
			[
				__DIR__ . '/test-autodiscover-priority-dot',
				__DIR__ . DIRECTORY_SEPARATOR . 'test-autodiscover-priority-dot' . DIRECTORY_SEPARATOR . '.phpstan.neon',
			],
		];
	}

	/**
	 * @param array<string, string> $parameters
	 */
	private function runCommand(int $expectedStatusCode, array $parameters = []): string
	{
		$commandTester = new CommandTester(new AnalyseCommand([], microtime(true)));

		$commandTester->execute([
			'paths' => [__DIR__ . DIRECTORY_SEPARATOR . 'test'],
			'--debug' => true,
		] + $parameters, ['debug' => true]);

		$this->assertSame($expectedStatusCode, $commandTester->getStatusCode(), $commandTester->getDisplay());

		return $commandTester->getDisplay();
	}

}
