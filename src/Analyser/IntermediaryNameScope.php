<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TypeAliasImportTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TypeAliasTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;

final class IntermediaryNameScope
{

	/**
	 * @param array<string, array{string, TemplateTagValueNode}> $templatePhpDocNodes
	 * @param array<string, true> $typeAliasesMap
	 * @param array{string, string, string, string|null, string|null}|null $traitData
	 * @param array<string, TypeNode> $localTypeAliasNodes the type aliases declared next to the @template tags, inlined into their bounds
	 * @param array<string, TypeAliasTagValueNode> $functionTypeAliasTagValueNodes the type aliases declared above a function or a method
	 * @param array<string, TypeAliasImportTagValueNode> $functionTypeAliasImportTagValueNodes the type aliases imported above a function or a method, by their local names
	 */
	public function __construct(
		private NamespaceUses $namespaceUses,
		private ?string $className = null,
		private ?string $functionName = null,
		private array $templatePhpDocNodes = [],
		private ?self $parent = null,
		private array $typeAliasesMap = [],
		private bool $bypassTypeAliases = false,
		private ?string $typeAliasClassName = null,
		private ?array $traitData = null,
		private array $localTypeAliasNodes = [],
		private array $functionTypeAliasTagValueNodes = [],
		private array $functionTypeAliasImportTagValueNodes = [],
	)
	{
	}

	/**
	 * @return non-empty-string|null
	 */
	public function getNamespace(): ?string
	{
		return $this->namespaceUses->getNamespace();
	}

	/**
	 * @return array<string, string>
	 */
	public function getUses(): array
	{
		return $this->namespaceUses->getUses();
	}

	/**
	 * @return array<string, string>
	 */
	public function getConstUses(): array
	{
		return $this->namespaceUses->getConstUses();
	}

	public function getClassName(): ?string
	{
		return $this->className;
	}

	public function getFunctionName(): ?string
	{
		return $this->functionName;
	}

	/**
	 * @return array<string, array{string, TemplateTagValueNode}>
	 */
	public function getTemplatePhpDocNodes(): array
	{
		return $this->templatePhpDocNodes;
	}

	public function withTraitData(string $fileName, string $className, string $traitName, ?string $lookForTraitName, ?string $docComment): self
	{
		return new self(
			$this->namespaceUses,
			$this->className,
			$this->functionName,
			$this->templatePhpDocNodes,
			$this->parent,
			$this->typeAliasesMap,
			$this->bypassTypeAliases,
			$this->typeAliasClassName,
			[$fileName, $className, $traitName, $lookForTraitName, $docComment],
			$this->localTypeAliasNodes,
			$this->functionTypeAliasTagValueNodes,
			$this->functionTypeAliasImportTagValueNodes,
		);
	}

	/**
	 * @param string[] $namesToUnset
	 */
	public function unsetTemplatePhpDocNodes(array $namesToUnset): self
	{
		$templatePhpDocNodes = $this->templatePhpDocNodes;
		foreach ($namesToUnset as $name) {
			unset($templatePhpDocNodes[$name]);
		}
		return new self(
			$this->namespaceUses,
			$this->className,
			$this->functionName,
			$templatePhpDocNodes,
			$this->parent,
			$this->typeAliasesMap,
			$this->bypassTypeAliases,
			$this->typeAliasClassName,
			$this->traitData,
			$this->localTypeAliasNodes,
			$this->functionTypeAliasTagValueNodes,
			$this->functionTypeAliasImportTagValueNodes,
		);
	}

	/**
	 * @return array{string, string, string, string|null, string|null}|null
	 */
	public function getTraitData(): ?array
	{
		return $this->traitData;
	}

	public function getParent(): ?self
	{
		return $this->parent;
	}

	/**
	 * @return array<string, true>
	 */
	public function getTypeAliasesMap(): array
	{
		return $this->typeAliasesMap;
	}

	/**
	 * @return array<string, TypeNode>
	 */
	public function getLocalTypeAliasNodes(): array
	{
		return $this->localTypeAliasNodes;
	}

	/**
	 * @return array<string, TypeAliasTagValueNode>
	 */
	public function getFunctionTypeAliasTagValueNodes(): array
	{
		return $this->functionTypeAliasTagValueNodes;
	}

	/**
	 * @return array<string, TypeAliasImportTagValueNode>
	 */
	public function getFunctionTypeAliasImportTagValueNodes(): array
	{
		return $this->functionTypeAliasImportTagValueNodes;
	}

	public function shouldBypassTypeAliases(): bool
	{
		return $this->bypassTypeAliases;
	}

	public function getClassNameForTypeAlias(): ?string
	{
		return $this->typeAliasClassName;
	}

}
