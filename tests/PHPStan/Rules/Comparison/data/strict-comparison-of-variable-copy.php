<?php // lint >= 8.0

namespace StrictComparisonOfVariableCopy;

/**
 * From url_to_postid() in WordPress. $request is a copy of $url and the loop writes neither of them.
 *
 * @param array<string, string> $rewrite
 */
function urlToPostId(string $url, array $rewrite): int
{
	$url = trim($url, '/');

	$request = $url;

	$request_match = $request;
	foreach ($rewrite as $match => $query) {
		if (!empty($url) && ($url !== $request) && str_starts_with($match, $url)) {
			$request_match = $url . '/' . $request;
		}

		if (preg_match("#^$match#", $request_match, $matches)) {
			return (int) $matches[0];
		}
	}

	return 0;
}

/**
 * @param array<string, string> $rewrite
 */
function urlChangesInLoop(string $url, array $rewrite): int
{
	$url = trim($url, '/');

	$request = $url;

	$request_match = $request;
	foreach ($rewrite as $match => $query) {
		if (!empty($url) && ($url !== $request) && str_starts_with($match, $url)) {
			$request_match = $url . '/' . $request;
		}

		if (preg_match("#^$match#", $request_match, $matches)) {
			return (int) $matches[0];
		}

		$url = trim($query, '/');
	}

	return 0;
}

/**
 * @param array<string, string> $rewrite
 */
function requestChangesBeforeLoop(string $url, array $rewrite, bool $index): int
{
	$url = trim($url, '/');

	$request = $url;
	if ($index) {
		$request = 'index.php/' . $request;
	}

	foreach ($rewrite as $match => $query) {
		if (!empty($url) && ($url !== $request) && str_starts_with($match, $url)) {
			return 1;
		}
	}

	return 0;
}
