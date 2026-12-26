<?php declare(strict_types = 1);

namespace SwitchConditionSubjectSideEffects;

function state(): void
{
	$state = 0;
	while (true) {
		switch ($state++) {
			case 0:
				echo 'first';
				break;
			case 1:
				echo 'second';
				break;
			default:
				return;
		}
	}
}

/** @param array{'add'|'remove', int} $command */
function command(array $command): void
{
	switch (array_shift($command)) {
		case 'add':
			echo $command[0];
			break;
		case 'remove':
			echo -$command[0];
			break;
	}
}

/** @param array{'add', int} $command */
function impossibleCase(array $command): void
{
	switch ($name = array_shift($command)) {
		case 'update':
			echo $name;
			break;
		case 'add':
			echo $command[0];
			break;
	}
}
