<?php // lint >= 8.0

namespace HashFunctions;

use function PHPStan\Testing\assertType;

/**
 * @see hash-functions-74.php
 * @see hash-functions-80.php
 */
class HashFunctionTests
{

	public function hash_hmac(): void
	{
		assertType('lowercase-string&non-falsy-string', hash_hmac('md5', 'data', 'key'));
		assertType('non-falsy-string', hash_hmac('md5', 'data', 'key', true));
		assertType('lowercase-string&non-falsy-string', hash_hmac('sha256', 'data', 'key'));
		assertType('non-falsy-string', hash_hmac('sha256', 'data', 'key', true));
	}

	public function hash_hmac_file(string $string): void
	{
		assertType('(lowercase-string&non-falsy-string)|false', hash_hmac_file('md5', 'filename', 'key'));
		assertType('non-falsy-string|false', hash_hmac_file('md5', 'filename', 'key', true));
		assertType('(lowercase-string&non-falsy-string)|false', hash_hmac_file('sha256', 'filename', 'key'));
		assertType('non-falsy-string|false', hash_hmac_file('sha256', 'filename', 'key', true));
		assertType('((lowercase-string&non-falsy-string)|false)', hash_hmac_file($string, 'filename', 'key'));
		assertType('(non-falsy-string|false)', hash_hmac_file($string, 'filename', 'key', true));
	}

	public function hash($mixed): void
	{
		assertType('lowercase-string&non-falsy-string', hash(algo: 'sha256', data: 'data', binary: false));
		assertType('non-falsy-string', hash(algo: 'sha256', data: 'data', binary: true));
		assertType('lowercase-string&non-falsy-string', hash('sha256', 'data', false));
		assertType('non-falsy-string', hash('sha256', 'data', true));
		assertType('lowercase-string&non-falsy-string', hash('md5', $mixed, false));
	}

	/** @param list<bool> $flags */
	public function hashUnpacked(string $string, array $flags): void
	{
		assertType('non-falsy-string', hash(...['sha256', $string, true]));
		assertType('non-falsy-string', hash('sha256', $string, ...[true]));
		assertType('non-falsy-string', hash(...[2 => 'sha256', 0 => '', 1 => true]));
		assertType('lowercase-string&non-falsy-string', hash('sha256', $string, ...[false]));
		assertType('non-falsy-string', hash('sha256', $string, ...$flags));
		assertType('lowercase-string&non-falsy-string', hash(...['sha256', $string]));
		assertType('non-falsy-string|false', hash_file(...['sha256', $string, true]));
		assertType('non-falsy-string', hash_hmac(...['sha256', $string, 'key', true]));
	}

	public function hash_file(): void
	{
		assertType('(lowercase-string&non-falsy-string)|false', hash_file('sha256', 'filename', false));
		assertType('non-falsy-string|false', hash_file('sha256', 'filename', true));
		assertType('(lowercase-string&non-falsy-string)|false', hash_file('crc32', 'filename'));
		assertType('non-falsy-string|false', hash_file('crc32', 'filename', true));
	}

	public function md5AndSha1(string $string, bool $binary): void
	{
		assertType('non-falsy-string', md5(binary: true, string: $string));
		assertType('lowercase-string&non-falsy-string', md5(binary: false, string: $string));
		assertType('non-falsy-string|false', md5_file(binary: true, filename: $string));
		assertType('(lowercase-string&non-falsy-string)|false', md5_file(binary: false, filename: $string));
		assertType('lowercase-string&non-falsy-string', md5($string));
		assertType('lowercase-string&non-falsy-string', md5($string, false));
		assertType('non-falsy-string', md5($string, true));
		assertType('non-falsy-string', md5($string, $binary));
		assertType('lowercase-string&non-falsy-string', md5($string, 0));
		assertType('non-falsy-string', md5($string, 1));
		assertType('non-falsy-string', sha1(string: $string, binary: true));
		assertType('lowercase-string&non-falsy-string', sha1(string: $string, binary: false));
		assertType('lowercase-string&non-falsy-string', sha1($string));
		assertType('lowercase-string&non-falsy-string', sha1($string, 0));
		assertType('non-falsy-string', sha1($string, true));
		assertType('non-falsy-string', sha1($string, 1));
		assertType('non-falsy-string', sha1($string, $binary));
		assertType('(lowercase-string&non-falsy-string)|false', md5_file($string));
		assertType('(lowercase-string&non-falsy-string)|false', md5_file($string, 0));
		assertType('non-falsy-string|false', md5_file($string, true));
		assertType('non-falsy-string|false', md5_file($string, 1));
		assertType('(lowercase-string&non-falsy-string)|false', sha1_file($string));
		assertType('(lowercase-string&non-falsy-string)|false', sha1_file($string, 0));
		assertType('non-falsy-string|false', sha1_file($string, true));
		assertType('non-falsy-string|false', sha1_file($string, 1));
	}

	/** @param list<bool> $flags */
	public function md5AndSha1Unpacked(string $string, bool $binary, array $flags): void
	{
		assertType('non-falsy-string', md5(...[$string, true]));
		assertType('non-falsy-string', md5($string, ...[true]));
		assertType('non-falsy-string', md5(...[1 => '', 0 => true]));
		assertType('non-falsy-string', md5(...[$string], ...[true]));
		assertType('non-falsy-string', md5(...[$string, $binary]));
		assertType('lowercase-string&non-falsy-string', md5(...[$string, false]));
		assertType('lowercase-string&non-falsy-string', md5($string, ...[false]));
		assertType('non-falsy-string', md5($string, ...$flags));
		assertType('lowercase-string&non-falsy-string', md5($string, ...[]));
		assertType('lowercase-string&non-falsy-string', md5(...[$string], ...[false]));
		assertType('non-falsy-string', md5(...[3 => $string, 1 => true]));
		assertType('non-falsy-string', sha1(...[$string, true]));
		assertType('lowercase-string&non-falsy-string', sha1($string, ...[false]));
		assertType('non-falsy-string|false', md5_file(...[$string, true]));
		assertType('(lowercase-string&non-falsy-string)|false', md5_file($string, ...[false]));
		assertType('non-falsy-string|false', sha1_file(...[$string, true]));
		assertType('(lowercase-string&non-falsy-string)|false', sha1_file($string, ...[false]));
	}

	/** @param array{string, bool?} $args */
	public function md5WithOptionalUnpackedFlag(array $args): void
	{
		assertType('non-falsy-string', md5(...$args));
	}

	public function hash_hkdf(): void
	{
		assertType('non-falsy-string', hash_hkdf('sha256', 'key'));
	}

	public function hash_pbkdf2(): void
	{
		assertType('lowercase-string&non-falsy-string', hash_pbkdf2('sha256', 'password', 'salt', 1000));
		assertType('non-falsy-string', hash_pbkdf2('sha256', 'password', 'salt', 1000, 0, true));
	}

	public function caseSensitive()
	{
		assertType('lowercase-string&non-falsy-string', hash('SHA256', 'data'));
		assertType('non-falsy-string', hash('SHA256', 'data', true));
	}

	public function constantStrings(int $type)
	{
		switch ($type) {
			case 1:
				$algorithm = 'md5';
				break;
			case 2:
				$algorithm = 'sha256';
				break;
			case 3:
				$algorithm = 'sha512';
				break;
			default:
				return;
		}

		assertType('lowercase-string&non-falsy-string', hash_pbkdf2($algorithm, 'password', 'salt', 1000));
		assertType('non-falsy-string', hash_pbkdf2($algorithm, 'password', 'salt', 1000, 0, true));
	}

}
