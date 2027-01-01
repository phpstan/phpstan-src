<?php

if (!\function_exists('\\str_ends_with')) {
	function str_ends_with(string $haystack, string $needle): bool
	{
		return $needle === '' || substr($haystack, -strlen($needle)) === $needle;
	}
}

if (!class_exists('\\ValueError', false)) {
	class ValueError extends Error
	{
	}
}

if (!class_exists('\\Stringable', false)) {
	interface Stringable
	{
		public function __toString(): string;
	}
}
