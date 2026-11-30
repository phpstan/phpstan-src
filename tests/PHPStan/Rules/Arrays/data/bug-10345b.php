<?php

declare(strict_types = 1);

namespace Bug10345b;

use stdClass;

$container = new stdClass();
$container->items = [];

$func = function() use ($container): void {
	foreach ($container->items as $item) {}
};

$container->items[] = '1';

$func();

