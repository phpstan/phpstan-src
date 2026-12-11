<?php // lint >= 8.0

namespace Bug15998;

class A { /** @var array<int> */ public array $stmts = []; }
class B { /** @var array<int>|null */ public ?array $stmts = null; }

function f(A|B $node, int $key): void
{
	$prev = $node->stmts[$key] ?? null;
	if ($prev === null) {
		return;
	}
	unset($node->stmts[$key]);
}

class C { /** @var array<int> */ public array $items = []; }
class D { /** @var array<int|null> */ public array $items = []; }

function g(C|D $node): void
{
	array_splice($node->items, 1);
	sort($node->items);
	$node->items[] = 1;
	$node->items[] = 'string';
}
