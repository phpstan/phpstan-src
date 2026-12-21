<?php declare(strict_types = 1);

namespace PHPStan\Analyser\Ignore;

use Nette\Utils\Strings;
use PHPStan\Analyser\Error;
use PHPStan\File\FileExcluder;
use PHPStan\File\FileHelper;
use PHPStan\ShouldNotHappenException;
use function count;
use function implode;
use function is_array;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * @phpstan-import-type ExpandedIgnoredErrorData from IgnoredErrorHelperResult
 */
final class IgnoredError
{

	/** preg_quote('\r'), which preg_quote('\r\n') starts with too */
	private const QUOTED_CARRIAGE_RETURN = '\\\\r';

	/**
	 * @param ExpandedIgnoredErrorData|string $ignoredError
	 */
	public static function getIgnoredErrorLabel(array|string $ignoredError): string
	{
		if (is_array($ignoredError) && !isset($ignoredError['message']) && isset($ignoredError['rawMessage'])) {
			return 'Ignored error';
		}

		return 'Ignored error pattern';
	}

	/**
	 * @param mixed[]|string $ignoredError
	 * @return string Representation of the ignored error
	 */
	public static function stringifyPattern($ignoredError): string
	{
		if (!is_array($ignoredError)) {
			return $ignoredError;
		}

		$message = '';
		if (isset($ignoredError['message'])) {
			$message = $ignoredError['message'];
		} elseif (isset($ignoredError['rawMessage'])) {
			$message = '"' . $ignoredError['rawMessage'] . '"';
		}
		if (isset($ignoredError['identifier'])) {
			if ($message === '') {
				$message = $ignoredError['identifier'];
			} else {
				$message = sprintf('%s (%s)', $message, $ignoredError['identifier']);
			}
		} elseif (isset($ignoredError['identifiers'])) {
			$identifierList = implode(', ', $ignoredError['identifiers']);
			if ($message === '') {
				$message = $identifierList;
			} else {
				$message = sprintf('%s (%s)', $message, $identifierList);
			}
		}

		if ($message === '') {
			throw new ShouldNotHappenException();
		}

		// ignore by path
		if (isset($ignoredError['path'])) {
			return sprintf('%s in path %s', $message, $ignoredError['path']);
		} elseif (isset($ignoredError['paths'])) {
			if (count($ignoredError['paths']) === 1) {
				return sprintf('%s in path %s', $message, implode(', ', $ignoredError['paths']));

			}
			return sprintf('%s in paths: %s', $message, implode(', ', $ignoredError['paths']));
		}

		return $message;
	}

	/**
	 * The only message shouldIgnore() can let through for these, null when there may be more of them.
	 * A message with '\r' in it, or one more "\n" at its end, can pass with another message here.
	 *
	 * Baselines are made of such entries, each '#^' . preg_quote($message, '#') . '$#'. With the message
	 * known, IgnoredErrorHelperResult looks the entries of an error up instead of trying them all.
	 */
	public static function getOnlyMatchedMessage(?string $ignoredErrorPattern, ?string $ignoredErrorMessage): ?string
	{
		if ($ignoredErrorMessage !== null) {
			return $ignoredErrorMessage;
		}
		if (
			$ignoredErrorPattern === null
			|| strlen($ignoredErrorPattern) < 4
			|| !str_starts_with($ignoredErrorPattern, '#^')
			|| !str_ends_with($ignoredErrorPattern, '$#')
			|| str_contains($ignoredErrorPattern, self::QUOTED_CARRIAGE_RETURN)
		) {
			return null;
		}

		$quotedMessage = substr($ignoredErrorPattern, 2, -2);
		$message = preg_replace('~\\\\(.)~s', '$1', $quotedMessage);
		if ($message === null || preg_quote($message, '#') !== $quotedMessage) {
			return null;
		}

		return $message;
	}

	/**
	 * @return bool To ignore or not to ignore?
	 */
	public static function shouldIgnore(
		FileHelper $fileHelper,
		Error $error,
		?string $ignoredErrorPattern,
		?string $ignoredErrorMessage,
		?string $identifier,
		?string $path,
	): bool
	{
		if ($identifier !== null) {
			if ($error->getIdentifier() !== $identifier) {
				return false;
			}
		}

		if ($ignoredErrorPattern !== null) {
			// normalize newlines to allow working with ignore-patterns independent of used OS newline-format
			// a baseline with thousands of entries runs this for every entry of the error's file,
			// so the common case - nothing to normalize, a valid pattern - does only the matching
			$errorMessage = $error->getMessage();
			if (str_contains($errorMessage, '\r')) {
				$errorMessage = str_replace(['\r\n', '\r'], '\n', $errorMessage);
			}
			if (str_contains($ignoredErrorPattern, self::QUOTED_CARRIAGE_RETURN)) {
				$ignoredErrorPattern = str_replace([preg_quote('\r\n'), preg_quote('\r')], preg_quote('\n'), $ignoredErrorPattern);
			}
			$matched = @preg_match($ignoredErrorPattern, $errorMessage);
			if ($matched === false) {
				// an invalid pattern or a PCRE runtime error: Strings::match() reports both as RegexpException
				$matched = Strings::match($errorMessage, $ignoredErrorPattern) !== null ? 1 : 0;
			}
			if ($matched === 0) {
				return false;
			}
		}

		if ($ignoredErrorMessage !== null) {
			if ($error->getMessage() !== $ignoredErrorMessage) {
				return false;
			}
		}

		if ($path !== null) {
			$fileExcluder = new FileExcluder($fileHelper, [$path]);
			$isExcluded = $fileExcluder->isExcludedFromAnalysing($error->getFilePath());
			if (!$isExcluded && $error->getTraitFilePath() !== null) {
				return $fileExcluder->isExcludedFromAnalysing($error->getTraitFilePath());
			}

			return $isExcluded;
		}

		return true;
	}

}
