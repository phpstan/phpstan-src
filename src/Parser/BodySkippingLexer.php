<?php declare(strict_types = 1);

namespace PHPStan\Parser;

use CompileError;
use Override;
use PhpParser\ErrorHandler;
use PhpParser\Lexer;
use PhpParser\Token;
use PHPStan\Php\PhpVersion;
use PHPStan\Reflection\ParametersAcceptor;
use function array_pop;
use function count;
use function in_array;
use function intdiv;
use function preg_match;
use function str_contains;
use function stripos;
use function strlen;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;
use const PHP_VERSION_ID;
use const T_AS;
use const T_ATTRIBUTE;
use const T_CATCH;
use const T_CLASS;
use const T_COMMENT;
use const T_CURLY_OPEN;
use const T_DOC_COMMENT;
use const T_DOLLAR_OPEN_CURLY_BRACES;
use const T_DOUBLE_ARROW;
use const T_ENUM;
use const T_FINALLY;
use const T_FN;
use const T_FUNCTION;
use const T_HALT_COMPILER;
use const T_INTERFACE;
use const T_NAME_FULLY_QUALIFIED;
use const T_NAME_QUALIFIED;
use const T_NAME_RELATIVE;
use const T_PIPE;
use const T_STRING;
use const T_TRAIT;
use const T_TRY;
use const T_WHITESPACE;
use const T_YIELD;
use const T_YIELD_FROM;
use const TOKEN_PARSE;

/**
 * Leaves out the tokens of the function and method bodies CleaningVisitor would
 * empty anyway, so that the parser does not have to build their AST.
 *
 * The tokens are left out only when PHP itself parsed the whole file, which is
 * many times faster than PhpParser. A file with a syntax error keeps all of its
 * tokens, and so does a body with something only PhpParser reports, so that the
 * errors stay the same. A property hook keeps all of its tokens too.
 *
 * The startTokenPos and endTokenPos attributes count the remaining tokens. They
 * keep their order. All the other attributes are the same as without this lexer.
 */
final class BodySkippingLexer extends Lexer
{

	// ids of the single-character tokens are their ASCII codes
	private const OPENING_PARENTHESIS = 40;
	private const CLOSING_PARENTHESIS = 41;
	private const COMMA = 44;
	private const SEMICOLON = 59;
	private const OPENING_BRACKET = 91;
	private const CLOSING_BRACKET = 93;
	private const OPENING_BRACE = 123;
	private const CLOSING_BRACE = 125;

	/**
	 * Besides the structure of the body, these are the tokens CleaningVisitor can keep something for,
	 * or which can cause an error PHP does not report when it only parses the code
	 */
	private const EXAMINED_BODY_TOKENS = [
		self::COMMA => true,
		self::OPENING_BRACE => true,
		self::CLOSING_BRACE => true,
		T_CURLY_OPEN => true,
		T_DOLLAR_OPEN_CURLY_BRACES => true,
		T_TRY => true,
		T_STRING => true,
		T_NAME_QUALIFIED => true,
		T_NAME_FULLY_QUALIFIED => true,
		T_NAME_RELATIVE => true,
		T_YIELD => true,
		T_YIELD_FROM => true,
		T_FUNCTION => true,
		T_FN => true,
		T_CLASS => true,
		T_INTERFACE => true,
		T_TRAIT => true,
		T_ENUM => true,
		T_PIPE => true,
		T_HALT_COMPILER => true,
	];

	private const IGNORED_TOKENS = [
		T_WHITESPACE => true,
		T_COMMENT => true,
		T_DOC_COMMENT => true,
	];

	private const OPENING_TOKENS = [
		self::OPENING_PARENTHESIS => true,
		self::OPENING_BRACKET => true,
		self::OPENING_BRACE => true,
		T_ATTRIBUTE => true,
		T_CURLY_OPEN => true,
		T_DOLLAR_OPEN_CURLY_BRACES => true,
	];

	private const CLOSING_TOKENS = [
		self::CLOSING_PARENTHESIS => true,
		self::CLOSING_BRACKET => true,
		self::CLOSING_BRACE => true,
	];

	private const NAME_TOKENS = [
		T_STRING => true,
		T_NAME_QUALIFIED => true,
		T_NAME_FULLY_QUALIFIED => true,
		T_NAME_RELATIVE => true,
	];

	/** The oldest running PHP which reports the same syntax errors, e.g. PHP 8.2 still parses $a{0} */
	private const FIRST_KNOWN_MINOR_VERSION_ID = 80400;

	/** The last PHP version the new syntax of was compared with PhpParser, see hasNewerSyntax() and EXAMINED_BODY_TOKENS */
	private const LAST_KNOWN_MINOR_VERSION_ID = 80500;

	private const HOOK_NAMES = ['get', 'set'];

	/** '\self' and 'namespace\self' are invalid class names, unlike 'Foo\self' */
	private const SPECIAL_CLASS_NAMES = ['self', 'static', 'parent'];

	private bool $canParseNatively;

	private int $minorVersionId;

	public function __construct(private Lexer $lexer, PhpVersion $phpVersion)
	{
		$this->minorVersionId = intdiv($phpVersion->getVersionId(), 100) * 100;
		$this->canParseNatively = self::canParseNatively(PHP_VERSION_ID, $phpVersion->getVersionId());
	}

	/**
	 * Whether the running PHP says the same about a syntax error as PhpParser for the analysed version
	 */
	public static function canParseNatively(int $runningVersionId, int $analysedVersionId): bool
	{
		$runningMinorVersionId = intdiv($runningVersionId, 100) * 100;
		$analysedMinorVersionId = intdiv($analysedVersionId, 100) * 100;
		if ($runningMinorVersionId < self::FIRST_KNOWN_MINOR_VERSION_ID || $runningMinorVersionId > self::LAST_KNOWN_MINOR_VERSION_ID) {
			// it can accept something PhpParser does not
			return false;
		}

		// the running PHP does not know the syntax of newer versions,
		// for the older ones see hasNewerSyntax()
		return $analysedMinorVersionId >= 80100 && $analysedMinorVersionId <= $runningMinorVersionId;
	}

	/**
	 * @return Token[]
	 */
	#[Override]
	public function tokenize(string $code, ?ErrorHandler $errorHandler = null): array
	{
		if (!$this->canParseNatively || !self::canHaveBodyToSkip($code) || $this->hasNewerSyntax($code)) {
			return $this->lexer->tokenize($code, $errorHandler);
		}

		try {
			/** @var list<Token> $tokens */
			$tokens = @Token::tokenize($code, TOKEN_PARSE);
		} catch (CompileError) {
			return $this->lexer->tokenize($code, $errorHandler);
		}

		$tokens = $this->skipBodies($tokens, stripos($code, 'func_') !== false);
		$this->postprocessTokens($tokens, $errorHandler ?? new ErrorHandler\Throwing());

		return $tokens;
	}

	/**
	 * Whether something is between the braces after a parameter list or a return type.
	 * Files of stubs have only empty bodies, parsing them twice would not pay off.
	 */
	private static function canHaveBodyToSkip(string $code): bool
	{
		return preg_match('~\)[^(){};]*+\{(?!\s*+\})~', $code) === 1;
	}

	/**
	 * Whether the code can have a token which is not in the analysed PHP version.
	 * PhpParser\Lexer\Emulative splits such tokens. It leaves the other code
	 * as it is, so the tokens are the same as from the running PHP.
	 */
	private function hasNewerSyntax(string $code): bool
	{
		if (
			$this->minorVersionId < 80500
			&& PHP_VERSION_ID >= 80500
			&& (str_contains($code, '|>') || preg_match('~\([ \t]*void[ \t]*\)~i', $code) === 1)
		) {
			return true;
		}

		return $this->minorVersionId < 80400
			&& (stripos($code, '(set)') !== false || stripos($code, '__property__') !== false);
	}

	/**
	 * @param list<Token> $tokens
	 * @return list<Token>
	 */
	private function skipBodies(array $tokens, bool $lookForVariadicFunctions): array
	{
		$result = [];
		$count = count($tokens);
		$copiedUntil = 0;
		for ($i = 0; $i < $count; $i++) {
			$id = $tokens[$i]->id;
			if ($id !== T_FUNCTION) {
				if (
					$lookForVariadicFunctions
					&& isset(self::NAME_TOKENS[$id])
					&& $this->isVariadicFunction($tokens[$i]->text)
					&& $tokens[$this->skipIgnored($tokens, $i + 1)]->id === T_AS
				) {
					// the bodies call it by another name
					return $tokens;
				}
				if ($id === T_STRING) {
					// CleaningVisitor looks for the property in everything the hook contains
					$i = $this->findPropertyHookEnd($tokens, $i) ?? $i;
				}

				continue;
			}

			$bodyStart = $this->findBodyStart($tokens, $i);
			if ($bodyStart === null) {
				continue;
			}

			[$bodyEnd, $skip] = $this->findBodyEnd($tokens, $bodyStart, $lookForVariadicFunctions);
			if ($skip && $bodyEnd > $bodyStart + 1) {
				for ($j = $copiedUntil; $j <= $bodyStart; $j++) {
					$result[] = $tokens[$j];
				}
				$copiedUntil = $bodyEnd;
			}

			$i = $bodyEnd;
		}

		if ($copiedUntil === 0) {
			return $tokens;
		}

		for ($j = $copiedUntil; $j < $count; $j++) {
			$result[] = $tokens[$j];
		}

		return $result;
	}

	/**
	 * Position of the last token of a property hook with this name, null for any other name outside of functions
	 *
	 * @param list<Token> $tokens
	 */
	private function findPropertyHookEnd(array $tokens, int $namePosition): ?int
	{
		$name = $tokens[$namePosition]->text;
		if (strlen($name) !== 3 || !in_array(strtolower($name), self::HOOK_NAMES, true)) {
			return null;
		}

		$bodyToken = null;
		$depth = 0;
		for ($i = $namePosition + 1, $count = count($tokens); $i < $count; $i++) {
			$id = $tokens[$i]->id;
			if (isset(self::OPENING_TOKENS[$id])) {
				if ($depth === 0 && $bodyToken === null) {
					if ($id === self::OPENING_BRACE) {
						$bodyToken = $id;
					} elseif ($id !== self::OPENING_PARENTHESIS) {
						return null;
					}
				}
				$depth++;
			} elseif (isset(self::CLOSING_TOKENS[$id])) {
				$depth--;
				if ($depth < 0) {
					// an item of an array
					return null;
				}
				if ($depth === 0 && $bodyToken === self::OPENING_BRACE) {
					return $i;
				}
			} elseif ($depth === 0) {
				if ($bodyToken === T_DOUBLE_ARROW) {
					if ($id === self::SEMICOLON) {
						return $i;
					}
				} elseif ($id === T_DOUBLE_ARROW) {
					$bodyToken = $id;
				} elseif (!isset(self::IGNORED_TOKENS[$id])) {
					return null;
				}
			}
		}

		return null;
	}

	/**
	 * Position of the opening brace of a named function or method, null for anything else
	 *
	 * @param list<Token> $tokens
	 */
	private function findBodyStart(array $tokens, int $functionPosition): ?int
	{
		$i = $this->skipIgnored($tokens, $functionPosition + 1);
		if ($tokens[$i]->text === '&') {
			$i = $this->skipIgnored($tokens, $i + 1);
		}
		if ($tokens[$i]->id !== T_STRING) {
			return null;
		}
		$i = $this->skipIgnored($tokens, $i + 1);
		if ($tokens[$i]->id !== self::OPENING_PARENTHESIS) {
			return null;
		}

		$depth = 0;
		for ($count = count($tokens); $i < $count; $i++) {
			$id = $tokens[$i]->id;
			if ($id === self::OPENING_PARENTHESIS) {
				$depth++;
			} elseif ($id === self::CLOSING_PARENTHESIS) {
				$depth--;
			} elseif ($depth === 0) {
				if ($id === self::OPENING_BRACE) {
					return $i;
				}
				if ($id === self::SEMICOLON) {
					return null;
				}
			}
		}

		return null;
	}

	/**
	 * @param list<Token> $tokens
	 * @return array{int, bool} position of the closing brace, and whether the body can be left out
	 */
	private function findBodyEnd(array $tokens, int $bodyStart, bool $lookForVariadicFunctions): array
	{
		$skip = true;
		$depth = 1;
		$tryDepths = [];
		$count = count($tokens);
		for ($i = $bodyStart + 1; $i < $count; $i++) {
			$id = $tokens[$i]->id;
			if (!isset(self::EXAMINED_BODY_TOKENS[$id])) {
				continue;
			}

			if (in_array($id, [self::OPENING_BRACE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
				$depth++;
			} elseif ($id === self::CLOSING_BRACE) {
				$depth--;
				if ($depth === 0) {
					return [$i, $skip];
				}
				if ($tryDepths !== [] && $tryDepths[count($tryDepths) - 1] === $depth) {
					array_pop($tryDepths);
					if (!in_array($tokens[$this->skipIgnored($tokens, $i + 1)]->id, [T_CATCH, T_FINALLY], true)) {
						// Cannot use try without catch or finally
						$skip = false;
					}
				}
			} elseif ($id === T_TRY) {
				$tryDepths[] = $depth;
			} elseif ($id === self::COMMA) {
				$previous = $i - 1;
				while (isset(self::IGNORED_TOKENS[$tokens[$previous]->id])) {
					$previous--;
				}
				if (in_array($tokens[$previous]->id, [self::COMMA, self::OPENING_BRACKET, self::OPENING_PARENTHESIS], true)) {
					// Cannot use empty array elements in arrays
					$skip = false;
				}
			} elseif (!isset(self::NAME_TOKENS[$id])) {
				// one of the tokens CleaningVisitor can keep something for
				$skip = false;
			} elseif (
				($id === T_NAME_FULLY_QUALIFIED || $id === T_NAME_RELATIVE)
				&& in_array(strtolower(substr($tokens[$i]->text, (int) strpos($tokens[$i]->text, '\\') + 1)), self::SPECIAL_CLASS_NAMES, true)
			) {
				$skip = false;
			} elseif ($lookForVariadicFunctions && $this->isVariadicFunction($tokens[$i]->text)) {
				$skip = false;
			}
		}

		return [$count - 1, false];
	}

	/**
	 * @param list<Token> $tokens
	 */
	private function skipIgnored(array $tokens, int $position): int
	{
		$last = count($tokens) - 1;
		while ($position < $last && isset(self::IGNORED_TOKENS[$tokens[$position]->id])) {
			$position++;
		}

		return $position < $last ? $position : $last;
	}

	private function isVariadicFunction(string $name): bool
	{
		$separator = strrpos($name, '\\');

		return in_array(strtolower($separator === false ? $name : substr($name, $separator + 1)), ParametersAcceptor::VARIADIC_FUNCTIONS, true);
	}

}
