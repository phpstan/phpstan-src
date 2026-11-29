<?php

namespace MissingTypehintClassStringMap;

class Foo
{

}

/**
 * @template Data of array
 * @template Key of key-of<Data>
 * @param class-string-map<T of Foo, Data[Key]> $m
 */
function valueOfOuterTemplates(array $m): void
{
}

/**
 * @param class-string-map<T of Foo, array> $m
 */
function valueWithoutItsValueType(array $m): void
{
}
