<?php declare(strict_types = 1);

use ReturnTypes\Foo;
use ReturnTypes\FooAlias;
use TestAccessProperties\FooAccessProperties;
use TestAccessProperties\FooAccessPropertiesAlias;

// the file declaring Foo returns from a constructor, a destructor and a finally block on purpose,
// which PHP 8.6 deprecates as it compiles the file - and a test running in a separate process
// fails on any output its process writes to stderr
$errorReporting = error_reporting();
error_reporting($errorReporting & ~E_DEPRECATED);
class_alias(Foo::class, FooAlias::class, true);
error_reporting($errorReporting);
class_alias(FooAccessProperties::class, FooAccessPropertiesAlias::class, true);
