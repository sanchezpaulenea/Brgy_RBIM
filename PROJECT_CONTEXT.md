# RBIM: project context handoff

**Repository:** `Brgy_rbim-testing` (GitHub `Daniel-Linus-Torres/Brgy_rbim-testing`, default branch `master`).
**System:** RBIM (Resident and Barangay Information Management) for Barangay Happy Hallow, Baguio City.
**Written:** 2026-12-14, from branch `feature/phase3-6-automation` at commit `aa921bb`.

This repo is the current cloud and testing build, deployed on Laravel Cloud. It is **not** the barangay hall's local deployment repo. This document describes what this repo contains, so that a separate deployment repo can be compared against it and features can be added or left out one at a time.

Conventions:

- File paths are relative to the repo root.
- **"Unverified"** marks anything not confirmed by reading code or data.
- Secrets are never shown. Only env variable names are given.

---

## Table of contents

1. Project overview, users, roles and permissions
2. Tech stack and versions
3. Directory structure
4. Database schema
5. Feature inventory
6. Cross-feature dependencies: what is safe to strip
7. Deployment: Laravel Cloud and local (XAMPP/offline)
8. Authentication and security
9. Known issues, quirks and hacks
10. Running it locally

---

## 1. Project overview, users, roles and permissions

### What the system does

RBIM is a barangay census and records system. Staff can:

- register households and their residents;
- record nine profiling sections per resident;
- verify residents;
- issue printable certificates;
- view dashboards and resident flags;
- generate reports;
- manage users, personnel, settings, logs and database backups.

### Architecture

- **Backend:** a Laravel JSON API under `/api/v1`.
- **Frontend:** a Vue 3 single-page app served from one Blade view.
- **Auth:** Sanctum stateful (cookie) authentication.

### Roles

Roles live in the `role` table. Name constants are in `app/Models/UserManagement/Role.php`.

| role_id | role_name | Code constant | Purpose |
|---|---|---|---|
| 1 | Encoder | `Role::ENCODER` | Day-to-day data entry: create, update and view all profiling modules; create, edit and view certificates. |
| 2 | Admin | `Role::ADMIN` | Everything Encoder has, plus reports, settings, log retention, audit log view, backup export, and lookup deletes. Counts as a **system administrator**. |
| 3 | Super Admin | `Role::SUPER_ADMIN` | Users, roles, personnel, settings, logs, backup export and restore. **Has no resident or certificate permissions by itself.** Real accounts combine it with Encoder. Counts as a system administrator. |
| 4 | Non-Editing Staff | `Role::GUEST` | `.create` and `.view` on the profiling modules, plus `user.changepassword`. No update, delete or certificates, and cannot verify residents. Formerly named "Guest". |

How role checks work:

- A user can hold several roles through `user_role` (`user_id`, `role_id`, `enable`). Only rows with `enable = 1` count.
- Permissions resolve through `role_permission` and `permission`.
- Key methods on `app/Models/UserManagement/User.php`:
  - `hasPermission($permission)`: any enabled role grants the permission.
  - `isSystemAdministrator()`: Super Admin or Admin.
  - `canVerifyResidents()`: false for Non-Editing Staff unless they are also Super Admin; otherwise true for Admin or for anyone with `resident.update`.

### Permissions

There are 81 rows in the `permission` table. Names follow the pattern `<module>.<action>`.

| Module prefix | Actions |
|---|---|
| household, resident, economic, education, health, infanthealth, womanhealth (spelled with "woman"), sociocivic, migration, ctc, skills, pet census, lookups | create / update / view |
| certificate | create / edit / view |
| report | create / update / view |
| ethnicity, nationality, religion, street | delete |
| auditlog, userlog | view |
| backup | export / restore |
| personnel, pposition (personnel position), userrole, retention, setting | various |
| user | create, delete, resetpassword, updatestatus, view, changepassword |

The exact list is the `INSERT INTO permission` block in `database/rbim_defense.sql`. Role grants are in `INSERT INTO role_permission` (175 rows) in the same file.

### Seeded accounts

These come from the `user` table in `database/rbim_defense.sql`. Only usernames are listed; no passwords.

| username | Roles (user_role.enable) |
|---|---|
| ellen | Super Admin + Encoder (Admin row present but disabled) |
| laila | Admin (Encoder row present but disabled) |
| deborah | Encoder |
| lpfamorca, redomantay, rmcabanilla | Super Admin (demo or panel accounts, unverified) |

The `personnel_position` table also contains demo panel rows: "It Panel Sir Lambert", "It Panel Maam Rona" and "It Adviser Sir Ramel". These are probably not wanted in production.

---

## 2. Tech stack and versions

Versions come from `composer.lock` and `package-lock.json`.

### Backend

| Item | Version |
|---|---|
| PHP (composer constraint) | `^8.3`. The dev machine runs 8.4. |
| laravel/framework | v13.42.0 |
| laravel/sanctum | v4.4.0 |
| barryvdh/laravel-dompdf | v3.1.2 (dompdf v3.1.6). Used for certificate and report PDFs. |
| maatwebsite/excel | 4.0.6 (phpspreadsheet 5.11.0). Used for report, dashboard and backup Excel exports. |
| laravel/tinker | yes |

Dev packages: laravel/boost, laravel/pail, laravel/pao, laravel/pint, phpunit ^12.5, mockery, nunomaduro/collision, fakerphp/faker.

### Database

- MySQL 8 is the target. The cloud runs MySQL 8.4 with SSL and `ONLY_FULL_GROUP_BY`.
- Tests use SQLite (`phpunit.xml`).

### Frontend

| Item | Version |
|---|---|
| Node | 24 on the dev machine |
| Vue | ^3.5 |
| vue-router | ^5 |
| axios | yes |
| chart.js + vue-chartjs | yes |
| FontAwesome | yes |
| Vite | ^8 |
| laravel-vite-plugin | ^3.1 |
| Tailwind CSS | v4, via `@tailwindcss/vite` |

`package.json` also lists `"route": "^0.2.5"`. It is an odd dependency and may be unused (unverified).

---

## 3. Directory structure

```
app/
  Console/Commands/      PrepareRbimDatabase (rbim:prepare-database), PromoteTransients (rbim:promote-transients), SignRbimBackup (rbim:sign-backup)
  Enums/                 LookupType (maps lookups/{lookup} slugs to tables), etc.
  Exports/               ReportWorkbookExport, DatabaseWorkbookExport/SheetExport, dashboard exports
  Http/
    Controllers/         Authentication/, BarangayPersonnel/, DatabaseBackup/, HouseholdManagament/ (sic), LogRetention/, Logs/,
                         Lookups/, ResidentManagement/, SystemSetting/, UserManagement/, plus CertificateController,
                         CensusDashboardController, DashboardController, ReportController, ResidentFlagController
    Middleware/          EnforceSessionTimeout, EnsureSystemAdministrator, EnsureUserHasPermission
    Requests/            FormRequests per module (Certificate/Concerns/ValidatesCertificateInput.php, etc.)
  Models/                Audit/, Authentication/, BarangayPersonnel/, Certificate/, Concerns/, Geographic/, HouseholdManagement/,
                         Logs/, ResidentManagement/, Setting/, UserManagement/ (User.php, Role.php), Report.php, DatabaseBackup.php
  Policies/              one policy per module (permission-string checks)
  Providers/             AppServiceProvider, AuthServiceProvider (policies), RepositoryServiceProvider (interface bindings)
  Repositories/          Eloquent/query repositories; Interfaces/ holds the contracts
  Rules/                 ValidPwdIdNumber, ValidBarangayContactNumber, ValidDefaultPassword, CurrentAdministratorPassword, ValidPersonnelName
  Services/              business logic per module, plus CertificateService, LowIncomeService, ResidentFlagService, ReportService,
                         CensusDashboardService, DashboardService
  Support/               CertificateRules (pure eligibility rules), HouseholdAgeOrder, BackupSigner, StreamingXlsxWriter,
                         CensusStatisticCatalog, PersonnelEligibility, PunongBarangayName, ApiExceptionMessage, etc.
bootstrap/app.php        routing, middleware aliases, statefulApi(), JSON exception rendering
config/                  standard Laravel config, plus census_statistics.php, certificate_types.php, certificates.php,
                         database_backup.php, report_categories.php, report_columns.php
database/
  *.sql                  SQL dumps: the real schema source (see section 4)
  migrations/            35 early or partial migrations: NOT a complete schema
  seeders/               reference-data seeders (see section 4)
  factories/UserFactory.php
docs/                    RBIM-Automation-Plan.md, SYSTEM_DEFENSE_GUIDE.md, HANDOFF-Automation.md
php-conf.d/pdo_mysql.ini dev-machine PHP ini that enables pdo_mysql (hardcoded Windows ext path)
resources/
  certificates/logos/    bagong_pilipinas.png, city_of_baguio.png, happy_hallow.png
  css/                   Tailwind entry
  js/                    Vue SPA: App.vue, router/index.js, pages/, components/, composables/ (useAuth.js), services/http.js, utils/
  views/                 app.blade.php (SPA shell), certificates/ (show, exact, partials), reports/ (export, master-list),
                         backups/records.blade.php, welcome.blade.php
routes/                  web.php (SPA catch-all), api.php (all /api/v1 routes), console.php (scheduler)
tests/                   Feature/ and Unit/ (PHPUnit, SQLite)
serve.bat                runs `php artisan serve` with PHP_INI_SCAN_DIR=php-conf.d
Brgy-RBIM-API.postman_collection.json
```

Stray files in the repo root: `done` and `echo` (empty or accidental), and certificate template images and PDFs used as design references.

---

## 4. Database schema

### Source of truth: SQL dumps, not migrations

- The working database is loaded from a SQL dump. `php artisan migrate` does **not** build a working database.
- `database/migrations/` has only 35 files. They create users, jobs, the auth, role and log tables, and a handful of later column changes. Those tables are already in the dumps.
- Schema changes on this project are made by editing the dumps directly and applying a matching SQL script to the cloud database.

| File | Status |
|---|---|
| `database/rbim_defense.sql` | **Newest schema (92 tables), matches cloud.** **Untracked in git**: present on disk, not committed. The schema below was extracted from it. |
| `database/brgy_defense-U.sql` | Tracked. Same 92-table schema as rbim_defense.sql. |
| `database/brgy_deployment.sql` | Tracked. **Older, stale schema.** For example, the certificate tables differ, and it lacks the low-income dependent and flag-snooze tables and the verification columns. Kept in sync for some recent edits, but not a reliable full copy. |
| `database/brgy_rbim (populated & merged from UT4).sql` | Tracked. Older populated dump. Stale. |
| `database/happy_hallow_census_backup.sql` | Tracked. An older backup (contents unverified). |

The most recent full data export (cloud wipe and re-import on 2026-12-13, about 1,299 residents) lives outside the repo, on the developer machine. Row counts below are from `rbim_defense.sql`, not from the live cloud.

### Database objects in the dump besides tables

Triggers:

- `trg_personnel_dob_insert` on `barangay_personnel`.
- `trg_resident_birthdate_insert` and `trg_resident_birthdate_update` on `resident`.
- All three reject a date of birth in the future. Importing the dump requires the SUPER or TRIGGER privilege.

### Tables NOT in the dump

`migrations`, `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `password_reset_tokens` and `personal_access_tokens` are not in the dump.

The app runs without them in its default config: sessions and cache use file drivers, nothing is queued, and Sanctum is cookie-based. If you set `QUEUE_CONNECTION=database` or a database session or cache driver, create those tables first, for example with `php artisan queue:table` and similar commands, or with the two `0001_01_01_*` migrations (unverified whether those run cleanly against the dump).

### Lookup and seed data (in the dump)

| Table | Values |
|---|---|
| `role` | 1 Encoder, 2 Admin, 3 Super Admin, 4 Non-Editing Staff |
| `user_status` (has `can_login`) | Active (can log in), Disabled, Locked, Suspended, Inactive |
| `login_status` | 1 Success, 2 Invalid Password, 3 Invalid Username, 4 Account Locked |
| `action` | Create, Update, View, Print, Export, Backup, Restore |
| `personnel_status` | 5 rows, 1 = Active (others: Inactive, Resigned, Retired, On Leave) |
| `type_of_certificate` | 1 Residency, 2 Clearance, 3 First Time Job Seeker, 4 Low Income (with amount), 6 Solo Parent, 7 Low Income, 8 Death, 9 Good Moral. There is no id 5; "oath" (FTJS page 2) is config-only. |
| `resident_status` | Active, Moved Out, Deceased, Archive |
| `resident_type` | Non-Migrant, Migrant, Transient |
| `household_status` | Active, Inactive, Archive |
| `supporting_document` | 11 rows (used for household-head reasons and solo parent) |

PSGC geography tables:

- `country` (1 row), `province` (51), `municipality_city` (966), `barangay` (24,108).
- `staging_psgc` (24,172) is a raw import staging table.

Other lookups: clan, street, sex, suffix, marital_status, relationship_to_hh, nationality, religion, ethnicity, the health, education, economic and housing lookups, and the pet specie and breed tables.

`system_setting` holds 16 keys (`setting_key` / `setting_value` varchar(45)):

- city_name, barangay_name, barangay_code, barangay_address, barangay_contact_no, barangay_email
- default_password *(plaintext default password for new users; value not reproduced here)*
- password_min_length, max_login_attempts, account_lockout_minutes, session_timeout_minutes
- audit_log_retention_days, user_log_retention_days
- punong_barangay_signature
- low_income_family_size, low_income_annual_threshold

### Seeders

`database/seeders/`:

- `DatabaseSeeder` calls, in order: UserStatusSeeder, LoginStatusSeeder, ActionSeeder, PersonnelPositionSeeder, PersonnelStatusSeeder, RoleSeeder, SystemSettingSeeder, SystemAdministrationPermissionSeeder. These seed only auth and system reference data. They do NOT build the profiling lookups or PSGC, so the dump is still required.
- `GuestUserSeeder` (run manually): creates username `guest` with role_id 4 and a hardcoded temporary password in the seeder source. **Do not ship this on a real deployment.**
- `DashboardDemoSeeder` (run manually): demo households and residents, house numbers 9001 and up. Remove them with `php artisan tinker --execute="Database\Seeders\DashboardDemoSeeder::purge();"`.

### Commands that touch schema or data

- `php artisan rbim:prepare-database [--pretend]`:
  - seeds id 0 "Not applicable" rows in the work-status, health-insurance, facility-visited, facility-visit-reason, family-planning ("None") and source-of-FP lookups;
  - widens `health.pwd_id_number` and `sociocivic.ncsc_rrn_id_number` from INT to VARCHAR.
  - Whether it has been run on cloud is unverified. The dump still shows both columns as `int`.
- `php artisan rbim:promote-transients`: promotes Transient → Migrant after 6 months. Scheduled daily at 00:05 in `routes/console.php`, and also run when the dashboard loads.
- `php artisan rbim:sign-backup <file>`: re-signs an edited SQL backup with APP_KEY (HMAC) so the Restore page accepts it. Prompts for the key.

### Full table listing

All 92 tables in `database/rbim_defense.sql`. Notation:

- `NN` = NOT NULL; `AI` = AUTO_INCREMENT.
- FKs are written `col→table.col`.
- Row counts are dump rows.
- No `created_at`/`updated_at` columns unless listed; most models set `$timestamps = false`.

- **`action`** (7 rows in dump) — PK `action_id`; columns: `action_id int NN AI`; `action varchar(45) NN`
- **`audit_log`** (71 rows in dump) — PK `audit_id`; columns: `audit_id int NN AI`; `user_id int NN`; `action_id int NN`; `record_id int NN`; `description varchar(255) NN`; `old_value varchar(45)`; `new_value varchar(45) NN`; `performed_at datetime NN DEFAULT CURRENT_TIMESTAMP`; `target varchar(45) NN`; `entity varchar(45) NN` — FKs: action_id→action.action_id, user_id→user.user_id
- **`audit_log_archive`** (0 rows in dump) — PK `audit_id`; columns: `audit_id int NN`; `user_id int NN`; `action_id int NN`; `record_id int NN`; `description varchar(255) NN`; `old_value varchar(45)`; `new_value varchar(45) NN`; `performed_at datetime NN`; `target varchar(45) NN`; `entity varchar(45) NN`; `archived_at datetime NN DEFAULT CURRENT_TIMESTAMP`; `archived_by int NN` — FKs: action_id→action.action_id, archived_by→user.user_id, user_id→user.user_id
- **`barangay`** (24108 rows in dump) — PK `barangay_id`; columns: `barangay_id int NN AI`; `municipality_city_id int NN`; `barangay_name varchar(60) NN` — FKs: municipality_city_id→municipality_city.municipality_city_id — UNIQUE KEY uq_barangay_municipality_city (barangay_name,municipality_city_id) USING BTREE
- **`barangay_personnel`** (11 rows in dump) — PK `personnel_id`; columns: `personnel_id int NN AI`; `position_id int NN`; `sex_id int NN`; `personnel_status_id int NN DEFAULT '1'`; `personnel_suffix_id int NN`; `personnel_last_name varchar(100) NN`; `personnel_first_name varchar(100) NN`; `personnel_middle_name varchar(100)`; `personnel_date_of_birth date NN` — FKs: personnel_suffix_id→suffix.suffix_id, position_id→personnel_position.position_id, sex_id→sex.sex_id, personnel_status_id→personnel_status.personnel_status_id
- **`birth_attendant`** (4 rows in dump) — PK `birth_attendant_id`; columns: `birth_attendant_id int NN AI`; `birth_attendant varchar(60) NN` — UNIQUE KEY uq_birth_attendant (birth_attendant)
- **`breed`** (5 rows in dump) — PK `breed_id`; columns: `breed_id int NN AI`; `breed varchar(45) NN`; `specie_id int` — FKs: specie_id→specie.specie_id — UNIQUE KEY uq_breed (breed); UNIQUE KEY uq_specie (breed,specie_id)
- **`building_house_type`** (6 rows in dump) — PK `building_house_type_id`; columns: `building_house_type_id int NN AI`; `building_house_type varchar(45) NN`
- **`certificate`** (0 rows in dump) — PK `certificate_id`; columns: `certificate_id int NN AI`; `type_of_certificate_id int NN`; `issuer_id int NN`; `resident_id int NN`; `resident_marital_status_id int NN`; `resident_gender_id int NN`; `brgy_captain_id int NN`; `purpose_of_request varchar(100) NN`; `representative_name varchar(100)`; `representative_relationship varchar(45)`; `representative_pronouns varchar(45)`; `date_of_issue datetime NN DEFAULT CURRENT_TIMESTAMP`; `representative_resident_id int`; `verifier_resident_id int`; `verifier_id_type varchar(45)`; `verifier_id_number varchar(45)`; `verifier_letter_presented tinyint(1) NN DEFAULT '0'` — FKs: brgy_captain_id→barangay_personnel.personnel_id, type_of_certificate_id→type_of_certificate.type_of_certificate_id, issuer_id→user.user_id, resident_id→resident.resident_id, resident_gender_id→resident.resident_id, resident_marital_status_id→resident.resident_id
- **`certificate_solo_parent`** (0 rows in dump) — PK `certificate_solo_parent_id`; columns: `certificate_solo_parent_id int NN`; `certificate_id int NN`; `social_service_kagawad_id int NN`; `president_name_id int NN`; `president_address varchar(255) NN`; `neighbor_name varchar(100) NN`; `neighbor_address varchar(255) NN`; `circumstance varchar(120) NN`; `supporting_document_id int` — FKs: social_service_kagawad_id→barangay_personnel.personnel_id, president_name_id→barangay_personnel.personnel_id, certificate_id→certificate.certificate_id, supporting_document_id→supporting_document.supporting_document_id
- **`certificate_solo_parent_child`** (0 rows in dump) — PK `certificate_solo_parent_child_id`; columns: `certificate_solo_parent_child_id int NN AI`; `certificate_solo_parent_id int NN`; `child_name varchar(100) NN`; `date_of_birth date NN` — FKs: certificate_solo_parent_id→certificate_solo_parent.certificate_solo_parent_id
- **`child_hhm_died`** (0 rows in dump) — PK `child_hhm_died_id`; columns: `child_hhm_died_id int NN AI`; `household_question_id int NN`; `sex_id int NN`; `age int NN`; `cause_of_death varchar(45) NN`
- **`clan`** (6 rows in dump) — PK `clan_id`; columns: `clan_id int NN AI`; `clan_name varchar(45) NN`
- **`common_disease`** (0 rows in dump) — PK ``; columns: `common_disease_id int NN`; `household_question_id int NN`
- **`common_disease_cause_death_in_brgy`** (3 rows in dump) — PK `common_disease_id`; columns: `common_disease_id int NN AI`; `common_disease varchar(60) NN` — UNIQUE KEY uq_common_disease (common_disease)
- **`community_tax_cert`** (0 rows in dump) — PK `community_tax_cert`; columns: `community_tax_cert int NN AI`; `resident_id int NN`; `has_valid_ctc tinyint(1) NN`; `ctc_issued_here tinyint(1) NN` — FKs: resident_id→resident.resident_id
- **`construction_material_outer_wall`** (10 rows in dump) — PK `construction_material_outer_wall_id`; columns: `construction_material_outer_wall_id int NN AI`; `construction_material_outer_wall varchar(45) NN`
- **`country`** (1 rows in dump) — PK `country_id`; columns: `country_id int NN AI`; `country_name varchar(60) NN` — UNIQUE KEY uq_country (country_name)
- **`current_enrollment_status`** (3 rows in dump) — PK `current_enrollment_status_id`; columns: `current_enrollment_status_id int NN AI`; `current_enrollement_status varchar(45) NN`
- **`death_certificate`** (0 rows in dump) — PK `death_certificate_id`; columns: `death_certificate_id int NN AI`; `certificate_id int NN`; `ethnicity_id int NN`; `date_of_death date NN`; `place_of_death varchar(60) NN`; `cause_of_death varchar(60) NN` — FKs: ethnicity_id→ethnicity.ethnicity_id, certificate_id→certificate.certificate_id
- **`disability`** (6 rows in dump) — PK `disability_id`; columns: `disability_id int NN AI`; `disability varchar(60) NN` — UNIQUE KEY uq_disability (disability)
- **`economic`** (892 rows in dump) — PK `economic_id`; columns: `economic_id int NN AI`; `monthly_income decimal(10,2)`; `source_of_income_id int`; `status_of_work_business_id int`; `place_of_work_business varchar(45)`; `resident_id int NN` — FKs: resident_id→resident.resident_id, source_of_income_id→source_of_income.source_of_income_id, status_of_work_business_id→status_of_work_business.status_of_work_business_id
- **`education`** (0 rows in dump) — PK `education_id`; columns: `education_id int NN AI`; `resident_id int NN`; `highest_lvl_of_educ_id int NN`; `current_enrollement_status_id int NN`; `school_lvl_id int NN`; `place_of_school_brgy_id int`; `school_id int` — FKs: school_lvl_id→school_lvl.school_lvl_id, current_enrollement_status_id→current_enrollment_status.current_enrollment_status_id, highest_lvl_of_educ_id→highest_lvl_of_educ.highest_lvl_of_educ_id, resident_id→resident.resident_id, place_of_school_brgy_id→barangay.barangay_id
- **`ethnicity`** (55 rows in dump) — PK `ethnicity_id`; columns: `ethnicity_id int NN AI`; `ethnicity varchar(100) NN` — UNIQUE KEY uq_ethnicity (ethnicity)
- **`facility_visit_reason`** (8 rows in dump) — PK `facility_visit_reason_id`; columns: `facility_visit_reason_id int NN AI`; `facility_visit_reason varchar(45) NN`
- **`facility_visited_past_12mos`** (8 rows in dump) — PK `facility_visited_past_12mos_id`; columns: `facility_visited_past_12mos_id int NN AI`; `facility_visited_past_12mos varchar(45) NN`
- **`family_planning_method`** (11 rows in dump) — PK `family_planning_method_id`; columns: `family_planning_method_id int NN AI`; `family_planning_method varchar(45) NN`
- **`female_hhm_died`** (0 rows in dump) — PK `female_hhm_died_id`; columns: `female_hhm_died_id int NN AI`; `household_question_id int NN`; `age int NN`; `cause_of_death varchar(45) NN` — FKs: household_question_id→household_questions.household_questions_id
- **`fuel_type`** (5 rows in dump) — PK `fuel_type_id`; columns: `fuel_type_id int NN AI`; `fuel_type varchar(45) NN`
- **`health`** (0 rows in dump) — PK `health_id`; columns: `health_id int NN AI`; `resident_id int NN`; `health_insurance_id int NN`; `facility_visited_past_12mos_id int NN`; `facility_visit_reason_id int NN`; `disability_id int NN`; `pwd_id_number int` — FKs: disability_id→disability.disability_id, facility_visit_reason_id→facility_visit_reason.facility_visit_reason_id, facility_visited_past_12mos_id→facility_visited_past_12mos.facility_visited_past_12mos_id, health_insurance_id→health_insurance.health_insurance_id, resident_id→resident.resident_id
- **`health_insurance`** (8 rows in dump) — PK `health_insurance_id`; columns: `health_insurance_id int NN AI`; `health_insurance varchar(45) NN`
- **`highest_lvl_of_educ`** (14 rows in dump) — PK `highest_lvl_of_educ_id`; columns: `highest_lvl_of_educ_id int NN AI`; `lvl_of_educ varchar(45) NN`
- **`household`** (324 rows in dump) — PK `household_id`; columns: `household_id int NN AI`; `clan_id int`; `street_id int NN`; `household_status_id int NN DEFAULT '1'`; `head_resident_id int NN`; `number_of_house_story int`; `number_of_basement_level int`; `house_number varchar(45)`; `registration_date datetime NN DEFAULT CURRENT_TIMESTAMP` — FKs: clan_id→clan.clan_id, head_resident_id→resident.resident_id, household_status_id→household_status.household_status_id, street_id→street.street_id
- **`household_questions`** (0 rows in dump) — PK `household_questions_id`; columns: `household_questions_id int NN AI`; `household_id int NN`; `ownership_of_housing_unit_id int NN`; `ownership_of_lot_id int NN`; `fuel_type_for_lighting_id int NN`; `fuel_type_for_cooking_id int NN`; `main_source_drinking_water_id int NN`; `kitchen_garbage_disposal_id int NN`; `toilet_facility_type_id int NN`; `type_of_building_house_id int NN`; `construction_material_outer_wall_id int NN`; `perform_garbage_seggragation tinyint(1) NN` — FKs: construction_material_outer_wall_id→construction_material_outer_wall.construction_material_outer_wall_id, kitchen_garbage_disposal_id→kitchen_garbage_disposal.kitchen_garbage_disposal_id, ownership_of_lot_id→ownership_type.ownership_type_id, ownership_of_housing_unit_id→ownership_type.ownership_type_id, type_of_building_house_id→building_house_type.building_house_type_id, household_id→household.household_id, fuel_type_for_cooking_id→fuel_type.fuel_type_id, fuel_type_for_lighting_id→fuel_type.fuel_type_id, toilet_facility_type_id→toilet_facility_type.toilet_facility_type_id, main_source_drinking_water_id→water_source.water_source_id
- **`household_status`** (3 rows in dump) — PK `household_status_id`; columns: `household_status_id int NN AI`; `household_status varchar(45) NN`
- **`immunization`** (5 rows in dump) — PK `immunization_id`; columns: `immunization_id int NN AI`; `immunization varchar(60) NN` — UNIQUE KEY uq_immunization (immunization)
- **`infant_health`** (0 rows in dump) — PK `infant_health_id`; columns: `infant_health_id int NN AI`; `resident_id int NN`; `place_of_delivery_id int NN`; `birth_attendant_id int NN`; `immunization_id int NN` — FKs: birth_attendant_id→birth_attendant.birth_attendant_id, place_of_delivery_id→place_of_delivery.place_of_delivery_id, immunization_id→immunization.immunization_id, resident_id→resident.resident_id
- **`intend_to_stay_5yrs_from_now`** (0 rows in dump) — PK `intend_to_stay_id`; columns: `intend_to_stay_id int NN AI`; `intend_to_stay_brgy_id int NN`; `household_question_id int NN` — FKs: household_question_id→household_questions.household_questions_id, intend_to_stay_brgy_id→barangay.barangay_id
- **`kitchen_garbage_disposal`** (6 rows in dump) — PK `kitchen_garbage_disposal_id`; columns: `kitchen_garbage_disposal_id int NN AI`; `kitchen_garbage_disposal varchar(45) NN`
- **`login_status`** (4 rows in dump) — PK `login_status_id`; columns: `login_status_id int NN AI`; `login_status varchar(45) NN`
- **`low_income_certificate`** (0 rows in dump) — PK `low_income_certificate_id`; columns: `low_income_certificate_id int NN AI`; `certificate_id int NN`; `include_income_amount tinyint(1) NN`; `stated_income_amount decimal(10,2)`; `resident_since date`; `family_size tinyint UNSIGNED`; `annual_income decimal(12,2)` — FKs: certificate_id→certificate.certificate_id
- **`low_income_certificate_dependent`** (0 rows in dump) — PK `low_income_certificate_dependent_id`; columns: `low_income_certificate_dependent_id int NN AI`; `low_income_certificate_id int NN`; `resident_id int`; `dependent_name varchar(100) NN` — FKs: low_income_certificate_id→low_income_certificate.low_income_certificate_id, resident_id→resident.resident_id
- **`marital_status`** (7 rows in dump) — PK `marital_status_id`; columns: `marital_status_id int NN AI`; `marital_status varchar(45) NN`
- **`migration`** (0 rows in dump) — PK `migration_id`; columns: `migration_id int NN AI`; `resident_id int NN`; `resident_type_id int NN`; `reason_for_leaving_id int NN`; `reason_for_transfer_id int NN`; `date_of_transfer_in_brgy date NN`; `will_return_to_previous_residence tinyint(1) NN`; `duration_of_stay date`; `promoted_to_migrant_on date` — FKs: resident_id→resident.resident_id, reason_for_leaving_id→reason_for_leaving.reason_for_leaving_id, reason_for_transfer_id→reason_for_transfer.reason_for_transfer_id, resident_type_id→resident_type.resident_type_id
- **`municipality_city`** (966 rows in dump) — PK `municipality_city_id`; columns: `municipality_city_id int NN AI`; `province_id int NN`; `municipality_city_name varchar(60) NN` — FKs: province_id→province.province_id — UNIQUE KEY uq_municipality_city_province (municipality_city_name,province_id)
- **`nationality`** (5 rows in dump) — PK `nationality_id`; columns: `nationality_id int NN AI`; `nationality varchar(100) NN` — UNIQUE KEY uq_nationality (nationality)
- **`ownership_type`** (4 rows in dump) — PK `ownership_type_id`; columns: `ownership_type_id int NN AI`; `ownership_type varchar(45) NN`
- **`permission`** (81 rows in dump) — PK `permission_id`; columns: `permission_id int NN AI`; `permission varchar(45) NN` — UNIQUE KEY uq_permission (permission) USING BTREE
- **`personnel_position`** (11 rows in dump) — PK `position_id`; columns: `position_id int NN AI`; `position_name varchar(45) NN` — UNIQUE KEY uq_position (position_name)
- **`personnel_status`** (5 rows in dump) — PK `personnel_status_id`; columns: `personnel_status_id int NN AI`; `personnel_status varchar(45) NN`
- **`pet_census`** (0 rows in dump) — PK `pet_census_id`; columns: `pet_census_id int NN AI`; `household_id int NN`; `breed_id int NN`; `sex_id int NN`; `pet_status_id int NN DEFAULT '1'`; `pet_date_of_birth date`; `is_spay_neuter tinyint(1) NN`; `rabies_vaccination_date date` — FKs: breed_id→breed.breed_id, sex_id→sex.sex_id, household_id→household.household_id, pet_status_id→pet_status.pet_status_id
- **`pet_status`** (2 rows in dump) — PK `pet_status_id`; columns: `pet_status_id int NN AI`; `pet_status varchar(45) NN`
- **`place_of_delivery`** (4 rows in dump) — PK `place_of_delivery_id`; columns: `place_of_delivery_id int NN AI`; `place_of_delivery varchar(60) NN` — UNIQUE KEY uq_place_of_delivery (place_of_delivery)
- **`primary_need`** (0 rows in dump) — PK ``; columns: `primary_need_id int NN`; `household_question_id int NN` — FKs: household_question_id→household_questions.household_questions_id, primary_need_id→primary_need_of_brgy.primary_need_id
- **`primary_need_of_brgy`** (3 rows in dump) — PK `primary_need_id`; columns: `primary_need_id int NN AI`; `primary_need varchar(60) NN` — UNIQUE KEY uq_primary_need (primary_need)
- **`province`** (51 rows in dump) — PK `province_id`; columns: `province_id int NN AI`; `country_id int NN`; `province_name varchar(60) NN` — FKs: country_id→country.country_id — UNIQUE KEY uq_province (province_name); UNIQUE KEY uq_province_in_country (province_name,country_id)
- **`reason_for_leaving`** (16 rows in dump) — PK `reason_for_leaving_id`; columns: `reason_for_leaving_id int NN AI`; `reason_for_leaving varchar(45) NN`
- **`reason_for_transfer`** (6 rows in dump) — PK `reason_for_transfer_id`; columns: `reason_for_transfer_id int NN AI`; `reason_for_transfer varchar(45) NN`
- **`relationship_to_hh`** (26 rows in dump) — PK `relationship_to_hh_id`; columns: `relationship_to_hh_id int NN AI`; `relationship_to_hh varchar(45) NN`
- **`religion`** (30 rows in dump) — PK `religion_id`; columns: `religion_id int NN AI`; `religion varchar(100) NN` — UNIQUE KEY uq_religion (religion)
- **`resident`** (1292 rows in dump) — PK `resident_id`; columns: `resident_id int NN AI`; `relationship_to_hh_id int`; `sex_id int`; `birth_city_municipality_id int`; `birth_province_id int`; `birth_country_id int`; `nationality_id int`; `religion_id int`; `ethnicity_id int`; `marital_status_id int`; `clan_id int`; `resident_status_id int NN DEFAULT '1'`; `household_id int NN`; `suffix_id int NN`; `last_name varchar(100) NN`; `first_name varchar(100) NN`; `middle_name varchar(100)`; `date_of_birth date`; `id_type varchar(45)`; `id_number varchar(45)`; `verifier_resident_id int`; `verification_status varchar(20) NN DEFAULT 'Verified'`; `verified_at datetime`; `verified_by_user_id int`; `head_reason varchar(255)`; `head_supporting_document_id int` — FKs: ethnicity_id→ethnicity.ethnicity_id, birth_city_municipality_id→municipality_city.municipality_city_id, birth_country_id→country.country_id, birth_province_id→province.province_id, nationality_id→nationality.nationality_id, marital_status_id→marital_status.marital_status_id, religion_id→religion.religion_id, relationship_to_hh_id→relationship_to_hh.relationship_to_hh_id, clan_id→clan.clan_id, sex_id→sex.sex_id, suffix_id→suffix.suffix_id, household_id→household.household_id, resident_status_id→resident_status.resident_status_id
- **`resident_flag_snooze`** (0 rows in dump) — PK `snooze_id`; columns: `snooze_id int NN AI`; `resident_id int NN`; `flag_type varchar(45) NN`; `snoozed_until date NN`; `snoozed_by_user_id int`; `created_at datetime NN DEFAULT CURRENT_TIMESTAMP` — UNIQUE KEY uq_resident_flag (resident_id,flag_type)
- **`resident_status`** (4 rows in dump) — PK `resident_status_id`; columns: `resident_status_id int NN AI`; `resident_status varchar(45) NN`
- **`resident_type`** (3 rows in dump) — PK `resident_type_id`; columns: `resident_type_id int NN AI`; `resident_type varchar(45) NN`
- **`role`** (4 rows in dump) — PK `role_id`; columns: `role_id int NN AI`; `role_name varchar(45) NN`
- **`role_permission`** (175 rows in dump) — PK `role_permission_id`; columns: `role_permission_id int NN AI`; `role_id int NN`; `permission_id int NN` — FKs: role_id→role.role_id, permission_id→permission.permission_id — UNIQUE KEY uq_permission_assignment (role_id,permission_id)
- **`school`** (0 rows in dump) — PK `school_id`; columns: `school_id int NN AI`; `school_name varchar(150) NN` — UNIQUE KEY uq_school_name (school_name)
- **`school_lvl`** (7 rows in dump) — PK `school_lvl_id`; columns: `school_lvl_id int NN AI`; `school_lvl varchar(45) NN`
- **`sex`** (3 rows in dump) — PK `sex_id`; columns: `sex_id int NN AI`; `sex varchar(10) NN`
- **`skill_type`** (19 rows in dump) — PK `skill_type_id`; columns: `skill_type_id int NN AI`; `skill_type varchar(60) NN` — UNIQUE KEY uq_skill_type (skill_type)
- **`skills_development`** (0 rows in dump) — PK `skills_development_id`; columns: `skills_development_id int NN AI`; `resident_id int NN`; `skill_type_id int NN`; `skills_development_training_id int NN` — FKs: resident_id→resident.resident_id, skill_type_id→skill_type.skill_type_id, skills_development_training_id→skills_development_training.skills_development_training_id
- **`skills_development_training`** (0 rows in dump) — PK `skills_development_training_id`; columns: `skills_development_training_id int NN AI`; `skills_development_training varchar(60) NN` — UNIQUE KEY uq_skills (skills_development_training)
- **`sociocivic`** (0 rows in dump) — PK `sociocivic_id`; columns: `sociocivic_id int NN AI`; `resident_id int NN`; `solo_parent_status_id int NN`; `solo_parent_id_number varchar(45)`; `registered_barangay_voter varchar(45)`; `ncsc_rrn_id_number int`; `osca_id_number varchar(45)` — FKs: resident_id→resident.resident_id, solo_parent_status_id→solo_parent_status.solo_parent_status_id
- **`solo_parent_status`** (3 rows in dump) — PK `solo_parent_status_id`; columns: `solo_parent_status_id int NN AI`; `solo_parent_status varchar(45) NN`
- **`source_of_fp_method`** (6 rows in dump) — PK `source_of_fp_method_id`; columns: `source_of_fp_method_id int NN AI`; `source_of_fp_method varchar(45) NN`
- **`source_of_income`** (5 rows in dump) — PK `source_of_income_id`; columns: `source_of_income_id int NN AI`; `source_of_income varchar(45) NN`
- **`specie`** (2 rows in dump) — PK `specie_id`; columns: `specie_id int NN AI`; `specie varchar(45) NN`
- **`staging_psgc`** (24172 rows in dump) — PK ``; columns: `province varchar(255) NN`; `municipality varchar(255) NN`; `barangay varchar(255) NN`
- **`status_of_work_business`** (8 rows in dump) — PK `status_of_work_business_id`; columns: `status_of_work_business_id int NN AI`; `status_of_work_business varchar(45) NN`
- **`street`** (4 rows in dump) — PK `street_id`; columns: `street_id int NN AI`; `street_name varchar(45) NN` — UNIQUE KEY uq_street (street_name)
- **`suffix`** (12 rows in dump) — PK `suffix_id`; columns: `suffix_id int NN AI`; `suffix varchar(10) NN`
- **`supporting_document`** (11 rows in dump) — PK `supporting_document_id`; columns: `supporting_document_id int NN AI`; `supporting_document_name varchar(150) NN` — UNIQUE KEY uq_supporting_document_name (supporting_document_name)
- **`system_setting`** (16 rows in dump) — PK `setting_id`; columns: `setting_id int NN AI`; `setting_key varchar(45) NN`; `setting_value varchar(45) NN`; `data_type varchar(45) NN`; `description varchar(255) NN` — UNIQUE KEY uq_setting_key (setting_key)
- **`toilet_facility_type`** (7 rows in dump) — PK `toilet_facility_type_id`; columns: `toilet_facility_type_id int NN AI`; `toilet_facility_type varchar(45) NN`
- **`type_of_certificate`** (8 rows in dump) — PK `type_of_certificate_id`; columns: `type_of_certificate_id int NN AI`; `type_of_certificate varchar(45) NN`
- **`user`** (6 rows in dump) — PK `user_id`; columns: `user_id int NN AI`; `personnel_id int`; `user_status_id int NN DEFAULT '1'`; `username varchar(100) NN`; `password_hash varchar(255) NN`; `must_change_password tinyint(1) NN DEFAULT '1'`; `avatar_path varchar(255)`; `avatar_preset varchar(10)`; `created_at datetime NN DEFAULT CURRENT_TIMESTAMP`; `dashboard_hidden_sections varchar(255)` — FKs: personnel_id→barangay_personnel.personnel_id, user_status_id→user_status.user_status_id — UNIQUE KEY uq_username (username); UNIQUE KEY uq_personnel (personnel_id)
- **`user_log`** (34 rows in dump) — PK `user_log_id`; columns: `user_log_id int NN AI`; `user_id int`; `login_status_id int NN`; `login_time datetime NN DEFAULT CURRENT_TIMESTAMP`; `logout_time datetime`; `ip_address varchar(45) NN`; `device varchar(45) NN` — FKs: user_id→user.user_id, login_status_id→login_status.login_status_id
- **`user_log_archive`** (0 rows in dump) — PK `user_log_id`; columns: `user_log_id int NN`; `user_id int`; `login_time datetime NN`; `logout_time datetime`; `login_status_id int NN`; `ip_address varchar(45) NN`; `device varchar(45) NN`; `archived_at datetime NN DEFAULT CURRENT_TIMESTAMP`; `archived_by int NN` — FKs: archived_by→user.user_id, login_status_id→login_status.login_status_id, user_id→user.user_id
- **`user_role`** (9 rows in dump) — PK `user_role_id`; columns: `user_role_id int NN AI`; `user_id int NN`; `role_id int NN`; `assigned_by int NN`; `assigned_at datetime NN DEFAULT CURRENT_TIMESTAMP`; `enable tinyint(1) NN` — FKs: assigned_by→user.user_id, user_id→user.user_id, role_id→role.role_id — UNIQUE KEY uq_role_assignment (user_id,role_id)
- **`user_status`** (5 rows in dump) — PK `user_status_id`; columns: `user_status_id int NN AI`; `user_status varchar(45) NN`; `can_login tinyint(1) NN`
- **`water_source`** (12 rows in dump) — PK `water_source_id`; columns: `water_source_id int NN AI`; `water_source varchar(45) NN`
- **`women_health`** (0 rows in dump) — PK `women_health_id`; columns: `women_health_id int NN AI`; `health_id int NN`; `family_planning_method_id int NN`; `source_of_fp_method_id int NN`; `number_pregnancies int NN`; `living_children int NN`; `have_intention_to_use_fp tinyint(1) NN` — FKs: family_planning_method_id→family_planning_method.family_planning_method_id, source_of_fp_method_id→source_of_fp_method.source_of_fp_method_id, health_id→health.health_id

### Key relationships

- `household.head_resident_id` → `resident` and `resident.household_id` → `household` are both NOT NULL, a circular reference. See section 9.
- Resident profiling sections:
  - One row per resident: `economic`, `education`, `health`, `infant_health`, `sociocivic`, `migration`, `community_tax_cert` and `skills_development`. There are unique indexes for "one record per parent" (migration `2026_10_29_150629`).
  - `women_health` hangs off `health.health_id`, not off `resident`.
- Certificate tables:
  - `certificate` is the parent row.
  - Child tables keyed by `certificate_id`: `certificate_solo_parent` (with `certificate_solo_parent_child`), `death_certificate`, `low_income_certificate` (with `low_income_certificate_dependent`).
  - `certificate.brgy_captain_id` → `barangay_personnel`; `issuer_id` → `user`.
- Resident verification:
  - Columns on `resident`: `id_type`, `id_number`, `verifier_resident_id`, `verification_status` (default 'Verified'), `verified_at`, `verified_by_user_id`.
  - Household-head fields: `head_reason`, `head_supporting_document_id`.
- Logs: `audit_log` and `user_log`, each with an `_archive` copy used by log retention.

---

## 5. Feature inventory

Each feature lists its backend routes, frontend page, tables and dependencies.

- All API routes are under `/api/v1` and behind `auth:sanctum` plus `session.timeout` unless stated otherwise.
- Policies check permission strings, so "permission X" means the policy requires X.
- Status values: **Complete** means working and in use on the cloud; **Partial** means it works but has known gaps; **Experimental** means new or not exercised much.

### F1. Authentication and session control — Complete

- **What it does:**
  - Username and password login with a lockout after N failed attempts.
  - Logs out on idle timeout, and allows one active session per user (a second login kicks the first).
  - Forced password change on first login; avatar upload or preset.
- **Routes:** `auth.login` (POST auth/login, public), `auth.logout`, `auth.me`, `auth.profile.avatar.update`, `auth.profile.avatar.show`, `auth.password.policy`, `auth.password.change`.
- **Backend:**
  - Controllers: `app/Http/Controllers/Authentication/AuthController.php`, `PasswordController.php`.
  - Service: `app/Services/Authentication/AuthenticationService.php`.
  - Repository: SessionRepository under `app/Repositories/Authentication/`.
  - Middleware: `app/Http/Middleware/EnforceSessionTimeout.php`.
- **Frontend:** `resources/js/pages/auth/LoginPage.vue`, `ChangePasswordPage.vue`, `resources/js/services/http.js` (CSRF and 419 retry), `App.vue` (client idle timer), `composables/useAuth.js`.
- **Tables:** user, user_status, user_role, role, permission, role_permission, user_log, login_status, system_setting, barangay_personnel (a personnel status check at login).
- **Depends on:** F12 (users and roles), F13 (settings: lockout and timeout values), F14 (user_log).

### F2. Household management — Complete

- **What it does:**
  - Registers a household (street, house number, clan, stories and basement levels) together with its head resident.
  - List, detail and edit screens.
  - Head assignment, including a reason and supporting document when the head is not the usual one.
  - Age-order check: children must be born after the head, parents before (`app/Support/HouseholdAgeOrder.php`).
- **Routes:** `households.index`, `.store`, `.show`, `.update`, `streets.index`, `streets.store`, `streets.destroy` (system.admin), `supporting-documents.index`, `.store`.
- **Backend:**
  - Controllers: `app/Http/Controllers/HouseholdManagament/HouseholdController.php`, `StreetController.php`.
  - Service: `app/Services/HouseholdManagement/HouseholdServices.php`.
  - Repositories: under `app/Repositories/HouseholdManagement/`.
- **Frontend:**
  - Pages: `pages/households/HouseholdsPage.vue`, `HouseholdRegisterPage.vue` (uses the sequential resident registration component), `HouseholdDetailPage.vue`, `HouseholdEncodingPage.vue`.
  - Router names: `households`, `household-register`, `household-detail`, `streets`.
- **Tables:** household, street, clan, household_status, resident, supporting_document.
- **Permissions:** household.create / update / view; street.delete.

### F3. Household questions (household questionnaire) — Complete, but unused in data

- **What it does:** a per-household survey covering water source, toilet facility, fuel type, garbage disposal, house type, wall material, ownership, deaths in household, common diseases and primary needs.
- **Routes:** `households.questions.store`, `household-questions.update`.
- **Backend:** `HouseholdManagament/HouseholdQuestionsController.php`.
- **Frontend:** `HouseholdQuestionsForm` on the register page.
- **Tables:** household_questions, child_hhm_died, female_hhm_died, common_disease, common_disease_cause_death_in_brgy, primary_need, primary_need_of_brgy, intend_to_stay_5yrs_from_now, water_source, toilet_facility_type, fuel_type, kitchen_garbage_disposal, building_house_type, construction_material_outer_wall, ownership_type.
- **Data:** 0 rows in the dump.
- **Safe to strip:** yes. Nothing else reads it except the dashboard tiles and statistics in F11, which read household questions (unverified which tiles).

### F4. Pet census — Complete, but unused in data

- **What it does:** a registry of household pets (species, breed, sex, status), with quick-add for species, breeds and sexes.
- **Routes:** `pet-census.index`, `.store`, `.update`, `species.store`, `breeds.store`, `sexes.store`.
- **Backend:** `HouseholdManagament/PetCensusController.php`, `PetLookupWriteController.php`.
- **Frontend:** `pages/households/HouseholdPetCensusPage.vue` (route `household-pet-census`).
- **Tables:** pet_census, specie, breed, pet_status, sex.
- **Safe to strip:** yes. Dashboard pet statistics use it; the `petsBySpecies` tests are already failing (section 9).

### F5. Resident management (core) — Complete

- **What it does:**
  - Resident create, list (search and filters), detail and edit.
  - Duplicate-person check, with `confirm_duplicate` to override.
  - Statuses: Active, Moved Out, Deceased, Archive.
  - Voter (18+) and SK voter (15–30) badges.
  - Demographic lookups.
- **Routes:** `residents.index`, `.store`, `.show`, `.update`.
- **Backend:**
  - Controller: `app/Http/Controllers/ResidentManagement/ResidentController.php`.
  - Service: `app/Services/ResidentManagement/ResidentServices.php`.
  - Repositories: under `app/Repositories/ResidentManagement/`.
- **Frontend:** `pages/residents/ResidentsPage.vue`, `ResidentRegisterPage.vue`, `ResidentDetailPage.vue` (routes `residents`, `resident-register`, `resident-detail`).
- **Tables:** resident plus lookups: sex, suffix, marital_status, relationship_to_hh, nationality, religion, ethnicity, clan, resident_status, country, province, municipality_city.
- **Permissions:** resident.create / update / view.

### F6. Resident verification — Complete (Phase 3, newer)

- **What it does:**
  - A resident is "For verification" until an ID type and number plus a verifier are recorded, which makes them "Verified" (blue check in the UI).
  - The verifier is chosen from household members first, then from the same clan.
  - Existing residents default to Verified (column default).
  - A head of household can be verified with an ID only, without a separate verifier.
  - Non-Editing Staff cannot verify (403 from the API; checkmark disabled in the UI) unless they also hold Super Admin.
- **Routes:** `residents.verifier-options`, `residents.verification.update`.
- **Backend:** `ResidentController::verifierOptions` / `updateVerification`, `app/Services/ResidentManagement/ResidentVerificationService.php`, `User::canVerifyResidents()`.
- **Frontend:** `ResidentVerificationPanel` component on resident detail; `useAuth.js` → `canVerifyResidents`.
- **Tables:** `resident` verification columns (section 4).
- **Required by:** F9 certificates (only Verified residents can request them; Death certificates are exempt) and F10 flags (pending_verification).

### F7. Resident profiling sections — Complete

There are nine sections, each self-contained, with the same pattern: `POST residents/{resident}/<section>` to create and `PATCH <section>/{id}` to update. Each has its own controller under `app/Http/Controllers/ResidentManagement/`, a service under `app/Services/ResidentManagement/`, a repository and a policy. The detail page renders them through `ResidentProfilingSectionFields`.

| # | Section | Routes | Tables | Permission prefix |
|---|---|---|---|---|
| F7a | Economic | residents.economic.store, economics.update | economic, source_of_income, status_of_work_business | economic |
| F7b | Education | residents.education.store, educations.update, schools.index/.store | education, school, highest_lvl_of_educ, current_enrollment_status, school_lvl, barangay (place of school) | education |
| F7c | Health | residents.health.store, health-records.update, disabilities.store, health-insurances.store, facilities-visited-past-12mos.store, facility-visit-reasons.store | health, disability, health_insurance, facility_visited_past_12mos, facility_visit_reason | health |
| F7d | Infant health | residents.infant-health.store, infant-health.update, places-of-delivery.store, birth-attendants.store, immunizations.store | infant_health, place_of_delivery, birth_attendant, immunization | infanthealth |
| F7e | Women's health | residents.women-health.store, women-health.update | women_health (FK to health), family_planning_method, source_of_fp_method | womanhealth |
| F7f | Socio-civic | residents.sociocivic.store, sociocivics.update | sociocivic, solo_parent_status | sociocivic |
| F7g | Migration | residents.migration.store, migrations.update | migration, resident_type, reason_for_leaving, reason_for_transfer | migration |
| F7h | CTC (community tax certificate) | residents.ctc.store, ctcs.update | community_tax_cert | ctc |
| F7i | Skills | residents.skills.store, skills.update, skill-types.store | skills_development, skills_development_training, skill_type | skills |

Section-specific notes:

- **Women's health** requires a Health record first (it copies `health_id`).
- **Migration** sets the resident type:
  - `app/Services/ResidentManagement/MigrationClassifier.php` classifies a resident as Transient if they have been here less than 6 months, otherwise Migrant.
  - `TransientPromotionService` and the `rbim:promote-transients` command promote Transients over time.
- **Certificates (F9)** need Migration for Residency, Clearance, FTJS and Low Income, and Economic for Low Income.
- **The Economic record** also feeds the FTJS job and income check and the low-income assessment.

### F8. Demographic lookups management — Complete

- **What it does:** list, add and delete nationalities, ethnicities, religions and streets.
- **Routes:** `nationalities.index/.store/.destroy`, `ethnicities.*`, `religions.*`, `streets.destroy`. Deletes require system.admin.
- **Backend:** controllers under `app/Http/Controllers/Lookups/`.
- **Frontend:** `pages/lookups/LookupManagementPage.vue` (routes `nationalities`, `ethnicities`, `religions`).
- **Generic read-only lookups:**
  - Endpoint `lookups.index` (`GET lookups/{lookup}`), mapped by the `LookupType` enum.
  - About 30 named aliases (clans.index, sexes.index, marital-statuses.index, and so on) on `LookupController`.
  - PSGC search and add: `lookups.provinces`, `lookups.municipalities`, `lookups.barangays` (GET and POST).
- **Required by:** almost every form. Keep it.

### F9. Certificate issuance — Complete (Phase 2, extended since)

- **What it does:**
  - Pick a type, pick a requester (with eligibility shown), fill in type-specific fields, preview as PDF, then issue.
  - History list and detail, and revise (PATCH).
  - Printed through dompdf on legal paper with logos and the Punong Barangay's name and signature.
- **Routes:**
  - `certificates.types`, `.history`, `.residents`, `.candidates`
  - `certificates.residents.history`, `.residents.eligibility`, `.residents.related`
  - `certificates.preview`, `.store`, `.update`, `.signature`
- **Backend:**
  - `app/Http/Controllers/CertificateController.php`
  - `app/Services/CertificateService.php` (`eligibility()`)
  - `app/Support/CertificateRules.php` (pure rules, unit tested)
  - `app/Services/LowIncomeService.php`
  - `app/Repositories/CertificateRepository.php`, `TypeOfCertificateRepository.php`
  - `app/Http/Requests/Certificate/Concerns/ValidatesCertificateInput.php`
  - `app/Policies/CertificatePolicy.php`
- **Models** (`app/Models/Certificate/`): Certificate, CertificateSoloParent, CertificateSoloParentChild, DeathCertificate, LowIncomeCertificate, LowIncomeCertificateDependent.
- **Config:**
  - `config/certificate_types.php`: per-type body text and the `kind` code. Kinds: residency, clearance, first_time_job_seeker, low_income_amount, solo_parent, low_income, oath (FTJS page 2), death, good_moral.
  - `config/certificates.php`: paper size, signature disk and path `signatures/punong_barangay.png` on the `local` disk, logo file names.
- **Views:** `resources/views/certificates/show.blade.php`, `exact.blade.php`, `partials/` (children, punong, punong-exact, stamp). Logos are in `resources/certificates/logos/`.
- **Frontend:** `pages/certificates/CertificatesPage.vue`, `CertificateHistoryPage.vue`, `CertificateHistoryDetailPage.vue`. Components: CertificateRecordForm (inline Migration or Economic entry), CertificateDemographicsForm, RelatedResidentPicker, HouseholdChildCombobox.
- **Tables:** certificate, type_of_certificate, certificate_solo_parent(+_child), death_certificate, low_income_certificate(+_dependent), supporting_document, barangay_personnel.
- **Permissions:** certificate.create / edit / view.

Eligibility rules (`CertificateRules::evaluate`):

- Status rules:
  - A Deceased resident can only get a Death certificate, and a Death certificate requires Deceased status.
  - Death is always requested by a representative.
  - Every other type requires an **Active** and **Verified** resident.
- Required records:
  - **Migration** is required for residency, clearance, first_time_job_seeker, low_income and low_income_amount. A missing record shows an inline form instead of blocking.
  - **Economic** is required for low_income and low_income_amount.
  - FTJS no longer requires an Economic record.
- FTJS:
  - Requester must be 15 or older and Filipino.
  - Blocked if the Economic record shows Employment or Business income, a work status other than Not Applicable, or monthly income above 0.
  - A missing birth date or nationality is filled in on the certificate form (only the missing fields are shown).
- Minors (under 18) need a representative for Residency and Clearance.
- Transients (per Migration) are allowed, but need a verifier (household or clan member, 18+), an ID type and number, and a "signed letter presented" checkbox.

Sub-features that can be included or excluded per certificate type:

- **F9a Residency / Clearance / Good Moral:** basic types.
- **F9b First Time Job Seeker:** two pages (certificate + oath).
- **F9c Solo Parent:**
  - Children list, social service kagawad and president (from personnel), neighbor, circumstance, supporting document.
  - The "solo parent candidate" list comes from F10 flags.
- **F9d Death:** ethnicity, date, place and cause of death.
- **F9e Low Income:** `LowIncomeService` (see F9f) plus resident-since date. Residency is taken from the Migration record, or must be entered if there is no record.
- **F9f Low Income with amount (type 4):** stated amount printed.
- **Low-income assessment (Experimental, newest):**
  - The user enters dependents, picked from the household or typed.
  - Annual income = monthly income × 12.
  - The threshold is `low_income_annual_threshold` scaled from `low_income_family_size` to the actual family size.
  - The result says whether the applicant falls within the bracket.
  - Stored in `low_income_certificate.family_size`, `annual_income` and `low_income_certificate_dependent`.

### F10. Resident flags — Complete (Phase 5, newer)

- **What it does:**
  - A list of residents needing attention, with counts shown on the dashboard.
  - Flag types (constants in `app/Services/ResidentFlagService.php`): `pending_verification`, `missing_migration`, `missing_economic`, `solo_parent_candidate`.
  - Each flag can be snoozed for N days per resident.
  - The "low income candidate" flag was removed on purpose.
- **Routes:** `flags.index`, `flags.snooze`, `flags.unsnooze`.
- **Backend:** `ResidentFlagController.php`, `ResidentFlagService.php`.
- **Frontend:** `pages/FlagsPage.vue` (route `flags`).
- **Tables:** resident_flag_snooze, plus reads from resident, migration, economic, sociocivic and household.
- **Depends on:** F5, F6, F7.
- **Used by:** F9c candidates and the F11 dashboard counts.

### F11. Dashboards — Complete

- **What it does:**
  - Census dashboard tiles: residents and households by category, voters (registered in Happy Hallow vs elsewhere), clans, streets, schools, and so on.
  - Drill-down statistic pages with Excel export.
  - Today's date, birthdays, and migrants due to return this month.
  - Flag counts.
  - Each user can hide sections; the choice is saved in `user.dashboard_hidden_sections`.
  - Loading the dashboard also runs transient promotion.
- **Routes:** `dashboard.tiles`, `dashboard.stats.show`, `dashboard.stats.export`, `dashboard.statistics.overview`, `dashboard.statistics`, `dashboard.preferences`.
- **Backend:**
  - Controllers: `CensusDashboardController.php` and `DashboardController.php`.
  - Services: `app/Services/CensusDashboardService.php`, `app/Services/DashboardService.php`, `app/Repositories/DashboardRepository.php`.
  - Catalog and config: `app/Support/CensusStatisticCatalog.php`, `config/census_statistics.php`.
- **Frontend:** `pages/DashboardPage.vue`, `dashboard/CategoryChartPage.vue`, `dashboard/StatisticPage.vue` (routes `dashboard`, `dashboard-category`, `dashboard-statistic`). Charts use chart.js.
- **Depends on:** most data tables. A tile whose source feature is stripped would show zeros or error (unverified per tile).

### F12. User, role and permission management — Complete

- **What it does:**
  - Create users, optionally linked to a barangay personnel record.
  - Change status, reset password, delete.
  - Assign roles and enable or disable each role.
  - View the read-only role → permission matrix.
- **Routes** (all `system.admin`):
  - `users.create-options`, `users.status-options`, `users.index`, `.store`, `.show`, `.destroy`, `users.update-status`, `users.reset-password`
  - `users.roles.index`, `users.roles.store`, `user-roles.update-status`
  - `role-permissions.index`
- **Backend:** controllers under `app/Http/Controllers/UserManagement/`, services under `app/Services/UserManagement/`.
- **Frontend:** `pages/users/UsersPage.vue`, `UserRolesPage.vue`, `RolePermissionsPage.vue` (routes `users`, `user-roles`, `role-permissions`).
- **Tables:** user, user_role, role, role_permission, permission, user_status.
- **Required by:** F1. Keep it.

### F13. System settings — Complete

- **What it does:**
  - Edits the `system_setting` keys: barangay profile, password policy, lockout, session timeout, log retention days, low-income threshold and family size.
  - Uploads or deletes the Punong Barangay signature PNG.
  - The location profile (city and barangay names) is used across forms and certificates.
- **Routes:** `settings.index`, `settings.update`, `settings.punong-barangay-signature.store/.destroy` (system.admin); `location-profile.show` (any authenticated user).
- **Backend:** controller under `app/Http/Controllers/SystemSetting/`, `SystemSettingService`, `UpdateSettingRequest`.
- **Frontend:** `pages/settings/SettingsPage.vue` (route `settings`).
- **Storage:** the signature file goes to the `local` disk at `storage/app/private/signatures/punong_barangay.png`.

### F14. Audit logs and user logs — Complete

- **What it does:**
  - Audit trail of create, update and other actions; values are truncated to 45 characters.
  - Login history: success, failed attempts, logout.
- **Routes:** `audit-logs.index`, `user-logs.index` (system.admin).
- **Backend:** `app/Http/Controllers/Logs/AuditLogController.php`, `UserLogController.php`.
- **Frontend:** `pages/logs/LogsPage.vue` (routes `audit-logs`, `user-logs`).
- **Tables:** audit_log, user_log, action, login_status.
- **Writes:** audit rows are written by services across all modules, so the audit writer cannot be removed without touching every service.

### F15. Log retention / archiving — Complete

- **What it does:** moves audit and user logs older than N days into `audit_log_archive` / `user_log_archive`. Retention days are editable.
- **Routes:** `log-retention.index`, `.update`, `.preview`, `.archive` (system.admin).
- **Backend:** controller under `app/Http/Controllers/LogRetention/`.
- **Frontend:** `pages/settings/LogRetentionPage.vue` (route `log-retention`).
- **Tables:** audit_log_archive, user_log_archive, system_setting (`*_retention_days`).
- **Scheduling:** archiving is manual; it is not scheduled (unverified that no scheduler hook exists beyond `routes/console.php`).
- **Safe to strip:** yes.

### F16. Database backup and restore — Complete

- **What it does:**
  - Export the whole database as signed SQL, Excel workbook (one sheet per table) or PDF (25 rows per table).
  - Restore from a signed SQL file uploaded through the browser.
  - Backups are HMAC-signed with `APP_KEY` (`app/Support/BackupSigner.php`), so a backup only restores on an install with the same `APP_KEY` unless re-signed with `rbim:sign-backup`.
- **Routes:** `database-backups.export`, `database-backups.restore` (system.admin + backup.export / backup.restore).
- **Backend:**
  - Controller: `app/Http/Controllers/DatabaseBackup/DatabaseBackupController.php`.
  - Service: `app/Services/DatabaseBackup/DatabaseBackupService.php`.
  - Exports: `app/Exports/DatabaseWorkbookExport.php`, `StreamingXlsxWriter`.
  - Config: `config/database_backup.php` (excluded tables, redacted columns, `max_upload_kilobytes` 32768).
- **Views:** `resources/views/backups/records.blade.php`.
- **Frontend:** `pages/settings/DatabaseBackupPage.vue` (route `database-backup`).
- **Notes:**
  - The SQL backup includes password hashes (needed so restore brings accounts back). Excel and PDF backups redact them.
  - Restore runs with `FOREIGN_KEY_CHECKS=0`.
- **Safe to strip:** yes, but it is the main way to move data between installs.

### F17. Report generation — Complete

- **What it does:** choose a category and columns, add filters, preview, then export to Excel or PDF, including a master list.
- **Routes:** `reports.index`, `reports.options`, `reports.preview`, `reports.export`.
- **Backend:**
  - `app/Http/Controllers/ReportController.php`
  - `app/Services/ReportService.php`, `app/Services/ReportSchema.php`, `app/Repositories/ReportRepository.php`
  - `app/Exports/ReportWorkbookExport.php`
  - `config/report_categories.php`, `config/report_columns.php`
  - `app/Policies/ReportPolicy.php` (report.view etc.)
- **Views:** `resources/views/reports/export.blade.php`, `master-list.blade.php`.
- **Frontend:** `pages/reports/ReportGenerationPage.vue` (route `reports`, meta report.view).
- **Permissions:** Admin only (Encoder lacks report.*).
- **Safe to strip:** yes. It is read-only over the data tables.

### F18. Barangay personnel and positions — Complete

- **What it does:**
  - Personnel records: name, sex, date of birth, position, status. A record can be pre-filled from a resident.
  - Positions list.
  - Personnel are used as the Punong Barangay on certificates, as Solo Parent signatories, and are linked to user accounts. Inactive personnel cannot log in.
- **Routes:**
  - `personnel-positions.index` (any authenticated user)
  - `barangay-personnel.index`, `.resident-candidates`, `.store`, `.update` (system.admin)
  - `personnel-positions.store`, `.destroy` (system.admin)
- **Backend:**
  - Controllers: `app/Http/Controllers/BarangayPersonnel/PersonnelController.php`, `BarangayPersonnelController.php`.
  - Support: `app/Support/PersonnelEligibility.php`, `PunongBarangayName.php`.
- **Frontend:** `pages/personnel/PersonnelPage.vue`, `PersonnelPositionsPage.vue` (routes `personnel`, `personnel-positions`).
- **Tables:** barangay_personnel, personnel_position, personnel_status, sex, suffix.
- **Required by:** F1 (login check) and F9 (Punong Barangay name; Solo Parent kagawad and president).

### F19. Scheduled transient → migrant promotion — Complete

- **What it does:** a daily job that reclassifies Transients to Migrants once they have stayed 6 months.
- **Where:** `routes/console.php` (dailyAt 00:05), `app/Console/Commands/PromoteTransients.php`, `TransientPromotionService`. Also triggered when the dashboard loads.
- **Tables:** migration (`promoted_to_migrant_on`, `resident_type_id`).
- **Notes:** works without a cron because the dashboard triggers it. For accuracy on a local install, run `php artisan schedule:run` from Windows Task Scheduler.

---

## 6. Cross-feature dependencies: what is safe to strip

### Core (do not remove)

- F1 Auth, F12 Users and roles, F13 Settings, F14 Logs (audit writes are everywhere).
- F2 Households, F5 Residents, F8 Lookups.
- F18 Personnel, which the login check and certificates use.

### Strippable with little impact

| Feature | Impact of removing it |
|---|---|
| F3 Household questions | Remove `HouseholdQuestionsForm` from the register page and its routes. Check dashboard tiles. |
| F4 Pet census | Remove the page, routes and dashboard pet stats. |
| F15 Log retention | Self-contained. |
| F16 Backup and restore | Self-contained. Lose in-app data transfer. |
| F17 Reports | Self-contained (read-only). |
| F19 Transient promotion | Remove the schedule entry and the dashboard trigger. Residents stay Transient until the Migration record is edited. |

### Strippable but entangled

- **F6 Verification:**
  - `CertificateRules` blocks unverified residents. Set `is_verified` to true, or remove that check.
  - Flags include `pending_verification`.
  - The UI shows check marks.
  - The `resident` columns can stay; the default 'Verified' makes them harmless.
- **F10 Flags:**
  - Used by the dashboard counts and the certificate "solo parent candidates" list (`CertificateService::candidateIds`).
  - Remove both, or return empty results.
- **F9 Certificates:**
  - Depends on F6, F7a (Economic), F7g (Migration), F10 (candidates), F13 (signature, thresholds) and F18 (Punong Barangay).
  - Individual types can be hidden by removing rows from `type_of_certificate` or entries from `config/certificate_types.php`, and keeping the rest.
  - The low-income assessment (F9e/F9f) needs `LowIncomeService`, the two `low_income_*` settings and the `low_income_certificate_dependent` table.
- **F7 Profiling sections:**
  - F9, F10, F11 and F17 read Economic and Migration.
  - The others (Education, Health, Infant, Women, Sociocivic, CTC, Skills) are mostly self-contained apart from dashboard and report columns.
  - Women's health depends on Health.
  - Solo parent candidate detection reads Sociocivic `solo_parent_status` (unverified exact fields).

### Schema dependency order (for building the DB in pieces)

1. Lookups and PSGC.
2. user_status, role, permission, personnel tables.
3. user, user_role, role_permission.
4. street, clan, household and resident (circular).
5. Profiling sections.
6. certificate, then its child tables.
7. Logs and archives.
8. resident_flag_snooze.

---

## 7. Deployment

### Current: Laravel Cloud

- **Deploy trigger:** pushes to `master` on GitHub.
- **Live URL:** `https://brgy-rbim-testing-testing-mbxrq1.laravel.cloud/` (from `docs/HANDOFF-Automation.md`).
- **Database:**
  - Managed MySQL 8.4 with SSL and `ONLY_FULL_GROUP_BY`.
  - The schema and data were loaded by importing a SQL dump, not by migrations.
  - Later changes go in as SQL scripts or through the in-app Restore.
- **Env variables used:**
  - Database: DB_CONNECTION, DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD (Cloud injects these).
  - App: APP_NAME, APP_ENV, APP_KEY, APP_DEBUG, APP_URL, APP_TIMEZONE (Asia/Manila).
  - Drivers: SESSION_DRIVER, SESSION_LIFETIME, CACHE_STORE, QUEUE_CONNECTION, FILESYSTEM_DISK, MAIL_MAILER.
  - Sanctum: SANCTUM_STATEFUL_DOMAINS.
- **Sanctum host handling:** `AppServiceProvider::appendCurrentHostToSanctumStatefulDomains()` adds the request host at runtime, because `config:cache` freezes the list. SANCTUM_STATEFUL_DOMAINS therefore does not have to list the Cloud host.
- **Timezone:** `AppServiceProvider::configureDatabaseTimezone()` runs `SET time_zone` to the APP_TIMEZONE offset on MySQL.
- **Health check:** `/up`.
- **Scheduler:** whether the Cloud scheduler is enabled is unverified. Promotion also runs when the dashboard loads.

### Changes for a local barangay-hall deployment (XAMPP / MySQL / offline)

**PHP**

- Version 8.3 or newer is required.
- Extensions: pdo_mysql, mbstring, openssl, gd (dompdf images), zip and xml (phpspreadsheet), fileinfo, intl (recommended).
- `php-conf.d/pdo_mysql.ini` and `serve.bat` hardcode a dev-machine path (`C:\Program Files\php-8.4.24\ext`). Do not copy them; use XAMPP's `php.ini` instead.

**Database**

1. Create the database (for example `brgy_rbim`, utf8mb4).
2. Import the 92-table dump (`rbim_defense.sql` or a current full export). Do **not** run `migrate` on top of it.
3. The importing user needs the TRIGGER (or SUPER) privilege for the 3 triggers.
4. Optionally run `php artisan rbim:prepare-database --pretend` and then without `--pretend`.

**.env (by name)**

- APP_ENV=production, APP_DEBUG=false, APP_URL=`http://<lan-host>`.
- APP_KEY: generate a fresh key, or reuse the cloud key if cloud backups must restore locally (see F16).
- DB_* for local MySQL.
- SESSION_DRIVER=file, CACHE_STORE=file, QUEUE_CONNECTION=sync. With `database`, the `jobs` table must exist, and it is not in the dump.
- MAIL_MAILER=log. The app sends no email.
- SANCTUM_STATEFUL_DOMAINS: include the LAN host and port that browsers will use.
- SESSION_DOMAIN: leave empty for IP or hostname access.

**Offline**

- No CDN or external API calls were found in the PHP code.
- The frontend bundle includes FontAwesome through npm.
- No `https://` asset references were found in `resources/views/app.blade.php`, `resources/css`, or (for CDN or Google Fonts hosts) `resources/js`, so the built bundle should work offline.

**Storage**

- `php artisan storage:link` is optional: signatures and avatars go to the private `local` disk and are served through API routes.
- `storage/` and `bootstrap/cache` must be writable.
- Re-upload the Punong Barangay signature in Settings after install.

**Assets**

- Run `npm ci && npm run build` once on a machine with internet.
- Ship `public/build/`. The hall machine then does not need Node.

**Queue and scheduler**

- No queue worker is needed: no queued jobs, mail or notifications were found in `app/`.
- Optional: a Windows Task Scheduler entry running `php artisan schedule:run` every minute (for transient promotion).

**Web server**

- Apache from XAMPP with DocumentRoot set to `public/` and mod_rewrite on. Laravel's `public/.htaccess` handles the SPA catch-all (`routes/web.php`: `Route::view('/{any?}', 'app')`).
- Or use `php artisan serve --host=0.0.0.0` for a quick LAN setup.

**Caching**

- After `.env` is final: `php artisan config:cache && php artisan route:cache && php artisan view:cache`.

**Security**

- Remove or disable the demo and panel accounts and the "It Panel"/"It Adviser" personnel positions.
- Do not run `GuestUserSeeder`.
- Change `default_password` in Settings.

---

## 8. Authentication and security

### Login flow

1. The SPA requests the CSRF cookie, then calls `POST /api/v1/auth/login`.
2. The `AuthenticationService::login` order is:
   1. Unknown username → logged as "Invalid username".
   2. A locked Super Admin is unlocked immediately; Super Admin is never locked.
   3. An expired lock window auto-unlocks the account.
   4. `user_status.can_login` must be true.
   5. A linked `barangay_personnel` record must have personnel_status Active.
   6. A wrong password increments the failure count. At `max_login_attempts`, the status becomes Locked for `account_lockout_minutes`.
3. On success: session regenerated, user_log row written, single-session key stored in cache.

### Session and middleware

Every authenticated request runs `EnforceSessionTimeout` (alias `session.timeout`). It:

1. Re-checks account access (status and personnel).
2. Enforces a single session (cache key `user_active_session:{userId}`; a 401 with reason `concurrent_login` logs out the older session).
3. Enforces the idle timeout from `session_timeout_minutes` (401 with `idle_timeout`).

There is also a client-side idle timer in `resources/js/App.vue`, hardcoded at 5 minutes (`INACTIVITY_TIME`). It does not read the setting.

### Authorization

- `permission:<name>` → `EnsureUserHasPermission`.
- `system.admin` → `EnsureSystemAdministrator` (Admin or Super Admin).
- Policies under `app/Policies/`, registered in `AuthServiceProvider`.
- The Vue router uses route meta (`permission`, `systemAdmin`) to send users to `forbidden`.

### Passwords

- Hashed with bcrypt into `user.password_hash`.
- New and reset users get `system_setting.default_password` (stored in plaintext in the DB) and `must_change_password = 1`. The router forces the change-password page.
- Minimum length comes from `password_min_length`.
- Usernames are lowercased on save and on lookup.

### CSRF

- Sanctum `XSRF-TOKEN` cookie; axios sends `X-XSRF-TOKEN`.
- On 419, `resources/js/services/http.js` refetches the cookie and retries once.

### Errors

- API exceptions render as JSON.
- In production, generic 500s are replaced by friendly text through `app/Support/ApiExceptionMessage.php` (`bootstrap/app.php`).

### Default accounts

See section 1. No default passwords are documented here. The `GuestUserSeeder` source contains a hardcoded password; do not use it in production.

---

## 9. Known issues, quirks and hacks

1. **Migrations do not build the schema.** Use the SQL dump. `rbim_defense.sql`, the newest dump, is untracked in git, so a fresh clone does not have it. `brgy_defense-U.sql` is the tracked equivalent.
2. **Stale dumps.** `brgy_deployment.sql` and the UT4 dump have an older schema (certificate tables, verification columns and new tables are missing or different). Do not use them as the base without diffing.
3. **Circular foreign key.** `HouseholdServices::createHousehold` (`app/Services/HouseholdManagement/HouseholdServices.php` around line 642):
   - sets `FOREIGN_KEY_CHECKS=0`;
   - inserts the household with `head_resident_id` 0;
   - inserts the head resident;
   - updates the household, then turns checks back on.
   - This requires MySQL or MariaDB.
4. **`login_status` mismatch.**
   - The PHP constants (`app/Models/Authentication/LoginStatus.php`) are `INVALID_CREDENTIALS = 4` and `ACCOUNT_LOCKED = 5`.
   - The table has rows 1–4 only, and row 4 is labeled "Account Locked".
   - The lockout path writes id 5, which violates the FK. Writing the log row at lockout time likely fails (existing defect).
5. **`pwd_id_number` and `ncsc_rrn_id_number` are INT.** Validation accepts 16-digit and 4–12-digit strings, which INT cannot hold. `rbim:prepare-database` widens them; this has not been applied in the dump.
6. **`setting_value` and audit `old_value`/`new_value` are varchar(45).** Long values are truncated. The barangay address is exactly 45 characters.
7. **`certificate.resident_gender_id` and `resident_marital_status_id`** are FKs to `resident.resident_id`, not to the sex or marital_status lookups. They hold the resident id.
8. **Misspellings that must be kept exactly:**
   - Controller namespace `HouseholdManagament`.
   - Columns `current_enrollement_status_id` and `perform_garbage_seggragation`.
   - Permission prefix `womanhealth`.
   - Pet status label `Diseased`.
9. **Two idle timeouts.** The client timer is hardcoded at 5 minutes; the server reads `session_timeout_minutes`.
10. **Super Admin alone cannot see residents or certificates.** It has no profiling permissions; real admin accounts also hold Encoder.
11. **Failing tests.**
    - `php vendor/bin/phpunit`: 216 tests, 9 errors, all in `tests/Unit/DashboardServiceTest.php` (Mockery expectations for `petsBySpecies`). These failures already existed before the recent changes.
    - Tests use SQLite, so MySQL-only behavior (triggers, FK checks) is not covered.
12. **`QUEUE_CONNECTION=database` in `.env.example`, but there is no `jobs` table in the dump.** Harmless only because nothing is queued.
13. **Dev-machine artifacts.** `php-conf.d/pdo_mysql.ini` and `serve.bat` have a hardcoded PHP path. The local `.env` on the dev machine points to a MySQL on 3306 whose credentials do not work, so `php artisan` commands that touch the DB fail locally unless DB_* is overridden. Stray `done` and `echo` files are in the root.
14. **README.md is the stock Laravel README.** The real documentation is in `docs/`. `docs/SYSTEM_DEFENSE_GUIDE.md` is detailed, but parts may predate the Phase 3–6 changes.
15. **Demo data.** The "It Panel" and "It Adviser" personnel positions and the extra Super Admin accounts in the dump. `DashboardDemoSeeder` rows use house numbers 9001 and up.
16. **Backups are tied to APP_KEY.** A cloud backup will not restore on a local install with a different APP_KEY unless re-signed with `php artisan rbim:sign-backup`.
17. **`package.json` "route" dependency** looks accidental (unverified).
18. **Grep for TODO, FIXME and HACK:** no real TODO markers in `app/`, `resources/js/`, `routes/` or `config/`. The only hits are `09XXXXXXXXX` phone-format placeholders.

---

## 10. Running it locally (dev)

```bash
# prerequisites: PHP 8.3+ (pdo_mysql, mbstring, gd, zip, xml, fileinfo), Composer, Node 20+, MySQL 8
composer install
cp .env.example .env
php artisan key:generate
# create an empty MySQL database, then import the dump (NOT php artisan migrate):
mysql -u <user> -p <db_name> < database/brgy_defense-U.sql   # or rbim_defense.sql if you have it
# set DB_HOST / DB_PORT / DB_DATABASE / DB_USERNAME / DB_PASSWORD in .env
php artisan rbim:prepare-database --pretend   # optional: review, then run without --pretend
npm install
npm run build          # or `npm run dev` for hot reload
php artisan serve      # http://127.0.0.1:8000
# optional all-in-one dev loop: composer run dev (serve + queue:listen + pail + vite)
```

Notes:

- `composer run setup` runs `migrate --force`. That creates only the early tables and does **not** produce a working database. Import a dump instead.
- **Tests:** `php vendor/bin/phpunit` (SQLite in-memory per `phpunit.xml`).
- **Login:** use an account from the imported dump. If the passwords are unknown, ask the project owner, or reset a `password_hash` with `php artisan tinker` (`Hash::make`).
- **Postman:** a collection for the API is in `Brgy-RBIM-API.postman_collection.json`.
