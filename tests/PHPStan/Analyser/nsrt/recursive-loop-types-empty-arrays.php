<?php // lint >= 8.0

declare(strict_types = 1);

// findPhpEntries() of PHPStan\Analyser\Ignore\IgnoreErrorsConfigFixer: the empty 'items'
// of the entries three loops collect are not the list they are in

namespace RecursiveLoopTypesEmptyArrays;

use Nette\DI\Helpers;
use Nette\InvalidArgumentException;
use Nette\Neon\Exception as NeonException;
use Nette\Neon\Lexer as NeonLexer;
use Nette\Neon\Node as NeonNode;
use Nette\Neon\Node\ArrayItemNode as NeonArrayItemNode;
use Nette\Neon\Node\ArrayNode as NeonArrayNode;
use Nette\Neon\Node\BlockArrayNode as NeonBlockArrayNode;
use Nette\Neon\Node\LiteralNode as NeonLiteralNode;
use Nette\Neon\Parser as NeonParser;
use Nette\Neon\Token as NeonToken;
use Nette\Neon\TokenStream as NeonTokenStream;
use Nette\Utils\Strings;
use PhpParser\ConstExprEvaluationException;
use PhpParser\ConstExprEvaluator;
use PhpParser\Error as PhpParserError;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PhpParser\Parser;
use PHPStan\Analyser\FixedErrorDiff;
use PHPStan\Command\Environment;
use PHPStan\Dependency\PackageDependencyResolver;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\DependencyInjection\NeonAdapter;
use PHPStan\File\CouldNotReadFileException;
use PHPStan\File\FileHelper;
use PHPStan\File\FileReader;
use PHPStan\Neon\Printer as NeonPrinter;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_pop;
use function array_search;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function dirname;
use function hash;
use function implode;
use function in_array;
use function intdiv;
use function is_array;
use function is_int;
use function is_string;
use function rtrim;
use function spl_object_id;
use function sprintf;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpos;
use function strrpos;
use function strspn;
use function substr;
use function substr_count;
use function trim;
use function usort;
use const PREG_SPLIT_DELIM_CAPTURE;
use const PREG_SPLIT_NO_EMPTY;
use function PHPStan\Testing\assertType;

final class Fixer
{

	private const ENTRY_KEYS = ['message', 'messages', 'rawMessage', 'rawMessages', 'identifier', 'identifiers', 'path', 'paths', 'count', 'reportUnmatched'];

	/** @var array<string, array{code: string, hash: string}> */
	private array $files = [];

	public function __construct(private \PhpParser\Parser $parser)
	{
	}

	/** @return array<string, mixed> */
	private function getParameters(): array
	{
		return [];
	}

	/** @return list<mixed> */
	public function findPhpEntries(string $file): array
	{
		try {
			$code = FileReader::read($file);
			$stmts = $this->parser->parse($code);
		} catch (CouldNotReadFileException | PhpParserError) {
			return [];
		}
		if ($stmts === null) {
			return [];
		}

		$this->files[$file] = ['code' => $code, 'hash' => hash('sha256', $code)];

		$evaluator = new ConstExprEvaluator(static function (Expr $expr) use ($file): string {
			if ($expr instanceof Node\Scalar\MagicConst\Dir) {
				return dirname($file);
			}
			if ($expr instanceof Node\Scalar\MagicConst\File) {
				return $file;
			}

			throw new ConstExprEvaluationException();
		});

		$parameters = $this->getParameters();

		$removableNodes = [];
		$entries = [];
		// in the order of the source, so the parent of an array comes before it
		foreach ((new NodeFinder())->find($stmts, static fn (Node $node): bool => $node instanceof Expr\Array_ || $node instanceof Node\Stmt\Expression) as $node) {
			if ($node instanceof Node\Stmt\Expression) {
				if (
					$node->expr instanceof Expr\Assign
					&& $node->expr->var instanceof Expr\ArrayDimFetch
					&& $node->expr->var->dim === null
				) {
					$removableNodes[spl_object_id($node->expr->expr)] = $node;
				}
				continue;
			}
			if (!$node instanceof Expr\Array_) {
				continue;
			}

			foreach ($node->items as $item) {
				$removableNodes[spl_object_id($item->value)] = $item;

				// plain string patterns, unlike entry arrays, are told apart from other strings only by being in an ignoreErrors list
				if (
					!$item->key instanceof Node\Scalar\String_
					|| $item->key->value !== 'ignoreErrors'
					|| !$item->value instanceof Expr\Array_
				) {
					continue;
				}

				foreach ($item->value->items as $patternItem) {
					if ($patternItem->key !== null || $patternItem->value instanceof Expr\Array_) {
						continue;
					}

					try {
						$pattern = Helpers::expand($evaluator->evaluateDirectly($patternItem->value), $parameters);
					} catch (ConstExprEvaluationException | InvalidArgumentException) {
						continue;
					}
					if (!is_string($pattern)) {
						continue;
					}

					$entries[] = [
						'file' => $file,
						'values' => ['message' => $pattern],
						'format' => 'php',
						'items' => [],
						'removableNode' => $patternItem,
						'line' => $patternItem->getStartLine(),
					];
				}
			}

			$items = [];
			$values = [];
			foreach ($node->items as $item) {
				if (!$item->key instanceof Node\Scalar\String_ || !in_array($item->key->value, self::ENTRY_KEYS, true)) {
					continue 2;
				}

				try {
					// %% is escaped % in parameters, and other parameters can be used as well
					$value = Helpers::expand($evaluator->evaluateDirectly($item->value), $parameters);
				} catch (ConstExprEvaluationException | InvalidArgumentException) {
					continue 2;
				}

				$items[$item->key->value] = $item;
				$values[$item->key->value] = $value;
			}

			if ($values === [] || (isset($values['count']) && !is_int($values['count']))) {
				continue;
			}

			$entries[] = [
				'file' => $file,
				'values' => $values,
				'format' => 'php',
				'items' => $items,
				'removableNode' => $removableNodes[spl_object_id($node)] ?? null,
				'line' => $node->getStartLine(),
			];
		}

		assertType("list<array{file: string, values: array{message: string}, format: 'php', items: array{}, removableNode: PhpParser\\Node\\ArrayItem, line: -1|int<1, max>}|array{file: string, values: non-empty-array{message?: mixed, messages?: mixed, rawMessage?: mixed, rawMessages?: mixed, identifier?: mixed, identifiers?: mixed, path?: mixed, paths?: mixed, count?: mixed, reportUnmatched?: mixed}, format: 'php', items: non-empty-array{message?: PhpParser\\Node\\ArrayItem, messages?: PhpParser\\Node\\ArrayItem, rawMessage?: PhpParser\\Node\\ArrayItem, rawMessages?: PhpParser\\Node\\ArrayItem, identifier?: PhpParser\\Node\\ArrayItem, identifiers?: PhpParser\\Node\\ArrayItem, path?: PhpParser\\Node\\ArrayItem, paths?: PhpParser\\Node\\ArrayItem, count?: PhpParser\\Node\\ArrayItem, reportUnmatched?: PhpParser\\Node\\ArrayItem}, removableNode: PhpParser\\Node\\ArrayItem|PhpParser\\Node\\Stmt\\Expression|null, line: -1|int<1, max>}>", $entries);
		return $entries;
	}

}
