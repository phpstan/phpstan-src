<?php

// a guarded fallback in the analysed project itself
if (!function_exists('str_contains')) {
	function str_contains(string $haystack, string $needle): ?bool
	{
		if ($haystack === '') {
			return null;
		}

		return $needle === '' || strpos($haystack, $needle) !== false;
	}
}

if (!class_exists('ValueError', false)) {
	class ValueError extends Error
	{

		public function getValue(): string
		{
			return '';
		}

	}
}
