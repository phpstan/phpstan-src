<?php declare(strict_types = 1);

namespace PHPStan\PhpDoc;

use Override;
use PHPStan\PhpDocParser\Ast\AbstractNodeVisitor;
use PHPStan\PhpDocParser\Ast\Node;
use PHPStan\PhpDocParser\Ast\NodeTraverser;
use PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use function array_key_exists;
use function array_keys;
use function array_pop;
use function min;

/**
 * Orders the @template tags of one declaration so that every tag comes after the tags
 * its bound and default mention, e.g. `@template U of T` after `@template T`, whatever
 * order they are written in. Tags that mention each other, directly or through others,
 * form one group.
 */
final class TemplateTagDependencyOrder
{

	/**
	 * @param array<non-empty-string, TemplateTagValueNode> $valueNodes
	 * @return list<list<non-empty-string>> groups of mutually dependent names, each after the groups it depends on
	 */
	public static function order(array $valueNodes): array
	{
		$edges = [];
		foreach ($valueNodes as $name => $valueNode) {
			$edges[$name] = self::findReferencedNames($valueNode, $valueNodes);
		}

		// Tarjan's algorithm emits strongly connected components in reverse topological
		// order of the "depends on" edges, i.e. dependencies first.
		$index = 0;
		$indices = [];
		$lowLinks = [];
		$stack = [];
		$onStack = [];
		$components = [];

		$visit = static function (string $name) use (&$visit, &$index, &$indices, &$lowLinks, &$stack, &$onStack, &$components, $edges): void {
			$indices[$name] = $index;
			$lowLinks[$name] = $index;
			$index++;
			$stack[] = $name;
			$onStack[$name] = true;

			foreach ($edges[$name] as $dependency) {
				if (!array_key_exists($dependency, $indices)) {
					$visit($dependency);
					$lowLinks[$name] = min($lowLinks[$name], $lowLinks[$dependency]);
				} elseif (array_key_exists($dependency, $onStack)) {
					$lowLinks[$name] = min($lowLinks[$name], $indices[$dependency]);
				}
			}

			if ($lowLinks[$name] !== $indices[$name]) {
				return;
			}

			$component = [];
			do {
				/** @var non-empty-string $member */
				$member = array_pop($stack);
				unset($onStack[$member]);
				$component[$member] = true;
			} while ($member !== $name);

			// keep declaration order inside a group
			$ordered = [];
			foreach (array_keys($edges) as $declaredName) {
				if (!array_key_exists($declaredName, $component)) {
					continue;
				}

				$ordered[] = $declaredName;
			}
			$components[] = $ordered;
		};

		foreach (array_keys($edges) as $name) {
			if (array_key_exists($name, $indices)) {
				continue;
			}

			$visit($name);
		}

		return $components;
	}

	/**
	 * @param array<non-empty-string, TemplateTagValueNode> $valueNodes
	 * @return list<non-empty-string>
	 */
	private static function findReferencedNames(TemplateTagValueNode $valueNode, array $valueNodes): array
	{
		$nodes = [];
		if ($valueNode->bound !== null) {
			$nodes[] = $valueNode->bound;
		}
		if ($valueNode->default !== null) {
			$nodes[] = $valueNode->default;
		}
		if ($nodes === []) {
			return [];
		}

		$visitor = new class ($valueNodes) extends AbstractNodeVisitor {

			/** @var array<non-empty-string, true> */
			public array $names = [];

			/**
			 * @param array<non-empty-string, TemplateTagValueNode> $valueNodes
			 */
			public function __construct(private array $valueNodes)
			{
			}

			#[Override]
			public function enterNode(Node $node)
			{
				if ($node instanceof IdentifierTypeNode && array_key_exists($node->name, $this->valueNodes)) {
					$this->names[$node->name] = true;
				}

				return null;
			}

		};

		(new NodeTraverser([$visitor]))->traverse($nodes);

		return array_keys($visitor->names);
	}

}
