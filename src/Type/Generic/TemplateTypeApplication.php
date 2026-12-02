<?php declare(strict_types = 1);

namespace PHPStan\Type\Generic;

use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Reflection\ClassMemberAccessAnswerer;
use PHPStan\Reflection\ConsistentTemplatesHelper;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ExtendedPropertyReflection;
use PHPStan\Reflection\ReflectionProviderStaticAccessor;
use PHPStan\Reflection\Type\UnresolvedMethodPrototypeReflection;
use PHPStan\Reflection\Type\UnresolvedPropertyPrototypeReflection;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\AcceptsResult;
use PHPStan\Type\CompoundType;
use PHPStan\Type\IsSuperTypeOfResult;
use PHPStan\Type\LateResolvableType;
use PHPStan\Type\StaticType;
use PHPStan\Type\Traits\LateResolvableTypeTrait;
use PHPStan\Type\Traits\NonGeneralizableTypeTrait;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\VerbosityLevel;
use function array_map;
use function array_merge;
use function count;
use function implode;
use function sprintf;

/**
 * `TColl<string>` for `@template TColl of Coll` where Coll has `@phpstan-consistent-templates`:
 * the class TColl is with other type arguments. Once TColl is known, like `Vec<int>`, the type
 * is that class with these arguments, `Vec<string>`. Until then it is a `Coll<string>`, and
 * only another `TColl<…>` is known to be the same class.
 *
 * The application is a `static<…>` of the bound's class, so a class below it gets the type
 * arguments the way `static<…>` called on it does.
 */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/TemplateTypeApplication.cpp')]
final class TemplateTypeApplication implements CompoundType, LateResolvableType
{

	use LateResolvableTypeTrait;
	use NonGeneralizableTypeTrait;

	/**
	 * @param bool $consistent Whether the bound's class has `@phpstan-consistent-templates`;
	 *                         without it, the type is the bound with the type arguments.
	 */
	public function __construct(
		private Type $constructor,
		private GenericStaticType $application,
		private bool $consistent,
	)
	{
	}

	/**
	 * `static<U>` called on a TColl, or on a TColl<…> that is not known yet, is TColl<U>
	 * when the class has `@phpstan-consistent-templates`.
	 */
	public static function ofCalledOnType(Type $calledOnType, StaticType $static): ?self
	{
		if (!$static instanceof GenericStaticType) {
			return null;
		}

		if ($calledOnType instanceof self) {
			if ($calledOnType->isResolvable()) {
				return null;
			}

			return new self($calledOnType->constructor, $static, true);
		}

		if (!$calledOnType instanceof TemplateType) {
			return null;
		}

		if ((new ConsistentTemplatesHelper())->findConsistentTemplatesClass($static->getClassReflection()) === null) {
			return null;
		}

		return new self($calledOnType, $static, true);
	}

	/**
	 * `new $class(…)` on a class-string<TColl> is a TColl<…> when the class TColl is bound by
	 * has `@phpstan-consistent-templates`: this application of TColl to that class's own
	 * template types, for the caller to resolve from the constructor's arguments.
	 */
	public static function ofInstantiation(Type $objectType): ?self
	{
		if (!$objectType instanceof TemplateType) {
			return null;
		}

		$classReflections = $objectType->getBound()->getObjectClassReflections();
		if (count($classReflections) !== 1) {
			return null;
		}

		$classReflection = ReflectionProviderStaticAccessor::getInstance()->getClass($classReflections[0]->getName());
		if (!$classReflection->isGeneric()) {
			return null;
		}

		if ((new ConsistentTemplatesHelper())->findConsistentTemplatesClass($classReflection) === null) {
			return null;
		}

		return new self(
			$objectType,
			new GenericStaticType($classReflection, $classReflection->typeMapToList($classReflection->getTemplateTypeMap()), null, []),
			true,
		);
	}

	public function isConsistent(): bool
	{
		return $this->consistent;
	}

	public function getConstructor(): Type
	{
		return $this->constructor;
	}

	public function getApplication(): GenericStaticType
	{
		return $this->application;
	}

	public function getReferencedClasses(): array
	{
		return array_merge($this->constructor->getReferencedClasses(), $this->application->getReferencedClasses());
	}

	public function getReferencedTemplateTypes(TemplateTypeVariance $positionVariance): array
	{
		return array_merge(
			$this->constructor->getReferencedTemplateTypes($positionVariance),
			$this->application->getReferencedTemplateTypes($positionVariance),
		);
	}

	public function equals(Type $type): bool
	{
		return $type instanceof self
			&& $this->constructor->equals($type->constructor)
			&& $this->application->equals($type->application);
	}

	public function describe(VerbosityLevel $level): string
	{
		if ($this->isResolvable() || !$this->constructor instanceof TemplateType) {
			return $this->resolve()->describe($level);
		}

		$constructor = $this->constructor;
		$arguments = implode(', ', array_map(static fn (Type $type): string => $type->describe($level), $this->application->getTypes()));

		// written as in the PHPDoc, but the cache keys tell apart the templates of the same name
		return $level->handle(
			static fn (): string => sprintf('%s<%s>', $constructor->getName(), $arguments),
			static fn (): string => sprintf('%s<%s>', $constructor->getName(), $arguments),
			static fn (): string => sprintf('%s<%s>', $constructor->getName(), $arguments),
			static fn (): string => sprintf('%s<%s>', $constructor->describe(VerbosityLevel::cache()), $arguments),
		);
	}

	public function isResolvable(): bool
	{
		return !$this->consistent || !$this->constructor instanceof TemplateType;
	}

	protected function getResult(): Type
	{
		if (!$this->consistent) {
			return $this->application->getStaticObjectType();
		}

		$applicationClassReflection = $this->application->getClassReflection();
		$results = [];
		foreach ($this->constructor->getObjectClassReflections() as $classReflection) {
			if ($classReflection->getName() !== $applicationClassReflection->getName() && !$classReflection->isSubclassOfClass($applicationClassReflection)) {
				continue;
			}

			$results[] = $this->application->changeBaseClass($classReflection)->getStaticObjectType();
		}

		if ($results === []) {
			return $this->application->getStaticObjectType();
		}

		return TypeCombinator::union(...$results);
	}

	public function isSuperTypeOf(Type $type): IsSuperTypeOfResult
	{
		if ($this->isSameUnresolvedClass($type)) {
			return $this->application->getStaticObjectType()->isSuperTypeOf($type->application->getStaticObjectType());
		}

		return $this->isSuperTypeOfDefault($type);
	}

	public function accepts(Type $type, bool $strictTypes): AcceptsResult
	{
		if ($this->isSameUnresolvedClass($type)) {
			return $this->application->getStaticObjectType()->accepts($type->application->getStaticObjectType(), $strictTypes);
		}

		$accepts = $this->resolve()->accepts($type, $strictTypes);
		if (!$this->isResolvable()) {
			// like a template, an unknown class is the same as another one only maybe
			return $accepts->and(AcceptsResult::createMaybe());
		}

		return $accepts;
	}

	public function isSubTypeOf(Type $otherType): IsSuperTypeOfResult
	{
		// a TColl<X> is a TColl
		if (!$this->isResolvable() && $otherType->isSuperTypeOf($this->constructor)->yes()) {
			return IsSuperTypeOfResult::createYes();
		}

		$result = $this->resolve();
		if ($result instanceof CompoundType) {
			return $result->isSubTypeOf($otherType);
		}

		return $otherType->isSuperTypeOf($result);
	}

	public function isAcceptedBy(Type $acceptingType, bool $strictTypes): AcceptsResult
	{
		if (!$this->isResolvable() && $acceptingType->accepts($this->constructor, $strictTypes)->yes()) {
			return AcceptsResult::createYes();
		}

		$result = $this->resolve();
		if ($result instanceof CompoundType) {
			return $result->isAcceptedBy($acceptingType, $strictTypes);
		}

		return $acceptingType->accepts($result, $strictTypes);
	}

	public function inferTemplateTypes(Type $receivedType): TemplateTypeMap
	{
		// the received object is the class the constructor stands for,
		// and its type arguments are what the application has
		return $this->constructor->inferTemplateTypes($receivedType)
			->union($this->application->getStaticObjectType()->inferTemplateTypes($receivedType));
	}

	// the methods and properties of the class TColl will be, where `static` is that class

	public function getMethod(string $methodName, ClassMemberAccessAnswerer $scope): ExtendedMethodReflection
	{
		return $this->getUnresolvedMethodPrototype($methodName, $scope)->getTransformedMethod();
	}

	public function getProperty(string $propertyName, ClassMemberAccessAnswerer $scope): ExtendedPropertyReflection
	{
		return $this->getUnresolvedPropertyPrototype($propertyName, $scope)->getTransformedProperty();
	}

	public function getInstanceProperty(string $propertyName, ClassMemberAccessAnswerer $scope): ExtendedPropertyReflection
	{
		return $this->getUnresolvedInstancePropertyPrototype($propertyName, $scope)->getTransformedProperty();
	}

	public function getStaticProperty(string $propertyName, ClassMemberAccessAnswerer $scope): ExtendedPropertyReflection
	{
		return $this->getUnresolvedStaticPropertyPrototype($propertyName, $scope)->getTransformedProperty();
	}

	public function getUnresolvedMethodPrototype(string $methodName, ClassMemberAccessAnswerer $scope): UnresolvedMethodPrototypeReflection
	{
		$prototype = $this->resolve()->getUnresolvedMethodPrototype($methodName, $scope);
		if ($this->isResolvable()) {
			return $prototype;
		}

		return $prototype->withCalledOnType($this);
	}

	public function getUnresolvedPropertyPrototype(string $propertyName, ClassMemberAccessAnswerer $scope): UnresolvedPropertyPrototypeReflection
	{
		$prototype = $this->resolve()->getUnresolvedPropertyPrototype($propertyName, $scope);
		if ($this->isResolvable()) {
			return $prototype;
		}

		return $prototype->withFechedOnType($this);
	}

	public function getUnresolvedInstancePropertyPrototype(string $propertyName, ClassMemberAccessAnswerer $scope): UnresolvedPropertyPrototypeReflection
	{
		$prototype = $this->resolve()->getUnresolvedInstancePropertyPrototype($propertyName, $scope);
		if ($this->isResolvable()) {
			return $prototype;
		}

		return $prototype->withFechedOnType($this);
	}

	public function getUnresolvedStaticPropertyPrototype(string $propertyName, ClassMemberAccessAnswerer $scope): UnresolvedPropertyPrototypeReflection
	{
		$prototype = $this->resolve()->getUnresolvedStaticPropertyPrototype($propertyName, $scope);
		if ($this->isResolvable()) {
			return $prototype;
		}

		return $prototype->withFechedOnType($this);
	}

	/** @phpstan-assert-if-true self $type */
	private function isSameUnresolvedClass(Type $type): bool
	{
		return $type instanceof self
			&& !$this->isResolvable()
			&& $this->constructor->equals($type->constructor);
	}

	/**
	 * @param callable(Type): Type $cb
	 */
	public function traverse(callable $cb): Type
	{
		$constructor = $cb($this->constructor);
		$application = $this->application->traverse($cb);

		if ($this->constructor === $constructor && $this->application === $application) {
			return $this;
		}

		return $this->create($constructor, $application);
	}

	public function traverseSimultaneously(Type $right, callable $cb): Type
	{
		if (!$right instanceof self) {
			return $this;
		}

		$constructor = $cb($this->constructor, $right->constructor);
		$application = $this->application->traverseSimultaneously($right->application, $cb);

		if ($this->constructor === $constructor && $this->application === $application) {
			return $this;
		}

		return $this->create($constructor, $application);
	}

	/** A traversal may turn the application into anything, which then stands on its own. */
	private function create(Type $constructor, Type $application): Type
	{
		if (!$application instanceof GenericStaticType) {
			return $application;
		}

		return new self($constructor, $application, $this->consistent);
	}

	public function toPhpDocNode(): TypeNode
	{
		$constructor = $this->constructor->toPhpDocNode();
		if (!$constructor instanceof IdentifierTypeNode) {
			return $this->resolve()->toPhpDocNode();
		}

		return new GenericTypeNode(
			$constructor,
			array_map(static fn (Type $type): TypeNode => $type->toPhpDocNode(), $this->application->getTypes()),
		);
	}

}
