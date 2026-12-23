-- SPDX-FileCopyrightText: 2026 The DocUp contributors
-- SPDX-License-Identifier: Apache-2.0
--
-- Make the audit log append-only to the application, and create the separate
-- maintenance principal (SPEC 8.22.1).
--
-- 🛑 Run this as a database ADMINISTRATOR, not as the application user. The
-- application cannot apply it, and that is not an oversight in the setup — it
-- is inherent. Both available mechanisms need privileges the application must
-- never hold:
--
--   * a table-level REVOKE needs a table-level GRANT to subtract from, and
--     MySQL 8's partial_revokes works at SCHEMA level, so "ALL on docup.* except
--     UPDATE on audit_events" cannot be expressed:
--         ERROR 1147: There is no such grant defined for user 'docup'
--                     on host '%' on table 'audit_events'
--
--   * CREATE TRIGGER requires SUPER while binary logging is enabled:
--         ERROR 1419: You do not have the SUPER privilege and binary logging
--                     is enabled
--
-- So an audit log that the application genuinely cannot rewrite requires a
-- privileged bootstrap. `docup:doctor` verifies the result and FAILS when it is
-- absent, so an installation that skipped this step is told so rather than
-- quietly keeping a forgeable log.
--
-- 🛑 A new stack is NOT hardened by itself. This file is mounted at
-- /opt/docup/mysql, and deploy/mysql/entrypoint/10-apply-hardening.sh runs it
-- at first initialisation, while the schema is still empty, so the triggers
-- and the grants on audit tables cannot be created then: that wrapper says
-- why at length. Run it once more after migrating, against the schema, as
-- README step 5 and the install guide do:
--
--     docker compose exec -T db sh -c 'mysql -u root -p"$MYSQL_ROOT_PASSWORD" docup' \
--         < deploy/mysql/init/10-audit-append-only.sql
--
-- `docup:doctor` fails until it has run. Idempotent: safe to run again.
--
-- 🛑 Deliberately UNQUALIFIED: it applies to whichever schema it is run
-- against, so the same file serves production, the development stack and CI.
-- An earlier version hardcoded `docup` and broke in CI, where the tables live
-- in `docup_test` — a script that names its own schema cannot be the script
-- that proves the configuration operators actually run.
--
-- So name the schema when you run it, as the command above does (`docup`,
-- or `DB_DATABASE` if you changed it). Without one, MySQL stops at the first
-- GRANT with "No database selected" (RM-778, B43-9).

-- ---------------------------------------------------------------------------
-- The maintenance principal (SPEC 8.22.1)
-- ---------------------------------------------------------------------------
-- Partition management and retention purging only. Its credentials belong in
-- the scheduled maintenance job, NOT in the application container.
--
-- 🛑 Change this password. It is here so a fresh development stack works, and
-- it is the only credential in this file for that reason. As root:
--
--     ALTER USER 'docup_maintenance'@'%' IDENTIFIED BY '<new password>';
--
-- then give the same value to the scheduler as DB_MAINTENANCE_PASSWORD
-- (compose.yaml says where it may and may not live). The scheduler runs
-- partition work and the audit log's retention as this account.
CREATE USER IF NOT EXISTS 'docup_maintenance'@'%' IDENTIFIED BY 'docup-maintenance';

-- ALTER, CREATE and INSERT are what MySQL requires for ALTER TABLE … ADD
-- PARTITION; DROP is for retention by DROP PARTITION.
GRANT SELECT, INSERT, CREATE, ALTER, DROP ON `audit_events` TO 'docup_maintenance'@'%';
GRANT SELECT, DELETE ON `audit_anchors` TO 'docup_maintenance'@'%';
-- The horizon top-up (REORGANIZE PARTITION) and SPEC 20.3's DROP PARTITION on
-- the decision log. The application has no ALTER or DROP
-- (30-application-principal.sql), so this account does that work too.
GRANT SELECT, INSERT, CREATE, ALTER, DROP ON `access_decisions` TO 'docup_maintenance'@'%';

-- ---------------------------------------------------------------------------
-- Append-only enforcement
-- ---------------------------------------------------------------------------
-- What this covers: UPDATE and DELETE, which is how a log gets quietly
-- rewritten. On its own it does not stop DROP TABLE, TRUNCATE or ALTER, and
-- whoever can drop a trigger can remove the protection.
-- 30-application-principal.sql closes that half (D2-03). It takes
-- CREATE, DROP, ALTER, INDEX and TRIGGER away from the application's user, so
-- the application cannot remove these triggers or touch the tables' definitions.
-- Apply the two together.
--
-- 🛑 The triggers raise MySQL's own permission error (1142, SQLSTATE 42000),
-- because that is what the refusal is: the grant the privilege system cannot
-- express (see the top of this file), enforced one row at a time. A
-- statement that matches no row changes nothing and is not refused.
--
-- Retention is unaffected: SPEC 20.3 purges events by DROP PARTITION, which is
-- not a DELETE and never reaches a row trigger. It runs as the maintenance
-- principal below, the only account that may.

DELIMITER $$

DROP TRIGGER IF EXISTS `audit_events_no_update`$$
CREATE TRIGGER `audit_events_no_update` BEFORE UPDATE ON `audit_events`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '42000' SET MYSQL_ERRNO = 1142, MESSAGE_TEXT = 'UPDATE denied: audit_events is append-only (SPEC 8.22.1)';
END$$

DROP TRIGGER IF EXISTS `audit_events_no_delete`$$
CREATE TRIGGER `audit_events_no_delete` BEFORE DELETE ON `audit_events`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '42000' SET MYSQL_ERRNO = 1142, MESSAGE_TEXT = 'DELETE denied: audit_events is append-only; purge by DROP PARTITION (SPEC 20.3)';
END$$

DROP TRIGGER IF EXISTS `audit_anchors_no_update`$$
CREATE TRIGGER `audit_anchors_no_update` BEFORE UPDATE ON `audit_anchors`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '42000' SET MYSQL_ERRNO = 1142, MESSAGE_TEXT = 'UPDATE denied: an anchor may never be re-signed (SPEC 8.22.1)';
END$$

-- Anchors ARE purged by row under SPEC 20.3, so the maintenance principal is
-- allowed through. SESSION_USER() is the account that connected, unlike
-- CURRENT_USER() which would be the trigger's definer and make this vacuous.
DROP TRIGGER IF EXISTS `audit_anchors_no_delete`$$
CREATE TRIGGER `audit_anchors_no_delete` BEFORE DELETE ON `audit_anchors`
FOR EACH ROW
BEGIN
    IF SUBSTRING_INDEX(SESSION_USER(), '@', 1) <> 'docup_maintenance' THEN
        SIGNAL SQLSTATE '42000' SET MYSQL_ERRNO = 1142, MESSAGE_TEXT = 'DELETE denied: only the maintenance principal may purge anchors (SPEC 8.22.1)';
    END IF;
END$$

-- 🛑 How the application learns that the triggers above exist (RM-282).
-- MySQL shows a trigger only to an account holding the TRIGGER privilege, and
-- 30-application-principal.sql takes that away. So on a correctly hardened
-- installation `docup:doctor` looked, saw nothing, and said the log was
-- unprotected. This function runs as its definer, who can see them, and
-- answers with their names alone. It changes nothing and takes no argument.
DROP FUNCTION IF EXISTS `docup_audit_guards`$$
CREATE FUNCTION `docup_audit_guards`() RETURNS TEXT
READS SQL DATA
SQL SECURITY DEFINER
BEGIN
    RETURN (
        SELECT GROUP_CONCAT(EVENT_OBJECT_TABLE, ':', EVENT_MANIPULATION)
          FROM information_schema.TRIGGERS
         WHERE TRIGGER_SCHEMA = DATABASE()
           AND EVENT_OBJECT_TABLE IN ('audit_events', 'audit_anchors')
    );
END$$

DELIMITER ;

FLUSH PRIVILEGES;
