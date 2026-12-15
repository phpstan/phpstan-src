<?php

namespace Bug8080;

trait FinalProtected
{

	final protected function foo(): string
	{
		return 'hello';
	}

}

class AliasedAsPrivate
{

	use FinalProtected {
		FinalProtected::foo as private bar;
	}

}

class MadePrivate
{

	use FinalProtected {
		foo as private;
	}

}

trait FinalPrivate
{

	final private function baz(): void
	{
	}

}

class UsesFinalPrivate
{

	use FinalPrivate;

}
