<?php

declare(strict_types=1);

/**
 * Migrationsklasse für BX Modified Ticker.
 * Erweitert die zentrale BxModuleMigration Basisklasse.
 */

require_once DIR_FS_ADMIN . 'includes/classes/BX/Github/BxModuleMigration.php';

final class BxModifiedTickerMigrations extends BxModuleMigration
{
    public const SCHEMA_VERSION = '1.3.0';
    public const STORED_SCHEMA_KEY = 'MODULE_BX_MODIFIED_TICKER_SCHEMA_VERSION';
    private const FAILURE_CACHE_SECONDS = 300;
    private const MIGRATION_LOCK_SECONDS = 10;

    public static function migratePending(): void
    {
        if (!self::shouldAttemptMigration()) {
            $failure = self::readFailure();
            if ($failure !== null) {
                throw new RuntimeException(
                    'Die letzte Migration ist fehlgeschlagen. Wiederholung frühestens in '
                    . max(0, self::FAILURE_CACHE_SECONDS - (time() - (int) $failure['time']))
                    . ' Sekunden: ' . (string) $failure['error']
                );
            }
            return;
        }

        if (!self::acquireMigrationLock()) {
            throw new RuntimeException(
                'Datenbankmigration konnte nicht gestartet werden: Migrationssperre ist belegt.'
            );
        }
        try {
            self::migratePendingUnlocked();
            self::removeFailureMarker();
        } catch (Throwable $exception) {
            try {
                self::recordFailure($exception);
            } catch (Throwable $cacheException) {
                throw new RuntimeException(
                    'Migration fehlgeschlagen: ' . $exception->getMessage()
                    . ' Zusätzlich konnte der Fehler-Cache nicht aktualisiert werden: '
                    . $cacheException->getMessage(),
                    0,
                    $exception
                );
            }
            throw $exception;
        } finally {
            self::releaseMigrationLock();
        }
    }

    private static function migratePendingUnlocked(): void
    {
        $storedVersion = self::readStoredSchemaVersion();
        if (version_compare($storedVersion, self::SCHEMA_VERSION, '>=')) {
            return;
        }

        self::migrate($storedVersion, self::SCHEMA_VERSION);
        self::writeStoredSchemaVersion(self::SCHEMA_VERSION);
    }

    public static function migrate(string $fromVersion, string $toVersion): void
    {
        self::migrateTo130($fromVersion, $toVersion);
    }

    private static function migrateTo130(string $fromVersion, string $toVersion): void
    {
        if (!self::crossesVersion($fromVersion, $toVersion, '1.3.0')) {
            return;
        }

        // Migration 1.3.0: Admin-Access Spalte für bx_modified_ticker
        // (wird bereits in install() angelegt, aber für Updates sicherstellen)
        self::ensureAdminAccessColumn();

        // Tabellen: Falls Spalten fehlen (Upgrade von < 1.3.0)
        if (!self::columnExists('bx_ticker_items', 'bx_ticker_link_target')) {
            $result = xtc_db_query(
                "ALTER TABLE " . self::quoteIdentifier('bx_ticker_items')
                . " ADD COLUMN bx_ticker_link_target varchar(10) NOT NULL DEFAULT '_self' AFTER bx_ticker_link"
            );
            if ($result === false) {
                throw new RuntimeException(
                    'Migration 1.3.0: Spalte bx_ticker_link_target konnte nicht angelegt werden.'
                );
            }
        }

    }

    private static function ensureAdminAccessColumn(): void
    {
        if (self::columnExists(TABLE_ADMIN_ACCESS, 'bx_modified_ticker')) {
            return;
        }

        $result = xtc_db_query(
            'ALTER TABLE ' . self::quoteIdentifier(TABLE_ADMIN_ACCESS)
            . ' ADD COLUMN `bx_modified_ticker` INTEGER(1) NOT NULL DEFAULT 1'
        );

        if ($result === false) {
            throw new RuntimeException(
                'Migration 1.3.0: Admin-Access-Spalte bx_modified_ticker konnte nicht angelegt werden.'
            );
        }
    }

    private static function readStoredSchemaVersion(): string
    {
        $query = xtc_db_query(
            "SELECT configuration_value
             FROM " . TABLE_CONFIGURATION . "
             WHERE configuration_key = '" . xtc_db_input(self::STORED_SCHEMA_KEY) . "'
             LIMIT 1"
        );
        if (!$query || xtc_db_num_rows($query) < 1) {
            return '0.0.0';
        }
        $row = xtc_db_fetch_array($query);
        $version = trim((string) ($row['configuration_value'] ?? ''));
        return $version !== '' ? $version : '0.0.0';
    }

    private static function writeStoredSchemaVersion(string $version): void
    {
        $query = xtc_db_query(
            "SELECT configuration_id
             FROM " . TABLE_CONFIGURATION . "
             WHERE configuration_key = '" . xtc_db_input(self::STORED_SCHEMA_KEY) . "'
             LIMIT 1"
        );

        if ($query && xtc_db_num_rows($query) > 0) {
            $result = xtc_db_query(
                "UPDATE " . TABLE_CONFIGURATION . "
                 SET configuration_value = '" . xtc_db_input($version) . "',
                     last_modified = NOW()
                 WHERE configuration_key = '" . xtc_db_input(self::STORED_SCHEMA_KEY) . "'"
            );
            if ($result === false) {
                throw new RuntimeException('Der gespeicherte Schemaschritt konnte nicht aktualisiert werden.');
            }
            return;
        }

        $groupId = self::findConfigurationGroupId();
        $sortOrder = self::nextConfigurationSortOrder($groupId);
        $result = xtc_db_query(
            "INSERT INTO " . TABLE_CONFIGURATION . "
             (configuration_key, configuration_value, configuration_group_id, sort_order, date_added)
             VALUES (
                '" . xtc_db_input(self::STORED_SCHEMA_KEY) . "',
                '" . xtc_db_input($version) . "',
                " . $groupId . ",
                " . $sortOrder . ",
                NOW()
             )"
        );
        if ($result === false) {
            throw new RuntimeException('Der gespeicherte Schemaschritt konnte nicht angelegt werden.');
        }
    }

    private static function findConfigurationGroupId(): int
    {
        foreach (array(
            'MODULE_BX_MODIFIED_TICKER_CONFIG_GROUP_ID',
            'MODULE_BX_MODIFIED_TICKER_STATUS',
        ) as $key) {
            $query = xtc_db_query(
                "SELECT configuration_value, configuration_group_id
                 FROM " . TABLE_CONFIGURATION . "
                 WHERE configuration_key = '" . xtc_db_input($key) . "'
                 LIMIT 1"
            );
            if (!$query || xtc_db_num_rows($query) < 1) {
                continue;
            }
            $row = xtc_db_fetch_array($query);
            $value = $key === 'MODULE_BX_MODIFIED_TICKER_CONFIG_GROUP_ID'
                ? ($row['configuration_value'] ?? '')
                : ($row['configuration_group_id'] ?? '');
            if ((int) $value > 0) {
                return (int) $value;
            }
        }

        throw new RuntimeException('Die Modul-Konfigurationsgruppe konnte nicht ermittelt werden.');
    }

    private static function acquireMigrationLock(): bool
    {
        $query = xtc_db_query(
            "SELECT GET_LOCK('bx_modified_ticker_migration', "
            . self::MIGRATION_LOCK_SECONDS . ") AS acquired"
        );
        $row = $query ? xtc_db_fetch_array($query) : array();
        return (int) ($row['acquired'] ?? 0) === 1;
    }

    private static function releaseMigrationLock(): void
    {
        xtc_db_query("SELECT RELEASE_LOCK('bx_modified_ticker_migration')");
    }

    private static function shouldAttemptMigration(): bool
    {
        $path = self::failureMarkerPath();
        if (!is_file($path)) {
            return true;
        }
        $modifiedAt = filemtime($path);
        if ($modifiedAt === false) {
            throw new RuntimeException(
                'Der Änderungszeitpunkt des Migrations-Fehler-Caches konnte nicht gelesen werden.'
            );
        }
        return time() - $modifiedAt >= self::FAILURE_CACHE_SECONDS;
    }

    private static function recordFailure(Throwable $exception): void
    {
        $path = self::failureMarkerPath();
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException(
                'Das Fehlerverzeichnis für die Datenbankmigration konnte nicht angelegt werden: '
                . $directory
            );
        }
        $htaccess = $directory . '/.htaccess';
        if (!is_file($htaccess)) {
            $written = file_put_contents(
                $htaccess,
                "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
                LOCK_EX
            );
            if ($written === false) {
                throw new RuntimeException(
                    'Die Zugriffsregel für das Migrations-Fehlerverzeichnis konnte nicht geschrieben werden.'
                );
            }
        }
        $encoded = json_encode([
            'time' => time(),
            'error' => $exception->getMessage(),
        ], JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            throw new RuntimeException(
                'Der Migrationsfehler konnte nicht in JSON kodiert werden.'
            );
        }
        $written = file_put_contents($path, $encoded, LOCK_EX);
        if ($written === false) {
            throw new RuntimeException(
                'Der Migrationsfehler konnte nicht im Fehler-Cache gespeichert werden.'
            );
        }
    }

    private static function removeFailureMarker(): void
    {
        $path = self::failureMarkerPath();
        if (is_file($path)) {
            $removed = unlink($path);
            if (!$removed) {
                throw new RuntimeException(
                    'Der veraltete Migrations-Fehler-Cache konnte nicht entfernt werden.'
                );
            }
        }
    }

    private static function readFailure(): ?array
    {
        $path = self::failureMarkerPath();
        if (!is_file($path)) {
            return null;
        }
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Der Migrations-Fehler-Cache konnte nicht gelesen werden.');
        }
        $data = json_decode($contents, true);
        if (
            !is_array($data)
            || !isset($data['time'], $data['error'])
        ) {
            throw new RuntimeException('Der Migrations-Fehler-Cache ist ungültig.');
        }
        return [
            'time' => (int) $data['time'],
            'error' => (string) $data['error'],
        ];
    }

    private static function failureMarkerPath(): string
    {
        return rtrim(DIR_FS_CATALOG, '/\\')
            . '/cache/bx_github_updater/bx-modified-ticker/migration-error.json';
    }
}