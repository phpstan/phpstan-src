<?php

namespace ResultCacheE2EReorderedSymbols;

final class Members
{

	public int $first = 1;

	public string $second = 'foo';

	public function getFirst(): int
	{
		return $this->first;
	}

	public function getSecond(): string
	{
		return $this->second;
	}

}
