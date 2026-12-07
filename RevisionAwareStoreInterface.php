<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Storage;

/** Optional capability: read the committed revision without fetching document data. */
interface RevisionAwareStoreInterface extends VersionedStoreInterface
{
    /** Zero means missing. Failures must propagate; never return a cached revision. */
    public function Revision(string $Key): int;
}
