<?php declare(strict_types = 1);

namespace FunctionCallRandomKeys;

function doFoo(): void
{
	// they only draw from the CSPRNG, which no call can seed
	sodium_crypto_core_ristretto255_random();
	sodium_crypto_core_ristretto255_scalar_random();
	sodium_crypto_stream_xchacha20_keygen();
}
