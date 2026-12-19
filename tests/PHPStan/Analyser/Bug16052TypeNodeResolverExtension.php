<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PHPStan\PhpDoc\TypeNodeResolver;
use PHPStan\PhpDoc\TypeNodeResolverAwareExtension;
use PHPStan\PhpDoc\TypeNodeResolverExtension;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\NullType;
use PHPStan\Type\Type;
use function count;

/**
 * Like phpstan-doctrine's QueryTypeNodeResolverExtension, resolves Query<TResult>
 * to a generic object of both template types without call-site variances.
 */
final class Bug16052TypeNodeResolverExtension implements TypeNodeResolverExtension, TypeNodeResolverAwareExtension
{

	private TypeNodeResolver $typeNodeResolver;

	public function setTypeNodeResolver(TypeNodeResolver $typeNodeResolver): void
	{
		$this->typeNodeResolver = $typeNodeResolver;
	}

	public function resolve(TypeNode $typeNode, NameScope $nameScope): ?Type
	{
		if (
			!$typeNode instanceof GenericTypeNode
			|| !$typeNode->type instanceof IdentifierTypeNode
			|| count($typeNode->genericTypes) !== 1
			|| $nameScope->resolveStringName($typeNode->type->name) !== 'Bug16052\Query'
		) {
			return null;
		}

		return new GenericObjectType('Bug16052\Query', [
			new NullType(),
			$this->typeNodeResolver->resolve($typeNode->genericTypes[0], $nameScope),
		]);
	}

}
