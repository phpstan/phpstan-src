<?php declare(strict_types = 1);

namespace Bug16112;

abstract class Model
{
	/** @return mixed */
	public function __get(string $name)
	{
		return 1;
	}
}

/** @mixin Post */
trait HasComments
{
}

class Post extends Model
{
	use HasComments;
}

/** @mixin Direct */
class Direct extends Model
{
}

/** @mixin B */
class A extends Model
{
}

/** @mixin A */
class B extends Model
{
}

class WithoutMixin extends Model
{
}

/** @mixin Dynamic */
#[\AllowDynamicProperties]
class Dynamic
{
}

class Known
{

	public int $known = 1;

}

/** @mixin Known */
class OtherMixin extends Model
{
}

function test(Post $post, Direct $direct, A $a, WithoutMixin $withoutMixin, Dynamic $dynamic, OtherMixin $otherMixin): void
{
	echo $post->nope;
	echo $direct->nope;
	echo $a->nope;
	echo $withoutMixin->nope;
	echo $dynamic->nope;
	echo $otherMixin->nope;
	echo $otherMixin->known;
}
