<?php

// The shape of mpdf/mpdf's src/functions.php: untyped fallbacks
// in a file whose path does not say "polyfill"

if (!function_exists('str_starts_with')) {
	function str_starts_with($haystack, $needle)
	{
		return strpos($haystack, $needle) === 0;
	}
}

// mbstring can be left out of a PHP build, so this fallback can be the one that runs
if (!function_exists('mb_str_pad')) {
	function mb_str_pad($string, $length, $pad_string = ' ', $pad_type = STR_PAD_RIGHT, $encoding = null)
	{
		return str_pad($string, $length, $pad_string, $pad_type);
	}
}

// standard compiles it on Windows only, so on other systems this fallback is the one that runs
if (!function_exists('sapi_windows_set_ctrl_handler')) {
	function sapi_windows_set_ctrl_handler($handler, $add = true)
	{
		return false;
	}
}
