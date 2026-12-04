<?php // lint >= 8.2

declare(strict_types = 1);

namespace SideEffectsRandomClock;

use Random\CryptoSafeEngine;
use Random\Engine;
use Random\Engine\Mt19937;
use Random\Engine\PcgOneseq128XslRr64;
use Random\Engine\Secure;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use function PHPStan\Testing\assertType;

class Foo
{

	public function randomResultsAreNotRemembered(): void
	{
		if (sodium_crypto_core_ristretto255_random() === 'a') {
			assertType('string', sodium_crypto_core_ristretto255_random());
		}
		if (sodium_crypto_core_ristretto255_scalar_random() === 'a') {
			assertType('string', sodium_crypto_core_ristretto255_scalar_random());
		}
		if (sodium_crypto_stream_xchacha20_keygen() === 'a') {
			assertType('non-empty-string', sodium_crypto_stream_xchacha20_keygen());
		}
		if (openssl_random_pseudo_bytes(1) === 'a') {
			assertType('string', openssl_random_pseudo_bytes(1));
		}
		if (openssl_pkey_new() === false) {
			assertType('OpenSSLAsymmetricKey|false', openssl_pkey_new());
		}
		if (gmp_strval(gmp_random_bits(1)) === '0') {
			assertType('string', gmp_strval(gmp_random_bits(1)));
		}
		if (gmp_strval(gmp_random_range(0, 1)) === '0') {
			assertType('string', gmp_strval(gmp_random_range(0, 1)));
		}
	}

	public function clockResultsAreNotRemembered(): void
	{
		if (strftime('%S') === '59') {
			assertType('string|false', strftime('%S'));
		}
		if (gmstrftime('%S') === '59') {
			assertType('string|false', gmstrftime('%S'));
		}
	}

	public function randomizer(Randomizer $r): void
	{
		if ($r->getInt(1, 6) === 6) {
			assertType('int<1, 6>', $r->getInt(1, 6));
		}
		if ($r->nextInt() === 0) {
			assertType('int<0, max>', $r->nextInt());
		}
		if ($r->getBytes(1) === 'a') {
			assertType('non-empty-string', $r->getBytes(1));
		}
		if ($r->shuffleBytes('ab') === 'ab') {
			assertType('lowercase-string&non-falsy-string', $r->shuffleBytes('ab'));
		}
		if ($r->shuffleArray([1, 2]) === [1, 2]) {
			assertType('non-empty-list<1|2>', $r->shuffleArray([1, 2]));
		}
		if ($r->pickArrayKeys([1, 2], 1) === [0]) {
			assertType('array{0}|array{1}', $r->pickArrayKeys([1, 2], 1));
		}
	}

	public function engines(Mt19937 $mt, PcgOneseq128XslRr64 $pcg, Xoshiro256StarStar $xoshiro, Secure $secure): void
	{
		if ($mt->generate() === 'a') {
			assertType('non-empty-string', $mt->generate());
		}
		if ($pcg->generate() === 'a') {
			assertType('non-empty-string', $pcg->generate());
		}
		if ($xoshiro->generate() === 'a') {
			assertType('non-empty-string', $xoshiro->generate());
		}
		if ($secure->generate() === 'a') {
			assertType('non-empty-string', $secure->generate());
		}
	}

	public function engineInterfaces(Engine $engine, CryptoSafeEngine $cryptoSafeEngine): void
	{
		if ($engine->generate() === 'a') {
			assertType('string', $engine->generate());
		}
		if ($cryptoSafeEngine->generate() === 'a') {
			assertType('string', $cryptoSafeEngine->generate());
		}
	}

}
