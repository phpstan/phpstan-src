<?php declare(strict_types = 1);

namespace PHPStan\Benchmark;

use LogicException;
use PHPStan\Analyser\Error;
use PHPStan\Analyser\Ignore\IgnoredErrorHelper;
use PHPStan\Analyser\Ignore\IgnoredErrorHelperResult;
use PHPStan\Analyser\Ignore\IgnoreErrorsConfigFixer;
use PHPStan\DependencyInjection\Container;
use PHPStan\File\FileHelper;
use Tally\Attribute\Before;
use Tally\Attribute\DataProvider;
use Tally\Attribute\Linear;
use Tally\ScratchDirectory;
use function count;
use function preg_quote;
use function sprintf;
use function touch;

final class IgnoredErrorHelperBaselineBench
{

	/** Errors come in the order of their lines, the entries of a baseline in the order of their messages. */
	private const ERROR_ORDER_STRIDE = 37;

	private ?IgnoredErrorHelperResult $ignoredErrors = null;

	/** @var list<Error> */
	private array $errors = [];

	private string $file = '';

	public function __construct(private ScratchDirectory $scratch)
	{
	}

	/**
	 * @return iterable<string, array{int}>
	 */
	public static function baselineEntries(): iterable
	{
		foreach ([64, 256, 1024] as $entries) {
			yield 'entries-' . $entries => [$entries];
		}
	}

	#[Before]
	public function boot(int $entries): void
	{
		$container = BenchContainer::create($this->scratch);
		$this->file = $container->getByType(FileHelper::class)->normalizePath($this->scratch->path() . '/Legacy.php');
		touch($this->file);

		[$warmupIgnoredErrors, $warmupErrors] = $this->baseline($container, 4);
		$warmupIgnoredErrors->process($warmupErrors, false, [$this->file], false);

		[$this->ignoredErrors, $this->errors] = $this->baseline($container, $entries);
	}

	/**
	 * A baseline has one entry for each distinct message of a file, and each error
	 * of the file is looked up among the entries of that file by its message.
	 */
	#[DataProvider(method: 'baselineEntries')]
	#[Linear(size: 'entries')]
	public function benchProcessErrorsOfBaselinedFile(int $entries): int
	{
		if ($this->ignoredErrors === null) {
			throw new LogicException('boot() did not run.');
		}

		$result = $this->ignoredErrors->process($this->errors, false, [$this->file], false);
		if (count($result->getNotIgnoredErrors()) !== 0 || count($result->getIgnoredErrors()) !== $entries) {
			throw new LogicException('The baseline did not ignore each error.');
		}

		return $entries;
	}

	/**
	 * @return array{IgnoredErrorHelperResult, list<Error>}
	 */
	private function baseline(Container $container, int $entries): array
	{
		$ignoreErrors = [];
		$messages = [];
		for ($i = 0; $i < $entries; $i++) {
			$message = sprintf('Parameter #1 $value of method Legacy::process%d() expects array<string, mixed>, array<int|string, mixed> given.', $i);
			$messages[] = $message;
			$ignoreErrors[] = [
				'message' => '#^' . preg_quote($message, '#') . '$#',
				'identifier' => 'argument.type',
				'count' => 1,
				'path' => $this->file,
			];
		}

		$errors = [];
		for ($i = 0; $i < $entries; $i++) {
			$errors[] = new Error($messages[($i * self::ERROR_ORDER_STRIDE) % $entries], $this->file, $i + 1, identifier: 'argument.type');
		}

		$helper = new IgnoredErrorHelper(
			$container->getByType(FileHelper::class),
			$container->getByType(IgnoreErrorsConfigFixer::class),
			$container->getService('fileExcluderAnalyse'),
			$ignoreErrors,
			true,
			[$this->file],
			[],
		);

		return [$helper->initialize(), $errors];
	}

}
