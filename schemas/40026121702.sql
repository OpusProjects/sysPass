-- Deleting a custom field takes its values with it, as on a fresh installation. One that came from
-- sysPass 3 refused to delete a field any item had a value for.
--
-- The key gets a new name because neither MariaDB nor MySQL replaces one under the same name in a
-- single statement, and two could leave the table without it. It has a file of its own for the same
-- reason: it applies whole or not at all, and cannot be repeated.

DELIMITER $$

ALTER TABLE `CustomFieldData`
    ADD CONSTRAINT `fk_CustomFieldData_definitionId_01` FOREIGN KEY (`definitionId`) REFERENCES `CustomFieldDefinition` (`id`) ON DELETE CASCADE,
    DROP FOREIGN KEY `fk_CustomFieldData_definitionId`$$
