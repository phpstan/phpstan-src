<?php // lint >= 8.0

declare(strict_types = 1);

namespace PropertyAllowedUndefinedAfterOffset;

interface HasMeta
{

}

function branches(HasMeta $meta, bool $flag, ?string $key): void
{
	echo $meta->meta[$flag ? 'a' : 'b'] ?? 'none';
	echo $meta->meta[$key ?? 'b'] ?? 'none';
	echo $meta->meta['a'][$flag ? 'a' : 'b'] ?? 'none';
	echo isset($meta->meta[$flag ? 'a' : 'b']) ? 1 : 0;
	echo empty($meta->meta[$flag ? 'a' : 'b']) ? 1 : 0;
}

function sameProperty(HasMeta $meta, ?HasMeta $nullable): void
{
	echo $meta->meta[$meta->meta ?? 'a'] ?? 'none';
	echo $nullable?->meta[$nullable?->meta ?? 'a'] ?? 'none';
	echo isset($meta->meta[isset($meta->meta) ? 'a' : 'b']) ? 1 : 0;
}

function notAllowed(HasMeta $meta, bool $flag): void
{
	echo $meta->meta[$flag ? 'a' : 'b'];
	echo $meta->meta[$meta->meta ?? 'a'];
	echo $meta->meta[$flag ? 'a' : 'b'] ?? $meta->meta;
}
