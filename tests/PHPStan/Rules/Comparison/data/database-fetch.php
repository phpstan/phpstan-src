<?php declare(strict_types = 1);

namespace DatabaseFetch;

use PDOStatement;
use PgSql\Result;

function countAfterHeader(PDOStatement $stmt): int
{
	if ($stmt->fetch() === false) {
		return 0;
	}

	$count = 0;
	while ($stmt->fetch() !== false) {
		$count++;
	}

	return $count;
}

/** @return array<int|string, string|null>|null */
function secondRow(Result $result): ?array
{
	if (pg_fetch_assoc($result) === false) {
		return null;
	}

	$second = pg_fetch_assoc($result);
	if ($second === false) {
		return null;
	}

	return $second;
}
