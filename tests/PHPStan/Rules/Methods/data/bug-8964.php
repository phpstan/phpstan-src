<?php declare(strict_types = 1);

namespace Bug8964;

use Exception;

class Model {}

class ModelCountry extends Model {}

class Cl
{
	/**
	 * @var \Closure<T of Model>(T): void
	 */
	public $prop;

	/**
	 * @param \Closure<T of Model>(T): void $fx
	 *
	 * @return never
	 */
	public function method(\Closure $fx): void
	{
		throw new Exception('unimplemented');
	}
}

$o = new Cl();
$o->prop = function (Model $c) {};
$o->prop = function (ModelCountry $c) {};
$o->method(function (ModelCountry $c) {});
