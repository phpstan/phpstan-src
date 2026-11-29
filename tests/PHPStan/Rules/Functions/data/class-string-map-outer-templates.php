<?php

namespace ClassStringMapOuterTemplatesCall;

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

function (): void {
	valueOfOuterTemplates(['x' => 1, 'y' => 'a'], 'y', [Foo::class => 'a']);
	valueOfOuterTemplates(['x' => 1, 'y' => 'a'], 'x', [Bar::class => 1]);
	valueOfOuterTemplates(['x' => 1, 'y' => 'a'], 'y', [Foo::class => 1]);
	valueOfOuterTemplates(['x' => 1, 'y' => 'a'], 'y', [\stdClass::class => 'a']);
	valueOfOuterTemplates(['x' => 1, 'y' => 'a'], 'z', [Foo::class => 'a']);
};

/**
 * @template Data of array
 * @template Key of key-of<Data>
 * @param Data $data
 * @param Key $key
 * @param class-string-map<T of Foo, Data[Key]> $m
 * @return Data[Key]
 */
function forwardsOuterTemplates(array $data, $key, array $m)
{
	return valueOfOuterTemplates($data, $key, $m);
}
