<?php declare(strict_types = 1);

namespace UnsetInFinally;

function always(): void
{
	$x = 1;
	try {
		echo 'x';
	} finally {
		unset($x);
	}
	echo $x;
}

function sometimes(bool $b): void
{
	$x = 1;
	try {
		echo 'x';
	} finally {
		if ($b) {
			unset($x);
		}
	}
	echo $x;
}

function assignedAgain(): void
{
	$x = 1;
	try {
		echo 'x';
	} finally {
		unset($x);
		$x = 1;
	}
	echo $x;
}

function beforeBreak(): void
{
	$x = 1;
	while (true) {
		try {
			break;
		} finally {
			unset($x);
		}
	}
	echo $x;
}

function definedByFinallyBeforeBreak(bool $b): void
{
	while (true) {
		try {
			if ($b) {
				break;
			}
			$x = 1;
			break;
		} finally {
			$x = 1;
		}
	}
	echo $x;
}
