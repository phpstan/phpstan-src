<?php declare(strict_types = 1);

namespace PHPStan\Analyser\Ignore;

use Nette\Utils\Json;
use Nette\Utils\JsonException;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\File\FileExcluder;
use PHPStan\File\FileHelper;
use PHPStan\ShouldNotHappenException;
use function array_key_exists;
use function array_map;
use function array_values;
use function is_array;
use function is_file;
use function sprintf;

/**
 * @phpstan-type IgnoredErrorData = array{
 *     message?: string,
 *     messages?: list<string>,
 *     rawMessage?: string,
 *     rawMessages?: list<string>,
 *     identifier?: string,
 *     identifiers?: list<string>,
 *     path?: string,
 *     paths?: list<string>,
 *     count?: int,
 *     reportUnmatched?: bool,
 * }
 */
#[AutowiredService]
final class IgnoredErrorHelper
{

	/**
	 * @param (string|IgnoredErrorData)[] $ignoreErrors
	 * @param string[] $analysedPaths
	 * @param string[] $analysedPathsFromConfig
	 */
	public function __construct(
		private FileHelper $fileHelper,
		private IgnoreErrorsConfigFixer $configFixer,
		#[AutowiredParameter(ref: '@fileExcluderAnalyse')]
		private FileExcluder $analyseFileExcluder,
		#[AutowiredParameter]
		private array $ignoreErrors,
		#[AutowiredParameter]
		private bool $reportUnmatchedIgnoredErrors,
		#[AutowiredParameter]
		private array $analysedPaths,
		#[AutowiredParameter]
		private array $analysedPathsFromConfig,
	)
	{
	}

	public function initialize(): IgnoredErrorHelperResult
	{
		$otherIgnoreErrors = [];
		$ignoreErrorsByFile = [];
		$errors = [];

		$expandedIgnoreErrors = [];
		foreach ($this->ignoreErrors as $ignoreError) {
			if (is_array($ignoreError)) {
				if (!isset($ignoreError['message']) && !isset($ignoreError['messages']) && !isset($ignoreError['rawMessage']) && !isset($ignoreError['rawMessages']) && !isset($ignoreError['identifier']) && !isset($ignoreError['identifiers'])) {
					$errors[] = sprintf(
						'Ignored error %s is missing a message or an identifier.',
						Json::encode($ignoreError),
					);
					continue;
				}
				// an entry can have a list of messages and a list of identifiers,
				// so expand both: one entry for every message and identifier pair
				$messageExpandedIgnoreErrors = [];
				if (isset($ignoreError['messages'])) {
					foreach ($ignoreError['messages'] as $message) {
						$expandedIgnoreError = $ignoreError;
						unset($expandedIgnoreError['messages']);
						$expandedIgnoreError['message'] = $message;
						$messageExpandedIgnoreErrors[] = $expandedIgnoreError;
					}
				} elseif (isset($ignoreError['rawMessages'])) {
					foreach ($ignoreError['rawMessages'] as $rawMessage) {
						$expandedIgnoreError = $ignoreError;
						unset($expandedIgnoreError['rawMessages']);
						$expandedIgnoreError['rawMessage'] = $rawMessage;
						$messageExpandedIgnoreErrors[] = $expandedIgnoreError;
					}
				} else {
					$messageExpandedIgnoreErrors[] = $ignoreError;
				}

				foreach ($messageExpandedIgnoreErrors as $messageExpandedIgnoreError) {
					if (!isset($messageExpandedIgnoreError['identifiers'])) {
						$expandedIgnoreErrors[] = $messageExpandedIgnoreError;
						continue;
					}

					foreach ($messageExpandedIgnoreError['identifiers'] as $identifier) {
						$expandedIgnoreError = $messageExpandedIgnoreError;
						unset($expandedIgnoreError['identifiers']);
						$expandedIgnoreError['identifier'] = $identifier;
						$expandedIgnoreErrors[] = $expandedIgnoreError;
					}
				}
			} else {
				$expandedIgnoreErrors[] = $ignoreError;
			}
		}

		$uniquedExpandedIgnoreErrors = [];
		foreach ($expandedIgnoreErrors as $ignoreError) {
			if (!isset($ignoreError['message']) && !isset($ignoreError['rawMessage']) && !isset($ignoreError['identifier'])) {
				$uniquedExpandedIgnoreErrors[] = $ignoreError;
				continue;
			}
			if (!isset($ignoreError['path'])) {
				$uniquedExpandedIgnoreErrors[] = $ignoreError;
				continue;
			}

			$key = $ignoreError['path'];
			if (isset($ignoreError['message'])) {
				$key = sprintf("%s\n%s", $key, $ignoreError['message']);
			}
			if (isset($ignoreError['rawMessage'])) {
				$key = sprintf("%s\n%s", $key, $ignoreError['rawMessage']);
			}
			if (isset($ignoreError['identifier'])) {
				$key = sprintf("%s\n%s", $key, $ignoreError['identifier']);
			}
			if ($key === '') {
				throw new ShouldNotHappenException();
			}

			if (!array_key_exists($key, $uniquedExpandedIgnoreErrors)) {
				$uniquedExpandedIgnoreErrors[$key] = $ignoreError;
				continue;
			}

			$reportUnmatched = $uniquedExpandedIgnoreErrors[$key]['reportUnmatched'] ?? $this->reportUnmatchedIgnoredErrors;
			if (!$reportUnmatched) {
				$reportUnmatched = $ignoreError['reportUnmatched'] ?? $this->reportUnmatchedIgnoredErrors;
			}

			$uniquedExpandedIgnoreErrors[$key] = [
				'message' => $ignoreError['message'] ?? null,
				'rawMessage' => $ignoreError['rawMessage'] ?? null,
				'path' => $ignoreError['path'],
				'identifier' => $ignoreError['identifier'] ?? null,
				'count' => ($uniquedExpandedIgnoreErrors[$key]['count'] ?? 1) + ($ignoreError['count'] ?? 1),
				'reportUnmatched' => $reportUnmatched,
			];
		}

		$expandedIgnoreErrors = array_values($uniquedExpandedIgnoreErrors);

		foreach ($expandedIgnoreErrors as $i => $ignoreError) {
			$ignoreErrorEntry = [
				'index' => $i,
				'ignoreError' => $ignoreError,
			];
			try {
				if (is_array($ignoreError)) {
					if (!isset($ignoreError['message']) && !isset($ignoreError['rawMessage']) && !isset($ignoreError['identifier'])) {
						$errors[] = sprintf(
							'Ignored error %s is missing a message or an identifier.',
							Json::encode($ignoreError),
						);
						continue;
					}
					if (!isset($ignoreError['path'])) {
						$otherIgnoreErrors[] = $ignoreErrorEntry;
					} elseif (@is_file($ignoreError['path'])) {
						$normalizedPath = $this->fileHelper->normalizePath($ignoreError['path']);
						$ignoreError['path'] = $normalizedPath;
						$ignoreErrorsByFile[$normalizedPath][] = $ignoreErrorEntry;
						$ignoreError['realPath'] = $normalizedPath;
						$expandedIgnoreErrors[$i] = $ignoreError;
					} else {
						$otherIgnoreErrors[] = $ignoreErrorEntry;
					}
				} else {
					$otherIgnoreErrors[] = $ignoreErrorEntry;
				}
			} catch (JsonException $e) {
				$errors[] = $e->getMessage();
			}
		}

		$normalizePath = fn (string $path): string => $this->fileHelper->normalizePath($path);

		return new IgnoredErrorHelperResult(
			$this->fileHelper,
			$this->configFixer,
			$this->analyseFileExcluder,
			$errors,
			$otherIgnoreErrors,
			$ignoreErrorsByFile,
			$expandedIgnoreErrors,
			$this->reportUnmatchedIgnoredErrors,
			array_map($normalizePath, $this->analysedPaths),
			array_map($normalizePath, $this->analysedPathsFromConfig),
		);
	}

}
