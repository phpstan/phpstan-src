<?php // lint >= 8.1

declare(strict_types = 1);

namespace Bug15283;

use function PHPStan\Testing\assertType;

/** @template T */
class Box {}

class Base
{
      /** @return Box<static> */
      public function box(): Box
      {
              /** @var Box<static> */
              return new Box();
      }

      /** @return static */
      public function me(): static
      {
              return $this;
      }
}

interface PlainMarker {}

/** @phpstan-require-extends Base */
interface TaggedMarker {}

function repro(Base&PlainMarker $plain, Base&TaggedMarker $tagged, TaggedMarker $only): void
{
      assertType('Bug15283\\Box<Bug15283\\Base&Bug15283\\PlainMarker>', $plain->box());
      assertType('Bug15283\\Box<Bug15283\\Base&Bug15283\\TaggedMarker>', $tagged->box());
      assertType('Bug15283\\Base&Bug15283\\TaggedMarker', $tagged->me());
      assertType('Bug15283\\Box<Bug15283\\Base>', $only->box());
}
