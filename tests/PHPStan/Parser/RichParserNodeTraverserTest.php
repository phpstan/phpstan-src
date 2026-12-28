<?php declare(strict_types = 1);

namespace PHPStan\Parser;

use FilesystemIterator;
use LogicException;
use Override;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PHPStan\File\FileReader;
use PHPStan\Testing\PHPStanTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use SplFileInfo;
use function array_diff;
use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function dirname;
use function get_class;
use function glob;
use function in_array;
use function is_a;
use function serialize;
use function sort;
use function str_replace;
use function strlen;
use function substr;

class RichParserNodeTraverserTest extends PHPStanTestCase
{

	public static function dataFiles(): iterable
	{
		foreach ([
			__DIR__ . '/data',
			__DIR__ . '/../Analyser/nsrt',
			__DIR__ . '/../Rules/Classes/data',
			__DIR__ . '/../Rules/DeadCode/data',
			__DIR__ . '/../Rules/Exceptions/data',
			__DIR__ . '/../Rules/Properties/data',
			__DIR__ . '/../Rules/Variables/data',
		] as $directory) {
			yield [$directory];
		}
	}

	#[DataProvider('dataFiles')]
	public function testSameResultAsNodeTraverser(string $directory): void
	{
		$parser = (new ParserFactory())->createForNewestSupportedVersion();
		$visitors = [new NameResolver(), new TraitCollectingVisitor()];
		foreach (self::getContainer()->getServicesByTag('phpstan.parser.richParserNodeVisitor') as $visitor) {
			$this->assertInstanceOf(NodeVisitor::class, $visitor);
			$visitors[] = $visitor;
		}

		// reused for all the files, like RichParser does
		$traverser = new RichParserNodeTraverser($visitors);

		$files = glob($directory . '/*.php');
		$this->assertNotFalse($files);
		$this->assertNotSame([], $files);
		foreach ($files as $file) {
			$code = FileReader::read($file);
			try {
				$expected = (new NodeTraverser(...$visitors))->traverse($parser->parse($code) ?? []);
			} catch (Error) {
				continue;
			}

			$this->assertTrue(serialize($expected) === serialize($traverser->traverse($parser->parse($code) ?? [])), $file);
		}
	}

	#[DataProvider('dataFiles')]
	public function testSameCleanedNodesAsNodeTraverser(string $directory): void
	{
		$parser = (new ParserFactory())->createForNewestSupportedVersion();
		$nameResolver = [new NameResolver()];
		$cleaning = [new CleaningVisitor(), new RemoveUnusedCodeByPhpVersionIdVisitor('8.1.0')];
		$nameResolverTraverser = new RichParserNodeTraverser($nameResolver);
		$cleaningTraverser = new RichParserNodeTraverser($cleaning);

		$files = glob($directory . '/*.php');
		$this->assertNotFalse($files);
		$this->assertNotSame([], $files);
		foreach ($files as $file) {
			$code = FileReader::read($file);
			try {
				$expected = (new NodeTraverser(...$cleaning))->traverse((new NodeTraverser(...$nameResolver))->traverse($parser->parse($code) ?? []));
			} catch (Error) {
				continue;
			}

			$actual = $cleaningTraverser->traverse($nameResolverTraverser->traverse($parser->parse($code) ?? []));
			$this->assertTrue(serialize($expected) === serialize($actual), $file);
		}
	}

	/**
	 * Fails for a new visitor nobody described in RichParserNodeTraverser,
	 * if it does not get all the nodes
	 */
	#[RequiresPhp('>= 8.1.0')]
	public function testVisitorsOfContainer(): void
	{
		$visitors = self::getContainer()->getServicesByTag('phpstan.parser.richParserNodeVisitor');
		$this->assertNotSame([], $visitors);
		$nodeClasses = self::getNodeClasses();
		foreach ($visitors as $visitor) {
			$this->assertInstanceOf(NodeVisitor::class, $visitor);
			$this->assertSame([], self::getUndescribedNodes($visitor, $nodeClasses), get_class($visitor));
		}
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testVisitorsOfExtensionsGetAllNodes(): void
	{
		$nodeClasses = self::getNodeClasses();
		$enters = new class extends NodeVisitorAbstract {

			#[Override]
			public function enterNode(Node $node): ?Node
			{
				return null;
			}

		};
		$leaves = new class extends NodeVisitorAbstract {

			#[Override]
			public function leaveNode(Node $node): ?Node
			{
				return null;
			}

		};
		$this->assertSame($nodeClasses, self::getCalledFor($enters, 'enterNode', $nodeClasses));
		$this->assertSame([], self::getCalledFor($enters, 'leaveNode', $nodeClasses));
		$this->assertSame($nodeClasses, self::getCalledFor($leaves, 'leaveNode', $nodeClasses));
		$this->assertSame([], self::getCalledFor($leaves, 'enterNode', $nodeClasses));
	}

	/**
	 * The lists of RichParserNodeTraverser have to be updated together with the visitors
	 */
	#[RequiresPhp('>= 8.1.0')]
	public function testNodesTheVisitorsLookFor(): void
	{
		$nodeClasses = self::getNodeClasses();
		$parser = (new ParserFactory())->createForNewestSupportedVersion();
		$nodeFinder = new NodeFinder();
		$checked = 0;
		foreach (self::getDescribedVisitors() as $visitorClass) {
			$fileName = (new ReflectionClass($visitorClass))->getFileName();
			$this->assertNotFalse($fileName);
			$nodes = (new NodeTraverser(new NameResolver()))->traverse($parser->parse(FileReader::read($fileName)) ?? []);
			foreach (['enterNode', 'leaveNode'] as $methodName) {
				$method = $nodeFinder->findFirst($nodes, static fn (Node $node): bool => $node instanceof Node\Stmt\ClassMethod && $node->name->toString() === $methodName);
				if (!$method instanceof Node\Stmt\ClassMethod) {
					continue;
				}

				$calledFor = self::getCalledFor((new ReflectionClass($visitorClass))->newInstanceWithoutConstructor(), $methodName, $nodeClasses);
				foreach (self::findInstanceofs($nodes, $method, $visitorClass === GotoLabelVisitor::class ? ['getStmts'] : []) as $instanceof) {
					if (!$instanceof->expr instanceof Node\Expr\Variable || $instanceof->expr->name !== 'node' || !$instanceof->class instanceof Node\Name) {
						continue;
					}

					$type = $instanceof->class->toString();
					$missing = array_values(array_filter($nodeClasses, static fn (string $nodeClass): bool => is_a($nodeClass, $type, true) && !in_array($nodeClass, $calledFor, true)));
					$this->assertSame([], $missing, $visitorClass . '::' . $methodName . '() looks for ' . $type);
					$checked++;
				}
			}
		}
		$this->assertGreaterThan(50, $checked);
	}

	/**
	 * Looks also into the methods the node is passed to
	 *
	 * @param Node[] $nodes
	 * @param list<string> $ignoredMethods called only after a goto or a label, when the visitor gets all the nodes
	 * @return list<Node\Expr\Instanceof_>
	 */
	private static function findInstanceofs(array $nodes, Node\Stmt\ClassMethod $method, array $ignoredMethods): array
	{
		$nodeFinder = new NodeFinder();
		$ignoredMethods[] = $method->name->toString();
		$instanceofs = array_values($nodeFinder->findInstanceOf($method, Node\Expr\Instanceof_::class));
		foreach ($nodeFinder->findInstanceOf($method, Node\Expr\MethodCall::class) as $call) {
			if (!$call->name instanceof Node\Identifier || in_array($call->name->toString(), $ignoredMethods, true)) {
				continue;
			}
			$methodName = $call->name->toString();
			foreach ($call->getArgs() as $arg) {
				if (!$arg->value instanceof Node\Expr\Variable || $arg->value->name !== 'node') {
					continue;
				}
				$calledMethod = $nodeFinder->findFirst($nodes, static fn (Node $node): bool => $node instanceof Node\Stmt\ClassMethod && $node->name->toString() === $methodName);
				if (!$calledMethod instanceof Node\Stmt\ClassMethod) {
					continue;
				}
				foreach (self::findInstanceofs($nodes, $calledMethod, $ignoredMethods) as $instanceof) {
					$instanceofs[] = $instanceof;
				}
			}
		}

		return $instanceofs;
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testGotoOfPreviousFileIsForgotten(): void
	{
		$parser = (new ParserFactory())->createForNewestSupportedVersion();
		$traverser = new RichParserNodeTraverser([new GotoLabelVisitor()]);
		$resolveLeave = new ReflectionMethod(RichParserNodeTraverser::class, 'resolveLeaveVisitors');
		$traverser->traverse($parser->parse('<?php start: goto start;') ?? []);
		$this->assertCount(1, $resolveLeave->invoke($traverser, Node\Expr\Variable::class));
		$traverser->traverse($parser->parse('<?php echo 1;') ?? []);
		$this->assertSame([], $resolveLeave->invoke($traverser, Node\Expr\Variable::class));
	}

	/**
	 * @return list<class-string<NodeVisitor>>
	 */
	private static function getDescribedVisitors(): array
	{
		$reflection = new ReflectionClass(RichParserNodeTraverser::class);
		/** @var array<class-string<NodeVisitor>, mixed> $visitors */
		$visitors = $reflection->getConstant('ENTERED_NODE_TYPES') + $reflection->getConstant('LEFT_NODE_TYPES');

		return array_keys($visitors);
	}

	/**
	 * @param list<class-string<Node>> $nodeClasses
	 * @return list<string>
	 */
	private static function getUndescribedNodes(NodeVisitor $visitor, array $nodeClasses): array
	{
		if (in_array(get_class($visitor), self::getDescribedVisitors(), true)) {
			return [];
		}

		$undescribed = [];
		foreach (['enterNode', 'leaveNode'] as $methodName) {
			if ((new ReflectionMethod($visitor, $methodName))->getDeclaringClass()->getName() === NodeVisitorAbstract::class) {
				continue;
			}
			foreach (array_diff($nodeClasses, self::getCalledFor($visitor, $methodName, $nodeClasses)) as $nodeClass) {
				$undescribed[] = $methodName . ' ' . $nodeClass;
			}
		}

		return $undescribed;
	}

	/**
	 * @param list<class-string<Node>> $nodeClasses
	 * @return list<class-string<Node>>
	 */
	private static function getCalledFor(NodeVisitor $visitor, string $methodName, array $nodeClasses): array
	{
		$resolveEnter = new ReflectionMethod(RichParserNodeTraverser::class, 'resolveEnterVisitors');
		$resolveLeave = new ReflectionMethod(RichParserNodeTraverser::class, 'resolveLeaveVisitors');

		return array_values(array_filter($nodeClasses, static function (string $nodeClass) use ($visitor, $methodName, $resolveEnter, $resolveLeave): bool {
			$traverser = new RichParserNodeTraverser([$visitor]);
			$visitors = $resolveEnter->invoke($traverser, $nodeClass);
			if ($methodName === 'leaveNode') {
				// after the node was entered, the visitors to call can depend on it
				$visitors = $resolveLeave->invoke($traverser, $nodeClass);
			}

			return $visitors !== [];
		}));
	}

	/**
	 * @return list<class-string<Node>>
	 */
	private static function getNodeClasses(): array
	{
		$directory = dirname((string) (new ReflectionClass(Node::class))->getFileName()) . '/Node';
		$classes = [];
		/** @var SplFileInfo $file */
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
			$class = 'PhpParser\\Node\\' . str_replace('/', '\\', substr($file->getPathname(), strlen($directory) + 1, -strlen('.php')));
			if (!is_a($class, Node::class, true)) {
				continue;
			}
			$reflection = new ReflectionClass($class);
			if (!$reflection->isInstantiable() || $reflection->getName() !== $class) {
				continue;
			}
			$classes[] = $class;
		}
		sort($classes);

		return $classes;
	}

	public static function dataOtherVisitors(): iterable
	{
		$onVariable = static fn (string $name, callable $return): callable => static fn (Node $node) => $node instanceof Node\Expr\Variable && $node->name === $name ? $return($node) : null;
		$onExpression = static fn (callable $return): callable => static fn (Node $node) => $node instanceof Node\Stmt\Expression && $node->expr instanceof Node\Expr\Assign ? $return($node) : null;

		$toArray = static fn (Node $node): Node => new Node\Expr\Array_([]);
		$toClosure = static fn (Node $node): Node => new Node\Expr\Closure();
		foreach (['enter', 'leave'] as $method) {
			yield [$method, $onVariable('a', $toArray)];
			yield [$method, $onVariable('a', $toClosure)];
			yield [$method, $onExpression(static fn (): Node => new Node\Stmt\Return_())];
			yield [$method, $onExpression(static fn (): Node => new Node\Stmt\Goto_('foo'))];
			yield [$method, $onExpression(static fn (): array => [new Node\Stmt\Nop(), new Node\Stmt\Return_()])];
			yield [$method, $onExpression(static fn (): int => NodeVisitor::REMOVE_NODE)];
			yield [$method, $onExpression(static fn (): int => NodeVisitor::STOP_TRAVERSAL)];
			yield [$method, static fn (Node $node) => $node instanceof Node\Expr\Variable && $node->name === 'a' ? NodeVisitor::STOP_TRAVERSAL : null];
			yield [$method, static fn (Node $node) => $node instanceof Node\Expr\Variable && $node->name === 'y' ? NodeVisitor::STOP_TRAVERSAL : null];
			yield [$method, static fn (Node $node) => $node instanceof Node\Arg ? new Node\Stmt\Nop() : null];
			yield [$method, static fn (Node $node) => $node instanceof Node\Stmt\Else_ ? NodeVisitor::REPLACE_WITH_NULL : null];
			yield [$method, static fn (Node $node) => $node instanceof Node\Name ? new Node\Name('Renamed') : null];
		}

		yield ['enter', $onExpression(static fn (): int => NodeVisitor::DONT_TRAVERSE_CHILDREN)];
		yield ['enter', $onExpression(static fn (): int => NodeVisitor::DONT_TRAVERSE_CURRENT_AND_CHILDREN)];
		yield ['enter', static fn (Node $node) => $node instanceof Node\Expr\Closure ? NodeVisitor::DONT_TRAVERSE_CHILDREN : null];
		yield ['enter', static fn (Node $node) => $node instanceof Node\Expr\Closure ? NodeVisitor::DONT_TRAVERSE_CURRENT_AND_CHILDREN : null];
	}

	/**
	 * @return iterable<array{'enter'|'leave', callable(Node): (Node|Node[]|int|null)}>
	 */
	public static function dataInvalidReplacements(): iterable
	{
		foreach (['enter', 'leave'] as $method) {
			yield [$method, static fn (Node $node) => $node instanceof Node\Stmt\Expression ? NodeVisitor::REPLACE_WITH_NULL : null];
			yield [$method, static fn (Node $node) => $node instanceof Node\Stmt\Expression ? new Node\Expr\Variable('replaced') : null];
			yield [$method, static fn (Node $node) => $node instanceof Node\Expr\Assign ? new Node\Stmt\Nop() : null];
			yield [$method, static fn (Node $node) => $node instanceof Node\Expr\Assign ? [] : null];
			yield [$method, static fn (Node $node) => $node instanceof Node\Expr\Assign ? 100 : null];
			yield [$method, static fn (Node $node) => $node instanceof Node\Stmt\Expression ? 100 : null];
		}
	}

	/**
	 * @param 'enter'|'leave' $method
	 * @param callable(Node): (Node|Node[]|int|null) $callback
	 */
	#[DataProvider('dataInvalidReplacements')]
	public function testInvalidReplacement(string $method, callable $callback): void
	{
		$messages = [];
		foreach ([NodeTraverser::class, RichParserNodeTraverser::class] as $traverserClass) {
			$visitor = new class ($method, $callback) extends NodeVisitorAbstract {

				/** @var callable(Node): (Node|Node[]|int|null) */
				private $callback;

				/**
				 * @param callable(Node): (Node|Node[]|int|null) $callback
				 */
				public function __construct(private string $method, callable $callback)
				{
					$this->callback = $callback;
				}

				#[Override]
				public function enterNode(Node $node)
				{
					return $this->method === 'enter' ? ($this->callback)($node) : null;
				}

				#[Override]
				public function leaveNode(Node $node)
				{
					return $this->method === 'leave' ? ($this->callback)($node) : null;
				}

			};
			$traverser = $traverserClass === NodeTraverser::class ? new NodeTraverser($visitor) : new RichParserNodeTraverser([$visitor]);
			try {
				$traverser->traverse((new ParserFactory())->createForNewestSupportedVersion()->parse('<?php $a = 1;') ?? []);
				$this->fail('The replacement was accepted.');
			} catch (LogicException $e) {
				$messages[] = $e->getMessage();
			}
		}

		$this->assertSame($messages[0], $messages[1]);
	}

	/**
	 * @param 'enter'|'leave' $method
	 * @param callable(Node): (Node|Node[]|int|null) $callback
	 */
	#[DataProvider('dataOtherVisitors')]
	public function testVisitorOfExtension(string $method, callable $callback): void
	{
		$code = <<<'PHP'
			<?php
			namespace Foo;
			class Bar {
				public function doFoo(int $a): void {
					start:
					try {
						$b = $a;
						if ($a) {
							$c = array_map(function ($x) use ($z) { $y = $x; return new class { public $p; }; }, [$a, $b]);
						} else {
							throw new \Exception();
						}
					} catch (\Exception $e) {
						goto start;
					}
				}
			}
			PHP;

		$results = array_map(static function (string $traverserClass) use ($code, $method, $callback): array {
			$extensionVisitor = new class ($method, $callback) extends NodeVisitorAbstract {

				/** @var list<string> */
				public array $log = [];

				/** @var callable(Node): (Node|Node[]|int|null) */
				private $callback;

				/**
				 * @param callable(Node): (Node|Node[]|int|null) $callback
				 */
				public function __construct(private string $method, callable $callback)
				{
					$this->callback = $callback;
				}

				#[Override]
				public function enterNode(Node $node)
				{
					$this->log[] = 'enter ' . $node->getType();

					return $this->method === 'enter' ? ($this->callback)($node) : null;
				}

				#[Override]
				public function leaveNode(Node $node)
				{
					$this->log[] = 'leave ' . $node->getType();

					return $this->method === 'leave' ? ($this->callback)($node) : null;
				}

			};
			$lastVisitor = new class extends NodeVisitorAbstract {

				/** @var list<string> */
				public array $log = [];

				#[Override]
				public function enterNode(Node $node): ?Node
				{
					$this->log[] = 'enter ' . $node->getType();

					return null;
				}

				#[Override]
				public function leaveNode(Node $node): ?Node
				{
					$this->log[] = 'leave ' . $node->getType();

					return null;
				}

			};
			$visitors = [
				new NameResolver(),
				new ParentStmtTypesVisitor(),
				$extensionVisitor,
				new AnonymousClassVisitor(),
				new TryCatchTypeVisitor(),
				new GotoLabelVisitor(),
				new PreservedPropertiesVisitor(),
				$lastVisitor,
			];
			$traverser = $traverserClass === NodeTraverser::class ? new NodeTraverser(...$visitors) : new RichParserNodeTraverser($visitors);
			$nodes = $traverser->traverse((new ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? []);
			$nodesOfNextFile = $traverser->traverse((new ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? []);

			return [[$extensionVisitor->log, $lastVisitor->log], serialize([$nodes, $nodesOfNextFile])];
		}, [NodeTraverser::class, RichParserNodeTraverser::class]);

		$this->assertSame($results[0][0], $results[1][0]);
		$this->assertTrue($results[0][1] === $results[1][1]);
	}

}
