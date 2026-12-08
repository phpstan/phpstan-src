<?php

// Analysed for PHP 7.4 to 8.6. Not linted or autoloaded, as it redeclares built-ins.

namespace {

	// maybe: PHP 7.4 lacks str_contains(), 8.0 and later have it
	function str_contains($haystack, $needle)
	{
		return strpos($haystack, $needle) !== false;
	}

	// maybe: the version is only narrowed for the functions in the branches
	class Error
	{
	}

	interface Stringable
	{
	}

	if (PHP_VERSION_ID < 80000) {
		// no: only PHP 7.4 gets here
		function str_starts_with($haystack, $needle)
		{
			return strpos($haystack, $needle) === 0;
		}

		class ValueError extends Error
		{
		}
	}

	if (PHP_VERSION_ID < 80500) {
		// no: array_first() is new in PHP 8.5
		function array_first(array $array)
		{
			return $array === [] ? null : $array[array_key_first($array)];
		}
	}

	if (PHP_VERSION_ID >= 80000) {
		// yes: every PHP version that gets here has them
		function str_ends_with($haystack, $needle)
		{
			return true;
		}

		final class Attribute
		{
		}
	}

	if (PHP_VERSION_ID >= 80400) {
		// yes
		enum RoundingMode
		{
		}

		// yes: new in PHP 8.4
		function array_any(array $array, callable $callback)
		{
			return false;
		}

		// maybe: PHP 8.5 adds it
		function array_last(array $array)
		{
			return $array === [] ? null : $array[array_key_last($array)];
		}
	}

	if (PHP_VERSION_ID >= 80000) {
		// no: guarded
		if (!function_exists('str_ends_with')) {
			function str_ends_with($haystack, $needle)
			{
				return true;
			}
		}

		if (!\function_exists('str_ends_with')) {
			function str_ends_with($haystack, $needle)
			{
				return true;
			}
		}

		if (!class_exists('UnhandledMatchError')) {
			class UnhandledMatchError extends Error
			{
			}
		}

		if (!class_exists('UnhandledMatchError', false)) {
			class UnhandledMatchError extends Error
			{
			}
		}

		if (!class_exists(\UnhandledMatchError::class)) {
			class UnhandledMatchError extends Error
			{
			}
		}

		if (!interface_exists('Stringable')) {
			interface Stringable
			{
			}
		}

		if (!interface_exists('Stringable', false)) {
			interface Stringable
			{
			}
		}

		// no: not every build has them
		function mb_str_pad(string $string, int $length)
		{
			return $string;
		}

		function symlink(string $target, string $link)
		{
			return false;
		}

		class DOMDocument
		{
		}

		// no: a method is not a function
		new class {
			public function str_contains()
			{
			}
		};
	}

}

namespace RedeclaredBuiltins {

	// no: a namespaced name
	function str_contains($haystack, $needle)
	{
		return false;
	}

}

namespace {

	if (PHP_VERSION_ID < 80000) {
		return;
	}

	if (class_exists('PhpToken', false)) {
		return;
	}

	// no: the file returns before it when PHP has it
	class PhpToken
	{
	}

	// yes: PHP 8.0 and later declare it at compile time, before the file returns
	function fdiv(float $num1, float $num2)
	{
		return $num1 / $num2;
	}

}
