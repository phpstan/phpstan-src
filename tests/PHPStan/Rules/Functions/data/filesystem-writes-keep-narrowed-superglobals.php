<?php declare(strict_types = 1);

namespace FilesystemWritesKeepNarrowedSuperglobals;

function save(string $id): void
{
}

function handle(string $path): void
{
	if (!isset($_POST['id']) || !is_string($_POST['id'])) {
		return;
	}

	file_put_contents($path, 'x');

	save($_POST['id']);
}

function handleAfterUnlink(string $path): void
{
	if (!isset($_POST['id']) || !is_string($_POST['id'])) {
		return;
	}

	unlink($path);

	save($_POST['id']);
}

function handleAfterMkdir(string $path): void
{
	if (!isset($_POST['id']) || !is_string($_POST['id'])) {
		return;
	}

	mkdir($path);

	save($_POST['id']);
}
