<?php // lint >= 8.0

namespace Bug16019;

use PDO;
use PDOStatement;

class MyPdo extends PDO
{

	public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
	{
		return new PDOStatement();
	}

}

class MyPdoChild extends MyPdo
{

	public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
	{
		return false;
	}

}

class MyPdoWithoutChild extends PDO
{

	public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
	{
		return new PDOStatement();
	}

}
