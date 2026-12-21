<?php declare(strict_types = 1);

namespace PHPStan\Analyser\Ignore;

use PHPStan\Analyser\Error;
use PHPStan\Analyser\ResultCache\LazyCollectedData;
use PHPStan\File\FileExcluder;
use PHPStan\File\FileHelper;
use PHPStan\ShouldNotHappenException;
use function array_fill_keys;
use function array_key_exists;
use function array_keys;
use function count;
use function is_array;
use function is_string;
use function sort;
use function spl_object_id;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function substr;

/**
 * `IgnoredErrorHelper` may collapse several configured ignores into one
 * merged entry, so `message`/`rawMessage`/`identifier` are nullable here.
 * It also attaches `realPath` once the configured path is resolved. The
 * `messages`/`rawMessages`/`identifiers` keys remain in the inferred shape
 * even after expansion + unset (PHPStan does not strip optional keys via
 * negative isset on sealed shapes), so the type lists them explicitly here
 * — they are never read, only tolerated. `paths` is `array<int<0, max>,
 * string>` rather than `list<string>` because `process()` unsets matched
 * entries by index, breaking list-ness.
 *
 * @phpstan-type ExpandedIgnoredErrorData = array{
 *     message?: string|null,
 *     rawMessage?: string|null,
 *     identifier?: string|null,
 *     messages?: list<string>,
 *     rawMessages?: list<string>,
 *     identifiers?: list<string>,
 *     path?: string,
 *     paths?: array<int<0, max>, string>,
 *     count?: int,
 *     reportUnmatched?: bool,
 *     realPath?: string,
 * }
 */
final class IgnoredErrorHelperResult
{

	/**
	 * @param list<string> $errors
	 * @param array<array{index: int<0, max>, ignoreError: string|ExpandedIgnoredErrorData}> $otherIgnoreErrors
	 * @param array<string, list<array{index: int<0, max>, ignoreError: string|ExpandedIgnoredErrorData}>> $ignoreErrorsByFile
	 * @param (string|ExpandedIgnoredErrorData)[] $ignoreErrors
	 * @param string[] $analysedPaths normalized
	 * @param string[] $analysedPathsFromConfig normalized
	 */
	public function __construct(
		private FileHelper $fileHelper,
		private IgnoreErrorsConfigFixer $configFixer,
		private FileExcluder $analyseFileExcluder,
		private array $errors,
		private array $otherIgnoreErrors,
		private array $ignoreErrorsByFile,
		private array $ignoreErrors,
		private bool $reportUnmatchedIgnoredErrors,
		private array $analysedPaths,
		private array $analysedPathsFromConfig,
	)
	{
	}

	/**
	 * @return list<string>
	 */
	public function getErrors(): array
	{
		return $this->errors;
	}

	/**
	 * @param array<array{index: int<0, max>, ignoreError: string|ExpandedIgnoredErrorData}> $ignoreErrors
	 * @return list<array{index: int<0, max>, ignoreError: string|ExpandedIgnoredErrorData}>
	 */
	private static function filterIgnoreErrorsByIdentifier(array $ignoreErrors, ?string $identifier): array
	{
		$filtered = [];
		foreach ($ignoreErrors as $ignoreError) {
			$ignore = $ignoreError['ignoreError'];
			if (is_array($ignore) && isset($ignore['identifier']) && $ignore['identifier'] !== $identifier) {
				continue;
			}

			$filtered[] = $ignoreError;
		}

		return $filtered;
	}

	/**
	 * A file of a baseline has an entry for each distinct message reported in it. Positions of the entries
	 * by the only message they can match, see IgnoredError::getOnlyMatchedMessage(), and of the other entries.
	 *
	 * @param list<array{index: int<0, max>, ignoreError: string|ExpandedIgnoredErrorData}> $ignoreErrors
	 * @return array{array<string, list<int>>, list<int>}
	 */
	private static function indexIgnoreErrorsByMessage(array $ignoreErrors): array
	{
		$byMessage = [];
		$others = [];
		foreach ($ignoreErrors as $position => $ignoreError) {
			$ignore = $ignoreError['ignoreError'];
			$message = is_array($ignore)
				? IgnoredError::getOnlyMatchedMessage($ignore['message'] ?? null, $ignore['rawMessage'] ?? null)
				: IgnoredError::getOnlyMatchedMessage($ignore, null);
			if ($message === null) {
				$others[] = $position;
				continue;
			}

			$byMessage[$message][] = $position;
		}

		return [$byMessage, $others];
	}

	/**
	 * The entries that can match the message and the identifier, in their order.
	 *
	 * @param list<array{index: int<0, max>, ignoreError: string|ExpandedIgnoredErrorData}> $ignoreErrors
	 * @param array{array<string, list<int>>, list<int>} $index
	 * @return list<array{index: int<0, max>, ignoreError: string|ExpandedIgnoredErrorData}>
	 */
	private static function selectIgnoreErrors(array $ignoreErrors, array $index, string $message, ?string $identifier): array
	{
		if (str_contains($message, '\r')) {
			// matched after its newlines are normalized
			return self::filterIgnoreErrorsByIdentifier($ignoreErrors, $identifier);
		}

		[$byMessage, $others] = $index;
		$positions = $others;
		foreach ($byMessage[$message] ?? [] as $position) {
			$positions[] = $position;
		}
		if (str_ends_with($message, "\n")) {
			// $ in a pattern also matches before the last newline
			foreach ($byMessage[substr($message, 0, -1)] ?? [] as $position) {
				$positions[] = $position;
			}
		}
		if (count($positions) === count($ignoreErrors)) {
			return self::filterIgnoreErrorsByIdentifier($ignoreErrors, $identifier);
		}
		if (count($positions) > count($others)) {
			// the entries of the message go between the others
			sort($positions);
		}

		$selected = [];
		foreach ($positions as $position) {
			$selected[] = $ignoreErrors[$position];
		}

		return self::filterIgnoreErrorsByIdentifier($selected, $identifier);
	}

	/**
	 * @param list<Error> $errors
	 * @param string[] $analysedFiles
	 * @param bool $collectedDataRuleSkipped see FinalizerResult::isCollectedDataRuleSkippedForOnlyFiles()
	 * @param LazyCollectedData|null $collectedData what is known about the traits of the analysed files
	 *        decides which unmatched entries are reported when the analysed paths do not cover the configured ones
	 */
	public function process(
		array $errors,
		bool $onlyFiles,
		array $analysedFiles,
		bool $hasInternalErrors,
		bool $collectedDataRuleSkipped = false,
		?LazyCollectedData $collectedData = null,
	): IgnoredErrorHelperProcessedResult
	{
		$unmatchedIgnoredErrors = $this->ignoreErrors;
		$stringErrors = [];

		// Per-entry runtime state for `count`-bounded ignores. Tracked in side
		// maps keyed by the same index so `$unmatchedIgnoredErrors` keeps the
		// `(string|ExpandedIgnoredErrorData)[]` shape across the closure's
		// offset writes — otherwise PHPStan widens it to `array<mixed>`.
		$realCounts = [];
		$matchedAt = [];

		// Preserve configuration order while filtering out identifier-specific
		// entries that cannot match, once per distinct error identifier.
		$otherIgnoreErrorsByIdentifier = [];

		// Which entries of a file can match a message at all: with a baseline, an error
		// is tried against the entries of its message instead of all those of its file.
		$ignoreErrorsIndexByFile = [];

		$processIgnoreError = function (Error $error, int $i, $ignore) use (&$unmatchedIgnoredErrors, &$stringErrors, &$realCounts, &$matchedAt): bool {
			$shouldBeIgnored = false;
			if (is_string($ignore)) {
				$shouldBeIgnored = IgnoredError::shouldIgnore($this->fileHelper, $error, ignoredErrorPattern: $ignore, ignoredErrorMessage: null, identifier: null, path: null);
				if ($shouldBeIgnored) {
					unset($unmatchedIgnoredErrors[$i]);
				}
			} else {
				if (isset($ignore['path'])) {
					$shouldBeIgnored = IgnoredError::shouldIgnore($this->fileHelper, $error, ignoredErrorPattern: $ignore['message'] ?? null, ignoredErrorMessage: $ignore['rawMessage'] ?? null, identifier: $ignore['identifier'] ?? null, path: $ignore['path']);
					if ($shouldBeIgnored) {
						if (isset($ignore['count'])) {
							$realCount = ($realCounts[$i] ?? 0) + 1;
							$realCounts[$i] = $realCount;

							$matchedAt[$i] ??= ['file' => $error->getFile(), 'line' => $error->getLine()];

							if ($realCount > $ignore['count']) {
								$shouldBeIgnored = false;
							}
						} else {
							unset($unmatchedIgnoredErrors[$i]);
						}
					}
				} elseif (isset($ignore['paths'])) {
					// Message and identifier do not depend on the path. Match them once
					// instead of repeating the potentially expensive regex for every path.
					$matchesMessageAndIdentifier = IgnoredError::shouldIgnore($this->fileHelper, $error, ignoredErrorPattern: $ignore['message'] ?? null, ignoredErrorMessage: $ignore['rawMessage'] ?? null, identifier: $ignore['identifier'] ?? null, path: null);
					if ($matchesMessageAndIdentifier) {
						foreach ($ignore['paths'] as $j => $ignorePath) {
							$shouldBeIgnored = IgnoredError::shouldIgnore($this->fileHelper, $error, ignoredErrorPattern: null, ignoredErrorMessage: null, identifier: null, path: $ignorePath);
							if (!$shouldBeIgnored) {
								continue;
							}

							if (isset($unmatchedIgnoredErrors[$i])) {
								if (!is_array($unmatchedIgnoredErrors[$i])) {
									throw new ShouldNotHappenException();
								}
								unset($unmatchedIgnoredErrors[$i]['paths'][$j]);
								if (isset($unmatchedIgnoredErrors[$i]['paths']) && count($unmatchedIgnoredErrors[$i]['paths']) === 0) {
									unset($unmatchedIgnoredErrors[$i]);
								}
							}
							break;
						}
					}
				} else {
					$shouldBeIgnored = IgnoredError::shouldIgnore($this->fileHelper, $error, ignoredErrorPattern: $ignore['message'] ?? null, ignoredErrorMessage: $ignore['rawMessage'] ?? null, identifier: $ignore['identifier'] ?? null, path: null);
					if ($shouldBeIgnored) {
						unset($unmatchedIgnoredErrors[$i]);
					}
				}
			}

			if ($shouldBeIgnored) {
				if (!$error->canBeIgnored()) {
					$stringErrors[] = sprintf(
						'Error message "%s" cannot be ignored, use excludePaths instead.',
						$error->getMessage(),
					);
					return true;
				}
				return false;
			}

			return true;
		};

		$ignoredErrors = [];
		$notIgnoredErrors = [];
		$strippedSurvivors = [];
		$errorQueue = $errors;
		for ($errorIndex = 0; $errorIndex < count($errorQueue); $errorIndex++) {
			$error = $errorQueue[$errorIndex];
			$identifier = $error->getIdentifier();
			$identifierKey = $identifier ?? '';
			$matchingOtherIgnoreErrors = $otherIgnoreErrorsByIdentifier[$identifierKey]
				??= self::filterIgnoreErrorsByIdentifier($this->otherIgnoreErrors, $identifier);

			// An error deduplicated directly into a trait (see ConstantConditionInTraitRule)
			// stands for one occurrence per using class. An ignoreErrors path pointing at one
			// of the using classes accounts only for that class's context - it must not hide
			// the occurrences of the remaining contexts, which are re-queued and reported
			// (or further ignored) each in its own context.
			$traitContexts = $error->getTraitContexts();
			if (count($traitContexts) > 0) {
				$errorTraitFilePath = $error->getTraitFilePath();
				$remainingContexts = $traitContexts;
				foreach (array_keys($traitContexts) as $contextFilePath) {
					$contextError = $error->asReportedInTraitContext($contextFilePath);
					$contextIgnored = false;
					$normalizedContextFilePath = $this->fileHelper->normalizePath($contextFilePath);
					$fileIgnoreErrors = $this->ignoreErrorsByFile[$normalizedContextFilePath] ?? [];
					$fileIgnoreErrorsIndex = $ignoreErrorsIndexByFile[$normalizedContextFilePath] ??= self::indexIgnoreErrorsByMessage($fileIgnoreErrors);
					foreach (self::selectIgnoreErrors($fileIgnoreErrors, $fileIgnoreErrorsIndex, $contextError->getMessage(), $identifier) as $ignoreError) {
						$i = $ignoreError['index'];
						$ignore = $ignoreError['ignoreError'];
						if (!$processIgnoreError($contextError, $i, $ignore)) {
							$ignoredErrors[] = [$contextError, $ignore];
							$contextIgnored = true;
							break;
						}
					}
					if (!$contextIgnored) {
						foreach ($matchingOtherIgnoreErrors as $ignoreError) {
							$i = $ignoreError['index'];
							$ignore = $ignoreError['ignoreError'];
							// only entries scoped to a path that does not cover the trait file
							// itself act per-context - everything else (pathless entries, paths
							// covering the trait) matches the deduplicated error as a whole below
							if (!is_array($ignore) || !isset($ignore['path'])) {
								continue;
							}
							if (
								$errorTraitFilePath !== null
								&& (new FileExcluder($this->fileHelper, [$ignore['path']]))->isExcludedFromAnalysing($errorTraitFilePath)
							) {
								continue;
							}
							if (!$processIgnoreError($contextError, $i, $ignore)) {
								$ignoredErrors[] = [$contextError, $ignore];
								$contextIgnored = true;
								break;
							}
						}
					}
					if (!$contextIgnored) {
						continue;
					}

					unset($remainingContexts[$contextFilePath]);
				}

				if (count($remainingContexts) < count($traitContexts)) {
					foreach (array_keys($remainingContexts) as $contextFilePath) {
						$survivor = $error->asReportedInTraitContext($contextFilePath);
						// the strip phase above already tried this occurrence against its
						// file's entries and the context-scoped path entries - it must not
						// be counted against them a second time below
						$strippedSurvivors[spl_object_id($survivor)] = true;
						$errorQueue[] = $survivor;
					}
					continue;
				}

				// no class-scoped entry matched any context - the error stays deduplicated
				// in the trait and is matched as a whole below
			}

			$isStrippedSurvivor = isset($strippedSurvivors[spl_object_id($error)]);

			$filePath = $this->fileHelper->normalizePath($error->getFilePath());
			if (!$isStrippedSurvivor && isset($this->ignoreErrorsByFile[$filePath])) {
				$fileIgnoreErrors = $this->ignoreErrorsByFile[$filePath];
				$fileIgnoreErrorsIndex = $ignoreErrorsIndexByFile[$filePath] ??= self::indexIgnoreErrorsByMessage($fileIgnoreErrors);
				foreach (self::selectIgnoreErrors($fileIgnoreErrors, $fileIgnoreErrorsIndex, $error->getMessage(), $identifier) as $ignoreError) {
					$i = $ignoreError['index'];
					$ignore = $ignoreError['ignoreError'];
					$result = $processIgnoreError($error, $i, $ignore);
					if (!$result) {
						$ignoredErrors[] = [$error, $ignore];
						continue 2;
					}
				}
			}

			$traitFilePath = $error->getTraitFilePath();
			if ($traitFilePath !== null) {
				$normalizedTraitFilePath = $this->fileHelper->normalizePath($traitFilePath);
				if (isset($this->ignoreErrorsByFile[$normalizedTraitFilePath])) {
					$fileIgnoreErrors = $this->ignoreErrorsByFile[$normalizedTraitFilePath];
					$fileIgnoreErrorsIndex = $ignoreErrorsIndexByFile[$normalizedTraitFilePath] ??= self::indexIgnoreErrorsByMessage($fileIgnoreErrors);
					foreach (self::selectIgnoreErrors($fileIgnoreErrors, $fileIgnoreErrorsIndex, $error->getMessage(), $identifier) as $ignoreError) {
						$i = $ignoreError['index'];
						$ignore = $ignoreError['ignoreError'];
						$result = $processIgnoreError($error, $i, $ignore);
						if (!$result) {
							$ignoredErrors[] = [$error, $ignore];
							continue 2;
						}
					}
				}
			}

			foreach ($matchingOtherIgnoreErrors as $ignoreError) {
				$i = $ignoreError['index'];
				$ignore = $ignoreError['ignoreError'];

				if (
					$isStrippedSurvivor
					&& is_array($ignore)
					&& isset($ignore['path'])
					&& $error->getTraitFilePath() !== null
					&& !(new FileExcluder($this->fileHelper, [$ignore['path']]))->isExcludedFromAnalysing($error->getTraitFilePath())
				) {
					// the strip phase already counted this occurrence against
					// context-scoped path entries
					continue;
				}

				$result = $processIgnoreError($error, $i, $ignore);
				if (!$result) {
					$ignoredErrors[] = [$error, $ignore];
					continue 2;
				}
			}

			$notIgnoredErrors[] = $error;
		}

		$errors = $notIgnoredErrors;

		foreach ($unmatchedIgnoredErrors as $i => $unmatchedIgnoredError) {
			if (!is_array($unmatchedIgnoredError) || !isset($unmatchedIgnoredError['count']) || !isset($realCounts[$i])) {
				continue;
			}

			$realCount = $realCounts[$i];
			if ($realCount <= $unmatchedIgnoredError['count']) {
				continue;
			}

			$matchedFile = $matchedAt[$i]['file'] ?? null;
			$matchedLine = $matchedAt[$i]['line'] ?? null;

			$errors[] = (new Error(sprintf(
				'%s %s is expected to occur %d %s, but occurred %d %s.',
				IgnoredError::getIgnoredErrorLabel($unmatchedIgnoredError),
				IgnoredError::stringifyPattern($unmatchedIgnoredError),
				$unmatchedIgnoredError['count'],
				$unmatchedIgnoredError['count'] === 1 ? 'time' : 'times',
				$realCount,
				$realCount === 1 ? 'time' : 'times',
			), $matchedFile ?? '', $matchedLine, false))->withIdentifier('ignore.count');
		}

		$analysedFilesKeys = array_fill_keys($analysedFiles, true);

		if (!$hasInternalErrors && !$collectedDataRuleSkipped) {
			$judge = null;
			foreach ($unmatchedIgnoredErrors as $i => $unmatchedIgnoredError) {
				$reportUnmatched = is_array($unmatchedIgnoredError)
					? ($unmatchedIgnoredError['reportUnmatched'] ?? $this->reportUnmatchedIgnoredErrors)
					: $this->reportUnmatchedIgnoredErrors;
				if ($reportUnmatched === false) {
					continue;
				}
				// asked only about an entry that would be reported; only an entry with `paths` has a part that differs from the entry
				$judge ??= new UnmatchedIgnoredErrorJudge(
					$this->fileHelper,
					$this->analyseFileExcluder,
					$analysedFiles,
					$this->analysedPaths,
					$this->analysedPathsFromConfig,
					$collectedData,
					$onlyFiles,
				);
				$realCount = $realCounts[$i] ?? null;
				if (
					isset($unmatchedIgnoredError['count'])
					&& $realCount !== null
				) {
					if ($realCount < $unmatchedIgnoredError['count']) {
						if ($judge->getJudgeablePart($unmatchedIgnoredError) === null) {
							continue;
						}
						$matchedFile = $matchedAt[$i]['file'] ?? null;
						$matchedLine = $matchedAt[$i]['line'] ?? null;
						// $realCount is at least 1 (it was incremented in the closure)
						// and strictly less than count, so count is always >= 2.
						$errors[] = new Error(
							sprintf(
								'%s %s is expected to occur %d times, but occurred only %d %s.',
								IgnoredError::getIgnoredErrorLabel($unmatchedIgnoredError),
								IgnoredError::stringifyPattern($unmatchedIgnoredError),
								$unmatchedIgnoredError['count'],
								$realCount,
								$realCount === 1 ? 'time' : 'times',
							),
							$matchedFile ?? '',
							$matchedLine,
							false,
							identifier: 'ignore.count',
							fixedErrorDiffs: $this->configFixer->lowerCount($unmatchedIgnoredError, $realCount),
						);
					}
				} elseif (isset($unmatchedIgnoredError['realPath'])) {
					if (!array_key_exists($unmatchedIgnoredError['realPath'], $analysedFilesKeys)) {
						continue;
					}

					if ($judge->getJudgeablePart($unmatchedIgnoredError) === null) {
						continue;
					}

					$errors[] = new Error(
						sprintf(
							'%s %s was not matched in reported errors.',
							IgnoredError::getIgnoredErrorLabel($unmatchedIgnoredError),
							IgnoredError::stringifyPattern($unmatchedIgnoredError),
						),
						$unmatchedIgnoredError['realPath'],
						canBeIgnored: false,
						identifier: 'ignore.unmatched',
						fixedErrorDiffs: $this->configFixer->removeUnmatched($unmatchedIgnoredError),
					);
				} else {
					$unmatchedIgnoredError = $judge->getJudgeablePart($unmatchedIgnoredError);
					if ($unmatchedIgnoredError === null) {
						continue;
					}

					$message = sprintf(
						'%s %s was not matched in reported errors.',
						IgnoredError::getIgnoredErrorLabel($unmatchedIgnoredError),
						IgnoredError::stringifyPattern($unmatchedIgnoredError),
					);
					// without a file of its own, the error is reported in the config file the entry is in
					$location = $this->configFixer->findEntryLocation($unmatchedIgnoredError);
					if ($location === null) {
						$stringErrors[] = $message;
						continue;
					}

					$errors[] = new Error(
						$message,
						$location[0],
						$location[1],
						canBeIgnored: false,
						identifier: 'ignore.unmatched',
						fixedErrorDiffs: $this->configFixer->removeUnmatched($unmatchedIgnoredError),
					);
				}
			}
		}

		return new IgnoredErrorHelperProcessedResult($errors, $ignoredErrors, $stringErrors);
	}

}
