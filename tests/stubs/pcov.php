<?php

// PCOV signatures for PHPStan only (the CI PHPStan job runs without the extension).
// Never loaded at runtime: the real functions come from the PCOV extension.

namespace pcov;

const all = 0;
const inclusive = 1;
const exclusive = 2;

function start(): void {}

function stop(): void {}

/**
 * @param list<string> $filter
 * @return array<string, array<int, int>>
 */
function collect(int $type = all, array $filter = []): array
{
    return [];
}
