<?php

// The shape of league/uri-polyfill: the class is declared for PHP versions without ext/uri
namespace Uri\WhatWg;

if (\PHP_VERSION_ID < 80500) {
	final class Url
	{

		public function __construct(string $uri)
		{
		}

		public function toAsciiString(): string
		{
			return '';
		}

		public function copy(): self
		{
			return clone $this;
		}

	}
}
