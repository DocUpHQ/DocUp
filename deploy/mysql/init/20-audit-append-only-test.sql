-- SPDX-FileCopyrightText: 2026 The DocUp contributors
-- SPDX-License-Identifier: Apache-2.0
--
-- The same append-only guards for the `docup_test` schema (SPEC 8.22.1).
--
-- 🛑 Development only. Mounted by compose.dev.yaml, never by compose.yaml, for
-- the same reason MailPit and phpMyAdmin are absent from production (§8.1.3):
-- a production installation has no test schema and must not carry setup that
-- assumes one.
--
-- It exists so that tests/Feature/AuditAppendOnlyTest.php can prove the
-- application connection is actually refused, rather than asserting that a
-- SQL file says it would be. A test that runs against an unhardened schema
-- would pass while proving nothing.
--
-- 🛑 Why this duplicates 10-audit-append-only.sql instead of reusing it: that
-- script is deliberately schema-agnostic and applies to whichever schema it is
-- run against, while the MySQL entrypoint runs every file in
-- docker-entrypoint-initdb.d against a SINGLE default schema
-- ($MYSQL_DATABASE). So 10-* hardens `docup` and this file is the only way to
-- reach `docup_test` during the same initialisation. CI does not use this file
-- at all — it runs 10-* against docup_test directly, which is why the
-- production script is the one under test.

GRANT SELECT, INSERT, CREATE, ALTER, DROP ON `docup_test`.`audit_events` TO 'docup_maintenance'@'%';
GRANT SELECT, DELETE ON `docup_test`.`audit_anchors` TO 'docup_maintenance'@'%';
-- The horizon top-up (REORGANIZE PARTITION) and SPEC 20.3's DROP PARTITION on
-- the decision log. The application has no ALTER or DROP
-- (30-application-principal.sql), so this account does that work too.
GRANT SELECT, INSERT, CREATE, ALTER, DROP ON `docup_test`.`access_decisions` TO 'docup_maintenance'@'%';

DELIMITER $$

DROP TRIGGER IF EXISTS `docup_test`.`audit_events_no_update`$$
CREATE TRIGGER `docup_test`.`audit_events_no_update` BEFORE UPDATE ON `docup_test`.`audit_events`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '42000' SET MYSQL_ERRNO = 1142, MESSAGE_TEXT = 'UPDATE denied: audit_events is append-only (SPEC 8.22.1)';
END$$

DROP TRIGGER IF EXISTS `docup_test`.`audit_events_no_delete`$$
CREATE TRIGGER `docup_test`.`audit_events_no_delete` BEFORE DELETE ON `docup_test`.`audit_events`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '42000' SET MYSQL_ERRNO = 1142, MESSAGE_TEXT = 'DELETE denied: audit_events is append-only; purge by DROP PARTITION (SPEC 20.3)';
END$$

DROP TRIGGER IF EXISTS `docup_test`.`audit_anchors_no_update`$$
CREATE TRIGGER `docup_test`.`audit_anchors_no_update` BEFORE UPDATE ON `docup_test`.`audit_anchors`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '42000' SET MYSQL_ERRNO = 1142, MESSAGE_TEXT = 'UPDATE denied: an anchor may never be re-signed (SPEC 8.22.1)';
END$$

DROP TRIGGER IF EXISTS `docup_test`.`audit_anchors_no_delete`$$
CREATE TRIGGER `docup_test`.`audit_anchors_no_delete` BEFORE DELETE ON `docup_test`.`audit_anchors`
FOR EACH ROW
BEGIN
    IF SUBSTRING_INDEX(SESSION_USER(), '@', 1) <> 'docup_maintenance' THEN
        SIGNAL SQLSTATE '42000' SET MYSQL_ERRNO = 1142, MESSAGE_TEXT = 'DELETE denied: only the maintenance principal may purge anchors (SPEC 8.22.1)';
    END IF;
END$$

-- The same function 10-audit-append-only.sql creates, and for its reason.
DROP FUNCTION IF EXISTS `docup_test`.`docup_audit_guards`$$
CREATE FUNCTION `docup_test`.`docup_audit_guards`() RETURNS TEXT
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
