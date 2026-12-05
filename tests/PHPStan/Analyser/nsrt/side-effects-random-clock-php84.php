<?php // lint >= 8.4

declare(strict_types = 1);

namespace SideEffectsRandomClockPhp84;

use function PHPStan\Testing\assertType;

class Foo
{

	public function randomResultsAreNotRemembered(): void
	{
		if (sodium_crypto_aead_aegis128l_keygen() === 'a') {
			assertType('non-empty-string', sodium_crypto_aead_aegis128l_keygen());
		}
		if (sodium_crypto_aead_aegis256_keygen() === 'a') {
			assertType('non-empty-string', sodium_crypto_aead_aegis256_keygen());
		}
	}

	public function cpuIsNotRemembered(): void
	{
		if (pcntl_getcpu() === 0) {
			assertType('int', pcntl_getcpu());
		}
	}

}
