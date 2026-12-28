<?php declare(strict_types = 1);

namespace PHPStan\Parser;

use Override;
use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Turbo\ShadowedByTurboExtension;
use function array_pop;
use function count;
use function get_class;
use function is_string;

/**
 * Marks $b in `$b = $a` with the node of $a when the function never makes a
 * reference to either of them. One of them can be a property.
 *
 * A referenced variable can be written by code that does not mention it, such
 * as a method calling a closure that captured it, so the scope would not notice
 * that the variables stopped holding the same value.
 */
#[AutowiredService]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/VariableCopyVisitor.cpp')]
final class VariableCopyVisitor extends NodeVisitorAbstract
{

	public const ATTRIBUTE_NAME = 'variableCopyOf';

	/** @var list<list<array{Node\Expr, string, Node\Expr, string}>> */
	private array $copies = [];

	/** @var list<array<string, true>> */
	private array $referencedNames = [];

	#[Override]
	public function beforeTraverse(array $nodes): ?array
	{
		$this->copies = [];
		$this->referencedNames = [];
		$this->enterFunction();
		return null;
	}

	#[Override]
	public function enterNode(Node $node): ?Node
	{
		// called for every node, a switch is a single lookup unlike a chain of instanceof checks
		switch (get_class($node)) {
			case Node\Expr\Assign::class:
				if (self::bindsReference($node->var)) {
					$this->addReferenced($node->expr);
					break;
				}
				$source = self::getSource($node->expr);
				if ($source instanceof Node\Expr\Variable ? $source->name === 'this' : !$node->var instanceof Node\Expr\Variable) {
					break;
				}
				$rootName = self::getRootName($node->var);
				$sourceRootName = self::getRootName($source);
				if ($rootName !== null && $sourceRootName !== null && $rootName !== $sourceRootName) {
					$this->copies[count($this->copies) - 1][] = [$node->var, $rootName, $source, $sourceRootName];
				}
				break;
			case Node\Expr\AssignRef::class:
				$this->addReferenced($node->var);
				$this->addReferenced($node->expr);
				break;
			case Node\ArrayItem::class:
				if ($node->byRef) {
					$this->addReferenced($node->value);
				}
				break;
			case Node\Stmt\Foreach_::class:
				if ($node->byRef) {
					$this->addReferenced($node->valueVar);
					$this->addReferenced($node->expr);
				} elseif (self::bindsReference($node->valueVar)) {
					$this->addReferenced($node->expr);
				}
				break;
			case Node\Stmt\Global_::class:
				foreach ($node->vars as $var) {
					$this->addReferenced($var);
				}
				break;
			case Node\StaticVar::class:
				$this->addReferenced($node->var);
				break;
			case Node\ClosureUse::class:
			case Node\Param::class:
				if ($node->byRef) {
					$this->addReferenced($node->var);
				}
				break;
			case Node\Expr\Closure::class:
				foreach ($node->uses as $use) {
					if (!$use->byRef) {
						continue;
					}
					$this->addReferenced($use->var);
				}
				$this->enterFunction();
				break;
			case Node\Stmt\Function_::class:
			case Node\Stmt\ClassMethod::class:
			case Node\PropertyHook::class:
				$this->enterFunction();
				break;
		}

		return null;
	}

	#[Override]
	public function leaveNode(Node $node): ?Node
	{
		switch (get_class($node)) {
			case Node\Expr\Closure::class:
			case Node\Stmt\Function_::class:
			case Node\Stmt\ClassMethod::class:
			case Node\PropertyHook::class:
				$this->markCopies();
				break;
		}

		return null;
	}

	#[Override]
	public function afterTraverse(array $nodes): ?array
	{
		$this->markCopies();
		return null;
	}

	private function enterFunction(): void
	{
		$this->copies[] = [];
		$this->referencedNames[] = [];
	}

	private function markCopies(): void
	{
		$copies = array_pop($this->copies) ?? [];
		$referencedNames = array_pop($this->referencedNames) ?? [];
		foreach ($copies as [$target, $rootName, $source, $sourceRootName]) {
			if (isset($referencedNames[$rootName]) || isset($referencedNames[$sourceRootName])) {
				continue;
			}

			$target->setAttribute(self::ATTRIBUTE_NAME, $source);
		}
	}

	/**
	 * What `$b = $c = $a` copies into each of its targets. Assigning to
	 * anything but a variable can convert the value, like a typed property does.
	 */
	private static function getSource(Node\Expr $expr): Node\Expr
	{
		while ($expr instanceof Node\Expr\Assign && $expr->var instanceof Node\Expr\Variable) {
			$expr = $expr->expr;
		}

		return $expr;
	}

	/**
	 * The name of a variable or of the one a property is fetched on, an empty
	 * string for a static property, null when the expression is neither.
	 */
	private static function getRootName(Node $node): ?string
	{
		while ($node instanceof Node\Expr\PropertyFetch && $node->name instanceof Node\Identifier) {
			$node = $node->var;
		}
		if ($node instanceof Node\Expr\StaticPropertyFetch) {
			return $node->class instanceof Node\Name && $node->name instanceof Node\VarLikeIdentifier ? '' : null;
		}

		return $node instanceof Node\Expr\Variable && is_string($node->name) ? $node->name : null;
	}

	/**
	 * A reference to an array item is a reference in the array the variable holds,
	 * and one to a property ends the copies of all properties of the variable.
	 */
	private function addReferenced(?Node $node): void
	{
		while ($node instanceof Node\Expr\ArrayDimFetch || $node instanceof Node\Expr\PropertyFetch) {
			$node = $node->var;
		}
		$rootName = $node !== null ? self::getRootName($node) : null;
		if ($rootName === null) {
			return;
		}

		$this->referencedNames[count($this->referencedNames) - 1][$rootName] = true;
	}

	/** Whether destructuring into $target makes references to items of the destructured array. */
	private static function bindsReference(Node $target): bool
	{
		if (!$target instanceof Node\Expr\List_ && !$target instanceof Node\Expr\Array_) {
			return false;
		}

		foreach ($target->items as $item) {
			if ($item !== null && ($item->byRef || self::bindsReference($item->value))) {
				return true;
			}
		}

		return false;
	}

}
