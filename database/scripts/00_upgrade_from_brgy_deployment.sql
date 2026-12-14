-- ============================================================================
-- 00_upgrade_from_brgy_deployment.sql
--
-- Moves the barangay's records from the OLD system (database/brgy_deployment.sql
-- schema, 79 tables) into the NEW schema (database/brgy_hall_deployment.sql).
--
-- How it is used (see docs/DEPLOYMENT_LOCAL.md, "Upgrade the hall's data"):
--   1. Export the hall's live database first and keep that file safe.
--   2. Import that export into a database named `brgy_old` (source, read only here).
--   3. Create the new database and import database/brgy_hall_deployment.sql.
--   4. Run this script against the NEW database:
--        mysql -u root -p brgy_rbim < database/scripts/00_upgrade_from_brgy_deployment.sql
--
-- What it does:
--   * Pre-flight: stops with a clear message, before changing anything, if a
--     record cannot be carried over (e.g. a household without a head).
--   * Prints warnings for values that are carried over but cannot be matched
--     to the new lookup lists (they become blank, nothing else is lost).
--   * Inside ONE transaction: replaces every table that exists in both
--     schemas with the rows from `brgy_old` (records, logs, users, lookups),
--     converting columns that changed shape. Tables that only exist in the new
--     schema (PSGC places, suffix, supporting documents, ...) are kept.
--   * system_setting is merged: the hall's values win, new settings are kept.
--
-- Nothing in `brgy_old` is modified. If any statement fails the transaction is
-- rolled back and the new database keeps the contents of the dump.
-- ============================================================================

SET NAMES utf8mb4;
SET @OLD_FK = @@FOREIGN_KEY_CHECKS;
SET @OLD_SQL_MODE = @@SQL_MODE;
-- Strict mode: values that do not fit fail loudly instead of being cut short.
-- (Partial birth dates such as 1930-00-00, which the records use for unknown
-- month/day, stay allowed.)
SET SQL_MODE = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

DROP PROCEDURE IF EXISTS rbim_upgrade_assert;
DELIMITER //
CREATE PROCEDURE rbim_upgrade_assert(IN problem_count INT, IN message VARCHAR(255))
BEGIN
    IF problem_count > 0 THEN
        SET @rbim_msg = CONCAT('UPGRADE STOPPED: ', problem_count, ' ', message);
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = @rbim_msg;
    END IF;
END //
DELIMITER ;

-- ----------------------------------------------------------------------------
-- 1. Pre-flight checks (nothing has been changed yet)
-- ----------------------------------------------------------------------------
SELECT 'Checking the old database...' AS step;

SELECT COUNT(*) INTO @n FROM information_schema.tables WHERE table_schema = 'brgy_old' AND table_name IN ('resident', 'household', 'user');
CALL rbim_upgrade_assert(3 - @n, 'required table(s) missing: import the hall export into a database named brgy_old first.');

SELECT COUNT(*) INTO @n FROM information_schema.columns WHERE table_schema = 'brgy_old' AND table_name = 'resident' AND column_name = 'suffix';
CALL rbim_upgrade_assert(1 - @n, 'old-schema column resident.suffix not found: brgy_old is not a brgy_deployment-era database.');

SELECT COUNT(*) INTO @n FROM brgy_old.household WHERE head_resident_id IS NULL;
CALL rbim_upgrade_assert(@n, 'household(s) have no head of household. Assign heads in the old system, export again, and retry.');

SELECT COUNT(*) INTO @n FROM brgy_old.certificate WHERE CHAR_LENGTH(purpose_of_request) > 100;
CALL rbim_upgrade_assert(@n, 'certificate purpose(s) are longer than 100 characters.');

SELECT COUNT(*) INTO @n FROM brgy_old.certificate WHERE type_of_certificate_id = 8 AND (CHAR_LENGTH(place_of_death) > 60 OR CHAR_LENGTH(cause_of_death) > 60);
CALL rbim_upgrade_assert(@n, 'death certificate place/cause value(s) are longer than 60 characters.');

SELECT COUNT(*) INTO @n FROM brgy_old.certificate WHERE type_of_certificate_id = 8 AND (date_of_death IS NULL OR place_of_death IS NULL OR cause_of_death IS NULL);
CALL rbim_upgrade_assert(@n, 'death certificate(s) are missing the date, place or cause of death.');

SELECT COUNT(*) INTO @n FROM (SELECT birth_attendant FROM brgy_old.birth_attendant GROUP BY birth_attendant HAVING COUNT(*) > 1) d;
CALL rbim_upgrade_assert(@n, 'duplicate value(s) in birth_attendant.birth_attendant; the new system requires them to be unique. Merge them in the old system first.');
SELECT COUNT(*) INTO @n FROM (SELECT breed FROM brgy_old.breed GROUP BY breed HAVING COUNT(*) > 1) d;
CALL rbim_upgrade_assert(@n, 'duplicate value(s) in breed.breed; the new system requires them to be unique. Merge them in the old system first.');
SELECT COUNT(*) INTO @n FROM (SELECT common_disease FROM brgy_old.common_disease_cause_death_in_brgy GROUP BY common_disease HAVING COUNT(*) > 1) d;
CALL rbim_upgrade_assert(@n, 'duplicate value(s) in common_disease_cause_death_in_brgy.common_disease; the new system requires them to be unique. Merge them in the old system first.');
SELECT COUNT(*) INTO @n FROM (SELECT disability FROM brgy_old.disability GROUP BY disability HAVING COUNT(*) > 1) d;
CALL rbim_upgrade_assert(@n, 'duplicate value(s) in disability.disability; the new system requires them to be unique. Merge them in the old system first.');
SELECT COUNT(*) INTO @n FROM (SELECT immunization FROM brgy_old.immunization GROUP BY immunization HAVING COUNT(*) > 1) d;
CALL rbim_upgrade_assert(@n, 'duplicate value(s) in immunization.immunization; the new system requires them to be unique. Merge them in the old system first.');
SELECT COUNT(*) INTO @n FROM (SELECT place_of_delivery FROM brgy_old.place_of_delivery GROUP BY place_of_delivery HAVING COUNT(*) > 1) d;
CALL rbim_upgrade_assert(@n, 'duplicate value(s) in place_of_delivery.place_of_delivery; the new system requires them to be unique. Merge them in the old system first.');
SELECT COUNT(*) INTO @n FROM (SELECT primary_need FROM brgy_old.primary_need_of_brgy GROUP BY primary_need HAVING COUNT(*) > 1) d;
CALL rbim_upgrade_assert(@n, 'duplicate value(s) in primary_need_of_brgy.primary_need; the new system requires them to be unique. Merge them in the old system first.');
SELECT COUNT(*) INTO @n FROM (SELECT skill_type FROM brgy_old.skill_type GROUP BY skill_type HAVING COUNT(*) > 1) d;
CALL rbim_upgrade_assert(@n, 'duplicate value(s) in skill_type.skill_type; the new system requires them to be unique. Merge them in the old system first.');

SELECT COUNT(*) INTO @n FROM brgy_old.certificate
WHERE NOT EXISTS (SELECT 1 FROM brgy_old.barangay_personnel bp WHERE bp.position_id = 5);
CALL rbim_upgrade_assert(@n, 'certificate(s) exist but no Punong Barangay is registered in Barangay Personnel.');

SELECT COUNT(*) INTO @n FROM brgy_old.intend_to_stay_5yrs_from_now i
WHERE (SELECT MIN(b.barangay_id) FROM barangay b WHERE b.municipality_city_id = (SELECT MIN(m.municipality_city_id) FROM municipality_city m WHERE m.province_id = (SELECT MIN(p.province_id) FROM province p WHERE p.province_name = TRIM(i.intend_to_stay_province)) AND (m.municipality_city_name = TRIM(i.intend_to_stay_municipality) OR m.municipality_city_name = CONCAT('City of ', TRIM(i.intend_to_stay_municipality)) OR m.municipality_city_name = CONCAT('City of ', TRIM(REPLACE(TRIM(i.intend_to_stay_municipality), ' City', ''))))) AND (b.barangay_name = TRIM(i.intend_to_stay_brgy) OR b.barangay_name = TRIM(REPLACE(TRIM(i.intend_to_stay_brgy), 'Barangay ', '')))) IS NULL;
CALL rbim_upgrade_assert(@n, 'intend-to-stay answer(s) name a barangay that is not in the PSGC list. Fix the spelling in the old system first.');

-- ----------------------------------------------------------------------------
-- 2. Warnings: carried over, but these values have no match and become blank
-- ----------------------------------------------------------------------------
SELECT 'WARNING: birthplace not found in PSGC list (saved blank)' AS warning, r.resident_id, r.birth_country, r.birth_province, r.birth_city_municipality
FROM brgy_old.resident r
WHERE (NULLIF(TRIM(r.birth_country), '') IS NOT NULL AND (SELECT MIN(c.country_id) FROM country c WHERE c.country_name = TRIM(r.birth_country)) IS NULL)
   OR (NULLIF(TRIM(r.birth_province), '') IS NOT NULL AND (SELECT MIN(p.province_id) FROM province p WHERE p.country_id = (SELECT MIN(c.country_id) FROM country c WHERE c.country_name = TRIM(r.birth_country)) AND p.province_name = TRIM(r.birth_province)) IS NULL)
   OR (NULLIF(TRIM(r.birth_city_municipality), '') IS NOT NULL AND (SELECT MIN(m.municipality_city_id) FROM municipality_city m WHERE m.province_id = (SELECT MIN(p.province_id) FROM province p WHERE p.country_id = (SELECT MIN(c.country_id) FROM country c WHERE c.country_name = TRIM(r.birth_country)) AND p.province_name = TRIM(r.birth_province)) AND (m.municipality_city_name = TRIM(r.birth_city_municipality) OR m.municipality_city_name = CONCAT('City of ', TRIM(r.birth_city_municipality)) OR m.municipality_city_name = CONCAT('City of ', TRIM(REPLACE(TRIM(r.birth_city_municipality), ' City', ''))))) IS NULL);

SELECT 'WARNING: school place not found in PSGC list (saved blank)' AS warning, e.education_id, e.resident_id, e.place_of_school_brgy, e.place_of_school_city_municipality
FROM brgy_old.education e
WHERE NULLIF(TRIM(e.place_of_school_brgy), '') IS NOT NULL
  AND (SELECT MIN(b.barangay_id) FROM barangay b WHERE b.municipality_city_id = (SELECT MIN(m.municipality_city_id) FROM municipality_city m WHERE m.municipality_city_name = TRIM(e.place_of_school_city_municipality) OR m.municipality_city_name = CONCAT('City of ', TRIM(REPLACE(TRIM(e.place_of_school_city_municipality), ' City', '')))) AND (b.barangay_name = TRIM(e.place_of_school_brgy) OR b.barangay_name = TRIM(REPLACE(TRIM(e.place_of_school_brgy), 'Barangay ', '')))) IS NULL;

SELECT 'NOTE: stated civil status on old certificates is not kept; the new system prints the resident''s own record' AS note, COUNT(*) AS certificates
FROM brgy_old.certificate WHERE NULLIF(TRIM(stated_civil_status), '') IS NOT NULL;

-- ----------------------------------------------------------------------------
-- 3. Copy (one transaction)
-- ----------------------------------------------------------------------------
SELECT 'Copying records...' AS step;
SET FOREIGN_KEY_CHECKS = 0;
START TRANSACTION;

-- New lookup values the old system kept as free text.
INSERT INTO suffix (suffix)
SELECT DISTINCT LEFT(TRIM(x.s), 10) FROM (
    SELECT suffix AS s FROM brgy_old.resident
    UNION SELECT personnel_suffix FROM brgy_old.barangay_personnel
) x
WHERE NULLIF(TRIM(x.s), '') IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM suffix s WHERE REPLACE(s.suffix, '.', '') = REPLACE(TRIM(x.s), '.', ''));
SELECT MIN(suffix_id) INTO @na_suffix FROM suffix WHERE suffix LIKE 'Not Applic%';

INSERT INTO skills_development_training (skills_development_training)
SELECT DISTINCT TRIM(sd.skills_development_training) FROM brgy_old.skills_development sd
WHERE NULLIF(TRIM(sd.skills_development_training), '') IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM skills_development_training t WHERE t.skills_development_training = TRIM(sd.skills_development_training));

-- Tables with the same shape in both schemas (shared columns copied as-is).
DELETE FROM `action`;
INSERT INTO `action` (`action_id`, `action`) SELECT o.`action_id`, o.`action` FROM brgy_old.`action` o;
DELETE FROM `audit_log`;
INSERT INTO `audit_log` (`audit_id`, `user_id`, `action_id`, `record_id`, `description`, `old_value`, `new_value`, `performed_at`, `target`, `entity`) SELECT o.`audit_id`, o.`user_id`, o.`action_id`, o.`record_id`, o.`description`, o.`old_value`, o.`new_value`, o.`performed_at`, o.`target`, o.`entity` FROM brgy_old.`audit_log` o;
DELETE FROM `audit_log_archive`;
INSERT INTO `audit_log_archive` (`audit_id`, `user_id`, `action_id`, `record_id`, `description`, `old_value`, `new_value`, `performed_at`, `target`, `entity`, `archived_at`, `archived_by`) SELECT o.`audit_id`, o.`user_id`, o.`action_id`, o.`record_id`, o.`description`, o.`old_value`, o.`new_value`, o.`performed_at`, o.`target`, o.`entity`, o.`archived_at`, o.`archived_by` FROM brgy_old.`audit_log_archive` o;
DELETE FROM `birth_attendant`;
INSERT INTO `birth_attendant` (`birth_attendant_id`, `birth_attendant`) SELECT o.`birth_attendant_id`, o.`birth_attendant` FROM brgy_old.`birth_attendant` o;
DELETE FROM `breed`;
INSERT INTO `breed` (`breed_id`, `breed`, `specie_id`) SELECT o.`breed_id`, o.`breed`, o.`specie_id` FROM brgy_old.`breed` o;
DELETE FROM `building_house_type`;
INSERT INTO `building_house_type` (`building_house_type_id`, `building_house_type`) SELECT o.`building_house_type_id`, o.`building_house_type` FROM brgy_old.`building_house_type` o;
DELETE FROM `child_hhm_died`;
INSERT INTO `child_hhm_died` (`child_hhm_died_id`, `household_question_id`, `sex_id`, `age`, `cause_of_death`) SELECT o.`child_hhm_died_id`, o.`household_question_id`, o.`sex_id`, o.`age`, o.`cause_of_death` FROM brgy_old.`child_hhm_died` o;
DELETE FROM `clan`;
INSERT INTO `clan` (`clan_id`, `clan_name`) SELECT o.`clan_id`, o.`clan_name` FROM brgy_old.`clan` o;
DELETE FROM `common_disease`;
INSERT INTO `common_disease` (`common_disease_id`, `household_question_id`) SELECT o.`common_disease_id`, o.`household_question_id` FROM brgy_old.`common_disease` o;
DELETE FROM `common_disease_cause_death_in_brgy`;
INSERT INTO `common_disease_cause_death_in_brgy` (`common_disease_id`, `common_disease`) SELECT o.`common_disease_id`, o.`common_disease` FROM brgy_old.`common_disease_cause_death_in_brgy` o;
DELETE FROM `community_tax_cert`;
INSERT INTO `community_tax_cert` (`community_tax_cert`, `resident_id`, `has_valid_ctc`, `ctc_issued_here`) SELECT o.`community_tax_cert`, o.`resident_id`, o.`has_valid_ctc`, o.`ctc_issued_here` FROM brgy_old.`community_tax_cert` o;
DELETE FROM `construction_material_outer_wall`;
INSERT INTO `construction_material_outer_wall` (`construction_material_outer_wall_id`, `construction_material_outer_wall`) SELECT o.`construction_material_outer_wall_id`, o.`construction_material_outer_wall` FROM brgy_old.`construction_material_outer_wall` o;
DELETE FROM `current_enrollment_status`;
INSERT INTO `current_enrollment_status` (`current_enrollment_status_id`, `current_enrollement_status`) SELECT o.`current_enrollment_status_id`, o.`current_enrollement_status` FROM brgy_old.`current_enrollment_status` o;
DELETE FROM `disability`;
INSERT INTO `disability` (`disability_id`, `disability`) SELECT o.`disability_id`, o.`disability` FROM brgy_old.`disability` o;
DELETE FROM `economic`;
INSERT INTO `economic` (`economic_id`, `resident_id`, `source_of_income_id`, `status_of_work_business_id`, `monthly_income`, `place_of_work_business`) SELECT o.`economic_id`, o.`resident_id`, o.`source_of_income_id`, o.`status_of_work_business_id`, o.`monthly_income`, o.`place_of_work_business` FROM brgy_old.`economic` o;
DELETE FROM `ethnicity`;
INSERT INTO `ethnicity` (`ethnicity_id`, `ethnicity`) SELECT o.`ethnicity_id`, o.`ethnicity` FROM brgy_old.`ethnicity` o;
DELETE FROM `facility_visit_reason`;
INSERT INTO `facility_visit_reason` (`facility_visit_reason_id`, `facility_visit_reason`) SELECT o.`facility_visit_reason_id`, o.`facility_visit_reason` FROM brgy_old.`facility_visit_reason` o;
DELETE FROM `facility_visited_past_12mos`;
INSERT INTO `facility_visited_past_12mos` (`facility_visited_past_12mos_id`, `facility_visited_past_12mos`) SELECT o.`facility_visited_past_12mos_id`, o.`facility_visited_past_12mos` FROM brgy_old.`facility_visited_past_12mos` o;
DELETE FROM `family_planning_method`;
INSERT INTO `family_planning_method` (`family_planning_method_id`, `family_planning_method`) SELECT o.`family_planning_method_id`, o.`family_planning_method` FROM brgy_old.`family_planning_method` o;
DELETE FROM `female_hhm_died`;
INSERT INTO `female_hhm_died` (`female_hhm_died_id`, `household_question_id`, `age`, `cause_of_death`) SELECT o.`female_hhm_died_id`, o.`household_question_id`, o.`age`, o.`cause_of_death` FROM brgy_old.`female_hhm_died` o;
DELETE FROM `fuel_type`;
INSERT INTO `fuel_type` (`fuel_type_id`, `fuel_type`) SELECT o.`fuel_type_id`, o.`fuel_type` FROM brgy_old.`fuel_type` o;
DELETE FROM `health`;
INSERT INTO `health` (`health_id`, `resident_id`, `health_insurance_id`, `facility_visited_past_12mos_id`, `facility_visit_reason_id`, `disability_id`, `pwd_id_number`) SELECT o.`health_id`, o.`resident_id`, o.`health_insurance_id`, o.`facility_visited_past_12mos_id`, o.`facility_visit_reason_id`, o.`disability_id`, o.`pwd_id_number` FROM brgy_old.`health` o;
DELETE FROM `health_insurance`;
INSERT INTO `health_insurance` (`health_insurance_id`, `health_insurance`) SELECT o.`health_insurance_id`, o.`health_insurance` FROM brgy_old.`health_insurance` o;
DELETE FROM `highest_lvl_of_educ`;
INSERT INTO `highest_lvl_of_educ` (`highest_lvl_of_educ_id`, `lvl_of_educ`) SELECT o.`highest_lvl_of_educ_id`, o.`lvl_of_educ` FROM brgy_old.`highest_lvl_of_educ` o;
DELETE FROM `household`;
INSERT INTO `household` (`household_id`, `clan_id`, `street_id`, `household_status_id`, `head_resident_id`, `number_of_house_story`, `number_of_basement_level`, `house_number`, `registration_date`) SELECT o.`household_id`, o.`clan_id`, o.`street_id`, o.`household_status_id`, o.`head_resident_id`, o.`number_of_house_story`, o.`number_of_basement_level`, o.`house_number`, o.`registration_date` FROM brgy_old.`household` o;
DELETE FROM `household_questions`;
INSERT INTO `household_questions` (`household_questions_id`, `household_id`, `ownership_of_housing_unit_id`, `ownership_of_lot_id`, `fuel_type_for_lighting_id`, `fuel_type_for_cooking_id`, `main_source_drinking_water_id`, `kitchen_garbage_disposal_id`, `toilet_facility_type_id`, `type_of_building_house_id`, `construction_material_outer_wall_id`, `perform_garbage_seggragation`) SELECT o.`household_questions_id`, o.`household_id`, o.`ownership_of_housing_unit_id`, o.`ownership_of_lot_id`, o.`fuel_type_for_lighting_id`, o.`fuel_type_for_cooking_id`, o.`main_source_drinking_water_id`, o.`kitchen_garbage_disposal_id`, o.`toilet_facility_type_id`, o.`type_of_building_house_id`, o.`construction_material_outer_wall_id`, o.`perform_garbage_seggragation` FROM brgy_old.`household_questions` o;
DELETE FROM `household_status`;
INSERT INTO `household_status` (`household_status_id`, `household_status`) SELECT o.`household_status_id`, o.`household_status` FROM brgy_old.`household_status` o;
DELETE FROM `immunization`;
INSERT INTO `immunization` (`immunization_id`, `immunization`) SELECT o.`immunization_id`, o.`immunization` FROM brgy_old.`immunization` o;
DELETE FROM `infant_health`;
INSERT INTO `infant_health` (`infant_health_id`, `resident_id`, `place_of_delivery_id`, `birth_attendant_id`, `immunization_id`) SELECT o.`infant_health_id`, o.`resident_id`, o.`place_of_delivery_id`, o.`birth_attendant_id`, o.`immunization_id` FROM brgy_old.`infant_health` o;
DELETE FROM `kitchen_garbage_disposal`;
INSERT INTO `kitchen_garbage_disposal` (`kitchen_garbage_disposal_id`, `kitchen_garbage_disposal`) SELECT o.`kitchen_garbage_disposal_id`, o.`kitchen_garbage_disposal` FROM brgy_old.`kitchen_garbage_disposal` o;
DELETE FROM `login_status`;
INSERT INTO `login_status` (`login_status_id`, `login_status`) SELECT o.`login_status_id`, o.`login_status` FROM brgy_old.`login_status` o;
DELETE FROM `marital_status`;
INSERT INTO `marital_status` (`marital_status_id`, `marital_status`) SELECT o.`marital_status_id`, o.`marital_status` FROM brgy_old.`marital_status` o;
DELETE FROM `migration`;
INSERT INTO `migration` (`migration_id`, `resident_id`, `resident_type_id`, `reason_for_leaving_id`, `reason_for_transfer_id`, `date_of_transfer_in_brgy`, `will_return_to_previous_residence`, `duration_of_stay`) SELECT o.`migration_id`, o.`resident_id`, o.`resident_type_id`, o.`reason_for_leaving_id`, o.`reason_for_transfer_id`, o.`date_of_transfer_in_brgy`, o.`will_return_to_previous_residence`, o.`duration_of_stay` FROM brgy_old.`migration` o;
DELETE FROM `nationality`;
INSERT INTO `nationality` (`nationality_id`, `nationality`) SELECT o.`nationality_id`, o.`nationality` FROM brgy_old.`nationality` o;
DELETE FROM `ownership_type`;
INSERT INTO `ownership_type` (`ownership_type_id`, `ownership_type`) SELECT o.`ownership_type_id`, o.`ownership_type` FROM brgy_old.`ownership_type` o;
DELETE FROM `permission`;
INSERT INTO `permission` (`permission_id`, `permission`) SELECT o.`permission_id`, o.`permission` FROM brgy_old.`permission` o;
DELETE FROM `personnel_position`;
INSERT INTO `personnel_position` (`position_id`, `position_name`) SELECT o.`position_id`, o.`position_name` FROM brgy_old.`personnel_position` o;
DELETE FROM `personnel_status`;
INSERT INTO `personnel_status` (`personnel_status_id`, `personnel_status`) SELECT o.`personnel_status_id`, o.`personnel_status` FROM brgy_old.`personnel_status` o;
DELETE FROM `pet_census`;
INSERT INTO `pet_census` (`pet_census_id`, `household_id`, `breed_id`, `sex_id`, `pet_status_id`, `pet_date_of_birth`, `is_spay_neuter`, `rabies_vaccination_date`) SELECT o.`pet_census_id`, o.`household_id`, o.`breed_id`, o.`sex_id`, o.`pet_status_id`, o.`pet_date_of_birth`, o.`is_spay_neuter`, o.`rabies_vaccination_date` FROM brgy_old.`pet_census` o;
DELETE FROM `pet_status`;
INSERT INTO `pet_status` (`pet_status_id`, `pet_status`) SELECT o.`pet_status_id`, o.`pet_status` FROM brgy_old.`pet_status` o;
DELETE FROM `place_of_delivery`;
INSERT INTO `place_of_delivery` (`place_of_delivery_id`, `place_of_delivery`) SELECT o.`place_of_delivery_id`, o.`place_of_delivery` FROM brgy_old.`place_of_delivery` o;
DELETE FROM `primary_need`;
INSERT INTO `primary_need` (`primary_need_id`, `household_question_id`) SELECT o.`primary_need_id`, o.`household_question_id` FROM brgy_old.`primary_need` o;
DELETE FROM `primary_need_of_brgy`;
INSERT INTO `primary_need_of_brgy` (`primary_need_id`, `primary_need`) SELECT o.`primary_need_id`, o.`primary_need` FROM brgy_old.`primary_need_of_brgy` o;
DELETE FROM `reason_for_leaving`;
INSERT INTO `reason_for_leaving` (`reason_for_leaving_id`, `reason_for_leaving`) SELECT o.`reason_for_leaving_id`, o.`reason_for_leaving` FROM brgy_old.`reason_for_leaving` o;
DELETE FROM `reason_for_transfer`;
INSERT INTO `reason_for_transfer` (`reason_for_transfer_id`, `reason_for_transfer`) SELECT o.`reason_for_transfer_id`, o.`reason_for_transfer` FROM brgy_old.`reason_for_transfer` o;
DELETE FROM `relationship_to_hh`;
INSERT INTO `relationship_to_hh` (`relationship_to_hh_id`, `relationship_to_hh`) SELECT o.`relationship_to_hh_id`, o.`relationship_to_hh` FROM brgy_old.`relationship_to_hh` o;
DELETE FROM `religion`;
INSERT INTO `religion` (`religion_id`, `religion`) SELECT o.`religion_id`, o.`religion` FROM brgy_old.`religion` o;
DELETE FROM `resident_status`;
INSERT INTO `resident_status` (`resident_status_id`, `resident_status`) SELECT o.`resident_status_id`, o.`resident_status` FROM brgy_old.`resident_status` o;
DELETE FROM `resident_type`;
INSERT INTO `resident_type` (`resident_type_id`, `resident_type`) SELECT o.`resident_type_id`, o.`resident_type` FROM brgy_old.`resident_type` o;
DELETE FROM `role`;
INSERT INTO `role` (`role_id`, `role_name`) SELECT o.`role_id`, o.`role_name` FROM brgy_old.`role` o;
DELETE FROM `role_permission`;
INSERT INTO `role_permission` (`role_permission_id`, `role_id`, `permission_id`) SELECT o.`role_permission_id`, o.`role_id`, o.`permission_id` FROM brgy_old.`role_permission` o;
DELETE FROM `school_lvl`;
INSERT INTO `school_lvl` (`school_lvl_id`, `school_lvl`) SELECT o.`school_lvl_id`, o.`school_lvl` FROM brgy_old.`school_lvl` o;
DELETE FROM `sex`;
INSERT INTO `sex` (`sex_id`, `sex`) SELECT o.`sex_id`, o.`sex` FROM brgy_old.`sex` o;
DELETE FROM `skill_type`;
INSERT INTO `skill_type` (`skill_type_id`, `skill_type`) SELECT o.`skill_type_id`, o.`skill_type` FROM brgy_old.`skill_type` o;
DELETE FROM `sociocivic`;
INSERT INTO `sociocivic` (`sociocivic_id`, `resident_id`, `solo_parent_status_id`, `solo_parent_id_number`, `registered_barangay_voter`, `ncsc_rrn_id_number`, `osca_id_number`) SELECT o.`sociocivic_id`, o.`resident_id`, o.`solo_parent_status_id`, o.`solo_parent_id_number`, o.`registered_barangay_voter`, o.`ncsc_rrn_id_number`, o.`osca_id_number` FROM brgy_old.`sociocivic` o;
DELETE FROM `solo_parent_status`;
INSERT INTO `solo_parent_status` (`solo_parent_status_id`, `solo_parent_status`) SELECT o.`solo_parent_status_id`, o.`solo_parent_status` FROM brgy_old.`solo_parent_status` o;
DELETE FROM `source_of_fp_method`;
INSERT INTO `source_of_fp_method` (`source_of_fp_method_id`, `source_of_fp_method`) SELECT o.`source_of_fp_method_id`, o.`source_of_fp_method` FROM brgy_old.`source_of_fp_method` o;
DELETE FROM `source_of_income`;
INSERT INTO `source_of_income` (`source_of_income_id`, `source_of_income`) SELECT o.`source_of_income_id`, o.`source_of_income` FROM brgy_old.`source_of_income` o;
DELETE FROM `specie`;
INSERT INTO `specie` (`specie_id`, `specie`) SELECT o.`specie_id`, o.`specie` FROM brgy_old.`specie` o;
DELETE FROM `status_of_work_business`;
INSERT INTO `status_of_work_business` (`status_of_work_business_id`, `status_of_work_business`) SELECT o.`status_of_work_business_id`, o.`status_of_work_business` FROM brgy_old.`status_of_work_business` o;
DELETE FROM `street`;
INSERT INTO `street` (`street_id`, `street_name`) SELECT o.`street_id`, o.`street_name` FROM brgy_old.`street` o;
DELETE FROM `toilet_facility_type`;
INSERT INTO `toilet_facility_type` (`toilet_facility_type_id`, `toilet_facility_type`) SELECT o.`toilet_facility_type_id`, o.`toilet_facility_type` FROM brgy_old.`toilet_facility_type` o;
DELETE FROM `type_of_certificate`;
INSERT INTO `type_of_certificate` (`type_of_certificate_id`, `type_of_certificate`) SELECT o.`type_of_certificate_id`, o.`type_of_certificate` FROM brgy_old.`type_of_certificate` o;
DELETE FROM `user`;
INSERT INTO `user` (`user_id`, `personnel_id`, `user_status_id`, `username`, `password_hash`, `must_change_password`, `avatar_path`, `avatar_preset`, `created_at`) SELECT o.`user_id`, o.`personnel_id`, o.`user_status_id`, o.`username`, o.`password_hash`, o.`must_change_password`, o.`avatar_path`, o.`avatar_preset`, o.`created_at` FROM brgy_old.`user` o;
DELETE FROM `user_log`;
INSERT INTO `user_log` (`user_log_id`, `user_id`, `login_status_id`, `login_time`, `logout_time`, `ip_address`, `device`) SELECT o.`user_log_id`, o.`user_id`, o.`login_status_id`, o.`login_time`, o.`logout_time`, o.`ip_address`, o.`device` FROM brgy_old.`user_log` o;
DELETE FROM `user_log_archive`;
INSERT INTO `user_log_archive` (`user_log_id`, `user_id`, `login_time`, `logout_time`, `login_status_id`, `ip_address`, `device`, `archived_at`, `archived_by`) SELECT o.`user_log_id`, o.`user_id`, o.`login_time`, o.`logout_time`, o.`login_status_id`, o.`ip_address`, o.`device`, o.`archived_at`, o.`archived_by` FROM brgy_old.`user_log_archive` o;
DELETE FROM `user_role`;
INSERT INTO `user_role` (`user_role_id`, `user_id`, `role_id`, `assigned_by`, `assigned_at`, `enable`) SELECT o.`user_role_id`, o.`user_id`, o.`role_id`, o.`assigned_by`, o.`assigned_at`, o.`enable` FROM brgy_old.`user_role` o;
DELETE FROM `user_status`;
INSERT INTO `user_status` (`user_status_id`, `user_status`, `can_login`) SELECT o.`user_status_id`, o.`user_status`, o.`can_login` FROM brgy_old.`user_status` o;
DELETE FROM `water_source`;
INSERT INTO `water_source` (`water_source_id`, `water_source`) SELECT o.`water_source_id`, o.`water_source` FROM brgy_old.`water_source` o;
DELETE FROM `women_health`;
INSERT INTO `women_health` (`women_health_id`, `health_id`, `family_planning_method_id`, `source_of_fp_method_id`, `number_pregnancies`, `living_children`, `have_intention_to_use_fp`) SELECT o.`women_health_id`, o.`health_id`, o.`family_planning_method_id`, o.`source_of_fp_method_id`, o.`number_pregnancies`, o.`living_children`, o.`have_intention_to_use_fp` FROM brgy_old.`women_health` o;

-- resident: suffix text -> suffix_id; birthplace text -> PSGC ids.
DELETE FROM resident;
INSERT INTO resident (`resident_id`, `relationship_to_hh_id`, `sex_id`, `nationality_id`, `religion_id`, `ethnicity_id`, `marital_status_id`, `clan_id`, `resident_status_id`, `household_id`, `last_name`, `first_name`, `middle_name`, `date_of_birth`, suffix_id, birth_country_id, birth_province_id, birth_city_municipality_id)
SELECT r.`resident_id`, r.`relationship_to_hh_id`, r.`sex_id`, r.`nationality_id`, r.`religion_id`, r.`ethnicity_id`, r.`marital_status_id`, r.`clan_id`, r.`resident_status_id`, r.`household_id`, r.`last_name`, r.`first_name`, r.`middle_name`, r.`date_of_birth`,
       COALESCE((SELECT MIN(s.suffix_id) FROM suffix s WHERE REPLACE(s.suffix, '.', '') = REPLACE(TRIM(r.suffix), '.', '')), @na_suffix),
       (SELECT MIN(c.country_id) FROM country c WHERE c.country_name = TRIM(r.birth_country)),
       (SELECT MIN(p.province_id) FROM province p WHERE p.country_id = (SELECT MIN(c.country_id) FROM country c WHERE c.country_name = TRIM(r.birth_country)) AND p.province_name = TRIM(r.birth_province)),
       (SELECT MIN(m.municipality_city_id) FROM municipality_city m WHERE m.province_id = (SELECT MIN(p.province_id) FROM province p WHERE p.country_id = (SELECT MIN(c.country_id) FROM country c WHERE c.country_name = TRIM(r.birth_country)) AND p.province_name = TRIM(r.birth_province)) AND (m.municipality_city_name = TRIM(r.birth_city_municipality) OR m.municipality_city_name = CONCAT('City of ', TRIM(r.birth_city_municipality)) OR m.municipality_city_name = CONCAT('City of ', TRIM(REPLACE(TRIM(r.birth_city_municipality), ' City', '')))))
FROM brgy_old.resident r;

-- barangay_personnel: suffix text -> suffix_id.
DELETE FROM barangay_personnel;
INSERT INTO barangay_personnel (`personnel_id`, `position_id`, `sex_id`, `personnel_status_id`, `personnel_last_name`, `personnel_first_name`, `personnel_middle_name`, `personnel_date_of_birth`, personnel_suffix_id)
SELECT p.`personnel_id`, p.`position_id`, p.`sex_id`, p.`personnel_status_id`, p.`personnel_last_name`, p.`personnel_first_name`, p.`personnel_middle_name`, p.`personnel_date_of_birth`, COALESCE((SELECT MIN(s.suffix_id) FROM suffix s WHERE REPLACE(s.suffix, '.', '') = REPLACE(TRIM(p.personnel_suffix), '.', '')), @na_suffix)
FROM brgy_old.barangay_personnel p;

-- certificate: the issuing Punong Barangay is the active one (else the latest
-- registered); gender and civil status are read from the resident record.
SELECT COALESCE(
    (SELECT MIN(personnel_id) FROM barangay_personnel WHERE position_id = 5 AND personnel_status_id = 1),
    (SELECT MAX(personnel_id) FROM barangay_personnel WHERE position_id = 5)
) INTO @captain;
DELETE FROM certificate;
INSERT INTO certificate (`certificate_id`, `type_of_certificate_id`, `issuer_id`, `resident_id`, `purpose_of_request`, `representative_name`, `representative_relationship`, `date_of_issue`, resident_marital_status_id, resident_gender_id, brgy_captain_id)
SELECT c.`certificate_id`, c.`type_of_certificate_id`, c.`issuer_id`, c.`resident_id`, c.`purpose_of_request`, c.`representative_name`, c.`representative_relationship`, c.`date_of_issue`, c.resident_id, c.resident_id, @captain
FROM brgy_old.certificate c;

-- Death details moved to death_certificate. Ethnic group text -> ethnicity_id,
-- falling back to the resident's own ethnicity.
DELETE FROM death_certificate;
INSERT INTO death_certificate (certificate_id, ethnicity_id, date_of_death, place_of_death, cause_of_death)
SELECT c.certificate_id,
       COALESCE((SELECT MIN(e.ethnicity_id) FROM ethnicity e WHERE e.ethnicity = TRIM(c.ethnic_group)), r.ethnicity_id),
       c.date_of_death, c.place_of_death, c.cause_of_death
FROM brgy_old.certificate c
JOIN brgy_old.resident r ON r.resident_id = c.resident_id
WHERE c.type_of_certificate_id = 8;

-- Income details moved to low_income_certificate.
DELETE FROM low_income_certificate_dependent;
DELETE FROM low_income_certificate;
INSERT INTO low_income_certificate (certificate_id, include_income_amount, stated_income_amount, resident_since)
SELECT c.certificate_id, COALESCE(c.include_income_amount, 0), c.stated_income_amount,
       CASE WHEN c.resident_since_year BETWEEN 1900 AND 2100 THEN MAKEDATE(c.resident_since_year, 1) END
FROM brgy_old.certificate c
WHERE c.type_of_certificate_id IN (4, 7);

-- Solo parent: names -> personnel ids (name match, else the person holding
-- the position), new surrogate key, children re-linked to it.
DELETE FROM certificate_solo_parent_child;
DELETE FROM certificate_solo_parent;
INSERT INTO certificate_solo_parent (`certificate_id`, `president_address`, `neighbor_name`, `neighbor_address`, `circumstance`, social_service_kagawad_id, president_name_id)
SELECT s.`certificate_id`, s.`president_address`, s.`neighbor_name`, s.`neighbor_address`, s.`circumstance`,
       COALESCE(
           (SELECT MIN(bp.personnel_id) FROM barangay_personnel bp
             WHERE TRIM(s.kagawad_name) IN (CONCAT_WS(' ', bp.personnel_first_name, bp.personnel_last_name),
                                            CONCAT_WS(' ', bp.personnel_first_name, bp.personnel_middle_name, bp.personnel_last_name))),
           (SELECT MIN(bp.personnel_id) FROM barangay_personnel bp WHERE bp.position_id = 8),
           @captain),
       COALESCE(
           (SELECT MIN(bp.personnel_id) FROM barangay_personnel bp
             WHERE TRIM(s.president_name) IN (CONCAT_WS(' ', bp.personnel_first_name, bp.personnel_last_name),
                                              CONCAT_WS(' ', bp.personnel_first_name, bp.personnel_middle_name, bp.personnel_last_name))),
           (SELECT MIN(bp.personnel_id) FROM barangay_personnel bp WHERE bp.position_id = 9),
           @captain)
FROM brgy_old.certificate_solo_parent s;

INSERT INTO certificate_solo_parent_child (`certificate_solo_parent_child_id`, `child_name`, `date_of_birth`, certificate_solo_parent_id)
SELECT ch.`certificate_solo_parent_child_id`, ch.`child_name`, ch.`date_of_birth`, sp.certificate_solo_parent_id
FROM brgy_old.certificate_solo_parent_child ch
JOIN certificate_solo_parent sp ON sp.certificate_id = ch.certificate_id;

-- education: school barangay/city text -> barangay_id (blank if unmatched).
DELETE FROM education;
INSERT INTO education (`education_id`, `resident_id`, `highest_lvl_of_educ_id`, `current_enrollement_status_id`, `school_lvl_id`, place_of_school_brgy_id)
SELECT e.`education_id`, e.`resident_id`, e.`highest_lvl_of_educ_id`, e.`current_enrollement_status_id`, e.`school_lvl_id`,
       (SELECT MIN(b.barangay_id) FROM barangay b WHERE b.municipality_city_id = (SELECT MIN(m.municipality_city_id) FROM municipality_city m WHERE m.municipality_city_name = TRIM(e.place_of_school_city_municipality) OR m.municipality_city_name = CONCAT('City of ', TRIM(REPLACE(TRIM(e.place_of_school_city_municipality), ' City', '')))) AND (b.barangay_name = TRIM(e.place_of_school_brgy) OR b.barangay_name = TRIM(REPLACE(TRIM(e.place_of_school_brgy), 'Barangay ', ''))))
FROM brgy_old.education e;

-- intend to stay: barangay/city/province text -> barangay_id (checked above).
DELETE FROM intend_to_stay_5yrs_from_now;
INSERT INTO intend_to_stay_5yrs_from_now (`intend_to_stay_id`, `household_question_id`, intend_to_stay_brgy_id)
SELECT i.`intend_to_stay_id`, i.`household_question_id`,
       (SELECT MIN(b.barangay_id) FROM barangay b WHERE b.municipality_city_id = (SELECT MIN(m.municipality_city_id) FROM municipality_city m WHERE m.province_id = (SELECT MIN(p.province_id) FROM province p WHERE p.province_name = TRIM(i.intend_to_stay_province)) AND (m.municipality_city_name = TRIM(i.intend_to_stay_municipality) OR m.municipality_city_name = CONCAT('City of ', TRIM(i.intend_to_stay_municipality)) OR m.municipality_city_name = CONCAT('City of ', TRIM(REPLACE(TRIM(i.intend_to_stay_municipality), ' City', ''))))) AND (b.barangay_name = TRIM(i.intend_to_stay_brgy) OR b.barangay_name = TRIM(REPLACE(TRIM(i.intend_to_stay_brgy), 'Barangay ', ''))))
FROM brgy_old.intend_to_stay_5yrs_from_now i;

-- skills: training text -> skills_development_training_id.
DELETE FROM skills_development;
INSERT INTO skills_development (`skills_development_id`, `resident_id`, `skill_type_id`, skills_development_training_id)
SELECT sd.`skills_development_id`, sd.`resident_id`, sd.`skill_type_id`,
       (SELECT MIN(t.skills_development_training_id) FROM skills_development_training t
         WHERE t.skills_development_training = TRIM(sd.skills_development_training))
FROM brgy_old.skills_development sd;

-- system_setting: the hall's values win for keys both systems know; settings
-- that only the new system has (e.g. low income threshold) keep their
-- defaults. punong_barangay_name is no longer used (the Punong Barangay now
-- comes from Barangay Personnel) and is not copied.
UPDATE system_setting n
JOIN brgy_old.system_setting o ON o.setting_key = n.setting_key
SET n.setting_value = o.setting_value;

-- The barangay's name is spelled "Hallow".
UPDATE system_setting
SET setting_value = REPLACE(setting_value, 'Happy Hollow', 'Happy Hallow')
WHERE setting_key IN ('barangay_name', 'barangay_address');

COMMIT;
SET FOREIGN_KEY_CHECKS = @OLD_FK;
SET SQL_MODE = @OLD_SQL_MODE;
DROP PROCEDURE IF EXISTS rbim_upgrade_assert;

-- ----------------------------------------------------------------------------
-- 4. Row counts: old vs new (the two numbers should match on every line)
-- ----------------------------------------------------------------------------
SELECT 'action' AS table_name, (SELECT COUNT(*) FROM brgy_old.`action`) AS old_rows, (SELECT COUNT(*) FROM `action`) AS new_rows
UNION ALL
SELECT 'audit_log' AS table_name, (SELECT COUNT(*) FROM brgy_old.`audit_log`) AS old_rows, (SELECT COUNT(*) FROM `audit_log`) AS new_rows
UNION ALL
SELECT 'audit_log_archive' AS table_name, (SELECT COUNT(*) FROM brgy_old.`audit_log_archive`) AS old_rows, (SELECT COUNT(*) FROM `audit_log_archive`) AS new_rows
UNION ALL
SELECT 'barangay_personnel' AS table_name, (SELECT COUNT(*) FROM brgy_old.`barangay_personnel`) AS old_rows, (SELECT COUNT(*) FROM `barangay_personnel`) AS new_rows
UNION ALL
SELECT 'birth_attendant' AS table_name, (SELECT COUNT(*) FROM brgy_old.`birth_attendant`) AS old_rows, (SELECT COUNT(*) FROM `birth_attendant`) AS new_rows
UNION ALL
SELECT 'breed' AS table_name, (SELECT COUNT(*) FROM brgy_old.`breed`) AS old_rows, (SELECT COUNT(*) FROM `breed`) AS new_rows
UNION ALL
SELECT 'building_house_type' AS table_name, (SELECT COUNT(*) FROM brgy_old.`building_house_type`) AS old_rows, (SELECT COUNT(*) FROM `building_house_type`) AS new_rows
UNION ALL
SELECT 'certificate' AS table_name, (SELECT COUNT(*) FROM brgy_old.`certificate`) AS old_rows, (SELECT COUNT(*) FROM `certificate`) AS new_rows
UNION ALL
SELECT 'certificate_solo_parent' AS table_name, (SELECT COUNT(*) FROM brgy_old.`certificate_solo_parent`) AS old_rows, (SELECT COUNT(*) FROM `certificate_solo_parent`) AS new_rows
UNION ALL
SELECT 'certificate_solo_parent_child' AS table_name, (SELECT COUNT(*) FROM brgy_old.`certificate_solo_parent_child`) AS old_rows, (SELECT COUNT(*) FROM `certificate_solo_parent_child`) AS new_rows
UNION ALL
SELECT 'child_hhm_died' AS table_name, (SELECT COUNT(*) FROM brgy_old.`child_hhm_died`) AS old_rows, (SELECT COUNT(*) FROM `child_hhm_died`) AS new_rows
UNION ALL
SELECT 'clan' AS table_name, (SELECT COUNT(*) FROM brgy_old.`clan`) AS old_rows, (SELECT COUNT(*) FROM `clan`) AS new_rows
UNION ALL
SELECT 'common_disease' AS table_name, (SELECT COUNT(*) FROM brgy_old.`common_disease`) AS old_rows, (SELECT COUNT(*) FROM `common_disease`) AS new_rows
UNION ALL
SELECT 'common_disease_cause_death_in_brgy' AS table_name, (SELECT COUNT(*) FROM brgy_old.`common_disease_cause_death_in_brgy`) AS old_rows, (SELECT COUNT(*) FROM `common_disease_cause_death_in_brgy`) AS new_rows
UNION ALL
SELECT 'community_tax_cert' AS table_name, (SELECT COUNT(*) FROM brgy_old.`community_tax_cert`) AS old_rows, (SELECT COUNT(*) FROM `community_tax_cert`) AS new_rows
UNION ALL
SELECT 'construction_material_outer_wall' AS table_name, (SELECT COUNT(*) FROM brgy_old.`construction_material_outer_wall`) AS old_rows, (SELECT COUNT(*) FROM `construction_material_outer_wall`) AS new_rows
UNION ALL
SELECT 'current_enrollment_status' AS table_name, (SELECT COUNT(*) FROM brgy_old.`current_enrollment_status`) AS old_rows, (SELECT COUNT(*) FROM `current_enrollment_status`) AS new_rows
UNION ALL
SELECT 'disability' AS table_name, (SELECT COUNT(*) FROM brgy_old.`disability`) AS old_rows, (SELECT COUNT(*) FROM `disability`) AS new_rows
UNION ALL
SELECT 'economic' AS table_name, (SELECT COUNT(*) FROM brgy_old.`economic`) AS old_rows, (SELECT COUNT(*) FROM `economic`) AS new_rows
UNION ALL
SELECT 'education' AS table_name, (SELECT COUNT(*) FROM brgy_old.`education`) AS old_rows, (SELECT COUNT(*) FROM `education`) AS new_rows
UNION ALL
SELECT 'ethnicity' AS table_name, (SELECT COUNT(*) FROM brgy_old.`ethnicity`) AS old_rows, (SELECT COUNT(*) FROM `ethnicity`) AS new_rows
UNION ALL
SELECT 'facility_visit_reason' AS table_name, (SELECT COUNT(*) FROM brgy_old.`facility_visit_reason`) AS old_rows, (SELECT COUNT(*) FROM `facility_visit_reason`) AS new_rows
UNION ALL
SELECT 'facility_visited_past_12mos' AS table_name, (SELECT COUNT(*) FROM brgy_old.`facility_visited_past_12mos`) AS old_rows, (SELECT COUNT(*) FROM `facility_visited_past_12mos`) AS new_rows
UNION ALL
SELECT 'family_planning_method' AS table_name, (SELECT COUNT(*) FROM brgy_old.`family_planning_method`) AS old_rows, (SELECT COUNT(*) FROM `family_planning_method`) AS new_rows
UNION ALL
SELECT 'female_hhm_died' AS table_name, (SELECT COUNT(*) FROM brgy_old.`female_hhm_died`) AS old_rows, (SELECT COUNT(*) FROM `female_hhm_died`) AS new_rows
UNION ALL
SELECT 'fuel_type' AS table_name, (SELECT COUNT(*) FROM brgy_old.`fuel_type`) AS old_rows, (SELECT COUNT(*) FROM `fuel_type`) AS new_rows
UNION ALL
SELECT 'health' AS table_name, (SELECT COUNT(*) FROM brgy_old.`health`) AS old_rows, (SELECT COUNT(*) FROM `health`) AS new_rows
UNION ALL
SELECT 'health_insurance' AS table_name, (SELECT COUNT(*) FROM brgy_old.`health_insurance`) AS old_rows, (SELECT COUNT(*) FROM `health_insurance`) AS new_rows
UNION ALL
SELECT 'highest_lvl_of_educ' AS table_name, (SELECT COUNT(*) FROM brgy_old.`highest_lvl_of_educ`) AS old_rows, (SELECT COUNT(*) FROM `highest_lvl_of_educ`) AS new_rows
UNION ALL
SELECT 'household' AS table_name, (SELECT COUNT(*) FROM brgy_old.`household`) AS old_rows, (SELECT COUNT(*) FROM `household`) AS new_rows
UNION ALL
SELECT 'household_questions' AS table_name, (SELECT COUNT(*) FROM brgy_old.`household_questions`) AS old_rows, (SELECT COUNT(*) FROM `household_questions`) AS new_rows
UNION ALL
SELECT 'household_status' AS table_name, (SELECT COUNT(*) FROM brgy_old.`household_status`) AS old_rows, (SELECT COUNT(*) FROM `household_status`) AS new_rows
UNION ALL
SELECT 'immunization' AS table_name, (SELECT COUNT(*) FROM brgy_old.`immunization`) AS old_rows, (SELECT COUNT(*) FROM `immunization`) AS new_rows
UNION ALL
SELECT 'infant_health' AS table_name, (SELECT COUNT(*) FROM brgy_old.`infant_health`) AS old_rows, (SELECT COUNT(*) FROM `infant_health`) AS new_rows
UNION ALL
SELECT 'intend_to_stay_5yrs_from_now' AS table_name, (SELECT COUNT(*) FROM brgy_old.`intend_to_stay_5yrs_from_now`) AS old_rows, (SELECT COUNT(*) FROM `intend_to_stay_5yrs_from_now`) AS new_rows
UNION ALL
SELECT 'kitchen_garbage_disposal' AS table_name, (SELECT COUNT(*) FROM brgy_old.`kitchen_garbage_disposal`) AS old_rows, (SELECT COUNT(*) FROM `kitchen_garbage_disposal`) AS new_rows
UNION ALL
SELECT 'login_status' AS table_name, (SELECT COUNT(*) FROM brgy_old.`login_status`) AS old_rows, (SELECT COUNT(*) FROM `login_status`) AS new_rows
UNION ALL
SELECT 'marital_status' AS table_name, (SELECT COUNT(*) FROM brgy_old.`marital_status`) AS old_rows, (SELECT COUNT(*) FROM `marital_status`) AS new_rows
UNION ALL
SELECT 'migration' AS table_name, (SELECT COUNT(*) FROM brgy_old.`migration`) AS old_rows, (SELECT COUNT(*) FROM `migration`) AS new_rows
UNION ALL
SELECT 'nationality' AS table_name, (SELECT COUNT(*) FROM brgy_old.`nationality`) AS old_rows, (SELECT COUNT(*) FROM `nationality`) AS new_rows
UNION ALL
SELECT 'ownership_type' AS table_name, (SELECT COUNT(*) FROM brgy_old.`ownership_type`) AS old_rows, (SELECT COUNT(*) FROM `ownership_type`) AS new_rows
UNION ALL
SELECT 'permission' AS table_name, (SELECT COUNT(*) FROM brgy_old.`permission`) AS old_rows, (SELECT COUNT(*) FROM `permission`) AS new_rows
UNION ALL
SELECT 'personnel_position' AS table_name, (SELECT COUNT(*) FROM brgy_old.`personnel_position`) AS old_rows, (SELECT COUNT(*) FROM `personnel_position`) AS new_rows
UNION ALL
SELECT 'personnel_status' AS table_name, (SELECT COUNT(*) FROM brgy_old.`personnel_status`) AS old_rows, (SELECT COUNT(*) FROM `personnel_status`) AS new_rows
UNION ALL
SELECT 'pet_census' AS table_name, (SELECT COUNT(*) FROM brgy_old.`pet_census`) AS old_rows, (SELECT COUNT(*) FROM `pet_census`) AS new_rows
UNION ALL
SELECT 'pet_status' AS table_name, (SELECT COUNT(*) FROM brgy_old.`pet_status`) AS old_rows, (SELECT COUNT(*) FROM `pet_status`) AS new_rows
UNION ALL
SELECT 'place_of_delivery' AS table_name, (SELECT COUNT(*) FROM brgy_old.`place_of_delivery`) AS old_rows, (SELECT COUNT(*) FROM `place_of_delivery`) AS new_rows
UNION ALL
SELECT 'primary_need' AS table_name, (SELECT COUNT(*) FROM brgy_old.`primary_need`) AS old_rows, (SELECT COUNT(*) FROM `primary_need`) AS new_rows
UNION ALL
SELECT 'primary_need_of_brgy' AS table_name, (SELECT COUNT(*) FROM brgy_old.`primary_need_of_brgy`) AS old_rows, (SELECT COUNT(*) FROM `primary_need_of_brgy`) AS new_rows
UNION ALL
SELECT 'reason_for_leaving' AS table_name, (SELECT COUNT(*) FROM brgy_old.`reason_for_leaving`) AS old_rows, (SELECT COUNT(*) FROM `reason_for_leaving`) AS new_rows
UNION ALL
SELECT 'reason_for_transfer' AS table_name, (SELECT COUNT(*) FROM brgy_old.`reason_for_transfer`) AS old_rows, (SELECT COUNT(*) FROM `reason_for_transfer`) AS new_rows
UNION ALL
SELECT 'relationship_to_hh' AS table_name, (SELECT COUNT(*) FROM brgy_old.`relationship_to_hh`) AS old_rows, (SELECT COUNT(*) FROM `relationship_to_hh`) AS new_rows
UNION ALL
SELECT 'religion' AS table_name, (SELECT COUNT(*) FROM brgy_old.`religion`) AS old_rows, (SELECT COUNT(*) FROM `religion`) AS new_rows
UNION ALL
SELECT 'resident' AS table_name, (SELECT COUNT(*) FROM brgy_old.`resident`) AS old_rows, (SELECT COUNT(*) FROM `resident`) AS new_rows
UNION ALL
SELECT 'resident_status' AS table_name, (SELECT COUNT(*) FROM brgy_old.`resident_status`) AS old_rows, (SELECT COUNT(*) FROM `resident_status`) AS new_rows
UNION ALL
SELECT 'resident_type' AS table_name, (SELECT COUNT(*) FROM brgy_old.`resident_type`) AS old_rows, (SELECT COUNT(*) FROM `resident_type`) AS new_rows
UNION ALL
SELECT 'role' AS table_name, (SELECT COUNT(*) FROM brgy_old.`role`) AS old_rows, (SELECT COUNT(*) FROM `role`) AS new_rows
UNION ALL
SELECT 'role_permission' AS table_name, (SELECT COUNT(*) FROM brgy_old.`role_permission`) AS old_rows, (SELECT COUNT(*) FROM `role_permission`) AS new_rows
UNION ALL
SELECT 'school_lvl' AS table_name, (SELECT COUNT(*) FROM brgy_old.`school_lvl`) AS old_rows, (SELECT COUNT(*) FROM `school_lvl`) AS new_rows
UNION ALL
SELECT 'sex' AS table_name, (SELECT COUNT(*) FROM brgy_old.`sex`) AS old_rows, (SELECT COUNT(*) FROM `sex`) AS new_rows
UNION ALL
SELECT 'skill_type' AS table_name, (SELECT COUNT(*) FROM brgy_old.`skill_type`) AS old_rows, (SELECT COUNT(*) FROM `skill_type`) AS new_rows
UNION ALL
SELECT 'skills_development' AS table_name, (SELECT COUNT(*) FROM brgy_old.`skills_development`) AS old_rows, (SELECT COUNT(*) FROM `skills_development`) AS new_rows
UNION ALL
SELECT 'sociocivic' AS table_name, (SELECT COUNT(*) FROM brgy_old.`sociocivic`) AS old_rows, (SELECT COUNT(*) FROM `sociocivic`) AS new_rows
UNION ALL
SELECT 'solo_parent_status' AS table_name, (SELECT COUNT(*) FROM brgy_old.`solo_parent_status`) AS old_rows, (SELECT COUNT(*) FROM `solo_parent_status`) AS new_rows
UNION ALL
SELECT 'source_of_fp_method' AS table_name, (SELECT COUNT(*) FROM brgy_old.`source_of_fp_method`) AS old_rows, (SELECT COUNT(*) FROM `source_of_fp_method`) AS new_rows
UNION ALL
SELECT 'source_of_income' AS table_name, (SELECT COUNT(*) FROM brgy_old.`source_of_income`) AS old_rows, (SELECT COUNT(*) FROM `source_of_income`) AS new_rows
UNION ALL
SELECT 'specie' AS table_name, (SELECT COUNT(*) FROM brgy_old.`specie`) AS old_rows, (SELECT COUNT(*) FROM `specie`) AS new_rows
UNION ALL
SELECT 'status_of_work_business' AS table_name, (SELECT COUNT(*) FROM brgy_old.`status_of_work_business`) AS old_rows, (SELECT COUNT(*) FROM `status_of_work_business`) AS new_rows
UNION ALL
SELECT 'street' AS table_name, (SELECT COUNT(*) FROM brgy_old.`street`) AS old_rows, (SELECT COUNT(*) FROM `street`) AS new_rows
UNION ALL
SELECT 'toilet_facility_type' AS table_name, (SELECT COUNT(*) FROM brgy_old.`toilet_facility_type`) AS old_rows, (SELECT COUNT(*) FROM `toilet_facility_type`) AS new_rows
UNION ALL
SELECT 'type_of_certificate' AS table_name, (SELECT COUNT(*) FROM brgy_old.`type_of_certificate`) AS old_rows, (SELECT COUNT(*) FROM `type_of_certificate`) AS new_rows
UNION ALL
SELECT 'user' AS table_name, (SELECT COUNT(*) FROM brgy_old.`user`) AS old_rows, (SELECT COUNT(*) FROM `user`) AS new_rows
UNION ALL
SELECT 'user_log' AS table_name, (SELECT COUNT(*) FROM brgy_old.`user_log`) AS old_rows, (SELECT COUNT(*) FROM `user_log`) AS new_rows
UNION ALL
SELECT 'user_log_archive' AS table_name, (SELECT COUNT(*) FROM brgy_old.`user_log_archive`) AS old_rows, (SELECT COUNT(*) FROM `user_log_archive`) AS new_rows
UNION ALL
SELECT 'user_role' AS table_name, (SELECT COUNT(*) FROM brgy_old.`user_role`) AS old_rows, (SELECT COUNT(*) FROM `user_role`) AS new_rows
UNION ALL
SELECT 'user_status' AS table_name, (SELECT COUNT(*) FROM brgy_old.`user_status`) AS old_rows, (SELECT COUNT(*) FROM `user_status`) AS new_rows
UNION ALL
SELECT 'water_source' AS table_name, (SELECT COUNT(*) FROM brgy_old.`water_source`) AS old_rows, (SELECT COUNT(*) FROM `water_source`) AS new_rows
UNION ALL
SELECT 'women_health' AS table_name, (SELECT COUNT(*) FROM brgy_old.`women_health`) AS old_rows, (SELECT COUNT(*) FROM `women_health`) AS new_rows;

SELECT 'Death certificates' AS moved_to, COUNT(*) AS new_rows FROM death_certificate
UNION ALL SELECT 'Low income certificates', COUNT(*) FROM low_income_certificate;

SELECT 'Upgrade finished.' AS step;
