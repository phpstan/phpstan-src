<?php declare(strict_types = 1);

namespace Bug15986;

/**
 * @template T
 * @param T $value
 */
function takesTemplate($value): void {}

$value = [
    'a' => [
        'a' => [
            [
                ['a' => null],
                [
                    'a' => null,
                    'b' => [],
                    'c' => [
                        'a' => null,
                        'b' => null,
                        'c' => ['a' => null, 'b' => null, 'c' => ['a' => null, 'b' => null, 'c' => ['a' => null, 'b' => null, 'c' => null]]],
                    ],
                    'd' => null,
                    'e' => null,
                ],
                ['a' => null, 'b' => [], 'c' => ['a' => null, 'b' => null, 'c' => ['a' => null, 'b' => null, 'c' => null]], 'd' => null, 'e' => null],
                ['a' => null, 'b' => [], 'c' => ['a' => null, 'b' => null, 'c' => null], 'd' => null, 'e' => null],
                ['a' => null, 'b' => [], 'c' => ['a' => null, 'b' => null, 'c' => null], 'd' => null, 'e' => null],
                [
                    'a' => null,
                    'b' => [],
                    'c' => [
                        'a' => null,
                        'b' => null,
                        'c' => ['a' => null, 'b' => null, 'c' => ['a' => null, 'b' => null, 'c' => ['a' => null, 'b' => null, 'c' => null]]],
                    ],
                    'd' => null,
                    'e' => null,
                ],
            ],
            [
                'a' => null,
                'b' => null,
                'c' => null,
                'd' => [
                    ['a' => null, 'b' => [], 'c' => ['a' => null, 'b' => null, 'c' => ['a' => null, 'b' => null, 'c' => null]], 'd' => null, 'e' => null],
                    ['a' => null, 'b' => [], 'c' => ['a' => null, 'b' => null, 'c' => null], 'd' => null, 'e' => null],
                    ['a' => null, 'b' => [], 'c' => ['a' => null, 'b' => null, 'c' => null], 'd' => null, 'e' => null],
                    ['a' => null, 'b' => [], 'c' => ['a' => null, 'b' => null, 'c' => null], 'd' => null, 'e' => null],
                    [
                        'a' => null,
                        'b' => [
                            [
                                'a' => null,
                                'b' => ['a' => null, 'b' => null, 'c' => ['a' => null, 'b' => null, 'c' => null]],
                                'c' => null,
                                'd' => null,
                                'e' => null,
                            ],
                        ],
                        'c' => ['a' => null, 'b' => null, 'c' => ['a' => null, 'b' => null, 'c' => ['a' => null, 'b' => null, 'c' => null]]],
                        'd' => null,
                        'e' => null,
                    ],
                    [
                        'a' => null,
                        'b' => [],
                        'c' => ['a' => null, 'b' => null, 'c' => ['a' => null, 'b' => null, 'c' => ['a' => null, 'b' => null, 'c' => null]]],
                        'd' => null,
                        'e' => null,
                    ],
                    [
                        'a' => null,
                        'b' => [],
                        'c' => ['a' => null, 'b' => null, 'c' => ['a' => null, 'b' => null, 'c' => ['a' => null, 'b' => null, 'c' => null]]],
                        'd' => null,
                        'e' => null,
                    ],
                    [
                        'a' => null,
                        'b' => [
                            [
                                'a' => null,
                                'b' => ['a' => null, 'b' => null, 'c' => ['a' => null, 'b' => null, 'c' => null]],
                                'c' => null,
                                'd' => null,
                                'e' => null,
                            ],
                        ],
                        'c' => ['a' => null, 'b' => null, 'c' => ['a' => null, 'b' => null, 'c' => ['a' => null, 'b' => null, 'c' => null]]],
                        'd' => null,
                        'e' => null,
                    ],
                    [
                        'a' => null,
                        'b' => [
                            [
                                'a' => null,
                                'b' => ['a' => null, 'b' => null, 'c' => ['a' => null, 'b' => null, 'c' => null]],
                                'c' => null,
                                'd' => null,
                                'e' => null,
                            ],
                        ],
                        'c' => ['a' => null, 'b' => null, 'c' => ['a' => null, 'b' => null, 'c' => ['a' => null, 'b' => null, 'c' => null]]],
                        'd' => null,
                        'e' => null,
                    ],
                    ['a' => null, 'b' => [], 'c' => ['a' => null, 'b' => null, 'c' => null], 'd' => null, 'e' => null],
                    ['a' => null, 'b' => [], 'c' => ['a' => null, 'b' => null, 'c' => null], 'd' => null, 'e' => null],
                ],
                'e' => null,
                'f' => [],
                'g' => null,
                'h' => null,
            ],
        ],
        'b' => ['a' => null, 'b' => ['a' => null, 'b' => null, 'c' => ['a' => null, 'b' => null, 'c' => null]], 'c' => null, 'd' => false, 'e' => null],
    ],
];

takesTemplate($value);
