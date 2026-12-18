<?php

namespace Bug16035;

class P1 {}
class P2 {}

function f(): void
{
	foreach ([P1::class, P2::class] as $plugin) {
		if (defined($plugin . '::EXTRA')) {
			echo $plugin::EXTRA; // accepted
		}
		if (defined("$plugin::EXTRA")) {
			echo $plugin::EXTRA;
		}
		if (defined(sprintf('%s::EXTRA', $plugin))) {
			echo $plugin::EXTRA;
		}
		$name = $plugin . '::EXTRA';
		if (defined($name)) {
			echo $plugin::EXTRA;
		}
	}

	$one = P1::class;
	if (defined($one . '::EXTRA')) {
		echo $one::EXTRA;
	}
}

/** @param class-string<P1> $plugin */
function guardsThatDoNotNameTheAccess(string $plugin): void
{
	if (defined("$plugin::OTHER")) {
		echo $plugin::EXTRA;
	}
	if (defined(sprintf('%s::OTHER', $plugin))) {
		echo $plugin::EXTRA;
	}
	if (defined(sprintf('%s::%s', 'EXTRA', $plugin))) {
		echo $plugin::EXTRA;
	}
	if (defined("Bug16035\\$plugin::EXTRA")) {
		echo $plugin::EXTRA;
	}
	if (defined("{$plugin}::EXTRA")) {
		echo $plugin::EXTRA;
	}
	echo $plugin::EXTRA;
}

/** @param class-string<P1> $plugin */
function guardsResolvedThroughTypes(string $plugin): void
{
	if (defined(sprintf('%2$s::EXTRA', 'unused', $plugin))) {
		echo $plugin::EXTRA;
	}
	$suffix = '::EXTRA';
	if (defined($plugin . $suffix)) {
		echo $plugin::EXTRA;
	}
	if (defined(sprintf('%1$s::EXTRA', 'Bug16035\P2', $plugin))) {
		echo $plugin::EXTRA;
	}
	if (defined(sprintf('%s::%s', $plugin, 'EXTRA'))) {
		echo $plugin::EXTRA;
	}
}
