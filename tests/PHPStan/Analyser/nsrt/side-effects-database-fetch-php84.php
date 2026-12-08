<?php // lint >= 8.4

declare(strict_types = 1);

namespace SideEffectsDatabaseFetchPhp84;

use Odbc\Result;
use Pdo\Pgsql;
use function PHPStan\Testing\assertType;

class Foo
{

	public function odbc(Result $result): void
	{
		if (odbc_fetch_array($result) === false) {
			assertType('array|false', odbc_fetch_array($result));
		}
		if (odbc_fetch_into($result, $row) === false) {
			assertType('int|false', odbc_fetch_into($result, $row));
		}
		if (odbc_fetch_object($result) === false) {
			assertType('stdClass|false', odbc_fetch_object($result));
		}
		if (odbc_fetch_row($result) === false) {
			assertType('bool', odbc_fetch_row($result));
		}
		if (odbc_next_result($result) === false) {
			assertType('bool', odbc_next_result($result));
		}
	}

	public function pdoPgsqlNotify(Pgsql $pdo): void
	{
		if ($pdo->getNotify() === false) {
			assertType('array|false', $pdo->getNotify());
		}
	}

}
