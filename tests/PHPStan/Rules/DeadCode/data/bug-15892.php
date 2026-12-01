<?php

namespace Bug15892Unreachable;

function signSwitch(int $n): string
{
	switch (true) {
		case $n < 0:
			return 'negative';
		case $n >= 0:
			return 'non-negative';
	}

	return 'implicit default';
}

function fallsThroughIntoAlwaysMatchingCase(int $n): string
{
	switch (true) {
		case $n < 0:
		case $n >= 0:
			return 'any';
	}

	return 'implicit default';
}

function notExhaustive(int $n): string
{
	switch (true) {
		case $n < 0:
			return 'negative';
		case $n > 0:
			return 'positive';
	}

	return 'zero';
}

function alwaysMatchingCaseBreaks(int $n): string
{
	switch (true) {
		case $n < 0:
			return 'negative';
		case $n >= 0:
			break;
	}

	return 'non-negative';
}

function throwsBelow(int $n): string
{
	switch (true) {
		case $n < 0:
			return 'negative';
		case $n >= 0:
			return 'non-negative';
	}

	throw new \LogicException();
}

function statementBelow(int $n): string
{
	switch (true) {
		case $n < 0:
			return 'negative';
		case $n >= 0:
			return 'non-negative';
	}

	$s = 'unreachable';
	return $s;
}

function codeBelowImplicitDefault(int $n): string
{
	switch (true) {
		case $n < 0:
			return 'negative';
		case $n >= 0:
			return 'non-negative';
	}

	throw new \LogicException();
	return 'unreachable';
}

function returnBelowDefaultCase(int $n): string
{
	switch (true) {
		case $n < 0:
			return 'negative';
		default:
			return 'non-negative';
	}

	return 'unreachable';
}
