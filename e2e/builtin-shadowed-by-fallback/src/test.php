<?php

\PHPStan\dumpType(str_starts_with('abc', 'a'));
\PHPStan\dumpType(str_contains('abc', 'b'));
\PHPStan\dumpType(mb_str_pad('a', 3));
\PHPStan\dumpType(sapi_windows_set_ctrl_handler(null));

$first = array_first([1, 2, 3], static fn (int $value): bool => $value > 1, 0);

$url = new \Uri\WhatWg\Url('https://example.com');
\PHPStan\dumpType($url->equals($url));
$url->copy();

(new Collator('en'))->compareIgnoringCase('a', 'B');

function (ValueError $error): void {
	$error->getValue();
};
