<?php

namespace Bug14534;

function test(\SplFileObject $spl): bool
{
	if ($spl->key() === 1) {
		return $spl->key() === 1;
	}

	return false;
}

function test2(\SplTempFileObject $spl): bool
{
	if ($spl->key() === 1) {
		return $spl->key() === 1;
	}

	return false;
}

/** @implements \Iterator<int, int> */
class LibraryIterator implements \Iterator
{

	#[\ReturnTypeWillChange]
	public function current()
	{
		return 1;
	}

	#[\ReturnTypeWillChange]
	public function key()
	{
		return rand(0, 5);
	}

	public function next(): void
	{
	}

	public function rewind(): void
	{
	}

	public function valid(): bool
	{
		return true;
	}

}

function test3(LibraryIterator $iterator): bool
{
	if ($iterator->key() === 1) {
		return $iterator->key() === 1;
	}

	return false;
}
