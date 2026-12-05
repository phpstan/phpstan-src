<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use Error;
use PHPStan\Collectors\Collector;
use PHPStan\Rules\Rule;
use PHPStan\Turbo\InfiniteRecursionError;
use Throwable;
use function array_map;
use function array_slice;
use function count;
use function dirname;
use function implode;
use function is_a;
use function number_format;
use function preg_replace_callback;
use function rtrim;
use function sprintf;
use function str_starts_with;
use function strlen;
use function substr;
use function substr_replace;

/**
 * The internal error of a recursion that does not end: the InfiniteRecursionError
 * the turbo extension's watchdog throws, or the Error of PHP's C stack limit.
 * Names the calls that repeat and, when they are not PHPStan's own, the rule
 * they run in, and keeps only the frames that show it.
 *
 * @phpstan-import-type Trace from InternalError
 * @phpstan-type Frame array{file?: string, line?: int, function: string, class?: string, type?: string, ...}
 */
final class InfiniteRecursionReport
{

	/** The calls of one repetition, at most. */
	private const CYCLE_LENGTH_LIMIT = 25;

	/** The innermost frames that may come before the first repetition. */
	private const CYCLE_START_LIMIT = 10;

	/** The outermost frames kept in the trace. */
	private const OUTER_FRAMES_LIMIT = 40;

	/**
	 * @param Trace $trace
	 */
	private function __construct(
		private string $message,
		private array $trace,
		private string $traceAsString,
		private bool $shouldReportBug,
	)
	{
	}

	public static function fromThrowable(Throwable $throwable): ?self
	{
		$frames = $throwable->getTrace();
		if ($throwable instanceof InfiniteRecursionError) {
			// "Infinite recursion: the call stack grew to 102354 frames."
			$reason = (string) preg_replace_callback(
				'~\d{4,}~',
				static fn (array $digits): string => number_format((int) $digits[0]),
				rtrim(substr($throwable->getMessage(), strlen('Infinite recursion: ')), '.'),
			);
		} elseif ($throwable instanceof Error && str_starts_with($throwable->getMessage(), 'Maximum call stack size')) {
			$reason = sprintf('the call stack reached PHP\'s stack size limit after %s frames', number_format(count($frames)));
		} else {
			return null;
		}

		$cycle = self::findCycle($frames);
		// PHPStan's own code, which a rule in its repository is not
		$phpstanRoot = dirname(__DIR__) . '/';
		$culprit = null;
		if ($cycle !== null) {
			foreach (array_slice($frames, $cycle[0], $cycle[1]) as $frame) {
				if (!isset($frame['file']) || str_starts_with($frame['file'], $phpstanRoot)) {
					continue;
				}

				$culprit = $frame;
				break;
			}
		}

		// the first line is followed by "while analysing file …"
		$message = sprintf('Infinite recursion: %s', $reason);
		if ($culprit !== null) {
			$rule = self::findRule($frames);
			$message .= $rule !== null
				? sprintf("\nIt runs in %s %s, not in PHPStan.", is_a($rule, Collector::class, true) ? 'collector' : 'rule', $rule)
				: sprintf("\nIt runs in %s, not in PHPStan.", $culprit['file']);
		}
		if ($cycle !== null) {
			$message .= "\nThese calls repeat:";
			foreach (array_slice($frames, $cycle[0], $cycle[1]) as $frame) {
				$message .= sprintf("\n  %s", self::describeFrame($frame, dirname($phpstanRoot) . '/'));
			}
		} else {
			$message .= "\nNo PHP calls repeat: the recursion runs in the native code of the turbo extension.";
		}
		if ($culprit !== null) {
			$message .= "\nA walk through the values of a recursive type, like @phpstan-type Tree array<string, Tree>, never reaches a type that is not an array: stop at a type seen before, compared with equals().";
		}

		// two repetitions, and where the analysis entered them
		$keptInner = $cycle !== null ? $cycle[0] + 2 * $cycle[1] : self::OUTER_FRAMES_LIMIT;
		$kept = [];
		$traceLines = [];
		$index = 0;
		$omitted = 0;
		foreach ($frames as $i => $frame) {
			if (!isset($frame['file']) && str_starts_with($frame['function'], '{')) {
				$omitted += (int) substr($frame['function'], 1);
				continue;
			}
			if ($i >= $keptInner && $i < count($frames) - self::OUTER_FRAMES_LIMIT) {
				$omitted++;
				continue;
			}
			if ($omitted > 0) {
				$traceLines[] = sprintf('... %s frames ...', number_format($omitted));
				$omitted = 0;
			}
			$kept[] = ['file' => $frame['file'] ?? null, 'line' => $frame['line'] ?? null];
			$traceLines[] = sprintf('#%d %s', $index++, self::describeFrame($frame, ''));
		}

		return new self(
			$message,
			[['file' => $throwable->getFile(), 'line' => $throwable->getLine()], ...$kept],
			implode("\n", $traceLines),
			$culprit === null,
		);
	}

	/**
	 * The first frame and the length of the shortest run of calls that
	 * repeats three times in a row among the innermost frames.
	 *
	 * @param list<Frame> $frames
	 * @return array{int, int}|null
	 */
	private static function findCycle(array $frames): ?array
	{
		$signatures = array_map(static fn (array $frame): string => sprintf(
			'%s%s%s@%s:%d',
			$frame['class'] ?? '',
			$frame['type'] ?? '',
			$frame['function'],
			$frame['file'] ?? '',
			$frame['line'] ?? 0,
		), $frames);
		for ($length = 1; $length <= self::CYCLE_LENGTH_LIMIT; $length++) {
			for ($start = 0; $start <= self::CYCLE_START_LIMIT; $start++) {
				if ($start + 3 * $length > count($signatures)) {
					break;
				}
				for ($i = $start; $i < $start + 2 * $length; $i++) {
					if ($signatures[$i] !== $signatures[$i + $length]) {
						continue 2;
					}
				}

				return [$start, $length];
			}
		}

		return null;
	}

	/**
	 * The rule or collector the analysis was running, outermost first.
	 *
	 * @param list<Frame> $frames
	 */
	private static function findRule(array $frames): ?string
	{
		for ($i = count($frames) - 1; $i >= 0; $i--) {
			$class = $frames[$i]['class'] ?? null;
			if ($class === null || $frames[$i]['function'] !== 'processNode') {
				continue;
			}
			if (!is_a($class, Rule::class, true) && !is_a($class, Collector::class, true)) {
				continue;
			}

			return $class;
		}

		return null;
	}

	/**
	 * @param Frame $frame
	 */
	private static function describeFrame(array $frame, string $root): string
	{
		$file = $frame['file'] ?? null;
		if ($file !== null && $root !== '' && str_starts_with($file, $root)) {
			$file = substr_replace($file, '', 0, strlen($root));
		}

		return sprintf(
			'%s%s%s() %s',
			$frame['class'] ?? '',
			$frame['type'] ?? '',
			$frame['function'],
			$file !== null ? sprintf('called at %s:%d', $file, $frame['line'] ?? 0) : '[internal function]',
		);
	}

	public function getMessage(): string
	{
		return $this->message;
	}

	/**
	 * @return Trace
	 */
	public function getTrace(): array
	{
		return $this->trace;
	}

	public function getTraceAsString(): string
	{
		return $this->traceAsString;
	}

	public function shouldReportBug(): bool
	{
		return $this->shouldReportBug;
	}

}
