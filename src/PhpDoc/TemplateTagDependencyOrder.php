<?php declare(strict_types = 1);

namespace PHPStan\PhpDoc;

use Override;
use PHPStan\PhpDocParser\Ast\AbstractNodeVisitor;
use PHPStan\PhpDocParser\Ast\Node;
use PHPStan\PhpDocParser\Ast\NodeTraverser;
use PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IntersectionTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use function array_fill_keys;
use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_merge;
use function array_pop;
use function array_reverse;
use function array_shift;
use function array_values;
use function count;
use function in_array;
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
	 * @return list<list<non-empty-string>> groups of mutually dependent names, each after the groups it depends on, and inside a group after the names its bound and default mention directly
	 */
	public static function order(array $valueNodes): array
	{
		$edges = [];
		$bareEdges = [];
		foreach ($valueNodes as $name => $valueNode) {
			$edges[$name] = self::findReferencedNames($valueNode, $valueNodes);
			$bareNames = [];
			foreach ([$valueNode->bound, $valueNode->default] as $node) {
				if ($node === null) {
					continue;
				}

				self::collectBareNames($node, $valueNodes, $bareNames);
			}
			$bareEdges[$name] = array_keys($bareNames);
		}

		$groups = [];
		foreach (self::components($edges) as $component) {
			if (count($component) === 1) {
				$groups[] = $component;
				continue;
			}

			// inside a group, `T of U` with `U of list<T>` resolves U first, so that T is
			// bounded by U itself and only references inside generic types wait for their
			// template
			$members = array_fill_keys($component, true);
			$groupEdges = [];
			foreach ($component as $name) {
				$groupEdges[$name] = array_values(array_filter($bareEdges[$name], static fn (string $dependency): bool => array_key_exists($dependency, $members)));
			}
			$groups[] = array_merge(...self::components($groupEdges));
		}

		return $groups;
	}

	/**
	 * Finds the tags whose bound (or default, with $defaults) refers back to the tag itself
	 * through bare templates only: at the top level, or as a member of a union, an
	 * intersection or a nullable type. Nothing can satisfy such a bound. A reference
	 * inside a generic type, an array or a shape does not count, so `@template T of
	 * Comparable<T>` is fine.
	 *
	 * @param array<non-empty-string, TemplateTagValueNode> $valueNodes
	 * @return array<non-empty-string, non-empty-list<non-empty-string>> the cycle starting and ending at each tag on one, e.g. A, B, A
	 */
	public static function findBareCycles(array $valueNodes, bool $defaults): array
	{
		$edges = [];
		foreach ($valueNodes as $name => $valueNode) {
			$node = $defaults ? $valueNode->default : $valueNode->bound;
			$names = [];
			if ($node !== null) {
				self::collectBareNames($node, $valueNodes, $names);
			}
			$edges[$name] = array_keys($names);
		}

		$cycles = [];
		foreach (self::components($edges) as $component) {
			$first = $component[0];
			if (count($component) === 1 && !in_array($first, $edges[$first], true)) {
				continue;
			}

			$members = array_fill_keys($component, true);
			foreach ($component as $name) {
				$cycles[$name] = self::findPathBack($name, $edges, $members);
			}
		}

		return $cycles;
	}

	/**
	 * @param array<non-empty-string, TemplateTagValueNode> $valueNodes
	 * @param array<non-empty-string, true> $names
	 */
	private static function collectBareNames(TypeNode $typeNode, array $valueNodes, array &$names): void
	{
		if ($typeNode instanceof IdentifierTypeNode) {
			if (array_key_exists($typeNode->name, $valueNodes)) {
				$names[$typeNode->name] = true;
			}
			return;
		}

		if ($typeNode instanceof UnionTypeNode || $typeNode instanceof IntersectionTypeNode) {
			foreach ($typeNode->types as $innerType) {
				self::collectBareNames($innerType, $valueNodes, $names);
			}
			return;
		}

		if (!($typeNode instanceof NullableTypeNode)) {
			return;
		}

		self::collectBareNames($typeNode->type, $valueNodes, $names);
	}

	/**
	 * Shortest walk from $start along $edges, staying among $members, back to $start.
	 *
	 * @param non-empty-string $start
	 * @param array<non-empty-string, list<non-empty-string>> $edges
	 * @param array<non-empty-string, true> $members
	 * @return non-empty-list<non-empty-string>
	 */
	private static function findPathBack(string $start, array $edges, array $members): array
	{
		$previous = [];
		$queue = [$start];
		while ($queue !== []) {
			$name = array_shift($queue);
			foreach ($edges[$name] as $next) {
				if (!array_key_exists($next, $members)) {
					continue;
				}
				if ($next === $start) {
					$path = [$start];
					for ($at = $name; $at !== $start; $at = $previous[$at]) {
						$path[] = $at;
					}
					$path[] = $start;

					return array_reverse($path);
				}
				if (array_key_exists($next, $previous)) {
					continue;
				}

				$previous[$next] = $name;
				$queue[] = $next;
			}
		}

		return [$start, $start];
	}

	/**
	 * @param array<non-empty-string, list<non-empty-string>> $edges
	 * @return list<list<non-empty-string>>
	 */
	private static function components(array $edges): array
	{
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

		// the closure captures itself by reference; PHPStan runs with the cycle collector disabled, so break the cycle here
		$visit = null; // phpcs:ignore SlevomatCodingStandard.Variables.UnusedVariable.UnusedVariable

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
