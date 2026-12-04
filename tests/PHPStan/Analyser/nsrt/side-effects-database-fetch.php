<?php // lint >= 8.1

declare(strict_types = 1);

namespace SideEffectsDatabaseFetch;

use mysqli;
use mysqli_result;
use mysqli_stmt;
use PDOStatement;
use PgSql\Result;
use function PHPStan\Testing\assertType;

class Foo
{

	public function pdo(PDOStatement $stmt): void
	{
		if ($stmt->fetch() === false) {
			assertType('mixed', $stmt->fetch());
		}
		if ($stmt->fetchColumn() === false) {
			assertType('int|string|false|null', $stmt->fetchColumn());
		}
		if ($stmt->fetchObject() === false) {
			assertType('stdClass|false', $stmt->fetchObject());
		}
		if ($stmt->fetchAll() === []) {
			assertType('array', $stmt->fetchAll());
		}
		if ($stmt->nextRowset() === true) {
			assertType('bool', $stmt->nextRowset());
		}
	}

	public function mysqli(mysqli $mysqli, mysqli_result $result, mysqli_stmt $stmt): void
	{
		if ($result->fetch_all() === []) {
			assertType('list<array>', $result->fetch_all());
		}
		if ($result->fetch_array() === null) {
			assertType('array|false|null', $result->fetch_array());
		}
		if ($result->fetch_assoc() === null) {
			assertType('array<string, float|int|string|null>|false|null', $result->fetch_assoc());
		}
		if ($result->fetch_column() === false) {
			assertType('float|int|string|false|null', $result->fetch_column());
		}
		if ($result->fetch_field() === false) {
			assertType('(object{name: string, orgname: string, table: string, orgtable: string, def: string, db: string, catalog: \'def\', max_length: 0, length: int, charsetnr: string, flags: int, type: int, decimals: int}&stdClass)|false', $result->fetch_field());
		}
		if ($result->fetch_object() === null) {
			assertType('stdClass|false|null', $result->fetch_object());
		}
		if ($result->fetch_row() === null) {
			assertType('array|null', $result->fetch_row());
		}
		if ($stmt->fetch() === null) {
			assertType('bool|null', $stmt->fetch());
		}
		if ($stmt->next_result() === false) {
			assertType('bool', $stmt->next_result());
		}
		if ($mysqli->next_result() === false) {
			assertType('bool', $mysqli->next_result());
		}
	}

	public function pgsql(Result $result): void
	{
		if (pg_fetch_array($result) === false) {
			assertType('array<int|string, string|null>|false', pg_fetch_array($result));
		}
		if (pg_fetch_assoc($result) === false) {
			assertType('array<int|string, string|null>|false', pg_fetch_assoc($result));
		}
		if (pg_fetch_object($result) === false) {
			assertType('object|false', pg_fetch_object($result));
		}
		if (pg_fetch_result($result, 0) === null) {
			assertType('string|false|null', pg_fetch_result($result, 0));
		}
		if (pg_fetch_row($result) === false) {
			assertType('array<int|string, string|null>|false', pg_fetch_row($result));
		}
	}

}
