<?php

namespace App\Services;

/** An upload unpacked and checked, waiting to be installed as a deployment. */
final class StagedBuild
{
    /** @param array{file_count: int, size_bytes: int} $stats */
    public function __construct(
        public readonly string $path,
        public readonly array $stats,
    ) {}
}
