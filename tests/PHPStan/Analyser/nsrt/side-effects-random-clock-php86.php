<?php // lint >= 8.6

declare(strict_types = 1);

namespace SideEffectsRandomClockPhp86;

use function PHPStan\Testing\assertType;

class Foo
{

	public function randomResultsAreNotRemembered(): void
	{
		if (sodium_crypto_ipcrypt_keygen() === 'a') {
			assertType('string', sodium_crypto_ipcrypt_keygen());
		}
		if (sodium_crypto_ipcrypt_nd_keygen() === 'a') {
			assertType('string', sodium_crypto_ipcrypt_nd_keygen());
		}
		if (sodium_crypto_ipcrypt_ndx_keygen() === 'a') {
			assertType('string', sodium_crypto_ipcrypt_ndx_keygen());
		}
		if (sodium_crypto_ipcrypt_pfx_keygen() === 'a') {
			assertType('string', sodium_crypto_ipcrypt_pfx_keygen());
		}
		if (sodium_crypto_kem_keypair() === 'a') {
			assertType('string', sodium_crypto_kem_keypair());
		}
		if (sodium_crypto_kem_mlkem768_keypair() === 'a') {
			assertType('string', sodium_crypto_kem_mlkem768_keypair());
		}
	}

	public function randomizedEncryptionIsNotRemembered(string $key, string $publicKey): void
	{
		if (sodium_crypto_ipcrypt_nd_encrypt('192.0.2.1', $key) === 'a') {
			assertType('string', sodium_crypto_ipcrypt_nd_encrypt('192.0.2.1', $key));
		}
		if (sodium_crypto_ipcrypt_ndx_encrypt('192.0.2.1', $key) === 'a') {
			assertType('string', sodium_crypto_ipcrypt_ndx_encrypt('192.0.2.1', $key));
		}
		if (sodium_crypto_kem_enc($publicKey) === []) {
			assertType('array', sodium_crypto_kem_enc($publicKey));
		}
		if (sodium_crypto_kem_mlkem768_enc($publicKey) === []) {
			assertType('array', sodium_crypto_kem_mlkem768_enc($publicKey));
		}
	}

	public function deterministicEncryptionIsRemembered(string $key): void
	{
		if (sodium_crypto_ipcrypt_encrypt('192.0.2.1', $key) === 'a') {
			assertType('\'a\'', sodium_crypto_ipcrypt_encrypt('192.0.2.1', $key));
		}
		if (sodium_crypto_ipcrypt_pfx_encrypt('192.0.2.1', $key) === 'a') {
			assertType('\'a\'', sodium_crypto_ipcrypt_pfx_encrypt('192.0.2.1', $key));
		}
	}

}
