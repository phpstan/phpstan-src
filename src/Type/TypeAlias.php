<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PHPStan\Analyser\NameScope;
use PHPStan\PhpDoc\TypeNodeResolver;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Turbo\ReferencedByTurboExtension;

#[ReferencedByTurboExtension(key: 'typeAlias')]
final class TypeAlias
{

	private ?Type $resolvedType = null;

	public function __construct(
		private TypeNode $typeNode,
		private NameScope $nameScope,
	)
	{
	}

	public static function invalid(): self
	{
		$self = new self(new IdentifierTypeNode('*ERROR*'), new NameScope(null, []));
		$self->resolvedType = new CircularTypeAliasErrorType();
		return $self;
	}

	public function resolve(TypeNodeResolver $typeNodeResolver): Type
	{
		if ($this->resolvedType !== null) {
			return $this->resolvedType;
		}

		$type = $typeNodeResolver->resolve($this->typeNode, $this->nameScope);
		// inside an alias that is being resolved, its references are not bound yet
		if (!RecursiveType::hasFreeReferences($type)) {
			$this->resolvedType = $type;
		}

		return $type;
	}

}
