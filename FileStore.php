<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Storage;

use GalacticShrine\Translation\Contracts\ExceptionMessages;
use GalacticShrine\Ender\Storage\Exception\StorageConflictException;

/** Local filesystem only. Directory and its ancestors must be trusted and private. */
abstract class FileStore implements VersionedStoreInterface
{
    private readonly string $Directory;
    private const MAX_FILE_BYTES = 2097152;

    protected function __construct(string $Directory, private readonly string $Format)
    {
        $Resolved = realpath($Directory);
        if ($Resolved === false || !is_dir($Resolved)) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('An existing storage directory is required.'),
                'ender.storage.directory_unavailable',
            );
        }
        $this->Directory = $Resolved;
        if ($Format === 'yaml') { $this->CheckYaml(); }
    }

    public function Load(string $Key): array
    {
        return $this->Locked($Key, LOCK_SH, fn (string $Path): array => $this->Read($Path, $Key));
    }

    public function Save(string $Key, int $ExpectedRevision, array $Data): int
    {
        DocumentCodec::CheckRevision($ExpectedRevision);
        DocumentCodec::Encode($Data);
        return $this->Locked($Key, LOCK_EX, function (string $Path) use ($Key, $ExpectedRevision, $Data): int {
            if ($this->Read($Path, $Key)['revision'] !== $ExpectedRevision) {
                throw StorageConflictException::ForPublicMessage('ender.storage.document_write_conflict', 'The document has changed. Reload it and retry.', 'Document changed concurrently.');
            }
            $Revision = $ExpectedRevision + 1;
            $Snapshot = ['format' => 1, 'key' => $Key, 'revision' => $Revision, 'data' => $Data];
            if ($this->Format === 'yaml') {
                $this->CheckYaml();
                $Content = "---\n" . $this->EmitYaml($Snapshot) . "...\n";
                if (!is_string($Content)) {
                    throw ExceptionMessages::Attach(
                        new \RuntimeException('Cannot encode YAML document.'),
                        'ender.storage.yaml_write_invalid',
                    );
                }
                // Native YAML scalar rules must never silently change application data.
                if ($this->Decode($Content, $Key) !== ['revision' => $Revision, 'data' => $Data]) {
                    throw ExceptionMessages::Attach(
                        new \InvalidArgumentException('YAML cannot preserve these document value types.'),
                        'ender.storage.yaml_value_incompatible',
                    );
                }
            } else {
                $Content = json_encode($Snapshot, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION);
            }
            if (strlen($Content) > self::MAX_FILE_BYTES) {
                throw ExceptionMessages::Attach(
                    new \InvalidArgumentException('Encoded document exceeds file limit.'),
                    'ender.storage.document_too_large',
                );
            }
            $Temporary = tempnam($this->Directory, '.ender-document-');
            if ($Temporary === false) {
                throw ExceptionMessages::Attach(
                    new \RuntimeException('Cannot create temporary document.'),
                    'ender.storage.document_write_failed',
                );
            }
            try {
                if (PHP_OS_FAMILY !== 'Windows' && !chmod($Temporary, 0600)) {
                    throw ExceptionMessages::Attach(
                        new \RuntimeException('Cannot restrict document permissions.'),
                        'ender.storage.document_protection_failed',
                    );
                }
                if (file_put_contents($Temporary, $Content, LOCK_EX) !== strlen($Content)) {
                    throw ExceptionMessages::Attach(
                        new \RuntimeException('Cannot write document.'),
                        'ender.storage.document_write_failed',
                    );
                }
                if (!rename($Temporary, $Path)) {
                    throw ExceptionMessages::Attach(
                        new \RuntimeException('Cannot replace document atomically.'),
                        'ender.storage.document_replace_failed',
                    );
                }
            } finally {
                if (is_file($Temporary)) { unlink($Temporary); }
            }
            return $Revision;
        });
    }

    private function Locked(string $Key, int $Mode, \Closure $Operation): mixed
    {
        DocumentCodec::CheckKey($Key);
        // Hashing also avoids Windows reserved names and case-insensitive filename collisions.
        $Path = $this->Directory . '/' . hash('sha256', $Key) . '.' . $this->Format;
        foreach ([$Path, $Path . '.lock'] as $Candidate) {
            clearstatcache(true, $Candidate);
            if (is_link($Candidate) || file_exists($Candidate) && !is_file($Candidate)) {
                throw ExceptionMessages::Attach(
                    new \RuntimeException('Unsafe document path.'),
                    'ender.storage.document_path_invalid',
                );
            }
        }
        $Lock = fopen($Path . '.lock', 'c+b');
        if ($Lock === false) {
            throw ExceptionMessages::Attach(
                new \RuntimeException('Cannot open document lock.'),
                'ender.storage.document_lock_failed',
            );
        }
        try {
            if (!flock($Lock, $Mode)) {
                throw ExceptionMessages::Attach(
                    new \RuntimeException('Cannot lock document.'),
                    'ender.storage.document_lock_failed',
                );
            }
            return $Operation($Path);
        } finally {
            flock($Lock, LOCK_UN);
            fclose($Lock);
        }
    }

    private function Read(string $Path, string $Key): array
    {
        clearstatcache(true, $Path);
        if (!is_file($Path)) { return ['revision' => 0, 'data' => []]; }
        $Handle = fopen($Path, 'rb');
        if ($Handle === false) {
            throw ExceptionMessages::Attach(
                new \RuntimeException('Cannot read document.'),
                'ender.storage.document_read_failed',
            );
        }
        try { $Content = stream_get_contents($Handle, self::MAX_FILE_BYTES + 1); }
        finally { fclose($Handle); }
        if ($Content === false || strlen($Content) > self::MAX_FILE_BYTES) {
            throw ExceptionMessages::Attach(
                new \RuntimeException('Cannot read document or file exceeds size limit.'),
                'ender.storage.document_unreadable_or_large',
            );
        }
        return $this->Decode($Content, $Key);
    }

    private function Decode(string $Content, string $Key): array
    {
        try {
            if ($this->Format === 'yaml') {
                $this->CheckYaml();
                $Documents = 0;
                set_error_handler(static function (int $Severity, string $Message): never {
                    throw ExceptionMessages::Attach(
                        new \RuntimeException('Invalid YAML document: ' . $Message),
                        'ender.storage.yaml_document_invalid',
                    );
                });
                try { $Snapshots = yaml_parse($Content, -1, $Documents); }
                finally { restore_error_handler(); }
                if ($Documents !== 1 || !is_array($Snapshots)) {
                    throw ExceptionMessages::Attach(
                        new \RuntimeException('Exactly one YAML document is required.'),
                        'ender.storage.yaml_document_count_invalid',
                    );
                }
                $Snapshot = $Snapshots[0];
            } else {
                $Snapshot = json_decode($Content, true, 64, JSON_THROW_ON_ERROR);
            }
            if (!is_array($Snapshot) || ($Snapshot['format'] ?? null) !== 1 || ($Snapshot['key'] ?? null) !== $Key
                || !is_int($Snapshot['revision'] ?? null) || $Snapshot['revision'] < 1 || !is_array($Snapshot['data'] ?? null)
                || array_diff(array_keys($Snapshot), ['format', 'key', 'revision', 'data']) !== []) {
                throw ExceptionMessages::Attach(
                    new \RuntimeException('Invalid persisted document envelope.'),
                    'ender.storage.stored_document_invalid',
                );
            }
            DocumentCodec::Encode($Snapshot['data']);
            return ['revision' => $Snapshot['revision'], 'data' => $Snapshot['data']];
        } catch (\JsonException|\InvalidArgumentException $Error) {
            throw ExceptionMessages::Attach(
                new \RuntimeException('Invalid persisted document.', 0, $Error),
                'ender.storage.stored_document_invalid',
            );
        }
    }

    /** A data-only YAML emitter with explicit float tags, including integral floats. */
    private function EmitYaml(array $Values, int $Depth = 0): string
    {
        $Lines = [];
        $List = array_is_list($Values);
        $Flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
        foreach ($Values as $Key => $Value) {
            $Prefix = str_repeat('  ', $Depth) . ($List ? '-' : json_encode((string)$Key, $Flags) . ':');
            if (is_array($Value) && $Value !== []) {
                $Lines[] = $Prefix;
                $Lines[] = rtrim($this->EmitYaml($Value, $Depth + 1), "\n");
            } else {
                $Lines[] = $Prefix . ' ' . (is_float($Value) ? '!!float ' : '') . json_encode($Value, $Flags);
            }
        }
        return implode("\n", $Lines) . "\n";
    }

    private function CheckYaml(): void
    {
        if (!extension_loaded('yaml')) {
            throw ExceptionMessages::Attach(
                new \LogicException('The YAML store requires ext-yaml.'),
                'ender.storage.yaml_unavailable',
            );
        }
        if ((bool)ini_get('yaml.decode_php') || (bool)ini_get('yaml.decode_timestamp') || (bool)ini_get('yaml.decode_binary')) {
            throw ExceptionMessages::Attach(
                new \LogicException('YAML automatic PHP, timestamp and binary decoding must be disabled.'),
                'ender.storage.yaml_policy_invalid',
            );
        }
    }
}