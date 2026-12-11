<?php declare(strict_types = 1);

namespace PHPStan\Analyser\Ignore;

use Closure;
use Generator;
use Override;
use PHPStan\Analyser\FixedErrorDiff;
use PHPStan\Dependency\PackageDependencyResolver;
use PHPStan\File\FileHelper;
use PHPStan\Fixable\Patcher;
use PHPStan\Neon\Printer as NeonPrinter;
use PHPStan\Testing\PHPStanTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use function file_put_contents;
use function sprintf;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

class IgnoreErrorsConfigFixerTest extends PHPStanTestCase
{

	private const BASELINE_START = "<?php declare(strict_types = 1);\n\n\$ignoreErrors = [];\n";

	private const BASELINE_END = "\nreturn ['parameters' => ['ignoreErrors' => \$ignoreErrors]];\n";

	public static function dataRemoveUnmatched(): Generator
	{
		yield 'entry between other entries' => [
			self::BASELINE_START
			. "\$ignoreErrors[] = [\n\t'message' => '#^A$#',\n\t'count' => 1,\n\t'path' => __DIR__ . '/Foo.php',\n];\n"
			. "\$ignoreErrors[] = [\n\t'message' => '#^B$#',\n\t'count' => 2,\n\t'path' => __DIR__ . '/Foo.php',\n];\n"
			. "\$ignoreErrors[] = [\n\t'message' => '#^C$#',\n\t'count' => 1,\n\t'path' => __DIR__ . '/Foo.php',\n];\n"
			. self::BASELINE_END,
			['message' => '#^B$#', 'count' => 2, 'path' => '/Foo.php'],
			self::BASELINE_START
			. "\$ignoreErrors[] = [\n\t'message' => '#^A$#',\n\t'count' => 1,\n\t'path' => __DIR__ . '/Foo.php',\n];\n"
			. "\$ignoreErrors[] = [\n\t'message' => '#^C$#',\n\t'count' => 1,\n\t'path' => __DIR__ . '/Foo.php',\n];\n"
			. self::BASELINE_END,
		];

		yield 'same message in another path is kept' => [
			self::BASELINE_START
			. "\$ignoreErrors[] = [\n\t'message' => '#^A$#',\n\t'path' => __DIR__ . '/Bar.php',\n];\n"
			. "\$ignoreErrors[] = [\n\t'message' => '#^A$#',\n\t'path' => __DIR__ . '/Foo.php',\n];\n"
			. self::BASELINE_END,
			['message' => '#^A$#', 'path' => '/Foo.php'],
			self::BASELINE_START
			. "\$ignoreErrors[] = [\n\t'message' => '#^A$#',\n\t'path' => __DIR__ . '/Bar.php',\n];\n"
			. self::BASELINE_END,
		];

		yield 'entry with an identifier is told apart from one without it' => [
			self::BASELINE_START
			. "\$ignoreErrors[] = [\n\t'message' => '#^A$#',\n\t'identifier' => 'foo.bar',\n\t'path' => __DIR__ . '/Foo.php',\n];\n"
			. "\$ignoreErrors[] = [\n\t'message' => '#^A$#',\n\t'path' => __DIR__ . '/Foo.php',\n];\n"
			. self::BASELINE_END,
			['message' => '#^A$#', 'identifier' => 'foo.bar', 'path' => '/Foo.php'],
			self::BASELINE_START
			. "\$ignoreErrors[] = [\n\t'message' => '#^A$#',\n\t'path' => __DIR__ . '/Foo.php',\n];\n"
			. self::BASELINE_END,
		];

		yield 'escaped percent sign in the message' => [
			self::BASELINE_START
			. "\$ignoreErrors[] = [\n\t'message' => '#^100%% sure$#',\n\t'path' => __DIR__ . '/Foo.php',\n];\n"
			. self::BASELINE_END,
			['message' => '#^100% sure$#', 'path' => '/Foo.php'],
			self::BASELINE_START . self::BASELINE_END,
		];

		yield 'duplicate entries merged into one are all removed' => [
			self::BASELINE_START
			. "\$ignoreErrors[] = [\n\t'message' => '#^A$#',\n\t'path' => __DIR__ . '/Foo.php',\n];\n"
			. "\$ignoreErrors[] = [\n\t'message' => '#^B$#',\n\t'path' => __DIR__ . '/Foo.php',\n];\n"
			. "\$ignoreErrors[] = [\n\t'message' => '#^A$#',\n\t'path' => __DIR__ . '/Foo.php',\n];\n"
			. self::BASELINE_END,
			['message' => '#^A$#', 'count' => 2, 'path' => '/Foo.php'],
			self::BASELINE_START
			. "\$ignoreErrors[] = [\n\t'message' => '#^B$#',\n\t'path' => __DIR__ . '/Foo.php',\n];\n"
			. self::BASELINE_END,
		];

		yield 'middle item of a multi-line list' => [
			"<?php\nreturn ['parameters' => ['ignoreErrors' => [\n\t[\n\t\t'messages' => [\n\t\t\t'#^A$#',\n\t\t\t'#^B$#',\n\t\t\t'#^C$#',\n\t\t],\n\t\t'path' => __DIR__ . '/Foo.php',\n\t],\n]]];\n",
			['message' => '#^B$#', 'path' => '/Foo.php'],
			"<?php\nreturn ['parameters' => ['ignoreErrors' => [\n\t[\n\t\t'messages' => [\n\t\t\t'#^A$#',\n\t\t\t'#^C$#',\n\t\t],\n\t\t'path' => __DIR__ . '/Foo.php',\n\t],\n]]];\n",
		];

		yield 'first item of a one-line list' => [
			"<?php\nreturn ['parameters' => ['ignoreErrors' => [\n\t['messages' => ['#^A$#', '#^B$#'], 'path' => __DIR__ . '/Foo.php'],\n]]];\n",
			['message' => '#^A$#', 'path' => '/Foo.php'],
			"<?php\nreturn ['parameters' => ['ignoreErrors' => [\n\t['messages' => ['#^B$#'], 'path' => __DIR__ . '/Foo.php'],\n]]];\n",
		];

		yield 'last item of a one-line list' => [
			"<?php\nreturn ['parameters' => ['ignoreErrors' => [\n\t['messages' => ['#^A$#', '#^B$#'], 'path' => __DIR__ . '/Foo.php'],\n]]];\n",
			['message' => '#^B$#', 'path' => '/Foo.php'],
			"<?php\nreturn ['parameters' => ['ignoreErrors' => [\n\t['messages' => ['#^A$#'], 'path' => __DIR__ . '/Foo.php'],\n]]];\n",
		];

		yield 'only item of a list removes the entry' => [
			"<?php\nreturn ['parameters' => ['ignoreErrors' => [\n\t['identifiers' => ['foo.bar'], 'path' => __DIR__ . '/Foo.php'],\n\t['identifier' => 'baz.qux', 'path' => __DIR__ . '/Foo.php'],\n]]];\n",
			['identifier' => 'foo.bar', 'path' => '/Foo.php'],
			"<?php\nreturn ['parameters' => ['ignoreErrors' => [\n\t['identifier' => 'baz.qux', 'path' => __DIR__ . '/Foo.php'],\n]]];\n",
		];

		yield 'message of a message list with one identifier' => [
			"<?php\nreturn ['parameters' => ['ignoreErrors' => [\n\t['messages' => ['#^A$#', '#^B$#'], 'identifiers' => ['x.x'], 'path' => __DIR__ . '/Foo.php'],\n]]];\n",
			['message' => '#^B$#', 'identifier' => 'x.x', 'path' => '/Foo.php'],
			"<?php\nreturn ['parameters' => ['ignoreErrors' => [\n\t['messages' => ['#^A$#'], 'identifiers' => ['x.x'], 'path' => __DIR__ . '/Foo.php'],\n]]];\n",
		];

		yield 'identifier of an identifier list with one message' => [
			"<?php\nreturn ['parameters' => ['ignoreErrors' => [\n\t['messages' => ['#^A$#'], 'identifiers' => ['x.x', 'y.y'], 'path' => __DIR__ . '/Foo.php'],\n]]];\n",
			['message' => '#^A$#', 'identifier' => 'y.y', 'path' => '/Foo.php'],
			"<?php\nreturn ['parameters' => ['ignoreErrors' => [\n\t['messages' => ['#^A$#'], 'identifiers' => ['x.x'], 'path' => __DIR__ . '/Foo.php'],\n]]];\n",
		];

		yield 'last entry of a list without a trailing comma' => [
			"<?php\nreturn ['parameters' => ['ignoreErrors' => [\n\t[\n\t\t'message' => '#^A$#',\n\t\t'path' => __DIR__ . '/Foo.php',\n\t],\n\t[\n\t\t'message' => '#^B$#',\n\t\t'path' => __DIR__ . '/Foo.php',\n\t]\n]]];\n",
			['message' => '#^B$#', 'path' => '/Foo.php'],
			"<?php\nreturn ['parameters' => ['ignoreErrors' => [\n\t[\n\t\t'message' => '#^A$#',\n\t\t'path' => __DIR__ . '/Foo.php',\n\t]\n]]];\n",
		];
	}

	/**
	 * @param array{message?: string, identifier?: string, count?: int, path: string} $ignoreError path relative to this directory
	 */
	#[DataProvider('dataRemoveUnmatched')]
	public function testRemoveUnmatched(string $code, array $ignoreError, string $expected): void
	{
		[$fixer, $file] = $this->createFixer($code);
		$ignoreError['path'] = __DIR__ . $ignoreError['path'];
		$ignoreError['realPath'] = $ignoreError['path'];

		$this->assertSame($expected, $this->apply($file, $code, $fixer->removeUnmatched($ignoreError)));
	}

	public function testRemovingAllItemsOfListTakesTwoRounds(): void
	{
		$code = "<?php\nreturn ['parameters' => ['ignoreErrors' => [\n\t[\n\t\t'messages' => [\n\t\t\t'#^A$#',\n\t\t\t'#^B$#',\n\t\t],\n\t\t'path' => __DIR__ . '/Foo.php',\n\t],\n\t['message' => '#^C$#', 'path' => __DIR__ . '/Foo.php'],\n]]];\n";
		[$fixer, $file] = $this->createFixer($code);
		$path = __DIR__ . '/Foo.php';
		$patcher = self::getContainer()->getByType(Patcher::class);

		$result = $patcher->apply([$file => $code], [
			$fixer->removeUnmatched(['message' => '#^A$#', 'path' => $path, 'realPath' => $path]),
			$fixer->removeUnmatched(['message' => '#^B$#', 'path' => $path, 'realPath' => $path]),
		]);
		$this->assertSame(1, $result['appliedCount']);
		$this->assertSame(
			"<?php\nreturn ['parameters' => ['ignoreErrors' => [\n\t[\n\t\t'messages' => [\n\t\t\t'#^B$#',\n\t\t],\n\t\t'path' => __DIR__ . '/Foo.php',\n\t],\n\t['message' => '#^C$#', 'path' => __DIR__ . '/Foo.php'],\n]]];\n",
			$result['contents'][$file],
		);

		// the next round
		$code = $result['contents'][$file];
		[$fixer, $file] = $this->createFixer($code);
		$this->assertSame(
			"<?php\nreturn ['parameters' => ['ignoreErrors' => [\n\t['message' => '#^C$#', 'path' => __DIR__ . '/Foo.php'],\n]]];\n",
			$this->apply($file, $code, $fixer->removeUnmatched(['message' => '#^B$#', 'path' => $path, 'realPath' => $path])),
		);
	}

	public function testLowerCount(): void
	{
		$code = self::BASELINE_START
			. "\$ignoreErrors[] = [\n\t'message' => '#^A$#',\n\t'count' => 5,\n\t'path' => __DIR__ . '/Foo.php',\n];\n"
			. self::BASELINE_END;
		[$fixer, $file] = $this->createFixer($code);
		$path = __DIR__ . '/Foo.php';

		$this->assertSame(
			self::BASELINE_START
			. "\$ignoreErrors[] = [\n\t'message' => '#^A$#',\n\t'count' => 2,\n\t'path' => __DIR__ . '/Foo.php',\n];\n"
			. self::BASELINE_END,
			$this->apply($file, $code, $fixer->lowerCount(['message' => '#^A$#', 'count' => 5, 'path' => $path, 'realPath' => $path], 2)),
		);
	}

	public static function dataNotFixable(): Generator
	{
		// the merged count is spread over the entries, it is not clear which one to lower
		yield 'count of duplicate entries' => [
			self::BASELINE_START
			. "\$ignoreErrors[] = [\n\t'message' => '#^A$#',\n\t'count' => 2,\n\t'path' => __DIR__ . '/Foo.php',\n];\n"
			. "\$ignoreErrors[] = [\n\t'message' => '#^A$#',\n\t'count' => 3,\n\t'path' => __DIR__ . '/Foo.php',\n];\n"
			. self::BASELINE_END,
			['message' => '#^A$#', 'count' => 5, 'path' => '/Foo.php'],
			true,
		];

		// the rest of the count comes from an entry in a config file that is not fixed, like a NEON file
		yield 'count of an entry merged with an entry in another file' => [
			self::BASELINE_START
			. "\$ignoreErrors[] = [\n\t'message' => '#^A$#',\n\t'count' => 2,\n\t'path' => __DIR__ . '/Foo.php',\n];\n"
			. self::BASELINE_END,
			['message' => '#^A$#', 'count' => 3, 'path' => '/Foo.php'],
			true,
		];

		yield 'count of an entry that is not in the file' => [
			self::BASELINE_START
			. "\$ignoreErrors[] = [\n\t'message' => '#^A$#',\n\t'count' => 2,\n\t'path' => __DIR__ . '/Foo.php',\n];\n"
			. self::BASELINE_END,
			['message' => '#^B$#', 'count' => 2, 'path' => '/Foo.php'],
			true,
		];

		// one message and identifier pair cannot be removed when both lists have more items,
		// removing either value would also remove other pairs
		yield 'pair of a message list and an identifier list' => [
			"<?php\nreturn ['parameters' => ['ignoreErrors' => [\n\t['messages' => ['#^A$#', '#^B$#'], 'identifiers' => ['x.x', 'y.y'], 'path' => __DIR__ . '/Foo.php'],\n]]];\n",
			['message' => '#^B$#', 'identifier' => 'x.x', 'path' => '/Foo.php'],
			false,
		];

		yield 'entry in a variable is not removed on its own' => [
			"<?php\n\$entry = ['message' => '#^A$#', 'path' => __DIR__ . '/Foo.php'];\nreturn ['parameters' => ['ignoreErrors' => [\$entry]]];\n",
			['message' => '#^A$#', 'path' => '/Foo.php'],
			false,
		];
	}

	/**
	 * @param array{message?: string, identifier?: string, count?: int, path: string} $ignoreError path relative to this directory
	 */
	#[DataProvider('dataNotFixable')]
	public function testNotFixable(string $code, array $ignoreError, bool $lowerCount): void
	{
		[$fixer] = $this->createFixer($code);
		$ignoreError['path'] = __DIR__ . $ignoreError['path'];
		$ignoreError['realPath'] = $ignoreError['path'];

		$this->assertSame([], $lowerCount ? $fixer->lowerCount($ignoreError, 1) : $fixer->removeUnmatched($ignoreError));
	}

	public static function dataEntryWithoutPath(): Generator
	{
		$php = "<?php\nreturn ['parameters' => ['ignoreErrors' => [\n"
			. "\t'#^A$#',\n"
			. "\t['message' => '#^A$#', 'path' => __DIR__ . '/Foo.php'],\n"
			. "\t['message' => '#^A$#', 'identifier' => 'foo.bar'],\n"
			. "\t['rawMessage' => 'B'],\n"
			. "]]];\n";

		yield 'PHP string pattern, not the entries with a path or an identifier' => [
			$php,
			'php',
			'#^A$#',
			3,
			"<?php\nreturn ['parameters' => ['ignoreErrors' => [\n"
			. "\t['message' => '#^A$#', 'path' => __DIR__ . '/Foo.php'],\n"
			. "\t['message' => '#^A$#', 'identifier' => 'foo.bar'],\n"
			. "\t['rawMessage' => 'B'],\n"
			. "]]];\n",
		];

		yield 'PHP entry' => [
			$php,
			'php',
			['rawMessage' => 'B'],
			6,
			"<?php\nreturn ['parameters' => ['ignoreErrors' => [\n"
			. "\t'#^A$#',\n"
			. "\t['message' => '#^A$#', 'path' => __DIR__ . '/Foo.php'],\n"
			. "\t['message' => '#^A$#', 'identifier' => 'foo.bar'],\n"
			. "]]];\n",
		];

		$neon = "parameters:\n\tignoreErrors:\n"
			. "\t\t- '#^100%% sure$#'\n"
			. "\t\t-\n\t\t\tmessage: '#^100%% sure$#'\n\t\t\tpath: Foo.php\n"
			. "\t\t-\n\t\t\trawMessages:\n\t\t\t\t- B\n\t\t\t\t- C\n"
			. "\tlevel: 8\n";

		yield 'NEON string pattern' => [
			$neon,
			'neon',
			'#^100% sure$#',
			3,
			"parameters:\n\tignoreErrors:\n"
			. "\t\t-\n\t\t\tmessage: '#^100%% sure$#'\n\t\t\tpath: Foo.php\n"
			. "\t\t-\n\t\t\trawMessages:\n\t\t\t\t- B\n\t\t\t\t- C\n"
			. "\tlevel: 8\n",
		];

		yield 'NEON item of a list' => [
			$neon,
			'neon',
			['rawMessage' => 'C'],
			7,
			"parameters:\n\tignoreErrors:\n"
			. "\t\t- '#^100%% sure$#'\n"
			. "\t\t-\n\t\t\tmessage: '#^100%% sure$#'\n\t\t\tpath: Foo.php\n"
			. "\t\t-\n\t\t\trawMessages:\n\t\t\t\t- B\n"
			. "\tlevel: 8\n",
		];
	}

	/**
	 * @param string|array{message?: string, rawMessage?: string} $ignoreError
	 */
	#[DataProvider('dataEntryWithoutPath')]
	public function testEntryWithoutPath(string $code, string $extension, string|array $ignoreError, int $line, string $expected): void
	{
		[$fixer, $file] = $this->createFixer($code, $extension);

		$this->assertSame([$file, $line], $fixer->findEntryLocation($ignoreError));
		$this->assertSame($expected, $this->apply($file, $code, $fixer->removeUnmatched($ignoreError)));
	}

	public static function dataPairOfListsIsFoundButNotRemoved(): Generator
	{
		yield 'NEON' => [
			"parameters:\n\tignoreErrors:\n"
			. "\t\t-\n\t\t\tmessages:\n\t\t\t\t- '#^A$#'\n\t\t\t\t- '#^B$#'\n\t\t\tidentifiers:\n\t\t\t\t- x.x\n\t\t\t\t- y.y\n"
			. "\tlevel: 8\n",
			'neon',
		];

		yield 'PHP' => [
			"<?php\nreturn ['parameters' => ['ignoreErrors' => [\n"
			. "\t['messages' => ['#^A$#', '#^B$#'], 'identifiers' => ['x.x', 'y.y']],\n"
			. "]]];\n",
			'php',
		];
	}

	/**
	 * The unmatched pair is reported at the entry. Removing a value from either list
	 * would also remove pairs that are still matched, so no fix is offered.
	 */
	#[DataProvider('dataPairOfListsIsFoundButNotRemoved')]
	public function testPairOfListsIsFoundButNotRemoved(string $code, string $extension): void
	{
		[$fixer, $file] = $this->createFixer($code, $extension);
		$ignoreError = ['message' => '#^B$#', 'identifier' => 'x.x'];

		$this->assertSame([$file, 3], $fixer->findEntryLocation($ignoreError));
		$this->assertSame([], $fixer->removeUnmatched($ignoreError));
	}

	public function testEntryWithPathsIsNotFound(): void
	{
		[$fixer] = $this->createFixer("parameters:\n\tignoreErrors:\n\t\t-\n\t\t\tmessage: '#^A$#'\n\t\t\tpaths:\n\t\t\t\t- Foo.php\n\t\t\t\t- Bar.php\n", 'neon');
		$ignoreError = ['message' => '#^A$#', 'paths' => [1 => __DIR__ . '/Bar.php']];

		$this->assertNull($fixer->findEntryLocation($ignoreError));
		$this->assertSame([], $fixer->removeUnmatched($ignoreError));
	}

	public static function dataNeon(): Generator
	{
		$entries = "parameters:\n\tignoreErrors:\n"
			. "\t\t# A\n\t\t-\n\t\t\tmessage: '#^A$#'\n\t\t\tcount: 5\n\t\t\tpath: Foo.php\n"
			. "\n\t\t-\n\t\t\tmessage: '#^100%% sure$#' # percent\n\t\t\tpath: Foo.php\n"
			. "\n\t\t-\n\t\t\tmessages:\n\t\t\t\t- '#^C$#'\n\t\t\t\t- '#^D$#'\n\t\t\tpath: Foo.php\n"
			. "\tlevel: 8\n";

		yield 'entry with the comment above it' => [
			$entries,
			static fn (IgnoreErrorsConfigFixer $fixer, string $path) => $fixer->removeUnmatched(['message' => '#^A$#', 'count' => 5, 'path' => $path, 'realPath' => $path]),
			"parameters:\n\tignoreErrors:\n"
			. "\t\t-\n\t\t\tmessage: '#^100%% sure$#' # percent\n\t\t\tpath: Foo.php\n"
			. "\n\t\t-\n\t\t\tmessages:\n\t\t\t\t- '#^C$#'\n\t\t\t\t- '#^D$#'\n\t\t\tpath: Foo.php\n"
			. "\tlevel: 8\n",
		];

		yield 'escaped percent sign in the message' => [
			$entries,
			static fn (IgnoreErrorsConfigFixer $fixer, string $path) => $fixer->removeUnmatched(['message' => '#^100% sure$#', 'path' => $path, 'realPath' => $path]),
			"parameters:\n\tignoreErrors:\n"
			. "\t\t# A\n\t\t-\n\t\t\tmessage: '#^A$#'\n\t\t\tcount: 5\n\t\t\tpath: Foo.php\n"
			. "\n\t\t-\n\t\t\tmessages:\n\t\t\t\t- '#^C$#'\n\t\t\t\t- '#^D$#'\n\t\t\tpath: Foo.php\n"
			. "\tlevel: 8\n",
		];

		yield 'item of a list' => [
			$entries,
			static fn (IgnoreErrorsConfigFixer $fixer, string $path) => $fixer->removeUnmatched(['message' => '#^D$#', 'path' => $path, 'realPath' => $path]),
			"parameters:\n\tignoreErrors:\n"
			. "\t\t# A\n\t\t-\n\t\t\tmessage: '#^A$#'\n\t\t\tcount: 5\n\t\t\tpath: Foo.php\n"
			. "\n\t\t-\n\t\t\tmessage: '#^100%% sure$#' # percent\n\t\t\tpath: Foo.php\n"
			. "\n\t\t-\n\t\t\tmessages:\n\t\t\t\t- '#^C$#'\n\t\t\tpath: Foo.php\n"
			. "\tlevel: 8\n",
		];

		yield 'lower count' => [
			$entries,
			static fn (IgnoreErrorsConfigFixer $fixer, string $path) => $fixer->lowerCount(['message' => '#^A$#', 'count' => 5, 'path' => $path, 'realPath' => $path], 2),
			"parameters:\n\tignoreErrors:\n"
			. "\t\t# A\n\t\t-\n\t\t\tmessage: '#^A$#'\n\t\t\tcount: 2\n\t\t\tpath: Foo.php\n"
			. "\n\t\t-\n\t\t\tmessage: '#^100%% sure$#' # percent\n\t\t\tpath: Foo.php\n"
			. "\n\t\t-\n\t\t\tmessages:\n\t\t\t\t- '#^C$#'\n\t\t\t\t- '#^D$#'\n\t\t\tpath: Foo.php\n"
			. "\tlevel: 8\n",
		];

		yield 'only entry' => [
			"parameters:\n\tignoreErrors:\n\t\t-\n\t\t\tidentifier: foo.bar\n\t\t\tpath: Foo.php\n",
			static fn (IgnoreErrorsConfigFixer $fixer, string $path) => $fixer->removeUnmatched(['identifier' => 'foo.bar', 'path' => $path, 'realPath' => $path]),
			"parameters:\n\tignoreErrors: []\n",
		];

		yield 'last entry' => [
			"parameters:\n\tignoreErrors:\n\t\t- '#^A$#'\n\n\t\t# B\n\t\t-\n\t\t\tmessage: '#^B$#' # b\n\t\t\tpath: Foo.php\n\tlevel: 8\n",
			static fn (IgnoreErrorsConfigFixer $fixer, string $path) => $fixer->removeUnmatched(['message' => '#^B$#', 'path' => $path, 'realPath' => $path]),
			"parameters:\n\tignoreErrors:\n\t\t- '#^A$#'\n\tlevel: 8\n",
		];

		yield 'entry of a generated baseline' => [
			"parameters:\n\tignoreErrors:\n"
			. "\t\t-\n\t\t\tmessage: '#^A$#'\n\t\t\tidentifier: a.b\n\t\t\tcount: 1\n\t\t\tpath: Foo.php\n\n"
			. "\t\t-\n\t\t\tmessage: '#^B$#'\n\t\t\tidentifier: a.b\n\t\t\tcount: 2\n\t\t\tpath: Foo.php\n\n"
			. "\t\t-\n\t\t\tmessage: '#^C$#'\n\t\t\tidentifier: a.b\n\t\t\tcount: 1\n\t\t\tpath: Foo.php\n",
			static fn (IgnoreErrorsConfigFixer $fixer, string $path) => $fixer->removeUnmatched(['message' => '#^B$#', 'identifier' => 'a.b', 'count' => 2, 'path' => $path, 'realPath' => $path]),
			"parameters:\n\tignoreErrors:\n"
			. "\t\t-\n\t\t\tmessage: '#^A$#'\n\t\t\tidentifier: a.b\n\t\t\tcount: 1\n\t\t\tpath: Foo.php\n\n"
			. "\t\t-\n\t\t\tmessage: '#^C$#'\n\t\t\tidentifier: a.b\n\t\t\tcount: 1\n\t\t\tpath: Foo.php\n",
		];

		yield 'CRLF line breaks, second entry' => [
			"parameters:\r\n\tignoreErrors:\r\n\t\t-\r\n\t\t\tmessage: '#^A$#'\r\n\t\t\tcount: 3\r\n\t\t\tpath: Foo.php\r\n\t\t-\r\n\t\t\tmessage: '#^B$#'\r\n\t\t\tpath: Foo.php\r\n\tlevel: 8\r\n",
			static fn (IgnoreErrorsConfigFixer $fixer, string $path) => $fixer->removeUnmatched(['message' => '#^B$#', 'path' => $path, 'realPath' => $path]),
			"parameters:\r\n\tignoreErrors:\r\n\t\t-\r\n\t\t\tmessage: '#^A$#'\r\n\t\t\tcount: 3\r\n\t\t\tpath: Foo.php\r\n\tlevel: 8\r\n",
		];

		yield 'CRLF line breaks, lower count' => [
			"parameters:\r\n\tignoreErrors:\r\n\t\t-\r\n\t\t\tmessage: '#^A$#'\r\n\t\t\tcount: 3\r\n\t\t\tpath: Foo.php\r\n",
			static fn (IgnoreErrorsConfigFixer $fixer, string $path) => $fixer->lowerCount(['message' => '#^A$#', 'count' => 3, 'path' => $path, 'realPath' => $path], 1),
			"parameters:\r\n\tignoreErrors:\r\n\t\t-\r\n\t\t\tmessage: '#^A$#'\r\n\t\t\tcount: 1\r\n\t\t\tpath: Foo.php\r\n",
		];

		yield 'CRLF line breaks' => [
			"parameters:\r\n\tignoreErrors:\r\n\t\t-\r\n\t\t\tmessage: '#^A$#'\r\n\t\t\tpath: Foo.php\r\n\tlevel: 8\r\n",
			static fn (IgnoreErrorsConfigFixer $fixer, string $path) => $fixer->removeUnmatched(['message' => '#^A$#', 'path' => $path, 'realPath' => $path]),
			"parameters:\r\n\tignoreErrors: []\r\n\tlevel: 8\r\n",
		];
	}

	/**
	 * @param Closure(IgnoreErrorsConfigFixer, string): list<FixedErrorDiff> $fix
	 */
	#[DataProvider('dataNeon')]
	public function testNeon(string $code, Closure $fix, string $expected): void
	{
		[$fixer, $file] = $this->createFixer($code, 'neon');

		$this->assertSame($expected, $this->apply($file, $code, $fix($fixer, __DIR__ . '/Foo.php')));
	}

	public function testNeonCountOfDuplicateEntriesIsNotLowered(): void
	{
		[$fixer] = $this->createFixer(
			"parameters:\n\tignoreErrors:\n\t\t-\n\t\t\tmessage: '#^A$#'\n\t\t\tcount: 2\n\t\t\tpath: Foo.php\n\t\t-\n\t\t\tmessage: '#^A$#'\n\t\t\tcount: 3\n\t\t\tpath: Foo.php\n",
			'neon',
		);
		$path = __DIR__ . '/Foo.php';

		$this->assertSame([], $fixer->lowerCount(['message' => '#^A$#', 'count' => 5, 'path' => $path, 'realPath' => $path], 1));
	}

	public function testNeonRemovingAllItemsOfListTakesTwoRounds(): void
	{
		$code = "parameters:\n\tignoreErrors:\n\t\t-\n\t\t\tmessages:\n\t\t\t\t- '#^A$#'\n\t\t\t\t- '#^B$#'\n\t\t\tpath: Foo.php\n\t\t-\n\t\t\tmessage: '#^C$#'\n\t\t\tpath: Foo.php\n\t\t-\n\t\t\tmessage: '#^D$#'\n\t\t\tpath: Foo.php\n";
		[$fixer, $file] = $this->createFixer($code, 'neon');
		$path = __DIR__ . '/Foo.php';

		$result = self::getContainer()->getByType(Patcher::class)->apply([$file => $code], [
			$fixer->removeUnmatched(['message' => '#^A$#', 'path' => $path, 'realPath' => $path]),
			$fixer->removeUnmatched(['message' => '#^B$#', 'path' => $path, 'realPath' => $path]),
			$fixer->removeUnmatched(['message' => '#^C$#', 'path' => $path, 'realPath' => $path]),
			$fixer->removeUnmatched(['message' => '#^D$#', 'path' => $path, 'realPath' => $path]),
		]);
		// the entries after the first one are removed with only their own lines, the next one too
		$this->assertSame(3, $result['appliedCount']);
		$this->assertSame(
			"parameters:\n\tignoreErrors:\n\t\t-\n\t\t\tmessages:\n\t\t\t\t- '#^B$#'\n\t\t\tpath: Foo.php\n",
			$result['contents'][$file],
		);
	}

	public function testNeonRemovingAllEntriesInOneRoundKeepsAList(): void
	{
		$code = "parameters:\n\tignoreErrors:\n";
		for ($i = 0; $i < 4; $i++) {
			$code .= sprintf("\t\t-\n\t\t\tmessage: '#^E%d$#'\n\t\t\tcount: 1\n\t\t\tpath: Foo.php\n\n", $i);
		}
		$code .= "\tlevel: 8\n";
		[$fixer, $file] = $this->createFixer($code, 'neon');
		$path = __DIR__ . '/Foo.php';

		$diffGroups = [];
		for ($i = 0; $i < 4; $i++) {
			$diffGroups[] = $fixer->removeUnmatched(['message' => sprintf('#^E%d$#', $i), 'count' => 1, 'path' => $path, 'realPath' => $path]);
		}
		$result = self::getContainer()->getByType(Patcher::class)->apply([$file => $code], $diffGroups);
		$this->assertSame(3, $result['appliedCount']);
		$this->assertSame(
			"parameters:\n\tignoreErrors:\n\t\t-\n\t\t\tmessage: '#^E1$#'\n\t\t\tcount: 1\n\t\t\tpath: Foo.php\n\n\tlevel: 8\n",
			$result['contents'][$file],
		);
	}

	/**
	 * The config file sits next to this test, so __DIR__ . '/Foo.php' in it is __DIR__ . '/Foo.php' here.
	 *
	 * @return array{IgnoreErrorsConfigFixer, string}
	 */
	private function createFixer(string $code, string $extension = 'php'): array
	{
		$file = __DIR__ . '/' . uniqid('baseline-') . '.' . $extension;
		file_put_contents($file, $code);
		$this->filesToDelete[] = $file;

		return [$this->createFixerForFiles([$file]), $file];
	}

	/** @var list<string> */
	private array $filesToDelete = [];

	#[Override]
	protected function tearDown(): void
	{
		foreach ($this->filesToDelete as $file) {
			@unlink($file);
		}
		$this->filesToDelete = [];
		parent::tearDown();
	}

	/**
	 * @param list<string> $configFiles
	 */
	private function createFixerForFiles(array $configFiles): IgnoreErrorsConfigFixer
	{
		$container = self::getContainer();

		return new IgnoreErrorsConfigFixer(
			$container->getService('currentPhpVersionPhpParser'),
			$container->getByType(PackageDependencyResolver::class),
			new NeonPrinter(),
			$container->getByType(FileHelper::class),
			$configFiles,
			sys_get_temp_dir(),
			__DIR__,
		);
	}

	/**
	 * @param list<FixedErrorDiff> $diffs
	 */
	private function apply(string $file, string $code, array $diffs): string
	{
		$this->assertCount(1, $diffs);
		$result = self::getContainer()->getByType(Patcher::class)->apply([$file => $code], [$diffs]);
		$this->assertSame(1, $result['appliedCount']);

		return $result['contents'][$file];
	}

}
