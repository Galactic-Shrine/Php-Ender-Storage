<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Storage;

final class SqliteStore extends PdoStore
{
    public function __construct(\PDO $Database) { parent::__construct($Database, 'sqlite'); }

    public function InitializeSchema(): void
    {
        $this->AssertConnection();
        $this->Database->exec('CREATE TABLE IF NOT EXISTS ender_documents (
            document_key TEXT PRIMARY KEY COLLATE BINARY NOT NULL,
            revision INTEGER NOT NULL CHECK (revision > 0),
            payload TEXT NOT NULL
        )');
    }
}
