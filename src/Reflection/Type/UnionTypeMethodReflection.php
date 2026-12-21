<?php declare(strict_types = 1);

namespace PHPStan\Reflection\Type;

use PHPStan\DependencyInjection\BleedingEdgeToggle;
use PHPStan\PhpDoc\ResolvedPhpDocBlock;
use PHPStan\Reflection\Assertions;
use PHPStan\Reflection\ClassMemberReflection;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ExtendedParametersAcceptor;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\SideEffects;
use PHPStan\Reflection\SideEffectsFactory;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ReferencedByTurboExtension;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_map;
use function array_merge;
use function count;
use function implode;
use function is_bool;

#[ReferencedByTurboExtension(key: 'unionTypeMethodReflection')]
final class UnionTypeMethodReflection implements ExtendedMethodReflection
{

	/** @var list<ExtendedParametersAcceptor>|null */
	private ?array $variants = null;

	private ?ExtendedMethodReflection $mostRestrictive = null;

	/**
	 * @param non-empty-list<ExtendedMethodReflection> $methods
	 */
	public function __construct(private string $methodName, private array $methods)
	{
	}

	/**
	 * @return non-empty-list<ExtendedMethodReflection>
	 */
	public function getMethods(): array
	{
		return $this->methods;
	}

	public function getDeclaringClass(): ClassReflection
	{
		if (!BleedingEdgeToggle::isBleedingEdge()) {
			return $this->methods[0]->getDeclaringClass();
		}

		return $this->getMostRestrictive()->getDeclaringClass();
	}

	public function isStatic(): bool
	{
		foreach ($this->methods as $method) {
			if (!$method->isStatic()) {
				return false;
			}
		}

		return true;
	}

	public function isPrivate(): bool
	{
		if (!BleedingEdgeToggle::isBleedingEdge()) {
			foreach ($this->methods as $method) {
				if ($method->isPrivate()) {
					return true;
				}
			}

			return false;
		}

		return $this->getMostRestrictive()->isPrivate();
	}

	public function isPublic(): bool
	{
		if (!BleedingEdgeToggle::isBleedingEdge()) {
			foreach ($this->methods as $method) {
				if (!$method->isPublic()) {
					return false;
				}
			}

			return true;
		}

		return $this->getMostRestrictive()->isPublic();
	}

	public function getName(): string
	{
		return $this->methodName;
	}

	public function getPrototype(): ClassMemberReflection
	{
		return $this;
	}

	public function getVariants(): array
	{
		if (!BleedingEdgeToggle::isBleedingEdge()) {
			$variants = array_merge(...array_map(static fn (MethodReflection $method) => $method->getVariants(), $this->methods));

			return [ParametersAcceptorSelector::combineAcceptors($variants)];
		}

		if ($this->variants !== null) {
			return $this->variants;
		}

		// the call has to suit the method of every member, any variant of each one
		$acceptors = array_map(static fn (MethodReflection $method) => ParametersAcceptorSelector::combineAcceptors($method->getVariants()), $this->methods);

		return $this->variants = [ParametersAcceptorSelector::combineUnionMemberAcceptors($acceptors)];
	}

	public function getOnlyVariant(): ExtendedParametersAcceptor
	{
		return $this->getVariants()[0];
	}

	public function getNamedArgumentsVariants(): ?array
	{
		return null;
	}

	public function isDeprecated(): TrinaryLogic
	{
		return TrinaryLogic::lazyExtremeIdentity($this->methods, static fn (MethodReflection $method): TrinaryLogic => $method->isDeprecated());
	}

	public function getDeprecatedDescription(): ?string
	{
		$descriptions = [];
		foreach ($this->methods as $method) {
			if (!$method->isDeprecated()->yes()) {
				continue;
			}
			$description = $method->getDeprecatedDescription();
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

	public function isFinal(): TrinaryLogic
	{
		return TrinaryLogic::lazyExtremeIdentity($this->methods, static fn (MethodReflection $method): TrinaryLogic => $method->isFinal());
	}

	public function isFinalByKeyword(): TrinaryLogic
	{
		return TrinaryLogic::lazyExtremeIdentity($this->methods, static fn (ExtendedMethodReflection $method): TrinaryLogic => $method->isFinalByKeyword());
	}

	public function isInternal(): TrinaryLogic
	{
		return TrinaryLogic::lazyExtremeIdentity($this->methods, static fn (ExtendedMethodReflection $method): TrinaryLogic => $method->isInternal());
	}

	public function isBuiltin(): TrinaryLogic
	{
		return TrinaryLogic::lazyExtremeIdentity($this->methods, static fn (ExtendedMethodReflection $method): TrinaryLogic => is_bool($method->isBuiltin()) ? TrinaryLogic::createFromBoolean($method->isBuiltin()) : $method->isBuiltin());
	}

	public function getThrowType(): ?Type
	{
		$types = [];

		foreach ($this->methods as $method) {
			$type = $method->getThrowType();
			if ($type === null) {
				continue;
			}

			$types[] = $type;
		}

		if (count($types) === 0) {
			return null;
		}

		return TypeCombinator::union(...$types);
	}

	public function hasSideEffects(): TrinaryLogic
	{
		return TrinaryLogic::lazyExtremeIdentity($this->methods, static fn (MethodReflection $method): TrinaryLogic => $method->hasSideEffects());
	}

	public function isPure(): TrinaryLogic
	{
		return TrinaryLogic::lazyExtremeIdentity($this->methods, static fn (ExtendedMethodReflection $method): TrinaryLogic => $method->isPure());
	}

	public function getPureUnlessCallableIsImpureParameters(): array
	{
		return MergedConditionalPurityParameters::mergePureUnlessCallableIsImpure($this->methods);
	}

	public function getPureUnlessParameterPassedParameters(): array
	{
		return MergedConditionalPurityParameters::mergePureUnlessParameterPassed($this->methods);
	}

	public function getSideEffects(): SideEffects
	{
		return SideEffectsFactory::createFromReflection($this);
	}

	public function getDocComment(): ?string
	{
		return null;
	}

	public function getAsserts(): Assertions
	{
		$assertions = null;
		foreach ($this->methods as $method) {
			$assertions = $assertions === null ? $method->getAsserts() : $assertions->intersect($method->getAsserts());
		}

		return $assertions;
	}

	public function acceptsNamedArguments(): TrinaryLogic
	{
		return TrinaryLogic::lazyExtremeIdentity($this->methods, static fn (ExtendedMethodReflection $method): TrinaryLogic => $method->acceptsNamedArguments());
	}

	public function getSelfOutType(): ?Type
	{
		// the receiver is now what one of the members left it as; a member without
		// @phpstan-self-out leaves its own part as it was, which no type here describes
		$types = [];
		foreach ($this->methods as $method) {
			$type = $method->getSelfOutType();
			if ($type === null) {
				return null;
			}

			$types[] = $type;
		}

		return TypeCombinator::union(...$types);
	}

	public function returnsByReference(): TrinaryLogic
	{
		return TrinaryLogic::lazyExtremeIdentity($this->methods, static fn (ExtendedMethodReflection $method): TrinaryLogic => $method->returnsByReference());
	}

	public function isAbstract(): TrinaryLogic
	{
		return TrinaryLogic::lazyExtremeIdentity($this->methods, static fn (ExtendedMethodReflection $method): TrinaryLogic => is_bool($method->isAbstract()) ? TrinaryLogic::createFromBoolean($method->isAbstract()) : $method->isAbstract());
	}

	public function getAttributes(): array
	{
		return $this->methods[0]->getAttributes();
	}

	public function mustUseReturnValue(): TrinaryLogic
	{
		return TrinaryLogic::lazyExtremeIdentity($this->methods, static fn (ExtendedMethodReflection $method): TrinaryLogic => $method->mustUseReturnValue());
	}

	public function getResolvedPhpDoc(): ?ResolvedPhpDocBlock
	{
		return $this->methods[0]->getResolvedPhpDoc();
	}

	/** The member whose visibility stands for the union, found once (see UnionTypeMemberVisibility). */
	private function getMostRestrictive(): ExtendedMethodReflection
	{
		return $this->mostRestrictive ??= UnionTypeMemberVisibility::getMostRestrictive($this->methods);
	}

}
