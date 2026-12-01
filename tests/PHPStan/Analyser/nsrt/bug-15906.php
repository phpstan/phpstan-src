<?php declare(strict_types = 1);

namespace Bug15906;

use function PHPStan\Testing\assertType;

/**
 * @param array{a?: int, b?: int} $d
 */
function foo(array $d): int
{
	if (!isset($d['a'])) {
		$d['a'] = 1;
	}
	if (!isset($d['b'])) {
		$d['b'] = 1;
	}
	assertType('array{a: int, b: int}', $d);

	$d['a'] = 2;
	assertType('array{a: 2, b: int}', $d);

	return $d['b'];
}

/** @param array{id?: int} $tkt */
function f(array $tkt, bool $b): void
{
	$tkt['flag'] = false;
	if (isset($tkt['id'])) {
		assertType('array{id: int, flag: false}', $tkt);
		$tkt['flag'] = $b;
		assertType('array{id: int, flag: bool}', $tkt);
		echo $tkt['id'];
	}
}

class Newsletter { public function getId(): ?int { return 1; } }
class Task { public function getNewsletter(): ?Newsletter { return null; } }

/**
 * @param Task[] $tasks
 * @param int[] $ids
 */
function g(array $tasks, array $ids): void {
	/** @var array<int, array{newsletter: Newsletter, tasks: Task[]}> $held */
	$held = [];
	foreach ($tasks as $task) {
		$n = $task->getNewsletter();
		if ($n instanceof Newsletter) {
			$held[(int)$n->getId()]['newsletter'] = $n;
			$held[(int)$n->getId()]['tasks'][] = $task;
		}
	}
	assertType('array<int, array{newsletter: Bug15906\Newsletter, tasks: array<Bug15906\Task>}>', $held);
	foreach ($ids as $id) {
		if (!isset($held[$id])) {
			continue;
		}
		var_dump($held[$id]['newsletter'], $held[$id]['tasks']);
	}
}

/** @param list<array{option_id: string, title: string}> $rows */
function h(array $rows): void
{
	$fieldnames = ['option_id', 'title'];
	$types = [];
	foreach ($rows as $ll) {
		foreach ($fieldnames as $val) {
			$types[$ll['option_id']][$val] = $ll[$val];
		}
	}
	assertType('array<string, array{option_id: string, title: string}>', $types);
	foreach ($types as $t) {
		echo $t['option_id'], $t['title'];
	}
}
