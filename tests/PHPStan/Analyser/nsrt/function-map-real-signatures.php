<?php

namespace FunctionMapRealSignatures;

use ArrayIterator;
use ArrayObject;
use DateTimeZone;
use DOMCharacterData;
use IntlChar;
use IntlTimeZone;
use NumberFormatter;
use SplFileObject;
use SplMinHeap;
use SplPriorityQueue;
use ZipArchive;
use mysqli_stmt;
use function PHPStan\Testing\assertType;

/**
 * @param ArrayObject<int, string> $object
 * @param ArrayIterator<int, string> $iterator
 */
function sorting(ArrayObject $object, ArrayIterator $iterator): void
{
	assertType('true', $object->asort());
	assertType('true', $object->natsort());
	assertType('true', $object->uasort(static fn (string $a, string $b): int => $a <=> $b));
	assertType('true', $iterator->ksort());
	assertType('true', $iterator->uksort(static fn (int $a, int $b): int => $a <=> $b));
}

/**
 * @param SplMinHeap<int> $heap
 * @param SplPriorityQueue<int, int> $queue
 */
function spl(SplMinHeap $heap, SplPriorityQueue $queue, SplFileObject $file): void
{
	assertType('bool', $heap->isCorrupted());
	assertType('int', $queue->setExtractFlags(SplPriorityQueue::EXTR_BOTH));
	assertType('true', $queue->recoverFromCorruption());
	assertType('(int|false)', $file->getCTime());
}

function failures(ZipArchive $zip, DateTimeZone $timeZone): void
{
	assertType('NumberFormatter|null', NumberFormatter::create('en', NumberFormatter::DECIMAL));
	assertType('string|false', IntlTimeZone::getRegion('Europe/Prague'));
	assertType('string|null', IntlChar::chr(0x110000));
	assertType('int|null', IntlChar::ord('ab'));
	assertType('bool|null', IntlChar::isalpha(0x110000));
	assertType('int|false|null', IntlChar::digit('x'));
	assertType('list<array{ts: int, time: string, offset: int, isdst: bool, abbr: string}>|false', $timeZone->getTransitions());
	assertType('string|false', $zip->getArchiveComment());
	assertType('array|false', $zip->addGlob('*.txt'));
}

function characterData(DOMCharacterData $data): void
{
	assertType('true', $data->appendData('foo'));
}

function writtenByReference(): void
{
	$state = 'state';
	sodium_crypto_secretstream_xchacha20poly1305_push($state, 'message');
	assertType('mixed', $state);

	$number = 'number';
	sodium_add($number, 'number');
	assertType('mixed', $number);
}

function readByReference(mysqli_stmt $statement, string $name, int $age): void
{
	$statement->bind_param('s', $name);
	assertType('string', $name);

	mysqli_stmt_bind_param($statement, 'si', $name, $age);
	assertType('string', $name);
	assertType('int', $age);
}
