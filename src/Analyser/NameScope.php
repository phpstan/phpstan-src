<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PHPStan\PhpDoc\Tag\TemplateTag;
use PHPStan\PhpDoc\Tag\TypeAliasImportTag;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Generic\TemplateTypeScope;
use PHPStan\Type\Type;
use PHPStan\Type\TypeAlias;
use function array_key_exists;
use function array_merge;
use function array_shift;
use function count;
use function explode;
use function implode;
use function ltrim;
use function sprintf;
use function str_starts_with;
use function strtolower;

/**
 * @api
 */
final class NameScope
{

	private TemplateTypeMap $templateTypeMap;

	/**
	 * @api
	 * @param non-empty-string|null $namespace
	 * @param array<string, string> $uses alias(string) => fullName(string)
	 * @param array<string, string> $constUses alias(string) => fullName(string)
	 * @param array<string, TemplateTag> $templateTags
	 * @param array<string, true> $typeAliasesMap
	 * @param array<string, array{TypeAlias|TypeAliasImportTag, string}> $functionTypeAliases aliases declared or imported above the enclosing functions and methods, with the key they are cached under
	 */
	public function __construct(
		private ?string $namespace,
		private array $uses,
		private ?string $className = null,
		private ?string $functionName = null,
		?TemplateTypeMap $templateTypeMap = null,
		private array $templateTags = [],
		private array $typeAliasesMap = [],
		private bool $bypassTypeAliases = false,
		private array $constUses = [],
		private ?string $typeAliasClassName = null,
		private ?string $fileName = null,
		private array $functionTypeAliases = [],
	)
	{
		$this->templateTypeMap = $templateTypeMap ?? TemplateTypeMap::createEmpty();
	}

	/**
	 * The file the PHPDoc resolved in this scope is in, if it is in one.
	 */
	public function getFileName(): ?string
	{
		return $this->fileName;
	}

	public function getNamespace(): ?string
	{
		return $this->namespace;
	}

	/**
	 * @return array<string, string>
	 */
	public function getUses(): array
	{
		return $this->uses;
	}

	public function hasUseAlias(string $name): bool
	{
		return isset($this->uses[strtolower($name)]);
	}

	/**
	 * @return array<string, string>
	 */
	public function getConstUses(): array
	{
		return $this->constUses;
	}

	public function getClassName(): ?string
	{
		return $this->className;
	}

	public function getFunctionName(): ?string
	{
		return $this->functionName;
	}

	public function getClassNameForTypeAlias(): ?string
	{
		return $this->typeAliasClassName ?? $this->className;
	}

	public function resolveStringName(string $name): string
	{
		if (str_starts_with($name, '\\')) {
			return ltrim($name, '\\');
		}

		$nameParts = explode('\\', $name);
		$firstNamePart = strtolower($nameParts[0]);
		if (isset($this->uses[$firstNamePart])) {
			if (count($nameParts) === 1) {
				return $this->uses[$firstNamePart];
			}
			array_shift($nameParts);
			return sprintf('%s\\%s', $this->uses[$firstNamePart], implode('\\', $nameParts));
		}

		if ($this->namespace !== null) {
			return sprintf('%s\\%s', $this->namespace, $name);
		}

		return $name;
	}

	/**
	 * @return non-empty-list<string>
	 */
	public function resolveConstantNames(string $name): array
	{
		if (str_starts_with($name, '\\')) {
			return [ltrim($name, '\\')];
		}

		$nameParts = explode('\\', $name);
		$firstNamePart = strtolower($nameParts[0]);

		if (count($nameParts) > 1) {
			if (isset($this->uses[$firstNamePart])) {
				array_shift($nameParts);
				return [sprintf('%s\\%s', $this->uses[$firstNamePart], implode('\\', $nameParts))];
			}
		} elseif (isset($this->constUses[$firstNamePart])) {
			return [$this->constUses[$firstNamePart]];
		}

		if ($this->namespace !== null) {
			return [
				sprintf('%s\\%s', $this->namespace, $name),
				$name,
			];
		}

		return [$name];
	}

	public function getTemplateTypeScope(): ?TemplateTypeScope
	{
		if ($this->className !== null) {
			if ($this->functionName !== null) {
				return TemplateTypeScope::createWithMethod($this->className, $this->functionName);
			}

			return TemplateTypeScope::createWithClass($this->className);
		}

		if ($this->functionName !== null) {
			return TemplateTypeScope::createWithFunction($this->functionName);
		}

		return null;
	}

	public function getTemplateTypeMap(): TemplateTypeMap
	{
		return $this->templateTypeMap;
	}

	/**
	 * @return array<string, TemplateTag>
	 */
	public function getTemplateTags(): array
	{
		return $this->templateTags;
	}

	public function resolveTemplateTypeName(string $name): ?Type
	{
		return $this->templateTypeMap->getType($name);
	}

	/**
	 * @param array<string, TemplateTag> $templateTags
	 */
	public function withTemplateTypeMap(TemplateTypeMap $map, array $templateTags): self
	{
		if ($map->isEmpty() && $this->templateTypeMap->isEmpty()) {
			return $this;
		}

		return new self(
			$this->namespace,
			$this->uses,
			$this->className,
			$this->functionName,
			new TemplateTypeMap(array_merge(
				$this->templateTypeMap->getTypes(),
				$map->getTypes(),
			)),
			$templateTags,
			$this->typeAliasesMap,
			$this->bypassTypeAliases,
			$this->constUses,
			fileName: $this->fileName,
			functionTypeAliases: $this->functionTypeAliases,
		);
	}

	public function withoutNamespaceAndUses(): self
	{
		return new self(
			null,
			[],
			$this->className,
			$this->functionName,
			$this->templateTypeMap,
			$this->templateTags,
			$this->typeAliasesMap,
			$this->bypassTypeAliases,
			$this->constUses,
			fileName: $this->fileName,
			functionTypeAliases: $this->functionTypeAliases,
		);
	}

	public function withClassName(string $className): self
	{
		return new self(
			$this->namespace,
			$this->uses,
			$className,
			$this->functionName,
			$this->templateTypeMap,
			$this->templateTags,
			$this->typeAliasesMap,
			$this->bypassTypeAliases,
			$this->constUses,
			fileName: $this->fileName,
			functionTypeAliases: $this->functionTypeAliases,
		);
	}

	public function unsetTemplateType(string $name): self
	{
		$map = $this->templateTypeMap;
		if (!$map->hasType($name)) {
			return $this;
		}

		return new self(
			$this->namespace,
			$this->uses,
			$this->className,
			$this->functionName,
			$this->templateTypeMap->unsetType($name),
			$this->templateTags,
			$this->typeAliasesMap,
			$this->bypassTypeAliases,
			$this->constUses,
			fileName: $this->fileName,
			functionTypeAliases: $this->functionTypeAliases,
		);
	}

	public function bypassTypeAliases(): self
	{
		return new self($this->namespace, $this->uses, $this->className, $this->functionName, $this->templateTypeMap, $this->templateTags, $this->typeAliasesMap, true, $this->constUses, fileName: $this->fileName, functionTypeAliases: $this->functionTypeAliases);
	}

	public function shouldBypassTypeAliases(): bool
	{
		return $this->bypassTypeAliases;
	}

	public function hasTypeAlias(string $alias): bool
	{
		return array_key_exists($alias, $this->typeAliasesMap) || array_key_exists($alias, $this->functionTypeAliases);
	}

	/**
	 * An alias declared or imported above an enclosing function or method, with the key it is cached under.
	 * It takes precedence over an alias of the class.
	 *
	 * @return array{TypeAlias|TypeAliasImportTag, string}|null
	 */
	public function getFunctionTypeAlias(string $alias): ?array
	{
		return $this->functionTypeAliases[$alias] ?? null;
	}

	/**
	 * @return array<string, array{TypeAlias|TypeAliasImportTag, string}>
	 */
	public function getFunctionTypeAliases(): array
	{
		return $this->functionTypeAliases;
	}

	/**
	 * @param callable(self): array<string, array{TypeAlias|TypeAliasImportTag, string}> $createFunctionTypeAliases gets the new name scope,
	 *                                                                                           which the aliases declared in it resolve in
	 */
	public function withFunctionTypeAliases(callable $createFunctionTypeAliases): self
	{
		$self = clone $this;
		$self->functionTypeAliases = $createFunctionTypeAliases($self);

		return $self;
	}

}
