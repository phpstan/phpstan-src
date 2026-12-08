<?php

declare(strict_types = 1);

namespace Bug11468;

use function PHPStan\Testing\assertType;

/** @phpstan-impure */
$push = static function($value) use (&$datas):void {
	$datas[] = $value;
};

$datas = [];

$push(1);

assertType('list', $datas);
foreach($datas as $value) {
	echo $value . "\n";
}
