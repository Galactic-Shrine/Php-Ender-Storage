<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Storage;

use GalacticShrine\Translation\Contracts\ExceptionMessages;
use GalacticShrine\Ender\Storage\Exception\StorageConflictException;
use PDO;
use PDOException;

/** Single-statement committed writes. The caller owns connection credentials and schema provisioning. */
abstract class PdoStore implements RevisionAwareStoreInterface
{
    protected function __construct(protected readonly PDO $Database, private readonly string $Driver)
    {
        if ($Database->getAttribute(PDO::ATTR_DRIVER_NAME) !== $Driver) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('Expected PDO driver: ' . $Driver),
                'ender.storage.connection_incompatible',
            );
        }
        $Database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->AssertConnection();
        if ($Driver === 'sqlite') { $Database->exec('PRAGMA busy_timeout = 5000'); }
    }

    abstract public function InitializeSchema(): void;

    public function Revision(string $Key): int
    {
        DocumentCodec::CheckKey($Key);
        $this->AssertConnection();
        $Statement = $this->Database->prepare('SELECT revision FROM ender_documents WHERE document_key = :key');
        $Statement->execute(['key' => $Key]);
        $Value = $Statement->fetchColumn();
        $Statement->closeCursor();
        if ($Value === false) { return 0; }
        $Revision = filter_var($Value, FILTER_VALIDATE_INT);
        if ($Revision === false || $Revision < 1) {
            throw ExceptionMessages::Attach(
                new \RuntimeException('Invalid persisted document revision.'),
                'ender.storage.stored_revision_invalid',
            );
        }
        return $Revision;
    }

    public function Load(string $Key): array
    {
        DocumentCodec::CheckKey($Key);
        $this->AssertConnection();
        $Statement = $this->Database->prepare('SELECT revision, payload FROM ender_documents WHERE document_key = :key');
        $Statement->execute(['key' => $Key]);
        $Row = $Statement->fetch(PDO::FETCH_ASSOC);
        $Statement->closeCursor();
        if ($Row === false) { return ['revision' => 0, 'data' => []]; }
        $Revision = filter_var($Row['revision'], FILTER_VALIDATE_INT);
        if ($Revision === false || $Revision < 1 || !is_string($Row['payload'])) {
            throw ExceptionMessages::Attach(
                new \RuntimeException('Invalid persisted document.'),
                'ender.storage.stored_document_invalid',
            );
        }
        return ['revision' => $Revision, 'data' => DocumentCodec::Decode($Row['payload'])];
    }

    public function Save(string $Key, int $ExpectedRevision, array $Data): int
    {
        DocumentCodec::CheckKey($Key);
        DocumentCodec::CheckRevision($ExpectedRevision);
        $this->AssertConnection();
        $Json = DocumentCodec::Encode($Data);
        if ($ExpectedRevision === 0) {
            $Statement = $this->Database->prepare('INSERT INTO ender_documents (document_key, revision, payload) VALUES (:key, 1, :payload)');
            try { $Statement->execute(['key' => $Key, 'payload' => $Json]); }
            catch (PDOException $Error) {
                $Duplicate = $this->Driver === 'mysql' ? 1062 : 19;
                if (($Error->errorInfo[1] ?? null) === $Duplicate) {
                    throw StorageConflictException::ForPublicMessage('ender.storage.document_exists', 'This document already exists.', 'Document already exists.', 0, $Error);
                }
                throw $Error;
            }
        } else {
            $Statement = $this->Database->prepare('UPDATE ender_documents SET revision = :next, payload = :payload
                WHERE document_key = :key AND revision = :expected');
            $Statement->bindValue(':key', $Key, PDO::PARAM_STR);
            $Statement->bindValue(':payload', $Json, PDO::PARAM_STR);
            $Statement->bindValue(':next', $ExpectedRevision + 1, PDO::PARAM_INT);
            $Statement->bindValue(':expected', $ExpectedRevision, PDO::PARAM_INT);
            $Statement->execute();
        }
        $Changed = $Statement->rowCount();
        $Statement->closeCursor();
        if ($Changed !== 1) { throw StorageConflictException::ForPublicMessage('ender.storage.document_write_conflict', 'The document has changed. Reload it and retry.', 'Document changed concurrently.'); }
        return $ExpectedRevision + 1;
    }

    protected function AssertConnection(): void
    {
        if ($this->Database->inTransaction()
            || $this->Driver === 'mysql' && !(bool)$this->Database->getAttribute(PDO::ATTR_AUTOCOMMIT)) {
            throw ExceptionMessages::Attach(
                new \LogicException('Document storage requires autocommit and no caller-owned transaction.'),
                'ender.storage.write_requires_independent_operation',
            );
        }
        if ($this->Database->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw ExceptionMessages::Attach(
                new \LogicException('Document storage requires PDO exception mode.'),
                'ender.storage.connection_policy_invalid',
            );
        }
    }
}
