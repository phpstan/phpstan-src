<?php declare(strict_types = 1);

namespace PHPStan\Command\ErrorFormatter;

use PHPStan\Analyser\Error;
use PHPStan\Analyser\FixedErrorDiff;
use PHPStan\Command\AnalysisResult;
use PHPStan\File\FuzzyRelativePathHelper;
use PHPStan\File\NullRelativePathHelper;
use PHPStan\Testing\ErrorFormatterTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use function sprintf;

class GithubErrorFormatterTest extends ErrorFormatterTestCase
{

	public static function dataFormatterOutputProvider(): iterable
	{
		yield [
			'No errors',
			0,
			0,
			0,
			'',
		];

		yield [
			'One file error',
			1,
			1,
			0,
			'::error file=folder with unicode 😃/file name with "spaces" and unicode 😃.php,line=4,col=0::Foo
',
		];

		yield [
			'One generic error',
			1,
			0,
			1,
			'::error ::first generic error
',
		];

		yield [
			'Multiple file errors',
			1,
			4,
			0,
			'::error file=folder with unicode 😃/file name with "spaces" and unicode 😃.php,line=2,col=0::Bar%0ABar2
::error file=folder with unicode 😃/file name with "spaces" and unicode 😃.php,line=4,col=0::Foo
::error file=foo.php,line=1,col=0::Foo<Bar>
::error file=foo.php,line=5,col=0::Bar%0ABar2%0A💡  a tip
',
		];

		yield [
			'Multiple generic errors',
			1,
			0,
			2,
			'::error ::first generic error
::error ::second generic<error>
',
		];

		yield [
			'Multiple file, multiple generic errors',
			1,
			4,
			2,
			'::error file=folder with unicode 😃/file name with "spaces" and unicode 😃.php,line=2,col=0::Bar%0ABar2
::error file=folder with unicode 😃/file name with "spaces" and unicode 😃.php,line=4,col=0::Foo
::error file=foo.php,line=1,col=0::Foo<Bar>
::error file=foo.php,line=5,col=0::Bar%0ABar2%0A💡  a tip
::error ::first generic error
::error ::second generic<error>
',
		];

		yield [
			'One file, with @ tags',
			1,
			[6, 1],
			0,
			'::error file=bar.php,line=5,col=0::Error with `@param` or `@phpstan-param` and class@anonymous in the message.
',
		];
	}

	/**
	 * @param array{int, int}|int $numFileErrors
	 */
	#[DataProvider('dataFormatterOutputProvider')]
	public function testFormatErrors(
		string $message,
		int $exitCode,
		array|int $numFileErrors,
		int $numGenericErrors,
		string $expected,
	): void
	{
		$relativePathHelper = new FuzzyRelativePathHelper(new NullRelativePathHelper(), self::DIRECTORY_PATH, [], '/');
		$formatter = new GithubErrorFormatter(
			$relativePathHelper,
		);

		$this->assertSame($exitCode, $formatter->formatErrors(
			$this->getAnalysisResult($numFileErrors, $numGenericErrors),
			$this->getOutput(),
		), sprintf('%s: response code do not match', $message));

		$this->assertSame($expected, $this->getOutputContent(), sprintf('%s: output do not match', $message));
	}

	public function testFormatErrorsLikeTable(): void
	{
		$relativePathHelper = new FuzzyRelativePathHelper(new NullRelativePathHelper(), self::DIRECTORY_PATH, [], '/');
		$formatter = new GithubErrorFormatter($relativePathHelper);

		$errors = [
			new Error('Fixable error', self::DIRECTORY_PATH . '/foo.php', 1, identifier: 'foo.bar', fixedErrorDiffs: [new FixedErrorDiff('foo.php', 'hash', 'diff')]),
			new Error('Non-ignorable error', self::DIRECTORY_PATH . '/foo.php', 2, canBeIgnored: false, identifier: 'foo.baz'),
			new Error('Multi-line tip', self::DIRECTORY_PATH . '/foo.php', 3, tip: "• First line\n• Second <fg=cyan>line</> in %configurationFile%"),
			new Error('Tip with type', self::DIRECTORY_PATH . '/foo.php', 4, tip: 'Use array<int, string> instead.'),
		];

		$this->assertSame(1, $formatter->formatErrors(
			new AnalysisResult($errors, [], [], [], [], false, self::DIRECTORY_PATH . '/phpstan.neon', true, 0, false, []),
			$this->getOutput(),
		));

		$this->assertSame(
			'::error file=foo.php,line=1,col=0::Fixable error%0A🔧  Can be fixed automatically. Run PHPStan again with --fix.%0A🪪  [foo.bar](https://phpstan.org/error-identifiers/foo.bar)
::error file=foo.php,line=2,col=0::Non-ignorable error%0A🪪  [foo.baz](https://phpstan.org/error-identifiers/foo.baz) (non-ignorable)
::error file=foo.php,line=3,col=0::Multi-line tip%0A💡  First line%0A💡  Second line in phpstan.neon
::error file=foo.php,line=4,col=0::Tip with type%0A💡  Use array<int, string> instead.
',
			$this->getOutputContent(),
		);
	}

}
