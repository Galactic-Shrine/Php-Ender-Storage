<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Storage;

use GalacticShrine\Translation\Contracts\ExceptionMessages;

/** Data-only common representation. No PHP serialization or object hydration. */
final class DocumentCodec
{
    public const MAX_BYTES = 524288;

    public static function CheckKey(string $Key): void
    {
        if (preg_match('/\A[A-Za-z0-9_.-]{1,100}\z/D', $Key) !== 1) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('Invalid document key.'),
                'ender.storage.document_key_invalid',
            );
        }
    }

    public static function CheckRevision(int $Revision): void
    {
        if ($Revision < 0 || $Revision === PHP_INT_MAX) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('Invalid expected document revision.'),
                'ender.storage.expected_revision_invalid',
            );
        }
    }

    public static function Encode(array $Data): string
    {
        $Budget = self::MAX_BYTES;
        self::Validate($Data, 0, $Budget);
        $Json = json_encode($Data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES);
        if (strlen($Json) > self::MAX_BYTES) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('Document exceeds size limit.'),
                'ender.storage.document_too_large',
            );
        }
        return $Json;
    }

    public static function Decode(string $Json): array
    {
        if (strlen($Json) > self::MAX_BYTES) {
            throw ExceptionMessages::Attach(
                new \RuntimeException('Persisted document exceeds size limit.'),
                'ender.storage.document_too_large',
            );
        }
        try {
            $Data = json_decode($Json, true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($Data)) {
                throw ExceptionMessages::Attach(
                    new \InvalidArgumentException('Document must contain an array.'),
                    'ender.storage.document_structure_invalid',
                );
            }
            self::Encode($Data);
            return $Data;
        } catch (\JsonException|\InvalidArgumentException $Error) {
            throw ExceptionMessages::Attach(
                new \RuntimeException('Invalid persisted document.', 0, $Error),
                'ender.storage.stored_document_invalid',
            );
        }
    }

    private static function Validate(mixed $Value, int $Depth, int &$Budget): void
    {
        if ($Depth > 32) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('Document nesting exceeds limit.'),
                'ender.storage.document_too_deep',
            );
        }
        $Budget -= is_string($Value) ? strlen($Value) + 2 : 8;
        if ($Budget < 0) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('Document exceeds size limit.'),
                'ender.storage.document_too_large',
            );
        }
        if (is_array($Value)) {
            foreach ($Value as $Key => $Nested) {
                $Budget -= strlen((string)$Key) + 4;
                self::Validate($Nested, $Depth + 1, $Budget);
            }
        } elseif ($Value !== null && !is_string($Value) && !is_int($Value) && !is_bool($Value)
            && !(is_float($Value) && is_finite($Value))) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('Documents accept only arrays, strings, finite numbers, booleans and null.'),
                'ender.storage.document_values_invalid',
            );
        }
    }
}