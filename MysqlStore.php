<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Storage;

final class MysqlStore extends PdoStore
{
    public function __construct(\PDO $Database) { parent::__construct($Database, 'mysql'); }

    /** Run once during deployment with schema privileges, outside application transactions. */
    public function InitializeSchema(): void
    {
        $this->AssertConnection();
        $this->Database->exec('CREATE TABLE IF NOT EXISTS ender_documents (
            document_key VARBINARY(100) PRIMARY KEY NOT NULL,
            revision BIGINT NOT NULL,
            payload MEDIUMBLOB NOT NULL,
            CHECK (revision > 0)
        ) ENGINE=InnoDB');
    }
}
