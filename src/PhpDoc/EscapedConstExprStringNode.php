<?php declare(strict_types = 1);

namespace PHPStan\PhpDoc;

use Override;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode;
use PHPStan\Turbo\ReferencedByTurboExtension;
use function addcslashes;
use function chr;
use function preg_match;
use function sprintf;
use function str_contains;
use function strtr;

/**
 * A string literal that prints so that the PHPDoc parser reads the same value back,
 * the counterpart of PHPStan\PhpDocParser\Parser\StringUnescaper. It is single-quoted
 * unless the value has a line break, which a single-quoted literal cannot hold,
 * or a star followed by a slash, which would end the PHPDoc comment around it.
 */
#[ReferencedByTurboExtension(key: 'escapedConstExprStringNode')]
final class EscapedConstExprStringNode extends ConstExprStringNode
{

	/** @var array<string, string>|null */
	private static ?array $doubleQuotedEscapes = null;

	public function __construct(string $value)
	{
		parent::__construct(
			$value,
			preg_match('~[\r\n]~', $value) === 1 || str_contains($value, '*/') ? self::DOUBLE_QUOTED : self::SINGLE_QUOTED,
		);
	}

	#[Override]
	public function __toString(): string
	{
		if ($this->quoteType === self::SINGLE_QUOTED) {
			return sprintf("'%s'", addcslashes($this->value, '\'\\'));
		}

		return sprintf('"%s"', strtr($this->value, self::getDoubleQuotedEscapes()));
	}

	/**
	 * strtr() replaces the longest match first, so `*` before `/` is not escaped on its own.
	 *
	 * @return array<string, string>
	 */
	private static function getDoubleQuotedEscapes(): array
	{
		if (self::$doubleQuotedEscapes !== null) {
			return self::$doubleQuotedEscapes;
		}

		$escapes = [];
		for ($i = 0; $i < 0x20; $i++) {
			$escapes[chr($i)] = sprintf('\\x%02x', $i);
		}
		$escapes[chr(0x7F)] = '\\x7f';

		return self::$doubleQuotedEscapes = [
			'\\' => '\\\\',
			'"' => '\\"',
			"\n" => '\\n',
			"\r" => '\\r',
			"\t" => '\\t',
			"\f" => '\\f',
			"\v" => '\\v',
			"\x1B" => '\\e',
			'*/' => '*\\x2f',
		] + $escapes;
	}

}
