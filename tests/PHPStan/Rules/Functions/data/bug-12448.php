<?php declare(strict_types = 1);

namespace Bug12448;

interface AI {}
interface BI {}
interface CI {}

$consumers = [
	static function (AI $ai): void { var_dump($ai); },
	static function (BI $bi): void { var_dump($bi); },
];

foreach ($consumers as $consumer) {
	// Possible value
	$consumer(new class implements AI, BI {});

	// Also possible value
	$consumer(new class implements AI, BI, CI {});

	// Must be impossible
	$consumer(new class implements AI {});

	// Must be impossible too
	$consumer(new class implements BI {});

	// Obviously impossible
	$consumer(new class implements CI {});
}

