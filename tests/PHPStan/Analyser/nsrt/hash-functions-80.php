<?php // lint >= 8.0

namespace HashFunctions;

use function PHPStan\Testing\assertType;

class HashFunctionTests80
{

	public function hash_hmac(string $string): void
	{
		assertType('*NEVER*', hash_hmac('crc32', 'data', 'key'));
		assertType('*NEVER*', hash_hmac('invalid', 'data', 'key'));
		assertType('lowercase-string&non-falsy-string', hash_hmac($string, 'data', 'key'));
		assertType('non-falsy-string', hash_hmac($string, 'data', 'key', true));
	}

	public function hash_hmac_file(): void
	{
		assertType('*NEVER*', hash_hmac_file('crc32', 'filename', 'key'));
		assertType('*NEVER*', hash_hmac_file('invalid', 'filename', 'key'));
	}

	public function hash(string $string): void
	{
		assertType('lowercase-string&non-falsy-string', hash(algo: 'sha256', data: 'data', binary: false));
		assertType('non-falsy-string', hash(algo: 'sha256', data: 'data', binary: true));
		assertType('*NEVER*', hash('invalid', 'data', false));
		assertType('lowercase-string&non-falsy-string', hash($string, 'data'));
		assertType('*NEVER*', hash('invalid', 'data', ...[true]));
		assertType('*NEVER*', hash(...['invalid', 'data', true]));
		assertType('non-falsy-string', md5(...['string' => $string, 'binary' => true]));
	}

	public function md5AndSha1NamedArguments(string $string): void
	{
		assertType('non-falsy-string', md5(binary: true, string: $string));
		assertType('lowercase-string&non-falsy-string', md5(binary: false, string: $string));
		assertType('non-falsy-string|false', md5_file(binary: true, filename: $string));
		assertType('(lowercase-string&non-falsy-string)|false', md5_file(binary: false, filename: $string));
		assertType('non-falsy-string', sha1(string: $string, binary: true));
		assertType('lowercase-string&non-falsy-string', sha1(string: $string, binary: false));
	}

	public function hash_file(): void
	{
		assertType('*NEVER*', hash_file('invalid', 'filename', false));
	}

	public function hash_hkdf(string $string): void
	{
		assertType('*NEVER*', hash_hkdf('crc32', 'key'));
		assertType('*NEVER*', hash_hkdf('invalid', 'key'));
		assertType('non-falsy-string', hash_hkdf($string, 'key'));
	}

	public function hash_pbkdf2(string $string): void
	{
		assertType('*NEVER*', hash_pbkdf2('crc32', 'password', 'salt', 1000));
		assertType('*NEVER*', hash_pbkdf2('invalid', 'password', 'salt', 1000));
		assertType('lowercase-string&non-falsy-string', hash_pbkdf2($string, 'password', 'salt', 1000));
	}

	public function caseSensitive()
	{
		assertType('*NEVER*', hash_hkdf('CRC32', 'key'));
	}

}
