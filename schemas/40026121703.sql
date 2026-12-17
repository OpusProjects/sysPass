-- The public links of accounts that were deleted. They stayed, listed nowhere, and the user who had
-- made one could not be deleted because of it. Now a link goes with its account.
--
-- It can be repeated.

DELIMITER $$

DELETE FROM `PublicLink`
WHERE `itemId` NOT IN (SELECT `id` FROM `Account`)$$
