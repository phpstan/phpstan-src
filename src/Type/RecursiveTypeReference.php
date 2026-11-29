<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PHPStan\Php\PhpVersion;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprIntegerNode;
use PHPStan\PhpDocParser\Ast\Type\ConstTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ReferencedByTurboExtension;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\Traits\DelegatingTypeTrait;
use function sprintf;

/**
 * Where a RecursiveType contains itself, like the inner Selection in
 * `@phpstan-type Selection = array<string, true|Selection>` or `__recursion`.
 *
 * The RecursiveType binds the references in its body to itself when it is created,
 * and a bound reference answers like it. Before that, while the body is being resolved,
 * the type it stands for is not known yet, so it is only a subtype and a supertype of
 * itself, which keeps it apart from the other types in a union.
 *
 * describe(), equals(), traverse() and the other methods that walk the structure of a
 * type end here.
 */
#[ReferencedByTurboExtension(key: 'recursiveTypeReference')]
final class RecursiveTypeReference implements CompoundType
{

	use DelegatingTypeTrait;

	private ?RecursiveType $binder = null;

	public function __construct(
		private string $id,
		private ?string $name,
	)
	{
	}

	public function getId(): string
	{
		return $this->id;
	}

	public function getBinder(): ?RecursiveType
	{
		return $this->binder;
	}

	public function bindTo(RecursiveType $binder): self
	{
		if ($this->binder === $binder) {
			return $this;
		}

		$self = new self($this->id, $this->name);
		$self->binder = $binder;

		return $self;
	}

	protected function getDelegate(): Type
	{
		return $this->binder ?? new MixedType();
	}

	public function isSuperTypeOf(Type $type): IsSuperTypeOfResult
	{
		if ($this->binder !== null) {
			return $this->binder->isSuperTypeOf($type);
		}

		return IsSuperTypeOfResult::createFromBoolean($type instanceof NeverType || $this->equals($type));
	}

	public function isSubTypeOf(Type $otherType): IsSuperTypeOfResult
	{
		if ($this->binder !== null) {
			return $this->binder->isSubTypeOf($otherType);
		}

		return IsSuperTypeOfResult::createFromBoolean($this->equals($otherType) || ($otherType instanceof MixedType && !$otherType instanceof ErrorType));
	}

	public function accepts(Type $type, bool $strictTypes): AcceptsResult
	{
		if ($this->binder !== null) {
			return $this->binder->accepts($type, $strictTypes);
		}

		return AcceptsResult::createFromBoolean($type instanceof NeverType || $this->equals($type));
	}

	public function isAcceptedBy(Type $acceptingType, bool $strictTypes): AcceptsResult
	{
		if ($this->binder !== null) {
			return $this->binder->isAcceptedBy($acceptingType, $strictTypes);
		}

		return AcceptsResult::createFromBoolean($this->equals($acceptingType) || ($acceptingType instanceof MixedType && !$acceptingType instanceof ErrorType));
	}

	public function isGreaterThan(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		return $this->binder !== null ? $this->binder->isGreaterThan($otherType, $phpVersion) : TrinaryLogic::createMaybe();
	}

	public function isGreaterThanOrEqual(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		return $this->binder !== null ? $this->binder->isGreaterThanOrEqual($otherType, $phpVersion) : TrinaryLogic::createMaybe();
	}

	public function inferTemplateTypes(Type $receivedType): TemplateTypeMap
	{
		return $this->binder !== null ? $this->binder->inferTemplateTypes($receivedType) : TemplateTypeMap::createEmpty();
	}

	public function equals(Type $type): bool
	{
		return $type instanceof self && $type->id === $this->id;
	}

	public function describe(VerbosityLevel $level): string
	{
		$name = $this->name;
		if ($name !== null) {
			// the cache keys tell apart the aliases of the same name in different classes
			return $level->handle(
				static fn (): string => $name,
				static fn (): string => $name,
				static fn (): string => $name,
				fn (): string => sprintf('%s#%s', $name, $this->id),
			);
		}

		return $level->handle(
			static fn (): string => '*RECURSION*',
			static fn (): string => '*RECURSION*',
			fn (): string => $this->describeInBody(),
			fn (): string => $this->describeInBody(),
		);
	}

	private function describeInBody(): string
	{
		$level = $this->getLevel();
		if ($level === null) {
			// not bound yet, or taken out of the type it refers to
			return sprintf('__recursion#%s', $this->id);
		}

		return $level === 1 ? '__recursion' : sprintf('__recursion<%d>', $level);
	}

	private function getLevel(): ?int
	{
		return $this->binder !== null ? RecursiveType::getReferenceLevel($this->binder) : null;
	}

	public function getReferencedClasses(): array
	{
		return [];
	}

	public function getReferencedTemplateTypes(TemplateTypeVariance $positionVariance): array
	{
		return [];
	}

	public function hasTemplateOrLateResolvableType(): bool
	{
		return false;
	}

	public function hasUnresolvedTemplateArgumentType(): bool
	{
		return false;
	}

	public function getFiniteTypes(): array
	{
		return [];
	}

	public function generalize(GeneralizePrecision $precision): Type
	{
		return $this;
	}

	/**
	 * @param callable(Type): Type $cb
	 */
	public function traverse(callable $cb): Type
	{
		return $this;
	}

	public function traverseSimultaneously(Type $right, callable $cb): Type
	{
		return $this;
	}

	public function toPhpDocNode(): TypeNode
	{
		$level = $this->getLevel();
		if ($level === null || $level < 2) {
			return new IdentifierTypeNode('__recursion');
		}

		return new GenericTypeNode(new IdentifierTypeNode('__recursion'), [
			new ConstTypeNode(new ConstExprIntegerNode((string) $level)),
		]);
	}

}
