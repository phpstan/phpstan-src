<?php

namespace ConditionalParameterTypeRule;

/**
 * @param ($j is int ? int : string) $a
 */
function unknownParameter($a): void
{
}

/**
 * @param (int is int ? int : string) $a
 */
function subjectNotTemplate($a): void
{
}

/**
 * @param ($i is int ? 1 : 2) $a
 */
function alwaysTrue(int $i, $a): void
{
}

/**
 * The argument decides the condition at the call site, so this is not reported.
 *
 * @param ($a is int ? int : string) $a
 */
function selfReference($a): void
{
}

/**
 * @param ($b is int ? ($a is 1 ? 1 : 2) : 3) $a
 */
function nestedSelfReference($a, $b): void
{
}

/**
 * @param ($b is int ? int : string) $a
 * @param ($a is int ? int : string) $b
 */
function cycle($a, $b): void
{
}

/**
 * @param int|string $a
 * @param-out ($a is int ? int : string) $a
 */
function outTypeOnTheInput(&$a): void
{
}

/**
 * @param ($i is int ? 1 : 2) $a
 * @return ($i is int ? 1 : 2)
 */
function alwaysTrueInBoth(int $i, $a)
{
}
