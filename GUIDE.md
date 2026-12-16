# Ender Storage — alpha.11

Optional Composer package: `ender/storage`. Namespace: `GalacticShrine\Ender\Storage\`.
PHP 8.4+, no Symfony/Twig dependency. Install only the driver you use.

| Backend | Class | Requirement | Deployment |
| --- | --- | --- | --- |
| JSON | `JsonStore` | PHP JSON | Private local directory, single host |
| YAML | `YamlStore` | `ext-yaml` | Private local directory, single host |
| SQLite | `SqliteStore` | `ext-pdo_sqlite` | Private local database, single host |
| MySQL | `MysqlStore` | `ext-pdo_mysql`, MySQL 8+ / InnoDB | Shared database; multiple application hosts |

All implement `VersionedStoreInterface`:

```php
use GalacticShrine\Ender\Storage\JsonStore;

$Store = new JsonStore($ProjectRoot . '/var/state'); // Directory must already exist.
$Snapshot = $Store->Load('app.preferences');
$Revision = $Store->Save('app.preferences', $Snapshot['revision'], ['locale' => 'fr']);
```

A missing key reads as `['revision' => 0, 'data' => []]`. Save uses atomic compare-and-swap; a stale revision throws `Exception\StorageConflictException`. Saving `[]` empties the document while advancing its revision. There is deliberately no physical delete API, so old revisions cannot recreate a removed document.

Keys are case-sensitive ASCII identifiers, 1–100 characters, containing letters, numbers, dots, underscores and hyphens. Data is nested PHP arrays containing strings, integers, finite floats, booleans and null. Objects/resources and recursive or excessively deep structures are rejected. Limits: depth 32, bounded validation budget and maximum encoded JSON payload 512 KiB; file envelopes up to 2 MiB. Corrupted data fails instead of becoming empty defaults.

For PDO backends, explicitly call `InitializeSchema()` during deployment with schema privileges. Runtime connections need only SELECT/INSERT/UPDATE on `ender_documents`. Use a dedicated connection with autocommit and no active caller transaction; error mode is set to exceptions. MySQL stores keys and payloads as binary data to avoid collation/type coercion. SQLite sets a 5-second busy timeout.

JSON/YAML coordinate readers and writers with a sidecar lock and replace files atomically in the same directory. File names are SHA-256 hashes of keys, avoiding Windows name/case collisions. Do not delete lock files while any process may access the store. Use a trusted private directory with appropriate NTFS ACLs / Unix permissions, on a local filesystem.

YAML uses a data-only emitter with explicit float tags, and the native parser from ext-yaml. Automatic PHP object, binary and timestamp decoding must be disabled (`yaml.decode_php=0`, `yaml.decode_binary=0`, `yaml.decode_timestamp=0`). Multiple documents and type-changing writes are rejected. The store does not execute PHP from stored data.

This is structured state/configuration storage, not an ORM, message queue, session expiry system or atomic counter API. Multi-document transactions, query/filter APIs, encryption, access control and automatic migrations are outside this alpha. The host owns credentials, TLS, permissions and backups.

Optional integrations: `ender/storage-config` and `ender/odyssey-storage`. Existing specialized session/messenger/rate-limiter backends remain available. See workspace `../Php-Ender-Documentation/STORAGE.md` and `../Php-Ender-Documentation/MIGRATION-ALPHA11.md`.
