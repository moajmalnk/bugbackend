-- AMC deadline batch renewal
-- Why: AMC projects stay Ongoing (bugs/updates continue). Deadline is the
-- agreement end date — not a delivery close. Do not mark completed/archived.
--
-- Known renewals (IST business dates):
--   Albedo*  → 2027-03-31 09:00:00
--   Darna*   → 2027-11-01 00:00:00
--
-- Also tags project_categories with AMC (idempotent) and forces status=active.

-- Ensure categories column can hold AMC alongside existing tags
SET @db := DATABASE();
SET @has_cats := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'projects' AND COLUMN_NAME = 'project_categories'
);
SET @sql := IF(
  @has_cats > 0,
  'ALTER TABLE `projects` MODIFY COLUMN `project_categories` VARCHAR(120) DEFAULT NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Helper expression notes:
-- FIND_IN_SET works on comma lists without spaces; we normalize spaces away for the check.

UPDATE `projects`
SET
  `deadline_date` = '2027-03-31 09:00:00',
  `status` = 'active',
  `project_categories` = CASE
    WHEN `project_categories` IS NULL OR TRIM(`project_categories`) = '' THEN 'AMC'
    WHEN CONCAT(',', UPPER(REPLACE(`project_categories`, ' ', '')), ',') LIKE '%,AMC,%'
      THEN `project_categories`
    ELSE CONCAT(TRIM(`project_categories`), ',AMC')
  END,
  `updated_at` = CURRENT_TIMESTAMP
WHERE `name` LIKE '%Albedo%'
  AND COALESCE(`status`, '') <> 'archived';

UPDATE `projects`
SET
  `deadline_date` = '2027-11-01 00:00:00',
  `status` = 'active',
  `project_categories` = CASE
    WHEN `project_categories` IS NULL OR TRIM(`project_categories`) = '' THEN 'AMC'
    WHEN CONCAT(',', UPPER(REPLACE(`project_categories`, ' ', '')), ',') LIKE '%,AMC,%'
      THEN `project_categories`
    ELSE CONCAT(TRIM(`project_categories`), ',AMC')
  END,
  `updated_at` = CURRENT_TIMESTAMP
WHERE `name` LIKE '%Darna%'
  AND COALESCE(`status`, '') <> 'archived';
