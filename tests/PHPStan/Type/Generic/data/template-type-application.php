<?php declare(strict_types=1);

namespace PHPStan\Type\Test\TemplateTypeApplication;

/**
 * @template-covariant T
 * @phpstan-consistent-templates
 */
interface Coll {}

/**
 * @template-covariant T
 * @implements Coll<T>
 */
final class Vec implements Coll {}
