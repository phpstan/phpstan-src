<?php

namespace Bug8080;

trait FinalProtected
{

	final protected function foo(): string
	{
		return 'hello';
	}

}

if (PHP_VERSION_ID < 80302) {
	class AliasedAsPrivateBeforePhp832
	{

		use FinalProtected {
			FinalProtected::foo as private bar;
		}

	}
}

if (PHP_VERSION_ID >= 80302 && PHP_VERSION_ID < 80317) {
	class AliasedAsPrivatePhp832To8316
	{

		use FinalProtected {
			FinalProtected::foo as private bar;
		}

	}

	class MadePrivatePhp832To8316
	{

		use FinalProtected {
			foo as private;
		}

	}
}

if (PHP_VERSION_ID >= 80300 && PHP_VERSION_ID < 80400) {
	class AliasedAsPrivateAnyPhp83
	{

		use FinalProtected {
			FinalProtected::foo as private bar;
		}

	}
}

if (PHP_VERSION_ID >= 80317 && PHP_VERSION_ID < 80400) {
	class AliasedAsPrivatePhp8317To83
	{

		use FinalProtected {
			FinalProtected::foo as private bar;
		}

	}
}

if (PHP_VERSION_ID >= 80400 && PHP_VERSION_ID < 80404) {
	class AliasedAsPrivatePhp840To843
	{

		use FinalProtected {
			FinalProtected::foo as private bar;
		}

	}
}

if (PHP_VERSION_ID >= 80404) {
	class AliasedAsPrivateSincePhp844
	{

		use FinalProtected {
			FinalProtected::foo as private bar;
		}

	}

	class MadePrivateSincePhp844
	{

		use FinalProtected {
			foo as private;
		}

	}
}

trait FinalPrivate
{

	final private function baz(): void
	{
	}

}

if (PHP_VERSION_ID < 80000) {
	class UsesFinalPrivateBeforePhp8
	{

		use FinalPrivate;

	}
}

if (PHP_VERSION_ID >= 80000) {
	class UsesFinalPrivateSincePhp8
	{

		use FinalPrivate;

	}
}
