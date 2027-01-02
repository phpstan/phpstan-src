<?php // lint >= 8.1

declare(strict_types = 1);

namespace SideEffectsDatabaseFetch;

use mysqli;
use mysqli_result;
use mysqli_stmt;
use PDOStatement;
use PgSql\Connection;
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
			assertType('array|false|null', $result->fetch_row());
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

	/**
	 * An explicit row returns the same value on every call.
	 */
	public function pgsqlResultOfGivenRow(Result $result): void
	{
		if (pg_fetch_result($result, 0, 'id') === null) {
			return;
		}

		$id = pg_fetch_result($result, 0, 'id');
		assertType('string|false', $id);
	}

	public function pgsqlRowOfGivenRow(Result $result): void
	{
		if (pg_fetch_array($result, 0) !== false) {
			assertType('array<int|string, string|null>', pg_fetch_array($result, 0));
		}
		if (pg_fetch_assoc($result, 0) !== false) {
			assertType('array<int|string, string|null>', pg_fetch_assoc($result, 0));
		}
		if (pg_fetch_row($result, 0) !== false) {
			assertType('array<int|string, string|null>', pg_fetch_row($result, 0));
		}
		if (pg_fetch_result(row: 0, field: 'id', result: $result) === null) {
			assertType('null', pg_fetch_result(row: 0, field: 'id', result: $result));
		}
	}

	/**
	 * @param array{}|array{string} $rest
	 */
	public function pgsqlUnpackedArguments(Result $result, array $rest): void
	{
		// the two-argument form when $rest is empty
		if (pg_fetch_result($result, 0, ...$rest) === null) {
			assertType('string|false|null', pg_fetch_result($result, 0, ...$rest));
		}
	}

	public function columnCountAfterFetch(PDOStatement $stmt): void
	{
		if ($stmt->columnCount() !== 1) {
			return;
		}

		assertType('1', $stmt->columnCount());
		$stmt->fetchColumn();
		assertType('int<0, max>', $stmt->columnCount());
	}

	public function mysqliStatementMoreResults(mysqli_stmt $stmt): void
	{
		if ($stmt->more_results() === false) {
			assertType('bool', $stmt->more_results());
		}
	}

	public function pgsqlResultOfNextRow(Result $result, ?int $row): void
	{
		if (pg_fetch_result($result, null, 'id') === null) {
			assertType('string|false|null', pg_fetch_result($result, null, 'id'));
		}
		if (pg_fetch_result($result, $row, 'id') === null) {
			assertType('string|false|null', pg_fetch_result($result, $row, 'id'));
		}
		if (pg_fetch_result($result, 'id') === null) {
			assertType('string|false|null', pg_fetch_result($result, 'id'));
		}
	}

	public function mysqliResults(mysqli $mysqli, mysqli_stmt $stmt): void
	{
		if ($mysqli->more_results() === false) {
			assertType('bool', $mysqli->more_results());
		}
		if ($mysqli->reap_async_query() === false) {
			assertType('mysqli_result|false', $mysqli->reap_async_query());
		}
		if ($mysqli->store_result() === false) {
			assertType('mysqli_result|false', $mysqli->store_result());
		}
		if ($mysqli->use_result() === false) {
			assertType('mysqli_result|false', $mysqli->use_result());
		}
		if ($stmt->get_result() === false) {
			assertType('mysqli_result|false', $stmt->get_result());
		}
	}

	public function pgsqlConnection(Connection $connection): void
	{
		if (pg_get_notify($connection) === false) {
			assertType('array<int|string, int|string>|false', pg_get_notify($connection));
		}
		if (pg_get_result($connection) === false) {
			assertType('PgSql\\Result|false', pg_get_result($connection));
		}
	}

	/**
	 * @param resource $statement
	 */
	public function oci($statement): void
	{
		if (oci_fetch($statement) === false) {
			assertType('bool', oci_fetch($statement));
		}
		if (oci_fetch_all($statement, $output) === 0) {
			assertType('int', oci_fetch_all($statement, $output));
		}
		if (oci_fetch_array($statement) === false) {
			assertType('array|false', oci_fetch_array($statement));
		}
		if (oci_fetch_assoc($statement) === false) {
			assertType('array|false', oci_fetch_assoc($statement));
		}
		if (oci_fetch_object($statement) === false) {
			assertType('stdClass|false', oci_fetch_object($statement));
		}
		if (oci_fetch_row($statement) === false) {
			assertType('array|false', oci_fetch_row($statement));
		}
		if (oci_get_implicit_resultset($statement) === false) {
			assertType('resource|false', oci_get_implicit_resultset($statement));
		}
	}

	/**
	 * @param resource $statement
	 */
	public function sqlsrv($statement): void
	{
		if (sqlsrv_fetch($statement) === false) {
			assertType('bool|null', sqlsrv_fetch($statement));
		}
		if (sqlsrv_fetch_array($statement) === false) {
			assertType('array|false|null', sqlsrv_fetch_array($statement));
		}
		if (sqlsrv_fetch_object($statement) === false) {
			assertType('object|false|null', sqlsrv_fetch_object($statement));
		}
		if (sqlsrv_next_result($statement) === false) {
			assertType('bool|null', sqlsrv_next_result($statement));
		}
	}

	/**
	 * @param resource $statement
	 */
	public function db2($statement): void
	{
		if (db2_fetch_array($statement) === false) {
			assertType('non-empty-list<mixed>|false', db2_fetch_array($statement));
		}
		if (db2_fetch_assoc($statement) === false) {
			assertType('non-empty-array<string, mixed>|false', db2_fetch_assoc($statement));
		}
		if (db2_fetch_both($statement) === false) {
			assertType('array|false', db2_fetch_both($statement));
		}
		if (db2_fetch_object($statement) === false) {
			assertType('stdClass|false', db2_fetch_object($statement));
		}
		if (db2_fetch_row($statement) === false) {
			assertType('bool', db2_fetch_row($statement));
		}
		if (db2_next_result($statement) === false) {
			assertType('resource|false', db2_next_result($statement));
		}
	}

}
