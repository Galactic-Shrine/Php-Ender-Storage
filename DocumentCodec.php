<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Storage;

/** Data-only common representation. No PHP serialization or object hydration. */
final class DocumentCodec
{
    public const MAX_BYTES = 524288;

    public static function CheckKey(string $Key): void
    {
        if (preg_match('/\A[A-Za-z0-9_.-]{1,100}\z/D', $Key) !== 1) {
            throw new \InvalidArgumentException('Invalid document key.');
        }
    }

    public static function CheckRevision(int $Revision): void
    {
        if ($Revision < 0 || $Revision === PHP_INT_MAX) {
            throw new \InvalidArgumentException('Invalid expected document revision.');
        }
    }

    public static function Encode(array $Data): string
    {
        $Budget = self::MAX_BYTES;
        self::Validate($Data, 0, $Budget);
        $Json = json_encode($Data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES);
        if (strlen($Json) > self::MAX_BYTES) { throw new \InvalidArgumentException('Document exceeds size limit.'); }
        return $Json;
    }

    public static function Decode(string $Json): array
    {
        if (strlen($Json) > self::MAX_BYTES) { throw new \RuntimeException('Persisted document exceeds size limit.'); }
        try {
            $Data = json_decode($Json, true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($Data)) { throw new \InvalidArgumentException('Document must contain an array.'); }
            self::Encode($Data);
            return $Data;
        } catch (\JsonException|\InvalidArgumentException $Error) {
            throw new \RuntimeException('Invalid persisted document.', 0, $Error);
        }
    }

    private static function Validate(mixed $Value, int $Depth, int &$Budget): void
    {
        if ($Depth > 32) { throw new \InvalidArgumentException('Document nesting exceeds limit.'); }
        $Budget -= is_string($Value) ? strlen($Value) + 2 : 8;
        if ($Budget < 0) { throw new \InvalidArgumentException('Document exceeds size limit.'); }
        if (is_array($Value)) {
            foreach ($Value as $Key => $Nested) {
                $Budget -= strlen((string)$Key) + 4;
                self::Validate($Nested, $Depth + 1, $Budget);
            }
        } elseif ($Value !== null && !is_string($Value) && !is_int($Value) && !is_bool($Value)
            && !(is_float($Value) && is_finite($Value))) {
            throw new \InvalidArgumentException('Documents accept only arrays, strings, finite numbers, booleans and null.');
        }
    }
}
