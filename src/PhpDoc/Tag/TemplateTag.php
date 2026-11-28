<?php declare(strict_types = 1);

namespace PHPStan\PhpDoc\Tag;

use PHPStan\Turbo\ReferencedByTurboExtension;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\Type;

/**
 * @api
 */
#[ReferencedByTurboExtension(key: 'templateTag')]
final class TemplateTag
{

	/**
	 * @param non-empty-string $name
	 * @param non-empty-list<non-empty-string>|null $circularBoundPath
	 * @param non-empty-list<non-empty-string>|null $circularDefaultPath
	 */
	public function __construct(
		private string $name,
		private Type $bound,
		private ?Type $default,
		private TemplateTypeVariance $variance,
		private ?array $circularBoundPath = null,
		private ?array $circularDefaultPath = null,
	)
	{
	}

	/**
	 * @return non-empty-string
	 */
	public function getName(): string
	{
		return $this->name;
	}

	public function getBound(): Type
	{
		return $this->bound;
	}

	public function getDefault(): ?Type
	{
		return $this->default;
	}

	public function getVariance(): TemplateTypeVariance
	{
		return $this->variance;
	}

	/**
	 * The templates the written bound leads through back to this one, e.g. [A, B, A]
	 * for `@template A of B` and `@template B of A`. The bound is then mixed.
	 *
	 * @return non-empty-list<non-empty-string>|null
	 */
	public function getCircularBoundPath(): ?array
	{
		return $this->circularBoundPath;
	}

	/**
	 * Like getCircularBoundPath() for the default, which is then null.
	 *
	 * @return non-empty-list<non-empty-string>|null
	 */
	public function getCircularDefaultPath(): ?array
	{
		return $this->circularDefaultPath;
	}

}
