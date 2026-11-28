<?php

namespace ImportedTypeAliasTemplate;

/**
 * @template T of object
 * @phpstan-type TList list<T>
 * @phpstan-type TPlain array<string, int>
 */
class Coll
{
}

/**
 * @phpstan-import-type TList from Coll
 * @phpstan-import-type TPlain from Coll
 * @phpstan-import-type TList from Coll as Renamed
 */
class Importer
{
}
