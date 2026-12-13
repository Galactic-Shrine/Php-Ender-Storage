<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Storage\Exception;

final class StorageConflictException extends \RuntimeException implements \GalacticShrine\Translation\Contracts\TranslatableExceptionInterface
{
    use \GalacticShrine\Translation\Contracts\PublicException;
}
