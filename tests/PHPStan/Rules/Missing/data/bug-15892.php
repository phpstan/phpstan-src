<?php

namespace Bug15892;

function signSwitch(int $n): string
{
	switch (true) {
		case $n < 0:
			return 'negative';
		case $n >= 0:
			return 'non-negative';
	}
}

function signIf(int $n): string
{
	if ($n < 0) {
		return 'negative';
	} elseif ($n >= 0) {
		return 'non-negative';
	}
}

function bodyFallsThroughIntoAlwaysMatchingCase(int $n): string
{
	$s = 'negative';
	switch (true) {
		case $n < 0:
			$s .= '!';
		case $n >= 0:
			return $s;
	}
}

function notExhaustive(int $n): string
{
	switch (true) {
		case $n < 0:
			return 'negative';
		case $n > 0:
			return 'positive';
	}
}

function alwaysMatchingCaseBreaks(int $n): string
{
	switch (true) {
		case $n < 0:
			return 'negative';
		case $n >= 0:
			break;
	}
}
