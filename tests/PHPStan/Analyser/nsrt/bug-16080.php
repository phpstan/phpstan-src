<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug16080Types;

use function PHPStan\Testing\assertType;

function relay(\Relay\Relay $relay): void
{
	if ($relay->isConnected()) {
		return;
	}

	$relay->connect('localhost');
	assertType('bool', $relay->isConnected());
}

function cluster(\Relay\Cluster $cluster): void
{
	if ($cluster->getLastError() !== null) {
		return;
	}

	$cluster->get('key');
	assertType('string|null', $cluster->getLastError());
}

function sentinel(\Relay\Sentinel $sentinel): void
{
	if ($sentinel->getLastError() !== null) {
		return;
	}

	$sentinel->ping();
	assertType('string|null', $sentinel->getLastError());
}
