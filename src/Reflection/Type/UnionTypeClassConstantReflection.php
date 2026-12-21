<?php declare(strict_types = 1);

namespace PHPStan\Reflection\Type;

use PhpParser\Node\Expr;
use PHPStan\PhpDoc\ResolvedPhpDocBlock;
use PHPStan\Reflection\ClassConstantReflection;
use PHPStan\Reflection\ClassReflection;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ReferencedByTurboExtension;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_map;
use function count;
use function implode;

#[ReferencedByTurboExtension(key: 'unionTypeClassConstantReflection')]
final class UnionTypeClassConstantReflection implements ClassConstantReflection
{

	private ?ClassConstantReflection $mostRestrictive = null;

	/**
	 * @param non-empty-list<ClassConstantReflection> $constants
	 */
	public function __construct(private array $constants)
	{
	}

	/**
	 * @return non-empty-list<ClassConstantReflection>
	 */
	public function getConstants(): array
	{
		return $this->constants;
	}

	public function getDeclaringClass(): ClassReflection
	{
		return $this->getMostRestrictive()->getDeclaringClass();
	}

	public function isStatic(): bool
	{
		return true;
	}

	public function isPrivate(): bool
	{
		return $this->getMostRestrictive()->isPrivate();
	}

	public function isPublic(): bool
	{
		return $this->getMostRestrictive()->isPublic();
	}

	public function getDocComment(): ?string
	{
		return null;
	}

	public function getName(): string
	{
		return $this->constants[0]->getName();
	}

	public function describe(): string
	{
		return $this->getMostRestrictive()->describe();
	}

	public function isBuiltin(): TrinaryLogic
	{
		return TrinaryLogic::lazyExtremeIdentity($this->constants, static fn (ClassConstantReflection $constant): TrinaryLogic => $constant->isBuiltin());
	}

	public function getValueType(): Type
	{
		return TypeCombinator::union(...array_map(static fn (ClassConstantReflection $constant): Type => $constant->getValueType(), $this->constants));
	}

	public function getValueExpr(): Expr
	{
		return $this->constants[0]->getValueExpr();
	}

	public function isDeprecated(): TrinaryLogic
	{
		return TrinaryLogic::lazyExtremeIdentity($this->constants, static fn (ClassConstantReflection $constant): TrinaryLogic => $constant->isDeprecated());
	}

	public function getDeprecatedDescription(): ?string
	{
		$descriptions = [];
		foreach ($this->constants as $constant) {
			if (!$constant->isDeprecated()->yes()) {
				continue;
			}
			$description = $constant->getDeprecatedDescription();
			if ($description === null) {
				continue;
			}

			$descriptions[] = $description;
		}

		if (count($descriptions) === 0) {
			return null;
		}

		return implode(' ', $descriptions);
	}

	public function isInternal(): TrinaryLogic
	{
		return TrinaryLogic::lazyExtremeIdentity($this->constants, static fn (ClassConstantReflection $constant): TrinaryLogic => $constant->isInternal());
	}

	public function getFileName(): ?string
	{
		return null;
	}

	public function getAttributes(): array
	{
		return $this->constants[0]->getAttributes();
	}

	public function isFinal(): bool
	{
		foreach ($this->constants as $constant) {
			if (!$constant->isFinal()) {
				return false;
			}
		}

		return true;
	}

	public function isFinalByKeyword(): bool
	{
		foreach ($this->constants as $constant) {
			if (!$constant->isFinalByKeyword()) {
				return false;
			}
		}

		return true;
	}

	public function hasPhpDocType(): bool
	{
		foreach ($this->constants as $constant) {
			if (!$constant->hasPhpDocType()) {
				return false;
			}
		}

		return true;
	}

	public function getPhpDocType(): ?Type
	{
		$types = [];
		foreach ($this->constants as $constant) {
			$type = $constant->getPhpDocType();
			if ($type === null) {
				return null;
			}

			$types[] = $type;
		}

		return TypeCombinator::union(...$types);
	}

	public function hasNativeType(): bool
	{
		foreach ($this->constants as $constant) {
			if (!$constant->hasNativeType()) {
				return false;
			}
		}

		return true;
	}

	public function getNativeType(): ?Type
	{
		$types = [];
		foreach ($this->constants as $constant) {
			$type = $constant->getNativeType();
			if ($type === null) {
				return null;
			}

			$types[] = $type;
		}

		return TypeCombinator::union(...$types);
	}

	public function getResolvedPhpDoc(): ?ResolvedPhpDocBlock
	{
		return null;
	}

	/** The member whose visibility stands for the union, found once (see UnionTypeMemberVisibility). */
	private function getMostRestrictive(): ClassConstantReflection
	{
		return $this->mostRestrictive ??= UnionTypeMemberVisibility::getMostRestrictive($this->constants);
	}

}
