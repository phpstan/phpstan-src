<?php declare(strict_types = 1);

namespace PHPStan\Fixable;

use Override;
use PhpParser\Internal\TokenStream;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\PhpVersion;
use PhpParser\PrettyPrinter\Standard;
use PhpParser\Token;
use function array_column;
use function array_last;
use function count;
use function implode;
use function rtrim;
use function substr;

final class PhpPrinter extends Standard
{

	public const TAB_WIDTH = 4;
	public const FUNC_ARGS_TRAILING_COMMA_ATTRIBUTE = 'trailing_comma';

	/** @var Token[] the tokens of the file printFormatPreservingShared() printed last */
	private array $sharedTokens = [];

	/** the code of $sharedTokens */
	private string $sharedCode = '';

	private ?TokenStream $sharedTokenStream = null;

	private bool $useTabs;

	/**
	 * @param array{phpVersion?: PhpVersion, newline?: string, indent?: string, shortArraySyntax?: bool} $options
	 */
	public function __construct(array $options = [])
	{
		parent::__construct($options);
		$this->useTabs = ($options['indent'] ?? null) === "\t";
	}

	/**
	 * Like printFormatPreserving(), but $stmts can contain nodes of $origStmts, which were not cloned,
	 * see PathCloningVisitor. Their code is copied from $origTokens.
	 *
	 * While printing, a shared node is its own origNode, so that the printer
	 * matches it with itself, like an unchanged clone with its original.
	 *
	 * @param Node[] $stmts
	 * @param Node[] $origStmts
	 * @param Token[] $origTokens
	 * @param list<Node> $sharedNodes the shared nodes in $stmts, without their descendants
	 */
	public function printFormatPreservingShared(array $stmts, array $origStmts, array $origTokens, array $sharedNodes): string
	{
		$attributes = [];
		foreach ($sharedNodes as $i => $sharedNode) {
			$attributes[$i] = $sharedNode->getAttributes();
			$sharedNode->setAttribute('origNode', $sharedNode);
		}

		$tokenStream = $this->sharedTokenStream;
		if ($tokenStream === null || $origTokens !== $this->sharedTokens) {
			$tokenStream = new PhpPrinterTokenStream($origTokens, $this->useTabs);
			$this->sharedTokenStream = $tokenStream;
			$this->sharedTokens = $origTokens;
			$this->sharedCode = implode('', array_column($origTokens, 'text'));
		}

		try {
			// printFormatPreserving(), but with the TokenStream of the file, computing its indentation map takes a while
			$this->initializeNodeListDiffer();
			$this->initializeLabelCharMap();
			$this->initializeFixupMap();
			$this->initializeRemovalMap();
			$this->initializeInsertionMap();
			$this->initializeListInsertionMap();
			$this->initializeEmptyListInsertionMap();
			$this->initializeModifierChangeMap();

			$this->resetState();
			$this->origTokens = $tokenStream;

			$this->preprocessNodes($stmts);

			$pos = 0;
			$result = $this->pArray($stmts, $origStmts, $pos, 0, 'File', 'stmts', null);
			if ($result !== null) {
				$result .= $tokenStream->getTokenCode($pos, count($origTokens) - 1, 0);
			} else {
				$result = '<?php' . $this->newline . $this->pStmts($stmts, false);
			}

			return $this->handleMagicTokens($result);
		} finally {
			foreach ($sharedNodes as $i => $sharedNode) {
				$sharedNode->setAttributes($attributes[$i]);
			}
		}
	}

	#[Override]
	protected function p(Node $node, int $precedence = self::MAX_PRECEDENCE, int $lhsPrecedence = self::MAX_PRECEDENCE, bool $parentFormatPreserved = false): string
	{
		if ($this->origTokens === null || $node->getAttribute('origNode') !== $node) {
			return parent::p($node, $precedence, $lhsPrecedence, $parentFormatPreserved);
		}

		// a shared node, printed like an unchanged clone of it would be
		$startPos = $node->getStartTokenPos();
		if (
			$this->indentLevel === $this->origTokens->getIndentationBefore($startPos)
			&& ($parentFormatPreserved || !$node instanceof Node\Stmt\InlineHTML)
		) {
			// what getTokenCode() returns without reindenting, without going through the tokens one by one
			$startFilePos = $this->sharedTokens[$startPos]->pos;

			return substr($this->sharedCode, $startFilePos, $this->sharedTokens[$node->getEndTokenPos() + 1]->pos - $startFilePos);
		}

		// reindented, or an InlineHTML that needs its PHP tags
		/** @var array{Node} $clones */
		$clones = (new NodeTraverser(new CloningVisitor()))->traverse([$node]);

		return parent::p($clones[0], $precedence, $lhsPrecedence, $parentFormatPreserved);
	}

	/**
	 * @param Node[] $nodes
	 */
	#[Override]
	protected function pCommaSeparated(array $nodes): string
	{
		$result = parent::pCommaSeparated($nodes);
		if (count($nodes) === 0) {
			return $result;
		}
		$last = array_last($nodes);

		$trailingComma = $last->getAttribute(self::FUNC_ARGS_TRAILING_COMMA_ATTRIBUTE);
		if ($trailingComma === false) {
			$result = rtrim($result, ',');
		}

		return $result;
	}

}
