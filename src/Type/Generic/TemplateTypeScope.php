<?php declare(strict_types = 1);

namespace PHPStan\Type\Generic;

use PHPStan\Turbo\ShadowedByTurboExtension;
use function sprintf;

#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/TemplateTypeScope.cpp')]
final class TemplateTypeScope
{

	public static function createWithAnonymousFunction(): self
	{
		return new self(null, null);
	}

	public static function createWithFunction(string $functionName): self
	{
		return new self(null, $functionName);
	}

	public static function createWithMethod(string $className, string $functionName): self
	{
		return new self($className, $functionName);
	}

	public static function createWithClass(string $className): self
	{
		return new self($className, null);
	}

	/**
	 * For templates a type declares for itself, like the T of callable<T>(T): T
	 * or the K of array<K of key-of<Config>, Config[K]>.
	 *
	 * The type, as written, tells apart the templates of different types that
	 * share a name, like the two Ts of callable<T>(callable<T of int>(T): T, T): T.
	 */
	public static function createWithType(string $typeDescription): self
	{
		return new self(null, null, $typeDescription);
	}

	/**
	 * For a template the key of an array declares, like the K of array<K of key-of<Config>, Config[K]>
	 * or the T of class-string-map<T of Foo, T>: the item type of that array is what it is for each key.
	 *
	 * Only the array declaring it gives its template that meaning. Other templates in an array key,
	 * like the T of callable<T>(array<class-string<T>, T>): T, keep the meaning of an ordinary key.
	 */
	public static function createWithArrayKey(string $typeDescription): self
	{
		return new self(null, null, $typeDescription, true);
	}

	private function __construct(private ?string $className, private ?string $functionName, private ?string $typeDescription = null, private bool $arrayKey = false)
	{
	}

	/** @api */
	public function getClassName(): ?string
	{
		return $this->className;
	}

	/** @api */
	public function getFunctionName(): ?string
	{
		return $this->functionName;
	}

	/**
	 * The type declaring the templates, as written, for a scope created with createWithType().
	 *
	 * @api
	 */
	public function getTypeDescription(): ?string
	{
		return $this->typeDescription;
	}

	/**
	 * Whether the scope was created with createWithArrayKey().
	 *
	 * @api
	 */
	public function isArrayKey(): bool
	{
		return $this->arrayKey;
	}

	/** @api */
	public function equals(self $other): bool
	{
		return $this->className === $other->className
			&& $this->functionName === $other->functionName
			&& $this->typeDescription === $other->typeDescription
			&& $this->arrayKey === $other->arrayKey;
	}

	/** @api */
	public function describe(): string
	{
		if ($this->typeDescription !== null) {
			return sprintf('type %s', $this->typeDescription);
		}

		if ($this->className === null && $this->functionName === null) {
			return 'anonymous function';
		}

		if ($this->className === null) {
			return sprintf('function %s()', $this->functionName);
		}

		if ($this->functionName === null) {
			return sprintf('class %s', $this->className);
		}

		return sprintf('method %s::%s()', $this->className, $this->functionName);
	}

}
