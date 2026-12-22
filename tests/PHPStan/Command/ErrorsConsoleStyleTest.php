<?php declare(strict_types = 1);

namespace PHPStan\Command;

use Override;
use PHPStan\Internal\AgentDetector;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\StreamOutput;
use function array_map;
use function explode;
use function fclose;
use function fopen;
use function getenv;
use function implode;
use function putenv;
use function rewind;
use function rtrim;
use function str_replace;
use function stream_get_contents;

class ErrorsConsoleStyleTest extends TestCase
{

	/** @var array<string, string|false> */
	private array $originalEnvVars = [];

	#[Override]
	protected function setUp(): void
	{
		foreach ([...AgentDetector::ENV_VARS, 'GITHUB_ACTIONS', 'COLUMNS'] as $var) {
			$this->originalEnvVars[$var] = getenv($var);
			putenv($var);
		}
	}

	#[Override]
	protected function tearDown(): void
	{
		foreach ($this->originalEnvVars as $var => $value) {
			putenv($var . ($value !== false ? '=' . $value : ''));
		}
	}

	public function testProgressOutputInAgentDoesNotOverwrite(): void
	{
		$agentOutput = $this->renderProgressOutput(true);
		$regularOutput = $this->renderProgressOutput(false);

		self::assertSame(
			rtrim(<<<'EOT'
				 0/2 [>---------------------------]   0%
				 2/2 [============================] 100%
				EOT),
			$agentOutput,
		);
		self::assertSame(
			" 0/2 [>---------------------------]   0%\033[1G\033[2K 2/2 [============================] 100%",
			$regularOutput,
		);
	}

	public function testPlainMessage(): void
	{
		putenv('COLUMNS=30');

		self::assertSame(
			<<<'EOT'

			 [ERROR] A title that is longer than <the> terminal
			         • first
			           second line
			         • src/<Foo>.php

			         💡 Pass --level to see more, this is longer than the terminal
			         💡 Another hint

			            parameters:
			                level: 5

			 [OK] No errors


			EOT,
			$this->renderOutput(false, static function (ErrorsConsoleStyle $style): void {
				$style->message(
					Message::error('A title that is longer than <the> terminal')
						->withList(["first\nsecond line", 'src/<Foo>.php'])
						->withHint('Pass <fg=cyan>--level</> to see more, this is longer than the terminal')
						->withHint('Another hint')
						->withExample("parameters:\n\tlevel: 5"),
				);
				$style->success('No errors');
			}),
		);
	}

	public function testDecoratedMessageIsWrapped(): void
	{
		putenv('COLUMNS=40');

		self::assertSame(
			"\n"
			. " \e[37;41m ERROR \e[39;49m \e[1mThe title does not fit on one\e[22m\n"
			. "         \e[1mline\e[22m\n"
			. "         /a/path/longer/than/the/line/is/kept/whole.php\n"
			. "\n"
			. "         💡 Run it with \e[36m--one --two\e[39m\n"
			. "            again\n"
			. "\n",
			$this->renderOutput(true, static function (ErrorsConsoleStyle $style): void {
				$style->message(
					Message::error('The title does not fit on one line')
						->withDetails('/a/path/longer/than/the/line/is/kept/whole.php')
						->withHint('Run it with <fg=cyan>--one --two</> again'),
				);
			}),
		);
	}

	public function testOneBlankLineBeforeMessage(): void
	{
		$input = new StringInput('');
		$stream = fopen('php://memory', 'w+');
		self::assertNotFalse($stream);
		$stdout = new ErrorsConsoleStyle($input, new StreamOutput($stream, StreamOutput::VERBOSITY_NORMAL, false));
		$stderr = new ErrorsConsoleStyle($input, new StreamOutput($stream, StreamOutput::VERBOSITY_NORMAL, false), $stdout);

		$stdout->writeln('text');
		$stderr->message(Message::warning('stderr after a line on stdout'));
		$stdout->message(Message::note('stdout after a message on stderr'));
		$stdout->table(['Line', 'Foo.php'], [['1', 'Foo']]);
		$stderr->message(Message::error('stderr after a table on stdout'));

		self::assertSame(
			<<<'EOT'
			text

			 [WARNING] stderr after a line on stdout

			 [NOTE] stdout after a message on stderr

			 ------ ---------
			  Line   Foo.php
			 ------ ---------
			  1      Foo
			 ------ ---------

			 [ERROR] stderr after a table on stdout


			EOT,
			self::getContents($stream),
		);
	}

	/**
	 * @param callable(ErrorsConsoleStyle): void $callback
	 */
	private function renderOutput(bool $decorated, callable $callback): string
	{
		$stream = fopen('php://memory', 'w+');
		self::assertNotFalse($stream);
		$callback(new ErrorsConsoleStyle(new StringInput(''), new StreamOutput($stream, StreamOutput::VERBOSITY_NORMAL, $decorated)));

		return self::getContents($stream);
	}

	/**
	 * @param resource $stream
	 */
	private static function getContents($stream): string
	{
		rewind($stream);
		$contents = stream_get_contents($stream);
		fclose($stream);

		self::assertIsString($contents);

		// the table pads its cells
		return implode("\n", array_map(static fn (string $line): string => rtrim($line), explode("\n", str_replace(["\r\n", "\r"], "\n", $contents))));
	}

	private function renderProgressOutput(bool $isAgent): string
	{
		if ($isAgent) {
			putenv('AI_AGENT=1');
		} else {
			putenv('AI_AGENT');
		}

		$stream = fopen('php://memory', 'w+');
		self::assertNotFalse($stream);

		$output = new StreamOutput($stream, StreamOutput::VERBOSITY_NORMAL, true);
		$errorStyle = new ErrorsConsoleStyle(new StringInput(''), $output);

		$progressBar = $errorStyle->createProgressBar(2);
		$progressBar->setBarCharacter('=');
		$progressBar->setEmptyBarCharacter('-');
		$progressBar->setProgressCharacter('>');
		$progressBar->setProgress(0);
		$progressBar->display();
		$progressBar->setProgress(2);
		$progressBar->display();

		return self::getContents($stream);
	}

}
