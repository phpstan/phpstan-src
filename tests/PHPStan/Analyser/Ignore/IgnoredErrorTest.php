<?php declare(strict_types = 1);

namespace PHPStan\Analyser\Ignore;

use PHPStan\Analyser\Error;
use PHPStan\File\FileHelper;
use PHPStan\Testing\PHPStanTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use function preg_quote;
use function sprintf;
use function str_contains;

class IgnoredErrorTest extends PHPStanTestCase
{

	private const MESSAGES = [
		'Fail.',
		"Fail.\n",
		"Fail.\n\n",
		'Fail',
		'fail.',
		' Fail.',
		'Fail. ',
		"Two\nlines.",
		'Parameter #1 $array of function reset is passed by reference, so it expects variables only.',
		'Call to "foo" (bar) <T>: a-b=c! x#y/z{1}[a]|b\\c ^$ * + ?',
		'Literal \r\n newline',
		'Literal \n newline',
		'Ends with a backslash\\',
		'',
	];

	/**
	 * @return iterable<string, array{string|null, string|null, string|null}>
	 */
	public static function dataGetOnlyMatchedMessage(): iterable
	{
		foreach (self::MESSAGES as $message) {
			if (str_contains($message, '\r')) {
				// such a pattern is rewritten before it is matched
				yield sprintf('baseline entry of "%s"', $message) => ['#^' . preg_quote($message, '#') . '$#', null, null];
				continue;
			}

			yield sprintf('baseline entry of "%s"', $message) => ['#^' . preg_quote($message, '#') . '$#', null, $message];
		}

		yield 'raw message' => [null, 'Fail.', 'Fail.'];
		yield 'raw message next to a pattern' => ['#Fail#', 'Fail.', 'Fail.'];
		yield 'identifier only' => [null, null, null];
		yield 'not anchored' => ['#Fail\.#', null, null];
		yield 'anchored at the start only' => ['#^Fail\.#', null, null];
		yield 'escaped dollar instead of the end anchor' => ['#^Fail\$#', null, null];
		yield 'any character' => ['#^Fail.$#', null, null];
		yield 'alternation' => ['#^Fail\.|Other\.$#', null, null];
		yield 'modifier' => ['#^Fail\.$#i', null, null];
		yield 'another delimiter' => ['~^Fail\.$~', null, null];
		yield 'escape sequence' => ['#^Fail\d$#', null, null];
		yield 'too short' => ['#$#', null, null];
	}

	#[DataProvider('dataGetOnlyMatchedMessage')]
	public function testGetOnlyMatchedMessage(?string $pattern, ?string $rawMessage, ?string $expected): void
	{
		$this->assertSame($expected, IgnoredError::getOnlyMatchedMessage($pattern, $rawMessage));
	}

	/**
	 * IgnoredErrorHelperResult tries an error only against the entries getOnlyMatchedMessage() does
	 * not rule out, so shouldIgnore() must not let through any message it does rule out.
	 */
	public function testOnlyMatchedMessageIsTheOnlyOneIgnored(): void
	{
		$fileHelper = self::getContainer()->getByType(FileHelper::class);
		$ruledOutButIgnored = [];
		$notIgnoringItsOwnMessage = [];
		foreach (self::dataGetOnlyMatchedMessage() as $name => [$pattern, $rawMessage]) {
			$onlyMessage = IgnoredError::getOnlyMatchedMessage($pattern, $rawMessage);
			if ($onlyMessage === null) {
				continue;
			}

			$ignoresItsOwnMessage = false;
			foreach (self::MESSAGES as $message) {
				if (!IgnoredError::shouldIgnore($fileHelper, new Error($message, __FILE__, 1), $pattern, $rawMessage, null, null)) {
					continue;
				}

				if ($message === $onlyMessage) {
					$ignoresItsOwnMessage = true;
					continue;
				}

				// the two messages IgnoredErrorHelperResult tries against every entry that could match them
				if (str_contains($message, '\r') || $message === $onlyMessage . "\n") {
					continue;
				}

				$ruledOutButIgnored[] = sprintf('%s: "%s"', $name, $message);
			}

			if ($ignoresItsOwnMessage || ($pattern !== null && $rawMessage !== null)) {
				continue;
			}

			$notIgnoringItsOwnMessage[] = $name;
		}

		$this->assertSame([], $ruledOutButIgnored);
		$this->assertSame([], $notIgnoringItsOwnMessage);
	}

}
