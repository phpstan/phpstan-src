<?php declare(strict_types = 1);

namespace PHPUnit\Framework\Attributes;

// The root Composer dependencies still use PHPUnit 11.
#[\Attribute(\Attribute::TARGET_CLASS)]
final class RunTestsInParallel
{
}
