-- What a fresh installation already has and one that came from sysPass 3 did not: its tables hold
-- three bytes per character, so a name or a note with an emoji was refused. And what every one has
-- wrong: a user whose login is longer than 25 characters left nothing in the event log.
--
-- Every statement can be repeated, so a run that is interrupted starts again from the top.
--
-- `Plugin` and `PluginData` keep their character set: the one is tied to the other by the plugin's
-- name, which the database does not let change on either side, and neither holds text people write.
--
-- The unique keys of a fresh installation are not added: which of two equal names is the right one
-- is for an administrator to say.

DELIMITER $$

ALTER TABLE `Account`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `AccountFile`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `AccountHistory`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `AccountToFavorite`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `AccountToTag`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `AccountToUser`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `AccountToUserGroup`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `AuthToken`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `Category`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `Client`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `Config`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `CustomFieldData`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `CustomFieldDefinition`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `CustomFieldType`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `EventLog`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `ItemPreset`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `Notification`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `PublicLink`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `Tag`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `Track`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `User`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `UserGroup`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `UserPassRecover`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `UserProfile`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `UserToUserGroup`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci$$

ALTER TABLE `EventLog`
    MODIFY COLUMN `login` varchar(50) DEFAULT NULL$$
