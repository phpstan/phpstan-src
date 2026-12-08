<?php

// The shape of laravel/helpers: a helper that PHP 8.5 adds natively with one parameter
if (!function_exists('array_first')) {
	/**
	 * @param  iterable<mixed>  $array
	 * @param  mixed  $default
	 * @return mixed
	 */
	function array_first($array, ?callable $callback = null, $default = null)
	{
		foreach ($array as $key => $value) {
			if ($callback === null || $callback($value, $key)) {
				return $value;
			}
		}

		return $default;
	}
}
