<?php declare(strict_types = 1);

namespace PHPStan\Parser;

use LogicException;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use ReflectionMethod;
use function array_splice;
use function count;
use function get_class;
use function gettype;
use function is_a;
use function is_array;
use function sprintf;
use const PHP_INT_MAX;

/**
 * Walks the AST like PhpParser\NodeTraverser with the same visitors in the same
 * order, but does not call a visitor for the nodes it is known to ignore: most
 * of the visitors of RichParser look at one or two node types, and calling all
 * of them for each node is most of the cost of the walk.
 *
 * A visitor that is not listed here, like the one of an extension, is called for
 * each node, unless it inherits the empty method of NodeVisitorAbstract.
 *
 * The lists have to be updated together with the visitors, RichParserNodeTraverserTest
 * compares the result with the one of PhpParser\NodeTraverser.
 */
final class RichParserNodeTraverser
{

	/** Nodes a visitor does something with in enterNode() */
	private const ENTERED_NODE_TYPES = [
		NameResolver::class => [
			Stmt\Namespace_::class,
			Stmt\Use_::class,
			Stmt\GroupUse::class,
			Stmt\ClassLike::class,
			Stmt\Function_::class,
			Stmt\ClassMethod::class,
			Expr\Closure::class,
			Expr\ArrowFunction::class,
			Stmt\Property::class,
			Node\PropertyHook::class,
			Stmt\Const_::class,
			Stmt\ClassConst::class,
			Stmt\EnumCase::class,
			Expr\StaticCall::class,
			Expr\StaticPropertyFetch::class,
			Expr\ClassConstFetch::class,
			Expr\New_::class,
			Expr\Instanceof_::class,
			Stmt\Catch_::class,
			Expr\FuncCall::class,
			Expr\ConstFetch::class,
			Stmt\TraitUse::class,
		],
		TraitCollectingVisitor::class => [Stmt\Trait_::class],
		AnonymousClassVisitor::class => [Stmt\Class_::class],
		ArrayFilterArgVisitor::class => [Expr\FuncCall::class],
		ArrayFindArgVisitor::class => [Expr\FuncCall::class],
		ArrayMapArgVisitor::class => [Expr\FuncCall::class],
		ArrayOffsetNormalizingVisitor::class => [Expr\ArrayDimFetch::class],
		ArrayWalkArgVisitor::class => [Expr\FuncCall::class],
		ArrowFunctionArgVisitor::class => [Expr\FuncCall::class],
		CleaningVisitor::class => [
			Stmt\Function_::class,
			Stmt\ClassMethod::class,
			Expr\Closure::class,
			Node\PropertyHook::class,
		],
		ClosureArgVisitor::class => [Expr\FuncCall::class],
		ClosureBindArgVisitor::class => [Expr\StaticCall::class],
		ClosureBindToVarVisitor::class => [Expr\MethodCall::class],
		CurlSetOptArgVisitor::class => [Expr\FuncCall::class],
		CurlSetOptArrayArgVisitor::class => [Expr\FuncCall::class],
		DeclarePositionVisitor::class => [Stmt::class],
		GotoLabelVisitor::class => [
			Stmt\Label::class,
			Stmt\Goto_::class,
			Stmt\Function_::class,
			Stmt\ClassMethod::class,
			Expr\Closure::class,
			Stmt\ClassLike::class,
			Node\PropertyHook::class,
		],
		ImmediatelyInvokedClosureVisitor::class => [Expr\FuncCall::class],
		ImplodeArgVisitor::class => [Expr\FuncCall::class],
		LastConditionVisitor::class => [
			Expr\Match_::class,
			Stmt\Function_::class,
			Stmt\ClassMethod::class,
			Stmt\If_::class,
			Stmt\ElseIf_::class,
			Stmt\Else_::class,
			Stmt\Case_::class,
			Stmt\Catch_::class,
			Stmt\Do_::class,
			Stmt\Finally_::class,
			Stmt\For_::class,
			Stmt\Foreach_::class,
			Stmt\Namespace_::class,
			Stmt\TryCatch::class,
			Stmt\While_::class,
		],
		MagicConstantParamDefaultVisitor::class => [Node\Param::class],
		NewAssignedToPropertyVisitor::class => [
			Expr\Assign::class,
			Expr\AssignRef::class,
			Expr\AssignOp::class,
		],
		ParentStmtTypesVisitor::class => [Stmt::class, Expr\Closure::class],
		PreservedPropertiesVisitor::class => [
			Stmt\ClassLike::class,
			Stmt\ClassMethod::class,
			Stmt\Function_::class,
			Stmt\Unset_::class,
			Stmt\Foreach_::class,
			Stmt\Return_::class,
			Node\ArrayItem::class,
			Node\Scalar\String_::class,
			Expr\Closure::class,
			Expr\ArrowFunction::class,
			Expr\Array_::class,
			Expr\Variable::class,
			Expr\PropertyFetch::class,
			Expr\NullsafePropertyFetch::class,
			Expr\Instanceof_::class,
			Expr\BinaryOp\Identical::class,
			Expr\BinaryOp\NotIdentical::class,
			Expr\BinaryOp\Equal::class,
			Expr\BinaryOp\NotEqual::class,
			Expr\ClassConstFetch::class,
			Expr\StaticPropertyFetch::class,
			Expr\MethodCall::class,
			Expr\NullsafeMethodCall::class,
			Expr\StaticCall::class,
			Expr\FuncCall::class,
			Expr\New_::class,
			Expr\Assign::class,
			Expr\AssignOp::class,
			Expr\AssignRef::class,
			Expr\PreInc::class,
			Expr\PreDec::class,
			Expr\PostInc::class,
			Expr\PostDec::class,
			Expr\Include_::class,
			Expr\Eval_::class,
		],
		RemoveUnusedCodeByPhpVersionIdVisitor::class => [Stmt\If_::class],
		StandaloneThrowExprVisitor::class => [Stmt\Expression::class],
		TryCatchTypeVisitor::class => [Stmt::class, Expr\Match_::class, Node\FunctionLike::class],
		TypeTraverserInstanceofVisitor::class => [Expr\Instanceof_::class, Expr\StaticCall::class],
		UseAliasVisitor::class => [
			Stmt\Namespace_::class,
			Stmt\Use_::class,
			Stmt\GroupUse::class,
			Node\Name::class,
		],
	];

	/** Nodes a visitor does something with in leaveNode() */
	private const LEFT_NODE_TYPES = [
		// it looks at all nodes once it has entered a label or a goto, see resolveEnterVisitors()
		GotoLabelVisitor::class => [
			Stmt\Function_::class,
			Stmt\ClassMethod::class,
			Expr\Closure::class,
			Stmt\ClassLike::class,
			Node\PropertyHook::class,
		],
		ParentStmtTypesVisitor::class => [Stmt::class, Expr\Closure::class],
		PreservedPropertiesVisitor::class => [
			Stmt\ClassLike::class,
			Stmt\ClassMethod::class,
			Stmt\Function_::class,
			Expr\Closure::class,
			Expr\ArrowFunction::class,
		],
		TryCatchTypeVisitor::class => [Stmt\TryCatch::class, Node\FunctionLike::class],
		TypeTraverserInstanceofVisitor::class => [Expr\StaticCall::class],
	];

	/** @var array<class-string<Node>, array<int, NodeVisitor>> visitors by their position, in the order to call them in */
	private array $enterVisitors = [];

	/** @var array<class-string<Node>, array<int, NodeVisitor>> visitors by their position, in the order to call them in */
	private array $leaveVisitors = [];

	private bool $hasGotoOrLabel = false;

	private bool $stopTraversal = false;

	/**
	 * @param list<NodeVisitor> $visitors
	 */
	public function __construct(private array $visitors)
	{
	}

	/**
	 * @return list<NodeVisitor>
	 */
	public function getVisitors(): array
	{
		return $this->visitors;
	}

	/**
	 * @param Node[] $nodes
	 * @return Node[]
	 */
	public function traverse(array $nodes): array
	{
		$this->stopTraversal = false;
		if ($this->hasGotoOrLabel) {
			$this->hasGotoOrLabel = false;
			$this->leaveVisitors = [];
		}

		foreach ($this->visitors as $visitor) {
			$return = $visitor->beforeTraverse($nodes);
			if ($return === null) {
				continue;
			}

			$nodes = $return;
		}

		$nodes = $this->traverseArray($nodes);

		for ($i = count($this->visitors) - 1; $i >= 0; $i--) {
			$return = $this->visitors[$i]->afterTraverse($nodes);
			if ($return === null) {
				continue;
			}

			$nodes = $return;
		}

		return $nodes;
	}

	private function traverseNode(Node $node): void
	{
		foreach ($node->getSubNodeNames() as $name) {
			$subNode = $node->$name;

			if (is_array($subNode)) {
				if ($subNode === []) {
					continue;
				}

				$node->$name = $this->traverseArray($subNode);
				if ($this->stopTraversal) {
					break;
				}

				continue;
			}

			if (!$subNode instanceof Node) {
				continue;
			}

			$traverseChildren = true;
			$lastVisitorIndex = PHP_INT_MAX;
			$class = get_class($subNode);
			$visitors = $this->enterVisitors[$class] ?? $this->resolveEnterVisitors($class);

			for (;;) {
				foreach ($visitors as $visitorIndex => $visitor) {
					$return = $visitor->enterNode($subNode);
					if ($return === null) {
						continue;
					}

					if ($return instanceof Node) {
						$this->ensureReplacementReasonable($subNode, $return);
						$subNode = $node->$name = $return;
						if (get_class($return) !== $class) {
							$class = get_class($return);
							$visitors = $this->getEnterVisitorsAfter($class, $visitorIndex);
							continue 2;
						}
					} elseif ($return === NodeVisitor::DONT_TRAVERSE_CHILDREN) {
						$traverseChildren = false;
					} elseif ($return === NodeVisitor::DONT_TRAVERSE_CURRENT_AND_CHILDREN) {
						$traverseChildren = false;
						$lastVisitorIndex = $visitorIndex;
						break;
					} elseif ($return === NodeVisitor::STOP_TRAVERSAL) {
						$this->stopTraversal = true;
						break 3;
					} elseif ($return === NodeVisitor::REPLACE_WITH_NULL) {
						$node->$name = null;
						continue 3;
					} else {
						throw new LogicException(sprintf('enterNode() returned invalid value of type %s', gettype($return)));
					}
				}

				break;
			}

			if ($traverseChildren) {
				$this->traverseNode($subNode);
				if ($this->stopTraversal) {
					break;
				}
			}

			$visitors = $this->leaveVisitors[$class] ?? $this->resolveLeaveVisitors($class);

			for (;;) {
				foreach ($visitors as $visitorIndex => $visitor) {
					if ($visitorIndex > $lastVisitorIndex) {
						continue;
					}

					$return = $visitor->leaveNode($subNode);
					if ($return === null) {
						continue;
					}

					if ($return instanceof Node) {
						$this->ensureReplacementReasonable($subNode, $return);
						$subNode = $node->$name = $return;
						if (get_class($return) !== $class) {
							$class = get_class($return);
							$lastVisitorIndex = $visitorIndex - 1;
							$visitors = $this->leaveVisitors[$class] ?? $this->resolveLeaveVisitors($class);
							continue 2;
						}
					} elseif ($return === NodeVisitor::STOP_TRAVERSAL) {
						$this->stopTraversal = true;
						break 3;
					} elseif ($return === NodeVisitor::REPLACE_WITH_NULL) {
						$node->$name = null;
						break;
					} elseif (is_array($return)) {
						throw new LogicException('leaveNode() may only return an array if the parent structure is an array');
					} else {
						throw new LogicException(sprintf('leaveNode() returned invalid value of type %s', gettype($return)));
					}
				}

				break;
			}
		}
	}

	/**
	 * @param array<mixed> $nodes
	 * @return array<mixed>
	 */
	private function traverseArray(array $nodes): array
	{
		$replacements = [];

		foreach ($nodes as $i => $node) {
			if (!$node instanceof Node) {
				if (is_array($node)) {
					throw new LogicException('Invalid node structure: Contains nested arrays');
				}
				continue;
			}

			$traverseChildren = true;
			$lastVisitorIndex = PHP_INT_MAX;
			$class = get_class($node);
			$visitors = $this->enterVisitors[$class] ?? $this->resolveEnterVisitors($class);

			for (;;) {
				foreach ($visitors as $visitorIndex => $visitor) {
					$return = $visitor->enterNode($node);
					if ($return === null) {
						continue;
					}

					if ($return instanceof Node) {
						$this->ensureReplacementReasonable($node, $return);
						$nodes[$i] = $node = $return;
						if (get_class($return) !== $class) {
							$class = get_class($return);
							$visitors = $this->getEnterVisitorsAfter($class, $visitorIndex);
							continue 2;
						}
					} elseif (is_array($return)) {
						$replacements[] = [$i, $return];
						continue 3;
					} elseif ($return === NodeVisitor::REMOVE_NODE) {
						$replacements[] = [$i, []];
						continue 3;
					} elseif ($return === NodeVisitor::DONT_TRAVERSE_CHILDREN) {
						$traverseChildren = false;
					} elseif ($return === NodeVisitor::DONT_TRAVERSE_CURRENT_AND_CHILDREN) {
						$traverseChildren = false;
						$lastVisitorIndex = $visitorIndex;
						break;
					} elseif ($return === NodeVisitor::STOP_TRAVERSAL) {
						$this->stopTraversal = true;
						break 3;
					} elseif ($return === NodeVisitor::REPLACE_WITH_NULL) {
						throw new LogicException('REPLACE_WITH_NULL can not be used if the parent structure is an array');
					} else {
						throw new LogicException(sprintf('enterNode() returned invalid value of type %s', gettype($return)));
					}
				}

				break;
			}

			if ($traverseChildren) {
				$this->traverseNode($node);
				if ($this->stopTraversal) {
					break;
				}
			}

			$visitors = $this->leaveVisitors[$class] ?? $this->resolveLeaveVisitors($class);

			for (;;) {
				foreach ($visitors as $visitorIndex => $visitor) {
					if ($visitorIndex > $lastVisitorIndex) {
						continue;
					}

					$return = $visitor->leaveNode($node);
					if ($return === null) {
						continue;
					}

					if ($return instanceof Node) {
						$this->ensureReplacementReasonable($node, $return);
						$nodes[$i] = $node = $return;
						if (get_class($return) !== $class) {
							$class = get_class($return);
							$lastVisitorIndex = $visitorIndex - 1;
							$visitors = $this->leaveVisitors[$class] ?? $this->resolveLeaveVisitors($class);
							continue 2;
						}
					} elseif (is_array($return)) {
						$replacements[] = [$i, $return];
						break;
					} elseif ($return === NodeVisitor::REMOVE_NODE) {
						$replacements[] = [$i, []];
						break;
					} elseif ($return === NodeVisitor::STOP_TRAVERSAL) {
						$this->stopTraversal = true;
						break 3;
					} elseif ($return === NodeVisitor::REPLACE_WITH_NULL) {
						throw new LogicException('REPLACE_WITH_NULL can not be used if the parent structure is an array');
					} else {
						throw new LogicException(sprintf('leaveNode() returned invalid value of type %s', gettype($return)));
					}
				}

				break;
			}
		}

		for ($j = count($replacements) - 1; $j >= 0; $j--) {
			[$i, $replacement] = $replacements[$j];
			array_splice($nodes, $i, 1, $replacement);
		}

		return $nodes;
	}

	/**
	 * @param class-string<Node> $class
	 * @return array<int, NodeVisitor>
	 */
	private function resolveEnterVisitors(string $class): array
	{
		$visitors = [];
		foreach ($this->visitors as $i => $visitor) {
			if (!$this->isCalledFor($visitor, 'enterNode', self::ENTERED_NODE_TYPES, $class)) {
				continue;
			}

			$visitors[$i] = $visitor;
		}

		if (is_a($class, Stmt\Label::class, true) || is_a($class, Stmt\Goto_::class, true)) {
			// not remembered, so that each file with one of these nodes gets here
			if (!$this->hasGotoOrLabel) {
				$this->hasGotoOrLabel = true;
				$this->leaveVisitors = [];
			}

			return $visitors;
		}

		return $this->enterVisitors[$class] = $visitors;
	}

	/**
	 * @param class-string<Node> $class
	 * @return array<int, NodeVisitor>
	 */
	private function getEnterVisitorsAfter(string $class, int $visitorIndex): array
	{
		$visitors = [];
		foreach ($this->enterVisitors[$class] ?? $this->resolveEnterVisitors($class) as $i => $visitor) {
			if ($i <= $visitorIndex) {
				continue;
			}

			$visitors[$i] = $visitor;
		}

		return $visitors;
	}

	/**
	 * @param class-string<Node> $class
	 * @return array<int, NodeVisitor>
	 */
	private function resolveLeaveVisitors(string $class): array
	{
		$visitors = [];
		for ($i = count($this->visitors) - 1; $i >= 0; $i--) {
			$visitor = $this->visitors[$i];
			if (
				!($this->hasGotoOrLabel && $visitor instanceof GotoLabelVisitor)
				&& !$this->isCalledFor($visitor, 'leaveNode', self::LEFT_NODE_TYPES, $class)
			) {
				continue;
			}

			$visitors[$i] = $visitor;
		}

		return $this->leaveVisitors[$class] = $visitors;
	}

	/**
	 * @param 'enterNode'|'leaveNode' $methodName
	 * @param array<class-string<NodeVisitor>, list<class-string>> $nodeTypes
	 * @param class-string<Node> $class
	 */
	private function isCalledFor(NodeVisitor $visitor, string $methodName, array $nodeTypes, string $class): bool
	{
		$visitorClass = get_class($visitor);
		if (!isset($nodeTypes[$visitorClass])) {
			return (new ReflectionMethod($visitor, $methodName))->getDeclaringClass()->getName() !== NodeVisitorAbstract::class;
		}

		foreach ($nodeTypes[$visitorClass] as $nodeType) {
			if (is_a($class, $nodeType, true)) {
				return true;
			}
		}

		return false;
	}

	private function ensureReplacementReasonable(Node $old, Node $new): void
	{
		if ($old instanceof Stmt && $new instanceof Expr) {
			throw new LogicException(sprintf('Trying to replace statement (%s) with expression (%s). Are you missing a Stmt_Expression wrapper?', $old->getType(), $new->getType()));
		}

		if ($old instanceof Expr && $new instanceof Stmt) {
			throw new LogicException(sprintf('Trying to replace expression (%s) with statement (%s)', $old->getType(), $new->getType()));
		}
	}

}
