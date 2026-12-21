<?php declare(strict_types = 1);

namespace PHPStan\Type\Generic;

use PhpParser\Node\Expr;
use PHPStan\Php\PhpVersion;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\ShouldNotHappenException;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\AcceptsResult;
use PHPStan\Type\BooleanType;
use PHPStan\Type\CompoundType;
use PHPStan\Type\GeneralizePrecision;
use PHPStan\Type\IsSuperTypeOfResult;
use PHPStan\Type\NeverType;
use PHPStan\Type\Traits\DelegatingTypeTrait;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeKind;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\VerbosityLevel;
use function spl_object_id;
use function sprintf;

/**
 * A template argument inferred from the arguments of a `new` expression or a
 * generic call, before the surrounding function body decided what it should be.
 *
 * Exists only during the observation pass of a function body (see
 * StatementsHandler::processBodyStmtNodesTwoPass()): every send of the object
 * to a declared type (property, parameter, return, @var) and every method call
 * on it is recorded against the site (the creating node) and the template name,
 * and the second pass substitutes the resolved type. Rules never see it.
 *
 * For every type question it behaves as its delegate - the inferred type, or the
 * template's default/bound when nothing could be inferred - except that it is
 * opaque to equals(): a marker equals only a marker of the same site and template
 * name, never its delegate. Invariant template positions compare arguments with
 * equals(), so `Foo<int>` does not accept `Foo<unresolved(1)>` and a union of
 * the two keeps both members - the marker survives until it is observed.
 *
 * Immutable: turbo's TypeCombinatorCache hashes the object structurally over
 * its properties (the site node by identity) and caches the hash per instance.
 */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/UnresolvedTemplateArgumentType.cpp')]
final class UnresolvedTemplateArgumentType implements CompoundType
{

	use DelegatingTypeTrait;

	public function __construct(
		private Expr $site,
		private TemplateType $templateType,
		private ?Type $initialType,
	)
	{
		if ($initialType instanceof self) {
			throw new ShouldNotHappenException('The initial type of an unresolved template argument is never itself unresolved.');
		}
	}

	public function getSite(): Expr
	{
		return $this->site;
	}

	public function getTemplateName(): string
	{
		return $this->templateType->getName();
	}

	public function getTemplate(): TemplateType
	{
		return $this->templateType;
	}

	public function getInitialType(): ?Type
	{
		return $this->initialType;
	}

	/**
	 * The type this marker behaves as: the inferred type, or the template's
	 * default/bound when nothing could be inferred.
	 */
	public function getDelegate(): Type
	{
		return $this->initialType ?? $this->templateType->getDefault() ?? $this->templateType->getBound();
	}

	/**
	 * A parameter or return type of a closure being inferred (see
	 * ClosureSignatureInference), as opposed to a template argument of a call
	 * or `new` site.
	 */
	public function isClosureSignature(): bool
	{
		return $this->site instanceof Expr\Closure || $this->site instanceof Expr\ArrowFunction;
	}

	public function withInitialType(?Type $initialType): self
	{
		return new self($this->site, $this->templateType, $initialType);
	}

	/** Re-keys a marker produced by a synthetic node onto the real site and its template. */
	public function withSite(Expr $site, TemplateType $templateType): self
	{
		return new self($site, $templateType, $this->initialType);
	}

	/**
	 * Replaces the markers standing bare in $type - not inside an object's
	 * arguments - by their delegates: a value read out of the object
	 * (`Foo<T>::get(): T`, or a union of such reads) is derived, it never
	 * constrains the site, and it must not look like the object's own argument
	 * to the code reading it. Objects keep their arguments: `Foo<T>::self(): self`
	 * still carries the site.
	 */
	public static function unwrapBare(Type $type): Type
	{
		if ($type instanceof self) {
			return self::unwrapBare($type->getDelegate());
		}
		// asks the structure, not the values: the iterable value type of an object
		// needs its class's ancestors, and this runs while they are being resolved
		if ($type->isObject()->yes() || !$type->hasUnresolvedTemplateArgumentType()) {
			return $type;
		}

		return TypeTraverser::map($type, static function (Type $type, callable $traverse): Type {
			if ($type instanceof self) {
				return self::unwrapBare($type->getDelegate());
			}
			if ($type->isObject()->yes()) {
				return $type;
			}

			return $traverse($type);
		});
	}

	public function equals(Type $type): bool
	{
		return $type instanceof self
			&& $type->site === $this->site
			&& $type->templateType->getName() === $this->templateType->getName();
	}

	public function describe(VerbosityLevel $level): string
	{
		if ($level->isCache()) {
			return sprintf('unresolved#%d(%s)', spl_object_id($this->site), $this->getDelegate()->describe($level));
		}

		if ($this->isClosureSignature()) {
			// a closure signature marker outlives the observation pass when its
			// site settled on the declared types it stands for
			return $this->getDelegate()->describe($level);
		}

		return sprintf('unresolved(%s)', $this->getDelegate()->describe($level));
	}

	public function accepts(Type $type, bool $strictTypes): AcceptsResult
	{
		if ($this->isDistinctClosureParameter($type)) {
			return AcceptsResult::createMaybe();
		}

		return $this->getDelegate()->accepts($type, $strictTypes);
	}

	public function isSuperTypeOf(Type $type): IsSuperTypeOfResult
	{
		if ($this->isDistinctClosureParameter($type)) {
			// parameters that share no value still tell the closures apart
			return TypeCombinator::intersect($this->getDelegate(), $type->getDelegate()) instanceof NeverType
				? IsSuperTypeOfResult::createNo()
				: IsSuperTypeOfResult::createMaybe();
		}

		return $this->getDelegate()->isSuperTypeOf($type);
	}

	/**
	 * Two closures whose parameter types are still being inferred are not
	 * interchangeable - Closure(unresolved(mixed)) must not absorb another one
	 * in a union, or the invocations of the union would reach only one of them.
	 * Parameters that share no value still tell the closures apart.
	 *
	 * @phpstan-assert-if-true self $type
	 */
	private function isDistinctClosureParameter(Type $type): bool
	{
		return $type instanceof self
			&& !$this->equals($type)
			&& ($this->site instanceof Expr\Closure || $this->site instanceof Expr\ArrowFunction)
			&& ($type->site instanceof Expr\Closure || $type->site instanceof Expr\ArrowFunction);
	}

	public function isAcceptedBy(Type $acceptingType, bool $strictTypes): AcceptsResult
	{
		return $acceptingType->accepts($this->getDelegate(), $strictTypes);
	}

	public function isSubTypeOf(Type $otherType): IsSuperTypeOfResult
	{
		return $otherType->isSuperTypeOf($this->getDelegate());
	}

	public function isGreaterThan(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		return $otherType->isSmallerThan($this->getDelegate(), $phpVersion);
	}

	public function isGreaterThanOrEqual(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		return $otherType->isSmallerThanOrEqual($this->getDelegate(), $phpVersion);
	}

	/**
	 * The initial type may be a template type of the enclosing class; when the
	 * callback substitutes it by another site's marker (templates resolve by
	 * name), the marker behaves as that delegate rather than nesting.
	 */
	public function traverse(callable $cb): Type
	{
		if ($this->initialType === null) {
			return $this;
		}

		$newInitialType = $cb($this->initialType);
		if ($newInitialType === $this->initialType) {
			return $this;
		}

		return $this->withInitialType(self::unwrapBare($newInitialType));
	}

	public function traverseSimultaneously(Type $right, callable $cb): Type
	{
		if ($this->initialType === null) {
			return $this;
		}

		$newInitialType = $cb($this->initialType, $right);
		if ($newInitialType === $this->initialType) {
			return $this;
		}

		return $this->withInitialType(self::unwrapBare($newInitialType));
	}

	public function generalize(GeneralizePrecision $precision): Type
	{
		if ($this->initialType === null) {
			return $this;
		}

		return $this->withInitialType($this->initialType->generalize($precision));
	}

	public function hasTemplateOrLateResolvableType(): bool
	{
		return $this->getDelegate()->hasTemplateOrLateResolvableType();
	}

	public function hasUnresolvedTemplateArgumentType(): bool
	{
		return true;
	}

	public function toPhpDocNode(): TypeNode
	{
		return $this->getDelegate()->toPhpDocNode();
	}

	public function getReferencedClasses(): array
	{
		return $this->getDelegate()->getReferencedClasses();
	}

	/** A variable of its site: not yet the values of the type it stands for. */
	public function getKindMask(): int
	{
		return TypeKind::ALL;
	}

	public function looseCompare(Type $type, PhpVersion $phpVersion): BooleanType
	{
		return $this->getDelegate()->looseCompare($type, $phpVersion);
	}

	public function getReferencedTemplateTypes(TemplateTypeVariance $positionVariance): array
	{
		return $this->getDelegate()->getReferencedTemplateTypes($positionVariance);
	}

}
