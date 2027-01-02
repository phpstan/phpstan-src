<?php // lint >= 8.0

/** @param array<mixed> $groups
 *  @phpstan-assert-if-true non-empty-array<mixed> $groups
 */
function captured(int|false $status, array $groups): bool
{
    return $status === 1 && $groups !== [];
}

/** @param array<mixed> $groups
 *  @phpstan-assert-if-true non-empty-array<mixed> $groups
 */
function capturedBefore(array $groups, int|false $status): bool
{
    return $status === 1 && $groups !== [];
}

function combined(string $subject): bool
{
    $groups = [];
    return captured(preg_match('/c(d)/', $subject, $groups), $groups);
}

function splitCalls(string $subject): bool
{
    $groups = [];
    $status = preg_match('/c(d)/', $subject, $groups);
    return captured($status, $groups);
}

function impossible(string $subject): bool
{
    $groups = [];
    return capturedBefore($groups, preg_match('/c(d)/', $subject, $groups));
}

/** @param array<string> $before
 *  @param array<string> $groups
 *  @phpstan-assert-if-true non-empty-array<string> $groups
 */
function captureReference(array $before, array &$groups, int $count): bool
{
    return $groups !== [];
}

function referenceWithLaterWrite(): bool
{
    $groups = ['old'];
    return captureReference($groups = [], $groups, array_push($groups, 'new'));
}
