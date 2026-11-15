<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Storage;

/** Versioned structured documents. Missing keys have revision 0 and empty data. */
interface VersionedStoreInterface
{
    /** @return array{revision:int,data:array<string|int,mixed>} */
    public function Load(string $Key): array;

    /** Atomic compare-and-swap; returns the committed revision.
     * @param array<string|int,mixed> $Data */
    public function Save(string $Key, int $ExpectedRevision, array $Data): int;
}
