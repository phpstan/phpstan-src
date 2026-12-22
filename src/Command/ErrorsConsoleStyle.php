<?php declare(strict_types = 1);

namespace PHPStan\Command;

use OndraM\CiDetector\CiDetector;
use Override;
use PHPStan\Internal\AgentDetector;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Helper\TableSeparator;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Terminal;
use function array_filter;
use function array_map;
use function array_merge;
use function array_unshift;
use function count;
use function explode;
use function implode;
use function intdiv;
use function is_array;
use function is_string;
use function min;
use function preg_match_all;
use function round;
use function rtrim;
use function sprintf;
use function str_repeat;
use function str_replace;
use function strlen;
use function strspn;
use function substr;
use function time;
use const DIRECTORY_SEPARATOR;

final class ErrorsConsoleStyle extends SymfonyStyle
{

	public const OPTION_NO_PROGRESS = 'no-progress';

	/** Unlike Symfony's %estimated%, which only counts the steps, comes from progressRemainingTime() */
	private const ESTIMATED_PLACEHOLDER = 'estimated_total';

	/** Unlike Symfony's %elapsed%, does not round down to whole minutes */
	private const ELAPSED_PLACEHOLDER = 'elapsed_time';

	private bool $showProgress;

	private ProgressBar $progressBar;

	private bool $hasRemainingTime = false;

	private ?bool $isCiDetected = null;

	private bool $isProgressShown = false;

	private bool $endsWithBlankLine = false;

	private self $terminal;

	/**
	 * @param self|null $sameTerminal the style of the standard output, when this one is for the error output:
	 * what one of them prints decides the spacing before a message of the other one
	 */
	public function __construct(InputInterface $input, OutputInterface $output, ?self $sameTerminal = null)
	{
		parent::__construct($input, $output);
		$this->terminal = $sameTerminal ?? $this;
		$this->showProgress = $input->hasOption(self::OPTION_NO_PROGRESS) && !(bool) $input->getOption(self::OPTION_NO_PROGRESS);
	}

	private function isCiDetected(): bool
	{
		if ($this->isCiDetected === null) {
			$ciDetector = new CiDetector();
			$this->isCiDetected = $ciDetector->isCiDetected();
		}

		return $this->isCiDetected;
	}

	/** For what is written to the output of this style without it. */
	public function setEndsWithBlankLine(bool $endsWithBlankLine): void
	{
		$this->terminal->endsWithBlankLine = $endsWithBlankLine;
	}

	/**
	 * @param string|iterable<mixed> $messages
	 */
	#[Override]
	public function writeln($messages, int $type = self::OUTPUT_NORMAL): void
	{
		parent::writeln($messages, $type);
		$this->terminal->endsWithBlankLine = $messages === '';
	}

	/**
	 * @param string|iterable<mixed> $messages
	 */
	#[Override]
	public function write($messages, bool $newline = false, int $type = self::OUTPUT_NORMAL): void
	{
		parent::write($messages, $newline, $type);
		$this->terminal->endsWithBlankLine = false;
	}

	/** Everything in this style and in its parent calls it at the end of a line. */
	#[Override]
	public function newLine(int $count = 1): void
	{
		parent::newLine($count);
		$this->terminal->endsWithBlankLine = true;
	}

	/**
	 * Every message PHPStan prints outside of the reported errors looks the way this method says.
	 *
	 * Without colours the lines are not wrapped, so that paths and sentences stay whole for whoever
	 * reads or greps the output of a pipe.
	 */
	public function message(Message $message): void
	{
		if ($this->terminal->isProgressShown) {
			// does not continue on the line of an unfinished progress bar
			$this->newLine(2);
		} elseif (!$this->terminal->endsWithBlankLine) {
			$this->newLine();
		}

		$isDecorated = $this->isDecorated();
		$severity = $message->getSeverity();
		$colour = [
			Message::ERROR => 'red',
			Message::WARNING => 'yellow',
			Message::NOTE => 'cyan',
			Message::SUCCESS => 'green',
		][$severity];
		$label = [
			Message::ERROR => 'ERROR',
			Message::WARNING => 'WARNING',
			Message::NOTE => 'NOTE',
			Message::SUCCESS => 'OK',
		][$severity];

		$firstPrefix = $isDecorated
			? sprintf(' <fg=%s;bg=%s> %s </> ', $severity === Message::ERROR ? 'white' : 'black', $colour, $label)
			: sprintf(' [%s] ', $label);
		$prefix = str_repeat(' ', strlen($label) + 4);
		$width = $isDecorated ? min((new Terminal())->getWidth(), self::MAX_LINE_LENGTH) - strlen($prefix) - 1 : null;

		$blocks = [[]];
		foreach (self::wrap($message->getTitle(), $width) as $line) {
			$blocks[0][] = sprintf('<options=bold>%s</>', $line);
		}

		$details = $message->getDetails();
		if ($message->isList() && count($details) > 1) {
			$items = [];
			foreach ($details as $detail) {
				foreach (self::wrap($detail, $width === null ? null : $width - 2) as $i => $line) {
					$items[] = ($i === 0 ? '• ' : '  ') . $line;
				}
			}
			$blocks[0] = array_merge($blocks[0], $items);
		} else {
			foreach ($details as $i => $detail) {
				$lines = self::wrap($detail, $width);
				if ($i === 0) {
					$blocks[0] = array_merge($blocks[0], $lines);
					continue;
				}
				$blocks[] = $lines;
			}
		}

		$hintPrefix = '💡 ';
		$hintIndent = str_repeat(' ', Helper::width($hintPrefix));
		$hints = [];
		foreach ($message->getHints() as $hint) {
			foreach (self::wrap($hint, $width === null ? null : $width - strlen($hintIndent)) as $i => $line) {
				$hints[] = ($i === 0 ? $hintPrefix : $hintIndent) . $line;
			}
		}
		if ($details === []) {
			$blocks[0] = array_merge($blocks[0], $hints);
		} elseif ($hints !== []) {
			$blocks[] = $hints;
		}

		if ($message->getExample() !== null) {
			$blocks[] = array_map(
				static fn (string $line): string => sprintf('%s<fg=cyan>%s</>', $hintIndent, $line),
				explode("\n", str_replace("\t", '    ', $message->getExample())),
			);
		}

		foreach ($blocks as $i => $lines) {
			if ($i > 0) {
				$this->newLine();
			}
			foreach ($lines as $j => $line) {
				$this->writeln(rtrim(($i === 0 && $j === 0 ? $firstPrefix : $prefix) . $line));
			}
		}

		$this->newLine();
	}

	/**
	 * Keeps the indentation of the text, and a word longer than the line whole, so that a path can be copied.
	 *
	 * @return list<string>
	 */
	private static function wrap(string $text, ?int $width): array
	{
		$lines = [];
		$formatter = new OutputFormatter();
		foreach (explode("\n", $text) as $textLine) {
			if ($width === null || Helper::width(Helper::removeDecoration($formatter, $textLine)) <= $width) {
				$lines[] = $textLine;
				continue;
			}

			$indent = substr($textLine, 0, strspn($textLine, ' '));
			$line = $indent;
			$lineWidth = strlen($indent);
			// a console tag with several words inside is one word
			preg_match_all('~(?:(?<!\\\\)<[a-z][^<>]*>.*?</[^<>]*>|\S)+~', $textLine, $matches);
			foreach ($matches[0] as $i => $word) {
				$wordWidth = Helper::width(Helper::removeDecoration($formatter, $word));
				if ($i > 0 && $lineWidth + 1 + $wordWidth > $width) {
					$lines[] = $line;
					$line = $indent . $word;
					$lineWidth = strlen($indent) + $wordWidth;
					continue;
				}
				if ($i > 0) {
					$line .= ' ';
					$lineWidth++;
				}
				$line .= $word;
				$lineWidth += $wordWidth;
			}
			$lines[] = $line;
		}

		return $lines;
	}

	/**
	 * @param string|mixed[] $message
	 */
	#[Override]
	public function success($message): void
	{
		$this->message(Message::fromText(Message::SUCCESS, self::toText($message)));
	}

	/**
	 * @param string|mixed[] $message
	 */
	#[Override]
	public function error($message): void
	{
		$this->message(Message::fromText(Message::ERROR, self::toText($message)));
	}

	/**
	 * @param string|mixed[] $message
	 */
	#[Override]
	public function warning($message): void
	{
		$this->message(Message::fromText(Message::WARNING, self::toText($message)));
	}

	/**
	 * @param string|mixed[] $message
	 */
	#[Override]
	public function note($message): void
	{
		$this->message(Message::fromText(Message::NOTE, self::toText($message)));
	}

	/**
	 * @param string|mixed[] $message
	 */
	#[Override]
	public function caution($message): void
	{
		$this->message(Message::fromText(Message::WARNING, self::toText($message)));
	}

	/**
	 * @param string|mixed[] $message
	 */
	private static function toText(string|array $message): string
	{
		return is_array($message) ? implode("\n", array_filter($message, static fn ($line): bool => is_string($line))) : $message;
	}

	/**
	 * @param string[] $headers
	 * @param string[][] $rows
	 */
	#[Override]
	public function table(array $headers, array $rows): void
	{
		/** @var int $terminalWidth */
		$terminalWidth = (new Terminal())->getWidth() - 2;
		$maxHeaderWidth = strlen($headers[0]);
		foreach ($rows as $row) {
			$length = Helper::width(Helper::removeDecoration($this->getFormatter(), $row[0]));

			if ($maxHeaderWidth !== 0 && $length <= $maxHeaderWidth) {
				continue;
			}

			$maxHeaderWidth = $length;
		}

		foreach ($headers as $i => $header) {
			$newHeader = [];
			foreach (explode("\n", $header) as $h) {
				$newHeader[] = sprintf('<info>%s</info>', $h);
			}

			$headers[$i] = implode("\n", $newHeader);
		}

		$table = $this->createTable();
		// -5 because there are 5 padding spaces: One on each side of the table, one on each side of a cell and one between columns.
		$table->setColumnMaxWidth(1, $terminalWidth - $maxHeaderWidth - 5);
		array_unshift($rows, $headers, new TableSeparator());
		$table->setRows($rows);

		$table->render();
		$this->newLine();
	}

	#[Override]
	public function createProgressBar(int $max = 0): ProgressBar
	{
		$this->progressBar = parent::createProgressBar($max);
		ProgressBar::setPlaceholderFormatterDefinition(self::ELAPSED_PLACEHOLDER, static fn (ProgressBar $bar): string => self::formatTime(time() - $bar->getStartTime()));
		$this->progressBar->setMessage('', self::ESTIMATED_PLACEHOLDER);
		$this->hasRemainingTime = false;

		$format = $this->getProgressBarFormat();
		if ($format !== null) {
			$this->progressBar->setFormat($format);
		}

		$ci = $this->isCiDetected();
		$agent = AgentDetector::isRunningInAgent();
		$this->progressBar->setOverwrite(!$ci && !$agent);

		if ($ci || $agent) {
			$this->progressBar->minSecondsBetweenRedraws(15);
			$this->progressBar->maxSecondsBetweenRedraws(30);
		} elseif (DIRECTORY_SEPARATOR === '\\') {
			$this->progressBar->minSecondsBetweenRedraws(0.5);
			$this->progressBar->maxSecondsBetweenRedraws(2);
		} else {
			$this->progressBar->minSecondsBetweenRedraws(0.1);
			$this->progressBar->maxSecondsBetweenRedraws(0.5);
		}

		return $this->progressBar;
	}

	private function getProgressBarFormat(): ?string
	{
		$format = ProgressBar::getFormatDefinition(ProgressBar::FORMAT_NORMAL);
		$elapsed = sprintf(' %%%s:6s%%', self::ELAPSED_PLACEHOLDER);
		switch ($this->getVerbosity()) {
			case OutputInterface::VERBOSITY_NORMAL:
				return $format;
			case OutputInterface::VERBOSITY_VERBOSE:
				return $format . $elapsed;
			case OutputInterface::VERBOSITY_VERY_VERBOSE:
			case OutputInterface::VERBOSITY_DEBUG:
				return $format . $elapsed . sprintf('%%%s:-7s%%', self::ESTIMATED_PLACEHOLDER);
			default:
				return null;
		}
	}

	#[Override]
	public function progressStart(int $max = 0): void
	{
		if (!$this->showProgress) {
			return;
		}
		parent::progressStart($max);
		$this->terminal->isProgressShown = true;
	}

	#[Override]
	public function progressAdvance(int $step = 1): void
	{
		if (!$this->showProgress) {
			return;
		}

		parent::progressAdvance($step);
	}

	public function progressRemainingTime(float $seconds): void
	{
		if (!$this->showProgress) {
			return;
		}

		$this->setEstimatedTime($seconds);
		if ($this->hasRemainingTime) {
			return;
		}

		// the first estimate can come long before the first progress
		$this->hasRemainingTime = true;
		if ($this->isCiDetected() || AgentDetector::isRunningInAgent()) {
			return;
		}

		$this->progressBar->display();
	}

	private function setEstimatedTime(float $remainingSeconds): void
	{
		$estimatedTime = time() - $this->progressBar->getStartTime() + $remainingSeconds;
		$this->progressBar->setMessage('/' . self::formatTime((int) round($estimatedTime)), self::ESTIMATED_PLACEHOLDER);
	}

	private static function formatTime(int $seconds): string
	{
		if ($seconds < 1) {
			return '< 1 sec';
		}

		$minutes = intdiv($seconds, 60);
		$units = $minutes >= 60
			? ['hr' => intdiv($minutes, 60), 'min' => $minutes % 60]
			: ['min' => $minutes, 'sec' => $seconds % 60];
		$parts = [];
		foreach ($units as $unit => $value) {
			if ($value === 0) {
				continue;
			}

			$parts[] = sprintf('%d %s%s', $value, $unit, $value > 1 ? 's' : '');
		}

		return implode(' ', $parts);
	}

	#[Override]
	public function progressFinish(): void
	{
		if (!$this->showProgress) {
			return;
		}

		$this->setEstimatedTime(0);
		parent::progressFinish();
		$this->terminal->isProgressShown = false;
	}

}
