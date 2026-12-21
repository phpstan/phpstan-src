<?php declare(strict_types = 1);

namespace PHPStan\Parallel;

use PHPStan\Analyser\ResultCache\ResultCachePathTransformer;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function filesize;
use function getmypid;
use function is_array;
use function is_int;
use function is_string;
use function pathinfo;
use function rename;
use function serialize;
use function sprintf;
use function uniqid;
use function unlink;
use function unserialize;
use const PATHINFO_FILENAME;

/**
 * Keeps how long each file took to analyse, for the Scheduler to estimate the
 * next run's jobs with. It is a file of its own next to the result cache: the
 * result cache is discarded whenever the PHPStan version or the configuration
 * changes, but the files cost about the same to analyse after that - and a CI
 * run that gets a new PHPStan build every time still finds them. Paths are
 * stored relative like the result cache's, so a moved checkout keeps them.
 */
#[AutowiredService]
final class AnalysisTimesStorage
{

	private string $path;

	private ?ResultCachePathTransformer $pathTransformer = null;

	public function __construct(
		#[AutowiredParameter(ref: '%resultCachePath%')]
		string $resultCachePath,
		#[AutowiredParameter(ref: '%rootDir%')]
		private string $anchorDirectory,
	)
	{
		$this->path = sprintf('%s/%s-analysisTimes.dat', dirname($resultCachePath), pathinfo($resultCachePath, PATHINFO_FILENAME));
	}

	/**
	 * @return array<string, array{int, int, int}> microseconds each file took to analyse, its size in bytes back then, and the bytes of the traits analysed with it
	 */
	public function load(): array
	{
		$contents = @file_get_contents($this->path);
		if ($contents === false) {
			return [];
		}

		$data = @unserialize($contents, ['allowed_classes' => false]);
		if (!is_array($data)) {
			return [];
		}

		$transformer = $this->getPathTransformer();
		$times = [];
		foreach ($data as $file => $entry) {
			if (!is_string($file) || !is_array($entry) || !isset($entry[0], $entry[1], $entry[2]) || !is_int($entry[0]) || !is_int($entry[1]) || !is_int($entry[2])) {
				continue;
			}

			$times[$transformer->absolutizePath($file)] = [$entry[0], $entry[1], $entry[2]];
		}

		return $times;
	}

	/**
	 * Records the times measured on this run, keeps the earlier times of the
	 * other analysed files, and forgets files that are not analysed any more.
	 * The times only steer the scheduling, so a file that cannot be written is
	 * no error.
	 *
	 * @param array<string, array{int, int, int}> $recorded what load() returned
	 * @param array<string, array{int, int}> $measured microseconds, and the bytes of the traits analysed with the file
	 * @param string[] $allAnalysedFiles
	 */
	public function save(array $recorded, array $measured, array $allAnalysedFiles): void
	{
		if ($measured === []) {
			return;
		}

		$transformer = $this->getPathTransformer();
		$data = [];
		foreach ($allAnalysedFiles as $file) {
			if (isset($measured[$file])) {
				$size = @filesize($file);
				if ($size === false) {
					continue;
				}

				$data[$transformer->relativizePath($file)] = [$measured[$file][0], $size, $measured[$file][1]];
				continue;
			}

			if (!isset($recorded[$file])) {
				continue;
			}

			$data[$transformer->relativizePath($file)] = $recorded[$file];
		}

		// a run reading the file while this one writes it must not see half of it
		$pid = getmypid();
		$temporaryFile = sprintf('%s.%s.tmp', $this->path, $pid === false ? uniqid() : $pid);
		if (@file_put_contents($temporaryFile, serialize($data)) === false) {
			@unlink($temporaryFile);
			return;
		}

		if (@rename($temporaryFile, $this->path)) {
			return;
		}

		@unlink($temporaryFile);
	}

	private function getPathTransformer(): ResultCachePathTransformer
	{
		return $this->pathTransformer ??= new ResultCachePathTransformer($this->anchorDirectory);
	}

}
