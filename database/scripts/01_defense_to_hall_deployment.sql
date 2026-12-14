-- ---------------------------------------------------------------------------
-- RBIM: brgy_defense schema -> Barangay Happy Hallow hall deployment schema
-- ---------------------------------------------------------------------------
-- Run ONCE on a database that has the brgy_defense.sql structure (88 tables).
-- Every change is additive: new tables, new nullable columns, wider columns,
-- two new settings, and one spelling fix. Nothing is dropped and no resident,
-- household or log row is changed.
--
--   mysql -u root -p brgy_rbim < database/scripts/01_defense_to_hall_deployment.sql
--
-- database/brgy_hall_deployment.sql already includes these changes; this file
-- is for upgrading a database that was loaded from brgy_defense.sql.
-- MySQL commits each ALTER TABLE on its own, so back up the database first
-- and restore that backup if any statement fails.
-- ---------------------------------------------------------------------------

SET NAMES utf8mb4;

-- 1. Certificates: representative picked from residents, and the verifier a
--    transient must present (PDF: Certificate A-C "For transients ...").
ALTER TABLE `certificate`
  ADD COLUMN `representative_resident_id` int DEFAULT NULL,
  ADD COLUMN `verifier_resident_id` int DEFAULT NULL,
  ADD COLUMN `verifier_id_type` varchar(45) DEFAULT NULL,
  ADD COLUMN `verifier_id_number` varchar(45) DEFAULT NULL,
  ADD COLUMN `verifier_letter_presented` tinyint(1) NOT NULL DEFAULT '0',
  ADD KEY `certificate_representative` (`representative_resident_id`),
  ADD KEY `certificate_verifier` (`verifier_resident_id`);

-- 2. Supporting documents (used by the Solo Parent certificate).
CREATE TABLE IF NOT EXISTS `supporting_document` (
  `supporting_document_id` int NOT NULL AUTO_INCREMENT,
  `supporting_document_name` varchar(150) NOT NULL,
  PRIMARY KEY (`supporting_document_id`),
  UNIQUE KEY `uq_supporting_document_name` (`supporting_document_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

INSERT IGNORE INTO `supporting_document` (`supporting_document_id`, `supporting_document_name`) VALUES
(1, 'Death Certificate of Parents'),
(2, 'Last Will and Testament'),
(3, 'Affidavit of Guardianship'),
(4, 'Court Order'),
(5, 'Death Certificate of Spouse'),
(6, 'Solo Parent ID'),
(7, 'Birth Certificate of Child'),
(8, 'Affidavit of Solo Parent'),
(9, 'Declaration of Nullity or Annulment of Marriage'),
(10, 'Certificate of Detention of Spouse'),
(11, 'Medical Certificate of Incapacitated Spouse');

ALTER TABLE `certificate_solo_parent`
  ADD COLUMN `supporting_document_id` int DEFAULT NULL,
  ADD KEY `solo_parent_supporting_document` (`supporting_document_id`),
  ADD CONSTRAINT `solo_parent_supporting_document` FOREIGN KEY (`supporting_document_id`)
    REFERENCES `supporting_document` (`supporting_document_id`) ON DELETE RESTRICT ON UPDATE RESTRICT;

-- 3. Low Income assessment: applicant's dependents, family size and annual
--    income, compared with the threshold in Settings.
ALTER TABLE `low_income_certificate`
  ADD COLUMN `family_size` tinyint UNSIGNED DEFAULT NULL,
  ADD COLUMN `annual_income` decimal(12,2) DEFAULT NULL;

CREATE TABLE IF NOT EXISTS `low_income_certificate_dependent` (
  `low_income_certificate_dependent_id` int NOT NULL AUTO_INCREMENT,
  `low_income_certificate_id` int NOT NULL,
  `resident_id` int DEFAULT NULL,
  `dependent_name` varchar(100) NOT NULL,
  PRIMARY KEY (`low_income_certificate_dependent_id`),
  KEY `low_income_dependent_certificate` (`low_income_certificate_id`),
  KEY `low_income_dependent_resident` (`resident_id`),
  CONSTRAINT `low_income_dependent_certificate` FOREIGN KEY (`low_income_certificate_id`)
    REFERENCES `low_income_certificate` (`low_income_certificate_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `low_income_dependent_resident` FOREIGN KEY (`resident_id`)
    REFERENCES `resident` (`resident_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

INSERT IGNORE INTO `system_setting` (`setting_id`, `setting_key`, `setting_value`, `data_type`, `description`) VALUES
(17, 'low_income_family_size', '5', 'int', 'Family size the annual threshold is for'),
(18, 'low_income_annual_threshold', '351210', 'int', 'Annual income threshold for a family (pesos)');

-- 4. Migration: date a transient was promoted to migrant (PDF: Migration,
--    dashboard "Transient promoted to Migrant").
ALTER TABLE `migration`
  ADD COLUMN `promoted_to_migrant_on` date DEFAULT NULL;

-- 5. Dashboard: each user's hidden Resident/Household statistics sections
--    (PDF: Dashboard "Save each user's choice").
ALTER TABLE `user`
  ADD COLUMN `dashboard_hidden_sections` varchar(255) DEFAULT NULL;

-- 6. Household questionnaire lookups: same length and uniqueness as the
--    other "add your own" lookups.
ALTER TABLE `common_disease_cause_death_in_brgy`
  MODIFY `common_disease` varchar(60) NOT NULL,
  ADD UNIQUE KEY `uq_common_disease` (`common_disease`);
ALTER TABLE `primary_need_of_brgy`
  MODIFY `primary_need` varchar(60) NOT NULL,
  ADD UNIQUE KEY `uq_primary_need` (`primary_need`);

-- 7. PWD and NCSC RRN ID numbers are stored as text: the forms accept IDs
--    longer than INT can hold (same change as `php artisan rbim:prepare-database`).
ALTER TABLE `health` MODIFY `pwd_id_number` varchar(45) DEFAULT NULL;
ALTER TABLE `sociocivic` MODIFY `ncsc_rrn_id_number` varchar(45) DEFAULT NULL;

-- 8. PDF Database item: the barangay is spelled "Hallow".
UPDATE `barangay` SET `barangay_name` = 'Happy Hallow' WHERE `barangay_name` = 'Happy Hollow';
UPDATE `staging_psgc` SET `barangay` = 'Happy Hallow' WHERE `barangay` = 'Happy Hollow';

