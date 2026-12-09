<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PHPStan\Analyser\NameScope;
use PHPStan\PhpDoc\Tag\TemplateTag;
use PHPStan\PhpDoc\TypeNodeResolver;
use PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Turbo\ReferencedByTurboExtension;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeFactory;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Generic\TemplateTypeScope;
use PHPStan\Type\Generic\TemplateTypeVariance;
use function array_key_exists;
use function array_map;
use function array_merge;
use function count;
use function implode;
use function sprintf;

#[ReferencedByTurboExtension(key: 'typeAlias')]
final class TypeAlias
{

	private ?Type $resolvedType = null;

	/** @var array<non-empty-string, TemplateTag>|null */
	private ?array $templateTags = null;

	/**
	 * @param list<TemplateTagValueNode> $templateTagValueNodes the alias's own parameters, like the T of `Foo<T>`
	 */
	public function __construct(
		private TypeNode $typeNode,
		private NameScope $nameScope,
		private string $name = '',
		private array $templateTagValueNodes = [],
	)
	{
	}

	public static function invalid(): self
	{
		$self = new self(new IdentifierTypeNode('*ERROR*'), new NameScope(null, []));
		$self->resolvedType = new CircularTypeAliasErrorType();
		return $self;
	}

	public function getName(): string
	{
		return $this->name;
	}

	/** The class that declares the alias with `@phpstan-type`, or null for a global alias or one above a function. */
	public function getDeclaringClassName(): ?string
	{
		if ($this->nameScope->getFunctionName() !== null) {
			return null;
		}

		return $this->nameScope->getClassNameForTypeAlias();
	}

	public function isGeneric(): bool
	{
		return $this->templateTagValueNodes !== [];
	}

	/**
	 * The names of the alias's own parameters, in the order they are declared.
	 *
	 * @return list<string>
	 */
	public function getTemplateNames(): array
	{
		return array_map(static fn (TemplateTagValueNode $node): string => $node->name, $this->templateTagValueNodes);
	}

	/**
	 * The alias's own parameters, in the order they are declared.
	 *
	 * @return array<non-empty-string, TemplateTag>
	 */
	public function getTemplateTags(TypeNodeResolver $typeNodeResolver): array
	{
		if ($this->templateTags !== null) {
			return $this->templateTags;
		}

		$valueNodes = [];
		foreach ($this->templateTagValueNodes as $valueNode) {
			$valueNodes[$valueNode->name] = [$valueNode, TemplateTypeVariance::createInvariant()];
		}

		return $this->templateTags = $typeNodeResolver->resolveTemplateTags($valueNodes, $this->nameScope, $this->getTemplateTypeScope(), new MixedType(true));
	}

	/** The scope of the alias's own parameters, which the arguments of `Foo<int>` replace. */
	public function getTemplateTypeScope(): TemplateTypeScope
	{
		return TemplateTypeScope::createWithType($this->describe());
	}

	/** The alias with the names of its parameters, like `Foo<T>`. */
	public function describe(): string
	{
		return sprintf(
			'%s<%s>',
			$this->name,
			implode(', ', $this->getTemplateNames()),
		);
	}

	/**
	 * The body of the alias. In the body of a generic alias, its parameters are
	 * templates of getTemplateTypeScope() until resolveWithArguments() replaces them.
	 */
	public function resolve(TypeNodeResolver $typeNodeResolver): Type
	{
		if ($this->resolvedType !== null) {
			return $this->resolvedType;
		}

		$type = $this->resolveWithMap($typeNodeResolver, $this->getParameterTypes($typeNodeResolver));
		// inside an alias that is being resolved, its references are not bound yet
		if (!RecursiveType::hasFreeReferences($type)) {
			$this->resolvedType = $type;
		}

		return $type;
	}

	/**
	 * The resolved body of a generic alias with its parameters replaced by $arguments,
	 * like `Foo<int>`. Arguments that do not fit the parameters make it an ErrorType that says why.
	 *
	 * @param list<Type> $arguments
	 * @param callable(Type): Type $adaptParameterType applied to the bounds and defaults like it was to $body,
	 *                                                 e.g. the templates of the class an alias is imported from replaced by their bounds
	 */
	public function resolveWithArguments(TypeNodeResolver $typeNodeResolver, Type $body, array $arguments, callable $adaptParameterType): Type
	{
		$map = $this->mapArguments($typeNodeResolver, $arguments, $adaptParameterType);
		if ($map instanceof ErrorType) {
			return $map;
		}

		return self::substitute($body, $this->getTemplateTypeScope(), $map);
	}

	/**
	 * The parameters as templates of getTemplateTypeScope(), by their names.
	 *
	 * @return array<string, Type>
	 */
	public function getParameterTypes(TypeNodeResolver $typeNodeResolver): array
	{
		$templateTypeScope = $this->getTemplateTypeScope();

		return array_map(static fn (TemplateTag $tag): Type => TemplateTypeFactory::fromTemplateTag($templateTypeScope, $tag), $this->getTemplateTags($typeNodeResolver));
	}

	/**
	 * The body resolved with the parameters standing for the types in $map, from mapArguments(),
	 * for an alias whose references to itself are expanded with the arguments they get.
	 *
	 * @param array<string, Type> $map
	 */
	public function resolveWithMap(TypeNodeResolver $typeNodeResolver, array $map): Type
	{
		if ($map === []) {
			return $typeNodeResolver->resolve($this->typeNode, $this->nameScope);
		}

		return $typeNodeResolver->resolve($this->typeNode, $this->nameScope->withTemplateTypeMap(
			new TemplateTypeMap($map),
			array_merge($this->nameScope->getTemplateTags(), $this->getTemplateTags($typeNodeResolver)),
		));
	}

	/**
	 * The type each parameter stands for. A parameter without an argument takes its default,
	 * and without one its bound.
	 *
	 * @param list<Type> $arguments
	 * @param callable(Type): Type $adaptParameterType
	 * @return array<string, Type>|ErrorType
	 */
	public function mapArguments(TypeNodeResolver $typeNodeResolver, array $arguments, callable $adaptParameterType)
	{
		$templateTypeScope = $this->getTemplateTypeScope();
		$templateTags = $this->getTemplateTags($typeNodeResolver);

		// like a missing argument, a bare alias is fine only when all its parameters have defaults
		$requiredCount = 0;
		foreach ($templateTags as $tag) {
			if ($tag->getDefault() !== null) {
				continue;
			}
			$requiredCount++;
		}
		$count = count($arguments);
		if ($count < $requiredCount || $count > count($templateTags)) {
			return new ErrorType(sprintf(
				'Type alias %s takes %s, %d given.',
				$this->describe(),
				$requiredCount === count($templateTags)
					? sprintf('%d type argument%s', $requiredCount, $requiredCount === 1 ? '' : 's')
					: sprintf('%d to %d type arguments', $requiredCount, count($templateTags)),
				$count,
			));
		}

		$map = [];
		$i = 0;
		foreach ($templateTags as $name => $tag) {
			if (array_key_exists($i, $arguments)) {
				// a bound may refer to the parameters before it, like the A of `Foo<A, B of A>`
				$bound = self::substitute($adaptParameterType($tag->getBound()), $templateTypeScope, $map);
				if (!$bound->isSuperTypeOf($arguments[$i])->yes()) {
					$verbosity = VerbosityLevel::value();
					return new ErrorType(sprintf(
						'Type %s in type alias %s is not subtype of the bound %s of its parameter %s.',
						$arguments[$i]->describe($verbosity),
						$this->describe(),
						$bound->describe($verbosity),
						$name,
					));
				}
				$map[$name] = $arguments[$i];
			} else {
				// a default may refer to the parameters before it, like the A of `Pair<A, B = A>`
				$map[$name] = self::substitute($adaptParameterType($tag->getDefault() ?? $tag->getBound()), $templateTypeScope, $map);
			}
			$i++;
		}

		return $map;
	}

	/**
	 * @param array<string, Type> $map
	 */
	private static function substitute(Type $type, TemplateTypeScope $templateTypeScope, array $map): Type
	{
		return TypeTraverser::map($type, static function (Type $type, callable $traverse) use ($templateTypeScope, $map): Type {
			if (
				$type instanceof TemplateType
				&& array_key_exists($type->getName(), $map)
				&& $type->getScope()->equals($templateTypeScope)
			) {
				return $map[$type->getName()];
			}

			return $traverse($type);
		});
	}

}
