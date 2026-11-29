<?php

namespace ClassStringMapOuterTemplates;

use function PHPStan\Testing\assertType;

class Foo {}
class Bar extends Foo {}

/**
 * @template Data of array
 * @template Key of key-of<Data>
 * @param Data $data
 * @param Key $key
 * @param class-string-map<T of Foo, Data[Key]> $m
 * @return Data[Key]
 */
function valueOfOuterTemplates(array $data, $key, array $m)
{
	return $data[$key];
}

/**
 * @template Data of array
 * @template Key of key-of<Data>
 * @param Data $data
 * @param Key $key
 * @return class-string-map<T of Foo, Data[Key]>
 */
function mapOfOuterTemplates(array $data, $key): array
{
	return [];
}

function (): void {
	assertType("'a'", valueOfOuterTemplates(['x' => 1, 'y' => 'a'], 'y', [Foo::class => 'a']));
	assertType('1', valueOfOuterTemplates(['x' => 1, 'y' => 'a'], 'x', [Bar::class => 1]));
	assertType("class-string-map<T of ClassStringMapOuterTemplates\\Foo, 'a'>", mapOfOuterTemplates(['x' => 1, 'y' => 'a'], 'y'));
	assertType('1', mapOfOuterTemplates(['x' => 1, 'y' => 'a'], 'x')[Bar::class]);
};
