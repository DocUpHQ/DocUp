-- SPDX-FileCopyrightText: 2026 The DocUp contributors
-- SPDX-License-Identifier: Apache-2.0
--
-- Take every privilege that changes a table's definition away from the
-- application's database user (SPEC 8.22.1, D2-03).
--
-- 🛑 Why. The MySQL image gives the application's user ALL on its schema,
-- and with ALL the append-only triggers in 10-audit-append-only.sql were a
-- formality: DROP TRIGGER, then UPDATE. ALTER TABLE ... DROP PARTITION,
-- TRUNCATE, or DROP TABLE removed history without a trigger ever firing.
-- After this file the application's user holds SELECT, INSERT, UPDATE and
-- DELETE on its schema and nothing that changes a definition. So:
--
--   * ALTER, DROP, TRUNCATE, RENAME and DROP TRIGGER on the audit tables fail
--     with MySQL's permission error (1142);
--   * UPDATE and DELETE on them still fail with 1142, from triggers the user
--     can no longer remove.
--
-- MySQL cannot subtract a table's privilege from a schema grant (see
-- 10-audit-append-only.sql), so the triggers carry UPDATE and DELETE and this
-- file makes them unremovable.
--
-- 🛑 What changes for an operator. The application's user can no longer run
-- migrations. `docup:install` runs before this file and is unaffected.
-- `docup:upgrade`, `migrate` and `docup:restore` now run as the database's
-- owner. Re-apply this file and 10-audit-append-only.sql after each of them;
-- both are safe to run twice. Partition maintenance and retention run as
-- docup_maintenance (10-audit-append-only.sql). `docup:doctor` fails while
-- the application's user still holds any of these privileges.
--
-- 🛑 Not applied to the test schema, and not by CI. The suite migrates,
-- re-lays out partitions and creates scratch tables as its own user.
-- tests/Feature/AuditPrincipalTest.php applies this file to a separate probe
-- account instead and proves the refusals as that account.
--
-- Plain statements only, with no DELIMITER, so the same file runs through the
-- mysql client and through PDO, the way the test applies it.
--
-- Run as root against the application's schema, after migrations:
--
--     mysql -u root -p docup < deploy/mysql/init/30-application-principal.sql
--
-- The account defaults to 'docup'@'%', the compose default. For another,
-- set it first:
--
--     SET @docup_app_user = 'name'; SET @docup_app_host = '%';

SET @docup_app_user := COALESCE(@docup_app_user, 'docup');
SET @docup_app_host := COALESCE(@docup_app_host, '%');

-- 🛑 Not before the schema exists. The MySQL image's entrypoint applies this
-- directory to an EMPTY schema on first initialisation, and `docup:install`
-- then migrates as the application's user. Revoking first would leave that
-- install unable to create a single table. So the revocation waits until the
-- audit log exists, which is also the first moment there is something to
-- protect.
SET @docup_migrated := (
    SELECT COUNT(*) FROM information_schema.TABLES
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_events'
);

-- `ON *` is the default schema, the one this file is run against, as in
-- 10-audit-append-only.sql. IF EXISTS and IGNORE UNKNOWN USER make a second
-- run, or a user who never held one of these, a warning rather than an error.
SET @docup_revoke := IF(
    @docup_migrated > 0,
    CONCAT(
        'REVOKE IF EXISTS CREATE, DROP, ALTER, INDEX, TRIGGER, REFERENCES, CREATE VIEW, ',
        'CREATE ROUTINE, ALTER ROUTINE, EVENT, LOCK TABLES, CREATE TEMPORARY TABLES, GRANT OPTION ',
        'ON * FROM ', QUOTE(@docup_app_user), '@', QUOTE(@docup_app_host), ' IGNORE UNKNOWN USER'
    ),
    'DO 0'
);

PREPARE docup_revoke FROM @docup_revoke;
EXECUTE docup_revoke;
DEALLOCATE PREPARE docup_revoke;

-- 🛑 RM-728: and on the escaped pattern. The MySQL image grants its user ALL
-- on the schema's name with `_` and `%` escaped, so for `docup_prod` the grant
-- row is `docup\_prod`, and `ON *` names the literal `docup_prod`: another row.
-- MySQL found nothing to revoke there, IF EXISTS made that a warning, and the
-- account kept every definition privilege. A name with neither character is
-- the same either way, and this is skipped.
SET @docup_schema_pattern := REPLACE(REPLACE(DATABASE(), '_', '\\_'), '%', '\\%');
SET @docup_revoke_pattern := IF(
    @docup_migrated > 0 AND @docup_schema_pattern <> DATABASE(),
    CONCAT(
        'REVOKE IF EXISTS CREATE, DROP, ALTER, INDEX, TRIGGER, REFERENCES, CREATE VIEW, ',
        'CREATE ROUTINE, ALTER ROUTINE, EVENT, LOCK TABLES, CREATE TEMPORARY TABLES, GRANT OPTION ',
        'ON `', REPLACE(@docup_schema_pattern, '`', '``'), '`.* FROM ',
        QUOTE(@docup_app_user), '@', QUOTE(@docup_app_host), ' IGNORE UNKNOWN USER'
    ),
    'DO 0'
);

PREPARE docup_revoke_pattern FROM @docup_revoke_pattern;
EXECUTE docup_revoke_pattern;
DEALLOCATE PREPARE docup_revoke_pattern;

-- 🛑 And proved, not assumed. Any schema grant that still reaches this schema
-- with a definition privilege, under any spelling, fails the file. A plain
-- statement cannot SIGNAL, so the failure is a query that cannot run, named
-- so the error says what is wrong.
SET @docup_still_defines := (
    SELECT COUNT(*) FROM information_schema.SCHEMA_PRIVILEGES
     WHERE GRANTEE = CONCAT(QUOTE(@docup_app_user), '@', QUOTE(@docup_app_host))
       AND DATABASE() LIKE TABLE_SCHEMA
       AND (PRIVILEGE_TYPE IN ('CREATE', 'DROP', 'ALTER', 'INDEX', 'TRIGGER', 'REFERENCES', 'CREATE VIEW',
                               'CREATE ROUTINE', 'ALTER ROUTINE', 'EVENT', 'LOCK TABLES', 'CREATE TEMPORARY TABLES')
            OR IS_GRANTABLE = 'YES')
);
SET @docup_verify := IF(
    @docup_migrated > 0 AND @docup_still_defines > 0,
    'SELECT 1 FROM `docup hardening failed: the application account still holds a definition privilege`',
    'DO 0'
);

PREPARE docup_verify FROM @docup_verify;
EXECUTE docup_verify;
DEALLOCATE PREPARE docup_verify;
