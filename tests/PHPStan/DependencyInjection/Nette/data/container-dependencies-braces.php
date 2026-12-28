<?php

namespace ContainerDependencies\Braces { use Foo\Braces; class InBraces { public function doFoo(Braces $a) { } } }

namespace {

	use Foo\GlobalImport as G;

	class ContainerDependenciesGlobal
	{

		public function doFoo(G $a): void
		{
		}

	}

}
