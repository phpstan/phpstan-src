<?php

namespace ClassConstantPhpDocReadsItself;

use function PHPStan\Testing\assertType;


function constantItselfFirst(): void
{
	assertType("'new'", Status::DEFAULT);
	assertType("array{'new', 'active'}", Status::OPEN);
	assertType("array{'new', 'active', 'done'}", Status::ALL);
}

function throughObjectFirst(StatusOfObject $status): void
{
	assertType("'active'|'done'|'new'", $status::DEFAULT);
	assertType("array{'new', 'active'}", StatusOfObject::OPEN);
	assertType("array{'new', 'active', 'done'}", StatusOfObject::ALL);
}

function throughFinalObjectFirst(FinalStatus $status): void
{
	assertType("'new'", $status::DEFAULT);
	assertType("array{'new', 'active'}", FinalStatus::OPEN);
	assertType("array{'new', 'active', 'done'}", FinalStatus::ALL);
}

function listFirst(ListedStatus $status): void
{
	assertType("array{'new', 'active'}", ListedStatus::OPEN);
	assertType("'new'", ListedStatus::DEFAULT);
	assertType("'active'|'done'|'new'", $status::DEFAULT);
}

class Status
{

	/** @var value-of<self::ALL> */
	const DEFAULT = 'new';
	const OPEN = [self::DEFAULT, 'active'];
	const ALL = [...self::OPEN, 'done'];

}

class StatusOfObject
{

	/** @var value-of<self::ALL> */
	const DEFAULT = 'new';
	const OPEN = [self::DEFAULT, 'active'];
	const ALL = [...self::OPEN, 'done'];

}

final class FinalStatus
{

	/** @var value-of<self::ALL> */
	const DEFAULT = 'new';
	const OPEN = [self::DEFAULT, 'active'];
	const ALL = [...self::OPEN, 'done'];

}

class ListedStatus
{

	/** @var value-of<self::ALL> */
	const DEFAULT = 'new';
	const OPEN = [self::DEFAULT, 'active'];
	const ALL = [...self::OPEN, 'done'];

}
