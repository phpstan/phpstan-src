<?php declare(strict_types = 1);

namespace PHPStan\Command;

use Symfony\Component\Console\Formatter\OutputFormatter;
use function array_map;
use function array_shift;
use function array_values;
use function explode;
use function rtrim;

/**
 * What PHPStan tells the user outside of the reported errors: why the analysis did not start,
 * how it ended, and what to do next. ErrorsConsoleStyle decides how it looks.
 *
 * The title says what happened in one sentence. Paths and other values go to the details, on lines
 * of their own. A hint says what to do about it and can contain console tags, like `<fg=cyan>--level</>`.
 */
final class Message
{

	public const ERROR = 'error';
	public const WARNING = 'warning';
	public const NOTE = 'note';
	public const SUCCESS = 'success';

	/** @var list<string> */
	private array $details = [];

	private bool $isList = false;

	/** @var list<string> */
	private array $hints = [];

	private ?string $example = null;

	/**
	 * @param self::* $severity
	 */
	private function __construct(private string $severity, private string $title)
	{
	}

	public static function error(string $title): self
	{
		return new self(self::ERROR, $title);
	}

	public static function warning(string $title): self
	{
		return new self(self::WARNING, $title);
	}

	public static function note(string $title): self
	{
		return new self(self::NOTE, $title);
	}

	public static function success(string $title): self
	{
		return new self(self::SUCCESS, $title);
	}

	/**
	 * The first line becomes the title, the rest the details.
	 *
	 * @param self::* $severity
	 */
	public static function fromText(string $severity, string $text): self
	{
		$lines = explode("\n", rtrim($text), 2);
		$message = new self($severity, array_shift($lines));

		return $lines === [] ? $message : $message->withDetails($lines[0]);
	}

	/** One detail can have several lines. */
	public function withDetails(string ...$details): self
	{
		$message = clone $this;
		foreach ($details as $detail) {
			$message->details[] = OutputFormatter::escape(rtrim($detail));
		}

		return $message;
	}

	/**
	 * Details that are separate problems, bulleted when there is more than one.
	 *
	 * @param string[] $items
	 */
	public function withList(array $items): self
	{
		$message = clone $this;
		$message->isList = true;
		$message->details = array_map(static fn (string $item): string => OutputFormatter::escape(rtrim($item)), array_values($items));

		return $message;
	}

	public function withHint(string $hint): self
	{
		$message = clone $this;
		$message->hints[] = $hint;

		return $message;
	}

	/** Shown below the last hint. */
	public function withExample(string $example): self
	{
		$message = clone $this;
		$message->example = OutputFormatter::escape($example);

		return $message;
	}

	/**
	 * @return self::*
	 */
	public function getSeverity(): string
	{
		return $this->severity;
	}

	public function getTitle(): string
	{
		return OutputFormatter::escape($this->title);
	}

	/**
	 * @return list<string>
	 */
	public function getDetails(): array
	{
		return $this->details;
	}

	public function isList(): bool
	{
		return $this->isList;
	}

	/**
	 * @return list<string>
	 */
	public function getHints(): array
	{
		return $this->hints;
	}

	public function getExample(): ?string
	{
		return $this->example;
	}

}
