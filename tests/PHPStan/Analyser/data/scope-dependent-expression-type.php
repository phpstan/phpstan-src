<?php

/** @phpstan-pure */
function scopeDependentFlag(): bool
{
	return true;
}

/** @phpstan-pure */
function scopeDependent(): string
{
	return 'a';
}

function scopeDependentCaller(): void
{
	if (scopeDependent() && scopeDependentFlag()) {
		echo 1;
	}
}
