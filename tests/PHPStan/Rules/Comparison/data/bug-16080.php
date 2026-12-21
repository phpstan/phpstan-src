<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug16080;

use Relay\Relay;

function relay(Relay $relay): void
{
	if ($relay->isConnected()) {
		return;
	}

	$relay->connect('localhost');

	if (!$relay->isConnected()) {
		throw new \RuntimeException();
	}
}

function redis(\Redis $redis): void
{
	if ($redis->isConnected()) {
		return;
	}

	$redis->connect('localhost');

	if (!$redis->isConnected()) {
		throw new \RuntimeException();
	}
}

/**
 * @param array{persistent_id?: string} $params
 */
function initializeRedis(\Redis|Relay $redis, string $host, int $port, array $params): \Redis|Relay
{
	if ($redis->isConnected()) {
		return $redis;
	}

	$connect = isset($params['persistent_id']) ? 'pconnect' : 'connect';

	@$redis->{$connect}($host, $port);

	$error = null;
	set_error_handler(static function ($type, $msg) use (&$error) {
		$error = $msg;
		return true;
	});

	try {
		$isConnected = $redis->isConnected();
	} finally {
		restore_error_handler();
	}

	if (!$isConnected) {
		throw new \InvalidArgumentException('Redis connection failed: ' . $error);
	}

	return $redis;
}
