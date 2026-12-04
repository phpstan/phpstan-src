<?php declare(strict_types = 1);

namespace HeadersKeepNarrowedSuperglobals;

function login(string $token): void
{
}

function handle(): void
{
	if (!isset($_POST['token']) || !is_string($_POST['token'])) {
		return;
	}

	header('X-Frame-Options: DENY');

	login($_POST['token']);
}

function handleWithCookie(): void
{
	if (!isset($_POST['token']) || !is_string($_POST['token'])) {
		return;
	}

	setcookie('seen', '1');

	login($_POST['token']);
}
