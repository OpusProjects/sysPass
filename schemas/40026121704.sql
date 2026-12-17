-- The hash that tells one item preset from another, with its parts kept apart. Together, the ones of
-- different users, groups or profiles could be the same, and the second was refused as a duplicate.
--
-- It can be repeated.

DELIMITER $$

UPDATE `ItemPreset`
SET `hash` = SHA1(
    CONCAT_WS(
        '|',
        IFNULL(`type`, ''),
        IFNULL(`userId`, 0),
        IFNULL(`userGroupId`, 0),
        IFNULL(`userProfileId`, 0),
        IFNULL(`priority`, 0)
    )
)$$
