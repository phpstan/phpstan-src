<?php declare(strict_types = 1);

namespace PHPStan\Fixable;

use Override;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;
use PHPStan\Rules\NodeFix;
use function array_key_exists;
use function spl_object_id;

/**
 * Like CloningVisitor, but clones only the nodes that contain a fixed node or are inside one.
 * The rest of the file stays the original nodes, shared by the original and the new statements,
 * and the nodes the following visitors do not visit. Printing them is copying their tokens,
 * see PhpPrinter::printFormatPreservingShared(), so a fix in a large file does not clone
 * and print the whole file.
 *
 * Runs before ReplacingNodeVisitor in the same traversal.
 */
final class PathCloningVisitor extends NodeVisitorAbstract
{

	/** @var list<array{int, int}> start and end file positions of the fixed nodes */
	private array $fixedRanges = [];

	/** @var list<Node> */
	private array $sharedNodes = [];

	/**
	 * @param non-empty-list<NodeFix> $fixes
	 */
	public function __construct(array $fixes)
	{
		foreach ($fixes as $fix) {
			$start = $fix->node->getStartFilePos();
			if ($start < 0) {
				// ReplacingNodeVisitor does not find it either, the fix is not complete
				continue;
			}

			$this->fixedRanges[] = [$start, $fix->node->getEndFilePos()];
		}
	}

	#[Override]
	public function enterNode(Node $node): Node|int
	{
		if (!$this->isOnPath($node)) {
			$this->sharedNodes[] = $node;
			return NodeVisitor::DONT_TRAVERSE_CURRENT_AND_CHILDREN;
		}

		$clone = clone $node;
		$clone->setAttribute('origNode', $node);

		return $clone;
	}

	/**
	 * The original nodes the new statements contain, without their descendants.
	 *
	 * @return list<Node>
	 */
	public function getSharedNodes(): array
	{
		return $this->sharedNodes;
	}

	/**
	 * Replaces the shared nodes in $stmts with their clones, for visitors that change the nodes
	 * they visit or that tell an added node by its missing origNode attribute.
	 *
	 * @param Node[] $stmts
	 * @return Node[]
	 */
	public function cloneSharedNodes(array $stmts): array
	{
		$sharedNodeIds = [];
		foreach ($this->sharedNodes as $sharedNode) {
			$sharedNodeIds[spl_object_id($sharedNode)] = true;
		}
		$this->sharedNodes = [];

		return (new NodeTraverser(new class ($sharedNodeIds) extends NodeVisitorAbstract {

			/**
			 * @param array<int, true> $sharedNodeIds
			 */
			public function __construct(private array $sharedNodeIds)
			{
			}

			#[Override]
			public function enterNode(Node $node): ?int
			{
				return array_key_exists(spl_object_id($node), $this->sharedNodeIds) ? NodeVisitor::DONT_TRAVERSE_CHILDREN : null;
			}

			#[Override]
			public function leaveNode(Node $node): ?Node
			{
				if (!array_key_exists(spl_object_id($node), $this->sharedNodeIds)) {
					return null;
				}

				/** @var array{Node} $clones */
				$clones = (new NodeTraverser(new CloningVisitor()))->traverse([$node]);

				return $clones[0];
			}

		}))->traverse($stmts);
	}

	/**
	 * A node without a position is cloned, it cannot be told where it is.
	 */
	private function isOnPath(Node $node): bool
	{
		$start = $node->getStartFilePos();
		if ($start < 0) {
			return true;
		}

		$end = $node->getEndFilePos();
		foreach ($this->fixedRanges as [$fixedStart, $fixedEnd]) {
			if ($start <= $fixedStart && $fixedEnd <= $end) {
				return true;
			}
			if ($fixedStart <= $start && $end <= $fixedEnd) {
				return true;
			}
		}

		return false;
	}

}
