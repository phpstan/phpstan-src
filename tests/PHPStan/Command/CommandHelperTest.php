<?php declare(strict_types = 1);

namespace PHPStan\Command;

use PHPStan\ShouldNotHappenException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\StreamOutput;
use function fopen;
use function realpath;
use function rewind;
use function stream_get_contents;
use const DIRECTORY_SEPARATOR;
use const PHP_EOL;

#[Group('exec')]
#[CoversNothing]
class CommandHelperTest extends TestCase
{

	public static function dataBegin(): array
	{
		return [
			[
				'',
				'',
				__DIR__ . '/data/testIncludesExpand.neon',
				null,
				[
					'level' => 'max',
				],
				false,
			],
			[
				'',
				'Recursive included file',
				__DIR__ . '/data/1.neon',
				null,
				[],
				true,
			],
			[
				'',
				'does not exist',
				__DIR__ . '/data/nonexistent.neon',
				null,
				[],
				true,
			],
			[
				'',
				'is missing or is not readable',
				__DIR__ . '/data/containsNonexistent.neon',
				null,
				[],
				true,
			],
			[
				'',
				' [ERROR] Configuration file cannot be loaded.' . PHP_EOL . '         Error while loading ',
				__DIR__ . '/data/syntaxError.neon',
				null,
				[],
				true,
			],
			[
				'',
				' [ERROR] Bootstrap file does not exist.' . PHP_EOL . '         ' . __DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'nonexistent.php' . PHP_EOL,
				__DIR__ . '/data/missingBootstrapFile.neon',
				'0',
				[],
				true,
			],
			[
				'',
				' [ERROR] Service of type PHPStan\Parser\Parser is no longer autowired.',
				__DIR__ . '/data/parserService.neon',
				'0',
				[],
				true,
			],
			[
				'',
				'These files are included multiple times',
				__DIR__ . '/../../../conf/config.level7.neon',
				'7',
				[],
				true,
			],
			[
				'',
				'These files are included multiple times',
				__DIR__ . '/../../../conf/config.level7.neon',
				'6',
				[],
				true,
			],
			[
				'',
				'These files are included multiple times',
				__DIR__ . '/../../../conf/config.level6.neon',
				'7',
				[],
				true,
			],
			[
				'',
				'',
				__DIR__ . '/data/includePhp.neon',
				null,
				[
					'level' => '3',
				],
				false,
			],
		];
	}

	/**
	 * @param mixed[] $expectedParameters
	 */
	#[DataProvider('dataBegin')]
	public function testBegin(
		string $input,
		string $expectedOutput,
		?string $projectConfigFile,
		?string $level,
		array $expectedParameters,
		bool $expectException,
	): void
	{
		$resource = fopen('php://memory', 'w', false);
		if ($resource === false) {
			throw new ShouldNotHappenException();
		}
		$output = new StreamOutput($resource);

		try {
			$result = CommandHelper::begin(
				new StringInput($input),
				$output,
				[__DIR__],
				null,
				null,
				[],
				$projectConfigFile,
				null,
				$level,
				false,
				false,
				null,
				null,
				false,
			);
			if ($expectException) {
				$this->fail();
			}
		} catch (InceptionNotSuccessfulException) {
			if (!$expectException) {
				rewind($output->getStream());
				$contents = stream_get_contents($output->getStream());
				$this->fail($contents);
			}
		}

		rewind($output->getStream());

		$contents = stream_get_contents($output->getStream());
		$this->assertStringContainsString($expectedOutput, $contents);

		if (isset($result)) {
			$parameters = $result->getContainer()->getParameters();
			foreach ($expectedParameters as $name => $expectedValue) {
				$this->assertArrayHasKey($name, $parameters);
				$this->assertSame($expectedValue, $parameters[$name]);
			}
		} else {
			$this->assertCount(0, $expectedParameters);
		}
	}

	public static function dataParameters(): array
	{
		return [
			[
				__DIR__ . '/relative-paths/root.neon',
				[
					'bootstrapFiles' => [
						realpath(__DIR__ . '/../../../stubs/runtime/ReflectionUnionType.php'),
						realpath(__DIR__ . '/../../../stubs/runtime/ReflectionAttribute.php'),
						realpath(__DIR__ . '/../../../stubs/runtime/Attribute85.php'),
						realpath(__DIR__ . '/../../../stubs/runtime/ReflectionIntersectionType.php'),
						__DIR__ . DIRECTORY_SEPARATOR . 'relative-paths' . DIRECTORY_SEPARATOR . 'here.php',
					],
					'scanFiles' => [
						__DIR__ . DIRECTORY_SEPARATOR . 'relative-paths' . DIRECTORY_SEPARATOR . 'here.php',
						__DIR__ . DIRECTORY_SEPARATOR . 'relative-paths' . DIRECTORY_SEPARATOR . 'test' . DIRECTORY_SEPARATOR . 'there.php',
						__DIR__ . DIRECTORY_SEPARATOR . 'up.php',
					],
					'scanDirectories' => [
						__DIR__ . DIRECTORY_SEPARATOR . 'relative-paths' . DIRECTORY_SEPARATOR . 'src',
						__DIR__ . DIRECTORY_SEPARATOR . 'relative-paths',
						realpath(__DIR__ . '/../../../') . DIRECTORY_SEPARATOR . 'conf',
					],
					'paths' => [
						__DIR__ . DIRECTORY_SEPARATOR . 'relative-paths' . DIRECTORY_SEPARATOR . 'src',
					],
					'excludePaths' => [
						'analyseAndScan' => [
							__DIR__ . DIRECTORY_SEPARATOR . 'relative-paths' . DIRECTORY_SEPARATOR . 'src',
							__DIR__ . DIRECTORY_SEPARATOR . 'relative-paths' . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . 'data',
							'*/src/*/data',
						],
						'analyse' => [],
					],
				],
			],
			[
				__DIR__ . '/relative-paths/nested/nested.neon',
				[
					'scanFiles' => [
						__DIR__ . DIRECTORY_SEPARATOR . 'relative-paths' . DIRECTORY_SEPARATOR . 'nested' . DIRECTORY_SEPARATOR . 'here.php',
						__DIR__ . DIRECTORY_SEPARATOR . 'relative-paths' . DIRECTORY_SEPARATOR . 'nested' . DIRECTORY_SEPARATOR . 'test' . DIRECTORY_SEPARATOR . 'there.php',
						__DIR__ . DIRECTORY_SEPARATOR . 'relative-paths' . DIRECTORY_SEPARATOR . 'up.php',
					],
					'reportUnmatchedIgnoredErrors' => false,
					'ignoreErrors' => [
						[
							'message' => '#aaa#',
							'path' => __DIR__ . DIRECTORY_SEPARATOR . 'relative-paths' . DIRECTORY_SEPARATOR . 'nested' . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'aaa.php',
						],
						[
							'message' => '#bbb#',
							'paths' => [
								__DIR__ . DIRECTORY_SEPARATOR . 'relative-paths' . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'aaa.php',
								__DIR__ . DIRECTORY_SEPARATOR . 'relative-paths' . DIRECTORY_SEPARATOR . 'nested' . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'bbb.php',
							],
						],
					],
				],
			],
			[
				// every path written through %rootDir% and a '.' or '..' segment: NeonAdapter expands the
				// placeholder itself and normalizes the result like a plain relative entry
				__DIR__ . '/relative-paths/placeholders.neon',
				[
					'bootstrapFiles' => [
						realpath(__DIR__ . '/../../../stubs/runtime/ReflectionUnionType.php'),
						realpath(__DIR__ . '/../../../stubs/runtime/ReflectionAttribute.php'),
						realpath(__DIR__ . '/../../../stubs/runtime/Attribute85.php'),
						realpath(__DIR__ . '/../../../stubs/runtime/ReflectionIntersectionType.php'),
						__DIR__ . DIRECTORY_SEPARATOR . 'relative-paths' . DIRECTORY_SEPARATOR . 'here.php',
					],
					'scanFiles' => [
						__DIR__ . DIRECTORY_SEPARATOR . 'relative-paths' . DIRECTORY_SEPARATOR . 'test' . DIRECTORY_SEPARATOR . 'there.php',
						__DIR__ . DIRECTORY_SEPARATOR . 'up.php',
					],
					'scanDirectories' => [
						__DIR__ . DIRECTORY_SEPARATOR . 'relative-paths',
					],
					'paths' => [
						__DIR__ . DIRECTORY_SEPARATOR . 'relative-paths' . DIRECTORY_SEPARATOR . 'src',
					],
					'excludePaths' => [
						'analyseAndScan' => [
							__DIR__ . DIRECTORY_SEPARATOR . 'relative-paths' . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . 'data',
							__DIR__ . DIRECTORY_SEPARATOR . 'relative-paths' . DIRECTORY_SEPARATOR . 'nonexistent',
						],
						'analyse' => [],
					],
					'ignoreErrors' => [
						[
							'message' => '#aaa#',
							'path' => __DIR__ . DIRECTORY_SEPARATOR . 'relative-paths' . DIRECTORY_SEPARATOR . 'nested' . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'aaa.php',
						],
						[
							'message' => '#bbb#',
							'paths' => [
								__DIR__ . DIRECTORY_SEPARATOR . 'relative-paths' . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'aaa.php',
							],
						],
					],
				],
			],
			[
				__DIR__ . '/exclude-paths/straightforward.neon',
				[
					'excludePaths' => [
						'analyseAndScan' => [
							__DIR__ . DIRECTORY_SEPARATOR . 'exclude-paths' . DIRECTORY_SEPARATOR . 'test',
							__DIR__ . DIRECTORY_SEPARATOR . 'exclude-paths' . DIRECTORY_SEPARATOR . 'test2',
						],
						'analyse' => [],
					],
				],
			],
			[
				__DIR__ . '/exclude-paths/full.neon',
				[
					'excludePaths' => [
						'analyseAndScan' => [
							__DIR__ . DIRECTORY_SEPARATOR . 'exclude-paths' . DIRECTORY_SEPARATOR . 'test2',
						],
						'analyse' => [
							__DIR__ . DIRECTORY_SEPARATOR . 'exclude-paths' . DIRECTORY_SEPARATOR . 'test',
						],
					],
				],
			],
			[
				__DIR__ . '/exclude-paths/including.neon',
				[
					'excludePaths' => [
						'analyseAndScan' => [
							__DIR__ . DIRECTORY_SEPARATOR . 'exclude-paths' . DIRECTORY_SEPARATOR . 'test3',
						],
						'analyse' => [
							__DIR__ . DIRECTORY_SEPARATOR . 'exclude-paths' . DIRECTORY_SEPARATOR . 'test',
							__DIR__ . DIRECTORY_SEPARATOR . 'exclude-paths' . DIRECTORY_SEPARATOR . 'test2',
						],
					],
				],
			],
			[
				__DIR__ . '/exclude-paths/including-mixed.neon',
				[
					'excludePaths' => [
						'analyseAndScan' => [
							'*.blade.php',
							__DIR__ . DIRECTORY_SEPARATOR . 'exclude-paths' . DIRECTORY_SEPARATOR . 'test2',
						],
						'analyse' => [
							__DIR__ . DIRECTORY_SEPARATOR . 'exclude-paths' . DIRECTORY_SEPARATOR . 'test',
						],
					],
				],
			],
			[
				__DIR__ . '/exclude-paths/including-mixed-vice-versa.neon',
				[
					'excludePaths' => [
						'analyseAndScan' => [
							'*.blade.php',
							__DIR__ . DIRECTORY_SEPARATOR . 'exclude-paths' . DIRECTORY_SEPARATOR . 'test',
						],
						'analyse' => [],
					],
				],
			],
		];
	}

	/**
	 * @param array<string, mixed> $expectedParameters
	 * @throws InceptionNotSuccessfulException
	 */
	#[DataProvider('dataParameters')]
	public function testResolveParameters(
		string $configFile,
		array $expectedParameters,
	): void
	{
		$result = CommandHelper::begin(
			new StringInput(''),
			new NullOutput(),
			[__DIR__],
			null,
			null,
			[],
			$configFile,
			null,
			'0',
			false,
			false,
			null,
			null,
			false,
		);
		$parameters = $result->getContainer()->getParameters();
		foreach ($expectedParameters as $name => $expectedValue) {
			$this->assertArrayHasKey($name, $parameters);
			$this->assertSame($expectedValue, $parameters[$name]);
		}
	}

	/**
	 * --autoload-file lands in the result cache meta (executedFilesHashes) and --configuration in
	 * additionalConfigFiles; both are normalized like every other path given on the command line, so
	 * './' and '../' segments never reach the container.
	 *
	 * @throws InceptionNotSuccessfulException
	 */
	public function testAutoloadFileAndConfigurationAreNormalized(): void
	{
		$result = CommandHelper::begin(
			new StringInput(''),
			new NullOutput(),
			[__DIR__],
			null,
			__DIR__ . '/relative-paths/nested/../here.php',
			[],
			__DIR__ . '/relative-paths/nested/../root.neon',
			null,
			'0',
			false,
			false,
			null,
			null,
			false,
		);
		$parameters = $result->getContainer()->getParameters();
		$relativePaths = __DIR__ . DIRECTORY_SEPARATOR . 'relative-paths' . DIRECTORY_SEPARATOR;
		$this->assertSame($relativePaths . 'here.php', $parameters['cliAutoloadFile']);
		$this->assertContains($relativePaths . 'root.neon', $parameters['additionalConfigFiles']);
	}

}
