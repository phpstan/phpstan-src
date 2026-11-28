<?php declare(strict_types = 1);

namespace PHPStan\PhpDoc;

use Override;
use PHPStan\PhpDocParser\Ast\AbstractNodeVisitor;
use PHPStan\PhpDocParser\Ast\Node;
use PHPStan\PhpDocParser\Ast\NodeTraverser;
use PHPStan\PhpDocParser\Ast\NodeVisitor\CloningVisitor;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeItemNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ObjectShapeItemNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use function array_key_exists;
use function array_keys;
use function spl_object_id;

/**
 * A class-level @template bound may name a type alias of the same class that mentions
 * the class's templates, e.g. `@template U of TList` with `@phpstan-type TList list<T>`.
 * Resolving the alias on its own would resolve T before the class's templates exist,
 * so such aliases are written into the bound instead. Aliases that mention no template
 * stay names and resolve as usual.
 */
final class TemplateBoundAliasInliner
{

	/**
	 * @param array<string, TypeNode> $aliasNodes
	 * @param array<string, mixed> $templateNames
	 */
	public static function inline(TypeNode $typeNode, array $aliasNodes, array $templateNames): TypeNode
	{
		if ($aliasNodes === []) {
			return $typeNode;
		}

		$aliasesToInline = [];
		foreach ($aliasNodes as $aliasName => $aliasNode) {
			if (array_key_exists($aliasName, $templateNames)) {
				// a template named like an alias is reported elsewhere; the alias wins there
				// already, but inlining it would only hide the template
				continue;
			}
			if (!self::mentionsTemplate($aliasName, $aliasNodes, $templateNames, [])) {
				continue;
			}

			$aliasesToInline[$aliasName] = $aliasNode;
		}

		if ($aliasesToInline === []) {
			return $typeNode;
		}

		return self::inlineAliases($typeNode, $aliasesToInline, []);
	}

	/**
	 * @param array<string, TypeNode> $aliasNodes
	 * @param array<string, mixed> $templateNames
	 * @param array<string, true> $visiting
	 */
	private static function mentionsTemplate(string $aliasName, array $aliasNodes, array $templateNames, array $visiting): bool
	{
		if (array_key_exists($aliasName, $visiting)) {
			return false;
		}
		$visiting[$aliasName] = true;

		foreach (array_keys(self::findIdentifierNames($aliasNodes[$aliasName])) as $name) {
			if (array_key_exists($name, $aliasNodes) && !array_key_exists($name, $templateNames)) {
				if (self::mentionsTemplate($name, $aliasNodes, $templateNames, $visiting)) {
					return true;
				}
				continue;
			}
			if (array_key_exists($name, $templateNames)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<string, TypeNode> $aliasesToInline
	 * @param array<string, true> $inlining aliases being inlined further up, left as names to break cycles
	 */
	private static function inlineAliases(TypeNode $typeNode, array $aliasesToInline, array $inlining): TypeNode
	{
		$visitor = new class ($aliasesToInline, $inlining) extends AbstractNodeVisitor {

			/** @var array<int, true> */
			private array $shapeKeys = [];

			/**
			 * @param array<string, TypeNode> $aliasesToInline
			 * @param array<string, true> $inlining
			 */
			public function __construct(private array $aliasesToInline, private array $inlining)
			{
			}

			#[Override]
			public function enterNode(Node $node)
			{
				if (($node instanceof ArrayShapeItemNode || $node instanceof ObjectShapeItemNode) && $node->keyName instanceof IdentifierTypeNode) {
					$this->shapeKeys[spl_object_id($node->keyName)] = true;
				}

				return null;
			}

			/**
			 * @return TypeNode|null
			 */
			#[Override]
			public function leaveNode(Node $node)
			{
				if (
					!$node instanceof IdentifierTypeNode
					|| array_key_exists(spl_object_id($node), $this->shapeKeys)
					|| !array_key_exists($node->name, $this->aliasesToInline)
					|| array_key_exists($node->name, $this->inlining)
				) {
					return null;
				}

				return TemplateBoundAliasInliner::inlineAlias($node->name, $this->aliasesToInline, $this->inlining);
			}

		};

		[$result] = (new NodeTraverser([new CloningVisitor(), $visitor]))->traverse([$typeNode]);

		return $result instanceof TypeNode ? $result : $typeNode;
	}

	/**
	 * @internal
	 * @param array<string, TypeNode> $aliasesToInline
	 * @param array<string, true> $inlining
	 */
	public static function inlineAlias(string $aliasName, array $aliasesToInline, array $inlining): TypeNode
	{
		$inlining[$aliasName] = true;

		return self::inlineAliases($aliasesToInline[$aliasName], $aliasesToInline, $inlining);
	}

	/**
	 * @return array<string, true>
	 */
	private static function findIdentifierNames(TypeNode $typeNode): array
	{
		$visitor = new class extends AbstractNodeVisitor {

			/** @var array<string, true> */
			public array $names = [];

			#[Override]
			public function enterNode(Node $node)
			{
				if ($node instanceof IdentifierTypeNode) {
					$this->names[$node->name] = true;
				}

				return null;
			}

		};
		(new NodeTraverser([$visitor]))->traverse([$typeNode]);

		return $visitor->names;
	}

}
