<?php declare(strict_types = 1);

namespace SessionStartHeaders;

function startSession(): void
{
	if (headers_list() === []) {
		session_start();
		if (headers_list() !== []) {
			echo 'the session cookie is set';
		}
	}
}
