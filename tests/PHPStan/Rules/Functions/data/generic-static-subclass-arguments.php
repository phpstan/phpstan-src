<?php declare(strict_types = 1);

namespace GenericStaticSubclassArgumentsRules;

/** @template-covariant T */
interface Coll
{

	/** @return static<T> */
	public function filter();

	/** @return static<positive-int> */
	public function positives();

	/**
	 * @template U
	 * @param callable(T): U $f
	 * @return static<U>
	 */
	public function map(callable $f);

}

/** @implements Coll<int> */
final class IntVec implements Coll
{

	public function filter()
	{
		return $this;
	}

	public function positives()
	{
		throw new \Exception();
	}

	public function map(callable $f)
	{
		throw new \Exception();
	}

}

/**
 * an IntVec holds only ints, the strings are in some Coll
 * @param callable(int): string $f
 */
function mapToString(IntVec $intVec, callable $f): IntVec
{
	return $intVec->map($f);
}

// an IntVec holds any int, not only positive ones
function positives(IntVec $intVec): IntVec
{
	return $intVec->positives();
}

function filter(IntVec $intVec): IntVec
{
	return $intVec->filter();
}
