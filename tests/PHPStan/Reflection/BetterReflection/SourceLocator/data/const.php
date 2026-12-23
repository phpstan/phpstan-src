<?php declare(strict_types = 1);

namespace ConstFile;

const TABLE_NAME = 'resized_images';

const FIRST_IN_LIST = 'first', SECOND_IN_LIST = 'second';

define('ANOTHER_NAME', 'foo_images');
define('ConstFile\\ANOTHER_NAME', 'bar_images');

define('TEST_VARIABLE', $foo);

define('const_with_dir_const', __DIR__);

define('OPTIMIZED_SFSL_OBJECT_CONSTANT', new \stdClass());
