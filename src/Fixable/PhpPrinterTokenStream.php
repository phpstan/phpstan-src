<?php declare(strict_types = 1);

namespace PHPStan\Fixable;

use Nette\Utils\Strings;
use Override;
use PhpParser\Internal\TokenStream;
use PhpParser\Token;
use function intdiv;
use function max;
use function str_contains;
use function str_repeat;
use function substr_count;
use const T_CONSTANT_ENCAPSED_STRING;
use const T_ENCAPSED_AND_WHITESPACE;
use const T_START_HEREDOC;

/**
 * Reindents the code of a node moved to another indentation level with the indentation of the printer.
 * php-parser shifts only spaces, so tabs kept their old level, or got spaces in front of them.
 * Blank lines stay blank and heredocs stay as they are.
 */
final class PhpPrinterTokenStream extends TokenStream
{

	/**
	 * @param Token[] $tokenList
	 */
	public function __construct(private array $tokenList, private bool $useTabs)
	{
		parent::__construct($tokenList, PhpPrinter::TAB_WIDTH);
	}

	#[Override]
	public function getTokenCode(int $from, int $to, int $indent): string
	{
		if ($indent === 0) {
			return parent::getTokenCode($from, $to, 0);
		}

		$result = '';
		for ($pos = $from; $pos < $to; $pos++) {
			$token = $this->tokenList[$pos];
			if (
				!str_contains($token->text, "\n")
				|| $token->id === T_CONSTANT_ENCAPSED_STRING
				|| $token->id === T_ENCAPSED_AND_WHITESPACE
				|| $token->id === T_START_HEREDOC
			) {
				$result .= $token->text;
				continue;
			}

			$result .= Strings::replace($token->text, '~\n([\t ]*+)(?![\r\n])~', fn (array $match): string => "\n" . $this->getIndentation(
				substr_count($match[1], ' ') + substr_count($match[1], "\t") * PhpPrinter::TAB_WIDTH + $indent,
			));
		}

		return $result;
	}

	private function getIndentation(int $width): string
	{
		$width = max($width, 0);
		if (!$this->useTabs) {
			return str_repeat(' ', $width);
		}

		return str_repeat("\t", intdiv($width, PhpPrinter::TAB_WIDTH)) . str_repeat(' ', $width % PhpPrinter::TAB_WIDTH);
	}

}
