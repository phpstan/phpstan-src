<?php

namespace ContainerDependencies\Before;

use Foo\Before;

namespace ContainerDependencies\Attribute;

use Foo\Named;

#[Named(namespace: 'a', use: 'b')]
abstract class NamespaceInAttribute
{

	abstract public function doFoo(Named $a): Named;

}
