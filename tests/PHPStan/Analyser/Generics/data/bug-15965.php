<?php declare(strict_types=1);

namespace Bug15965;

use function PHPStan\Testing\assertType;

/**
 * @param  list<int>  $first
 * @param  list<int>  $second
 * @return list<int>
 */
function ranked(int $need, array $first, array $second): array
{
    $ids = [];
    $add = function (array $more) use (&$ids, $need): void {
        foreach ($more as $id) {
            if (count($ids) < $need) {
                $ids[] = $id;
            }
        }
    };

    $add($first);

    if (count($ids) >= $need) {
        return $ids;
    }

    $add($second);

    assertType('bool', count($ids) >= $need);
    if (count($ids) >= $need) { // line 27: reported as always false
        return $ids;
    }

    return [];
}

var_dump(ranked(2, [1], [2, 3]));
