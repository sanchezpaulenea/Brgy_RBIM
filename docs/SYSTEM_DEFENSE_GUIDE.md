# Brgy RBIM Defense Guide

Study guide for the Lead Programmer. Every number, permission string, column, and route below was read from this repository or from the live MySQL database `brgy_rbim` on 16 November 2026.

How the facts were collected:

- `php artisan about` (Laravel Boost's application-info equivalent). Laravel Boost 2.10.4 is installed, but its MCP tools were not connected in the session that wrote this file, so the same live inspection was done with Artisan and `information_schema`.
- `php artisan route:list --path=api` (148 route records, 119 unique URI paths).
- `php artisan db:show` plus `information_schema.COLUMNS` and `KEY_COLUMN_USAGE` on database `brgy_rbim` (MySQL 8.0.46).
- Permission matrix query shown in section 6. Result: 81 permission rows, 4 roles, 175 `role_permission` grants.
- Source files named in each section.

Existing documentation: `README.md` is the stock Laravel framework readme. It does not describe this barangay system. There was no `docs/` guide before this file. Nothing in that README was reused as system fact.

SQL dumps on disk, newest first by the dump's own generation time:

| File | Database inside the dump | Generation time in the file header | Size |
|---|---|---|---|
| `database/brgy_defense-U.sql` | `brgy_rbim` | 11 November 2026, 06:19 | about 2.0 MB |
| `database/brgy_deployment.sql` | `brgy_deployment` | 29 October 2026, 05:36 | about 264 KB |

Both files share the same filesystem timestamp (12 November 2026, 1:47 PM). The defense dump is the newer export and it targets the same database name as the live app. There is no file named `v5_brgy_rbim-U.sql` and no file named `brgy_rbim.sql`. `app/Console/Commands/PrepareRbimDatabase.php` still comments that core tables come from `database/brgy_rbim_v2.1.sql`. That filename is not in the repo. Treat the live database as the schema you defend, and `database/brgy_defense-U.sql` as the newest dump of that database.

The live database has no `migrations` table. The PHP files under `database/migrations/` have not been applied by `php artisan migrate` to this database.

---

## Table of contents

1. [System overview](#1-system-overview)
2. [Tech stack and why](#2-tech-stack-and-why)
3. [Architecture](#3-architecture)
4. [Database](#4-database)
5. [Authentication, sessions, security](#5-authentication-sessions-security)
6. [Custom RBAC](#6-custom-rbac)
7. [Module-by-module breakdown](#7-module-by-module-breakdown)
8. [Audit logging](#8-audit-logging)
9. [Frontend](#9-frontend)
10. [Cross-cutting conventions](#10-cross-cutting-conventions)
11. [Data flow walkthroughs](#11-data-flow-walkthroughs)
12. [Challenges and how we solved them](#12-challenges-and-how-we-solved-them)
13. [Known limitations and honest weaknesses](#13-known-limitations-and-honest-weaknesses)
14. [Deployment status](#14-deployment-status)
15. [Defense Q&A prep](#15-defense-qa-prep)
16. [Quick reference cheat sheet](#16-quick-reference-cheat-sheet)

---

## 1. System overview

### What it is

Brgy RBIM is the Registry of Barangay Inhabitants and Migrants for Barangay Happy Hallow, Baguio City. The live `system_setting` rows say:

- `city_name` = Baguio City
- `barangay_name` = Barangay Happy Hallow
- `barangay_code` = 1430300006 (stored as the PSGC code)
- `barangay_address` = `Barangay Happy Hallow, Baguio City, Benguet, ` (45 characters, which is the full width of `system_setting.setting_value`)
- `barangay_email` = bchallowhappy@gmail.com

The app records households and the people who live in them, their profiling sections, pets, barangay certificates, and printable reports. Staff sign in through a Vue single-page application. The API is Laravel. Authorization is a custom role and permission model, not a package.

### 30-second pitch

"This is the resident registry for Barangay Happy Hallow. Staff register a household and its head together, add members, and fill the profiling sections that apply to that person's age and sex. From the same records they print certificates and export reports. Every account action and every changed field is written to an audit log. Access is by role: Encoder, Admin, Super Admin, and Guest."

### 2-minute pitch

"The barangay needed one system for the inhabitant and migrant registry instead of separate lists for households, people, certificates, and reports. We built a Vue front end and a Laravel API on MySQL. A household and its head resident are saved in one transaction, because each row points at the other and MySQL will not let us insert either one first. After that, encoders add members and the nine profiling sections. The system decides which sections apply. An infant gets infant health. A woman aged 10 to 54 can have women's health, and only after a health record exists. A transient resident, or a resident who is not Active, cannot be issued a certificate. An incomplete profile can still get a certificate, because the hall often issues a clearance before every section is filled. Reports are not 30 separate programs. One controller reads a category from config, builds one query, and can preview it or export Excel, CSV, or PDF. Login is a Sanctum cookie session, with lockout, idle timeout, one active session per user, and a fresh permission check on the action. The live database currently holds 324 households and 1,292 residents. The profiling section tables are empty in that database. The code for those sections is built."

### Users and roles

Four roles, from the live `role` table:

| role_id | role_name | What that role's own grants cover |
|---|---|---|
| 1 | Encoder | Registry create and update, certificates, lookups used while encoding. No reports. No user administration. |
| 2 | Admin | Registry, reports, certificates, settings, audit log, backup export, log retention. No user-account administration and no backup restore. |
| 3 | Super Admin | Users, roles, personnel, positions, settings, audit log, backup export and restore, log retention. The Super Admin role row itself has no household, resident, report, or certificate grants. |
| 4 | Guest | Change own password, and view plus create on most registry modules. No update, no delete, no certificates, no reports. |

Permissions are the union of every enabled `user_role` row. The three live accounts are:

| username | status | enabled roles |
|---|---|---|
| ellen | Active | Encoder and Super Admin |
| laila | Active | Admin and Super Admin |
| deborah | Active | Encoder |

ellen can encode and administer users because both roles are enabled. A person who held only Super Admin could manage accounts and could not open household pages, because `HouseholdPolicy` does not treat Super Admin as Admin. `User::isAdmin()` is the role name `Admin` only.

### Scope per increment

The repo does not contain a written increment specification. The evidence is the git branch names, plus one code comment.

| Branch | What the name tells you |
|---|---|
| `I1_UM/SM_Module` | Increment 1, user management and system management |
| `I2_RRM/SM_Module` and `I2.1_RRM/SM_Module` | Increment 2 and a 2.1 follow-up, resident registration |
| `I3_RGM/SAM_Module` | Increment 3, report generation and system administration |
| `I4_CGM/SAM_Module` | Increment 4, certificate generation. This is the checked-out branch, and it contains the full system described in this guide. |

`app/Enums/LookupType.php` calls a set of seeded lookup tables "Increment 2" and marks them read-only in `isReadOnlyReference()`. A file-by-file cutoff of which screen landed in which increment is UNVERIFIED beyond those branch names and that comment.

What is actually built on this branch is listed in section 7. Household questions were not removed. Pet census was added beside them. Resident verification is only a redirect to the resident list.

---

## 2. Tech stack and why

Versions are the installed ones from `composer.lock` and `package-lock.json`, confirmed against `php artisan about` where Artisan reports them.

| Piece | Installed version | What it does here | Why this, instead of the usual alternative |
|---|---|---|---|
| PHP | 8.4.15 | Runs Laravel. `composer.json` requires `^8.3`. | The barangay data has a lot of conditional rules. PHP with Eloquent is a direct fit for that server work. |
| Laravel | 13.42.0 | API, validation, policies, sessions. `composer.json` requires `^13.8`. | It gives Form Requests, Policies, and the service container we use to bind repositories. A micro-framework would have made us rebuild that. |
| Vue.js | 3.5.44 | The whole staff interface. Entry is `resources/js/app.js`. | The UI is one long encoding session with wizards and dialogs. Vue components match that. We did not use a second server-rendered page per form. |
| Vue Router | 5.2.0 | Client routes and the `beforeEach` guard in `resources/js/router/index.js`. | The API is separate from the screens. The router decides which screen a role may open. |
| Axios | 1.20.0 | `resources/js/services/http.js`, base URL `/api/v1`, `withCredentials: true`. | One client for CSRF, cookies, and JSON errors. |
| Vite | 8.3.5 | Dev server and production build. `laravel-vite-plugin` 3.1.3, `@vitejs/plugin-vue` 6.0.10. | Laravel's current asset pipeline. The Blade shell is `resources/views/app.blade.php`. |
| Tailwind CSS | 4.3.3 | Utility classes plus our `rbim-*` component classes in `resources/css/app.css`. Loaded with `@tailwindcss/vite`. | We needed one visual language for buttons, labels, and errors. We did not adopt a component kit such as Vuetify. |
| Font Awesome | `@fortawesome/vue-fontawesome` 3.3.3, solid icons 7.3.1 | Icons registered in `app.js`. | Consistent icons without a second UI kit. |
| Chart.js | 4.5.1, with `vue-chartjs` 5.3.4 | Dashboard pies and category charts. | The dashboard is charts over the same census tables, not a separate BI tool. |
| MySQL | 8.0.46, database `brgy_rbim`, InnoDB except `staging_psgc` (MyISAM) | All barangay data. | The registry is relational: households, residents, lookups, and foreign keys. A document store would hide those constraints. |
| Laravel Sanctum | 4.4.0 | Stateful cookie sessions for the first-party SPA. No personal access tokens are issued. | The staff app and the API are the same system. Cookie sessions give us CSRF, logout, and idle timeout. Bearer tokens would be a second session design we do not need. |
| Dompdf | `barryvdh/laravel-dompdf` 3.1.2 | Certificate PDFs (`certificates.show`) and report PDFs (`reports.export`). | The hall needs a file they can print. We render HTML we already control. |
| Maatwebsite Excel | 4.0.6 | Report export default format, via `ReportWorkbookExport`. | Encoders and admins open reports in a spreadsheet. CSV is also implemented. Excel is the default. |
| Pinia / Vuex | Not installed | No `resources/js/stores` directory. Shared state is module-scoped composables: `useAuth.js`, `useAppNotifications.js`. | The session payload is one user, one role list, and one permission list. A store package would wrap the same three refs. |
| Cursor and Laravel Boost | Boost 2.10.4, require-dev | Agent tooling. Boost is not part of the runtime the barangay uses. | It was the development aid. It does not run in production. |
| Postman | `Brgy-RBIM-API.postman_collection.json` at the repo root | Cookie-session collection. First request is `GET /sanctum/csrf-cookie`, then `POST /api/v1/auth/login`. | We needed a way to hit the API without the Vue screens, using the same cookies the browser uses. |

Other runtime facts from `php artisan about`: environment `local`, debug on, timezone `Asia/Manila`, cache driver `file`, session driver `file`, queue driver `database`, mail driver `log`, `public/storage` link not created.

---

## 3. Architecture

### The request chain

```
Vue page or component
  -> resources/js/services/*.js  (axios, base /api/v1)
    -> routes/api.php  (prefix v1, middleware auth:sanctum + session.timeout)
      -> Controller
        -> Form Request  (validation; authorize() is usually true)
        -> $this->authorize()  (Policy)
        -> Service
          -> Repository interface
            -> Repository
              -> Eloquent model
                -> MySQL
        <- JSON
  <- UI updates
```

`routes/web.php` is one line: `Route::view('/{any?}', 'app')`. Every browser path returns the SPA shell. The API lives under `/api/v1`.

### Why the layers

- The controller stays thin. `HouseholdController::store` authorizes, calls `HouseholdServices::createHousehold`, and returns JSON. It does not contain the circular foreign-key procedure.
- The Form Request owns input rules. Services receive `$request->validated()`.
- The Policy owns "may this user do this". It can see the model. Route middleware cannot express "Admin bypasses update, but create still needs the permission string" without a policy or a gate.
- The service owns the business rule: age gates, title case, the transaction, the audit rows.
- The repository owns the query. Services type-hint interfaces. `RepositoryServiceProvider` binds each interface to one class. A test can replace the binding. We can change a query without rewriting the rule.
- The model owns relationships, casts, and a few domain helpers such as `Resident::applicableSections()`.

### Why policies, and where middleware still is

`bootstrap/app.php` registers three aliases:

- `permission` -> `App\Http\Middleware\EnsureUserHasPermission`
- `system.admin` -> `App\Http\Middleware\EnsureSystemAdministrator`
- `session.timeout` -> `App\Http\Middleware\EnforceSessionTimeout`

`permission` is not attached to any route. The docblock on the middleware shows the shape `permission:user.create`, and we did not use it. Action checks go through `$this->authorize()` so the policy can combine a role bypass with a permission string, and so the check sits next to the model.

`system.admin` is a coarse gate. It wraps user administration, personnel administration, log retention, database backup, settings, and the log indexes. Inside those controllers the policy still runs. Example: `UserController` calls `$this->authorize('viewAny', User::class)`, and `UserPolicy` requires a system administrator and `user.view`.

`session.timeout` runs on every authenticated API route, including login's siblings. It re-checks the account, the single session, and idle time. It does not check the module permission. That stays in the policy.

`AuthServiceProvider::boot` loops `$policies` and calls `Gate::policy`. That array is the full map of model to policy, including `Household::class => HouseholdPolicy::class` and `Report::class => ReportPolicy::class`.

### Why services depend on interfaces

`RepositoryServiceProvider` binds, among others:

- `HouseholdRepositoryInterface` -> `HouseholdRepository`
- `ResidentRepositoryInterface` -> `ResidentRepository`
- `ReportRepositoryInterface` -> `ReportRepository`
- `CertificateRepositoryInterface` -> `CertificateRepository`
- `AuditLogRepositoryInterface` -> `AuditLogRepository`

The service asks for the interface. The container injects the class. Swapping the query implementation does not change the service constructor.

### SPA and the cookie

The Vue app is served by Laravel in this setup (`APP_URL=http://localhost:8000`). Axios uses a relative `/api/v1`, so the page and the API share an origin when the built assets are served by Laravel. `vite.config.js` does not define a dev proxy. There is no application `config/cors.php`. A credentialed call from the Vite port to port 8000 is not given an application CORS config. The intended authenticated use is same-origin through Laravel.

Sanctum stateful mode is turned on with `$middleware->statefulApi()` in `bootstrap/app.php`. `config/sanctum.php` builds the stateful host list from `SANCTUM_STATEFUL_DOMAINS` and then always appends the host that received the request. The comment in that file says an explicit list would otherwise drop the `php artisan serve` host and login would run with no session store. The live `.env` value is:

`localhost,localhost:5173,localhost:8000,127.0.0.1,127.0.0.1:5173,127.0.0.1:8000,::1`

Guard is `web`. Sanctum `expiration` is null. That expiration setting applies to tokens. This app does not issue tokens.

### Worked example: register a household

This is the real path for one module.

1. `resources/js/pages/households/HouseholdRegisterPage.vue` collects the head and the address.
2. `resources/js/services/householdService.js` `createHousehold` does `http.post('/households', payload)`.
3. `resources/js/services/http.js` sends the cookie and, because this is a POST, has already called `GET /sanctum/csrf-cookie` once.
4. `routes/api.php` maps `POST v1/households` to `HouseholdController::store`, inside `auth:sanctum` and `session.timeout`.
5. `EnforceSessionTimeout` re-checks account access, the single session, and idle time before the controller runs.
6. `StoreHouseholdRequest` validates the payload. The head must be at least 15. The request's `authorize()` does not decide the permission.
7. `HouseholdController::store` calls `$this->authorize('create', Household::class)`.
8. `HouseholdPolicy::create` returns true only when `hasPermission('household.create')` is true. Admin bypass is not in this method. Update does allow `isAdmin()`.
9. `HouseholdServices::createHousehold` takes an identical-person lock, opens `DB::transaction`, turns foreign key checks off for MySQL, inserts the household with `head_resident_id` 0, inserts the resident with that `household_id`, then updates the household to the real resident id, and turns foreign key checks back on in a `finally` block.
10. The service writes audit rows for the household and the head resident.
11. The controller returns HTTP 201 with `message` and `item`.
12. The page continues into `ResidentSectionWizard` for the head, then household questions, then `HouseholdContinueMembersFlow`.

```
Browser (HouseholdRegisterPage)
        |  POST /api/v1/households   cookie + X-XSRF-TOKEN
        v
EnforceSessionTimeout
        v
HouseholdController::store
        |  StoreHouseholdRequest
        |  HouseholdPolicy::create  -> household.create
        v
HouseholdServices::createHousehold
        |  transaction, FK checks off
        |  HouseholdRepository::create (head_resident_id = 0)
        |  ResidentRepository::create
        |  updateHeadResident
        |  FK checks on, audit
        v
JSON 201 -> wizard continues
```

---

## 4. Database

### Why a SQL dump, and why the migration files are still in the repo

`PrepareRbimDatabase` states the reason in its own docblock: the core RBIM tables are created from a SQL dump, so `php artisan migrate` cannot be used to adjust them. The live database confirms that. There is no `migrations` table, so Laravel has not recorded any migration as run.

The files under `database/migrations/` still document intended changes: user and log tables, avatar columns, lowercased usernames, archive tables, a few column tweaks, and `2026_11_12_133700_expand_reason_for_transfer_label.php`, which widens `reason_for_leaving` and `reason_for_transfer` from the truncated 45-character labels to `VARCHAR(100)`. That widen has not been applied. The live columns are still `varchar(45)`, and the label "Presence of relatives and friends in other places" is stored as `Presence of relatives and friends in other pl` (45 characters) in both tables.

`php artisan rbim:prepare-database` is a separate, re-runnable command. It widens `health.pwd_id_number` and `sociocivic.ncsc_rrn_id_number` to VARCHAR and inserts id-0 "Not Applicable" lookup rows. The live columns are still `int`. The command has not been applied to this database, or a later import restored the integer columns. Do not run it as part of reading this guide.

### Shape of the data

88 tables in `brgy_rbim`. Exact `COUNT(*)` on 16 November 2026:

| Area | Rows |
|---|---|
| `household` | 324 |
| `resident` | 1,292 |
| `barangay` | 24,108 |
| `municipality_city` | 966 |
| `province` | 51 |
| `staging_psgc` | 24,172 |
| `user` | 3 |
| `certificate` | 5 |
| `household_questions` | 0 |
| `pet_census` | 0 |
| `education`, `economic`, `infant_health`, `health`, `women_health`, `sociocivic`, `migration`, `community_tax_cert`, `skills_development` | 0 each |

The imported population is household and resident demographics. The profiling sections, household questions, and pet rows have not been filled in this database. The code that writes them is present.

### Lookup tables and transactional tables

A lookup table is a short list the forms choose from: sex, street, clan, certificate type, fuel type. A transactional table is a record about one household, person, pet, certificate, or log event.

Many lookup labels are `varchar(45)` or `varchar(60)` with no default. Transactional foreign keys that are `NOT NULL` cannot store "this question does not apply" as NULL. The application uses a sentinel row, often id 0 with the label "Not Applicable", for those. Nationality, religion, and ethnicity are the exception: `resident` stores a skipped answer as NULL. `PrepareRbimDatabase` says that in a comment and deliberately does not seed id 0 for those three.

### Core ERD

```mermaid
erDiagram
    household ||--o{ resident : "resides_in"
    resident ||--o| household : "head_resident"
    household ||--o| household_questions : "one questionnaire"
    household ||--o{ pet_census : "owns"
    resident ||--o| education : "one"
    resident ||--o| economic : "one"
    resident ||--o| infant_health : "one"
    resident ||--o| health : "one"
    health ||--o| women_health : "health_id"
    resident ||--o| sociocivic : "one"
    resident ||--o| migration : "one"
    resident ||--o| community_tax_cert : "one"
    resident ||--o| skills_development : "one"
    resident ||--o{ certificate : "issued_to"
    certificate }o--|| type_of_certificate : "type"
    user ||--o{ user_role : "assigned"
    role ||--o{ user_role : "has"
    role ||--o{ role_permission : "grants"
    permission ||--o{ role_permission : "named"
    user ||--o{ audit_log : "performed"
    user ||--o{ user_log : "signed in"
```

`household.head_resident_id` and `resident.household_id` are both `NOT NULL`. That circle is intentional and is handled in the service, not by a deferred constraint. MySQL has no deferred foreign keys here.

### Table inventory

Key columns only. "FK" is the live foreign key from `information_schema`.

#### Identity, access, and logs

| Table | Purpose | Key columns | Foreign keys |
|---|---|---|---|
| `user` | Staff account. 3 rows. | PK `user_id`. `username` unique, `password_hash`, `user_status_id` default 1, `personnel_id` unique and nullable, `must_change_password` default 1, `avatar_path`, `avatar_preset`, `created_at` | `personnel_id` -> `barangay_personnel`, `user_status_id` -> `user_status` |
| `user_status` | Can this account sign in. | PK `user_status_id`, `user_status`, `can_login` | |
| `role` | The four role names. | PK `role_id`, `role_name` | |
| `permission` | 81 `{module}.{action}` strings. Column name is `permission`, not `permission_name`. | PK `permission_id`, unique `permission` | |
| `role_permission` | Which role has which permission. 175 rows. No `enable` column. | PK `role_permission_id` | `role_id`, `permission_id` |
| `user_role` | Assignment. `enable` and `assigned_by` live here. | PK `user_role_id`, `enable` tinyint NOT NULL, `assigned_at` | `user_id`, `role_id`, `assigned_by` -> `user` |
| `login_status` | Labels for `user_log`. Ids 1 to 4 only. | PK `login_status_id`, `login_status` | |
| `user_log` | One row per sign-in attempt. 48 rows. | PK `user_log_id`, `login_time`, `logout_time` nullable, `ip_address`, `device`. `user_id` is nullable. | `user_id`, `login_status_id` |
| `user_log_archive` | Rows moved by retention. 0 rows. | Same columns plus `archived_at`, `archived_by` | |
| `action` | Create, Update, View, Print, Export, Backup, Restore. | PK `action_id` | |
| `audit_log` | Field-level and event log. 86 rows. | PK `audit_id`, `record_id`, `target`, `entity`, `old_value` nullable varchar(45), `new_value` varchar(45) NOT NULL, `description` varchar(255), `performed_at` | `user_id`, `action_id` |
| `audit_log_archive` | Archived audit rows. 0 rows. | Same plus `archived_at`, `archived_by` | |
| `system_setting` | Barangay profile and security numbers. 14 rows. | PK `setting_id`, unique `setting_key`, `setting_value` varchar(45) NOT NULL, `data_type`, `description` | |
| `barangay_personnel` | People who can be linked to a user and who sign certificates. 8 rows. | PK `personnel_id`, name columns, `personnel_status_id` default 1 | `position_id`, `sex_id`, `personnel_status_id`, `personnel_suffix_id` |
| `personnel_position` | 8 positions. | PK `position_id`, unique `position_name` | |
| `personnel_status` | Active, Inactive, Resigned, Retired, On Leave. | PK `personnel_status_id` | |

Live status labels that the code constants must match:

- `user_status`: 1 Active (`can_login` 1), 2 Disabled, 3 Locked, 4 Suspended, 8 Inactive. Ids 5, 6, and 7 are missing. The model constants stop at Suspended = 4. Inactive is a live row the constants do not name. Its `can_login` is 0, so the login check still blocks it.
- `household_status`: 1 Active, 2 Inactive, 3 Archive. Constants in `HouseholdStatus` match those three ids.
- `resident_status`: 1 Active, 2 Moved Out, 3 Deceased, 4 Archive. `ResidentStatus::HEAD_REPLACEMENT_STATUSES` is 2, 3, and 4.
- `resident_type`: 1 Non-Migrant, 2 Migrant, 3 Transient. `ResidentType::MIGRANT` is 2 and `TRANSIENT` is 3.
- `sex`: 1 Male, 2 Female, 3 LGBTQIA+. `Sex::FEMALE` is 2. There is no row named "Other".
- `login_status`: 1 Success, 2 Invalid Password, 3 Invalid Username, 4 Account Locked. The PHP constants disagree with ids 4 and 5. See the quirks below.
- `pet_status`: 1 Active, 2 Diseased. That is the stored spelling.

#### Household and pets

| Table | Purpose | Key columns | Foreign keys |
|---|---|---|---|
| `household` | One housing unit. 324 rows. | PK `household_id`, `head_resident_id` NOT NULL, `street_id` NOT NULL, `household_status_id` default 1, `clan_id` nullable, `house_number` varchar(45) nullable, `number_of_house_story`, `number_of_basement_level`, `registration_date` | `head_resident_id` -> `resident`, `street_id`, `clan_id`, `household_status_id` |
| `household_questions` | One housing questionnaire per household. 0 rows. Still in the schema and the API. | PK `household_questions_id`, `household_id`, tenure and facility lookup ids, `perform_garbage_seggragation` (the column name has three g's) | `household_id` and each facility lookup |
| `common_disease` | Rows tying a questionnaire to a disease. 0 rows. | `common_disease_id`, `household_question_id`. No foreign key is declared on this table in the live schema. | none |
| `primary_need` | Pivot of primary needs. | `primary_need_id`, `household_question_id` | |
| `intend_to_stay_5yrs_from_now` | Where the household intends to be. | `intend_to_stay_brgy_id`, `household_question_id` | `barangay`, `household_questions` |
| `female_hhm_died` | Female household members who died, attached to the questionnaire. | | `household_questions` |
| `child_hhm_died` | Child deaths on the questionnaire. | `sex_id`, `age`, `cause_of_death`. `sex_id` has no foreign key in the live schema. | `household_question_id` only |
| `pet_census` | One pet. 0 rows. | PK `pet_census_id`, `household_id`, `breed_id`, `sex_id`, `pet_status_id` default 1, birth, spay, rabies date | `household`, `breed`, `sex`, `pet_status` |
| `street` | 4 streets. | PK `street_id`, unique `street_name` | |
| `clan` | 6 clans. | PK `clan_id`, `clan_name` | |
| `ownership_type`, `fuel_type`, `water_source`, `kitchen_garbage_disposal`, `toilet_facility_type`, `building_house_type`, `construction_material_outer_wall` | Housing lookups used by household questions. | id plus one label column | |
| `specie` | Pet species. 2 rows. | PK `specie_id`, `specie` | |
| `breed` | 5 rows. | PK `breed_id`, unique `breed`, `specie_id` nullable | `specie_id` -> `specie` |
| `pet_status` | Active, Diseased. | PK `pet_status_id` | |

#### Resident and the nine sections

| Table | Purpose | Key columns | Foreign keys |
|---|---|---|---|
| `resident` | One person. 1,292 rows. | PK `resident_id`, `household_id` NOT NULL, `suffix_id` NOT NULL, `resident_status_id` default 1, names, `date_of_birth` nullable. `nationality_id`, `religion_id`, `ethnicity_id`, `sex_id`, `marital_status_id`, `relationship_to_hh_id`, birth place ids, and `clan_id` are nullable. | `household_id` -> `household`, plus each demographic lookup |
| `education` | Highest level, enrollment, school. 0 rows. | `current_enrollement_status_id` is the real column name (double l). | resident, highest level, enrollment status, school level, school barangay |
| `economic` | Income and work. 0 rows. | `source_of_income_id` and `status_of_work_business_id` are nullable. `monthly_income` decimal. | resident and the two lookups |
| `infant_health` | Place, attendant, immunization. 0 rows. | all three lookup ids NOT NULL | resident and the three lookups |
| `health` | Insurance, facility, disability. 0 rows. | `pwd_id_number` is `int NULL` in the live database | resident and the health lookups |
| `women_health` | Pregnancies, living children, family planning. 0 rows. | `health_id` NOT NULL, not `resident_id`. Counts are NOT NULL. | `health_id` -> `health.health_id`. Also FP method and FP source. |
| `sociocivic` | Solo parent, voter, senior IDs. 0 rows. | `ncsc_rrn_id_number` is `int NULL` in the live database. Solo parent id and OSCIA/OSCA id are varchar. | resident, `solo_parent_status` |
| `migration` | Resident type and transfer. 0 rows. | `resident_type_id`, leave and transfer reasons, `date_of_transfer_in_brgy` NOT NULL, `will_return_to_previous_residence` NOT NULL, `duration_of_stay` nullable | resident, resident type, both reason lookups |
| `community_tax_cert` | CTC. 0 rows. The primary key column is named `community_tax_cert`, not `community_tax_cert_id`. | `resident_id`, `has_valid_ctc`, `ctc_issued_here`. Both flags are TINYINT NOT NULL. | `resident_id` -> `resident` |
| `skills_development` | One skill record. 0 rows. | `skill_type_id`, `skills_development_training_id` | resident, skill type, training |
| `skills_development_training` | Training label, find-or-create. 0 rows. | unique label | |

Demographic and section lookups, all small reference tables: `suffix` (12), `relationship_to_hh` (26), `marital_status` (7), `nationality` (5), `religion` (30), `ethnicity` (55), `highest_lvl_of_educ` (14), `current_enrollment_status` (3), `school_lvl` (7), `source_of_income` (5), `status_of_work_business` (8), `place_of_delivery` (4), `birth_attendant` (4), `immunization` (5), `health_insurance` (8), `facility_visited_past_12mos` (8), `facility_visit_reason` (8), `disability` (6), `family_planning_method` (11), `source_of_fp_method` (6), `solo_parent_status` (3), `reason_for_leaving` (16), `reason_for_transfer` (6), `skill_type` (19).

#### Geography

| Table | Rows | Notes |
|---|---|---|
| `country` | 1 | Parent of province |
| `province` | 51 | FK to country |
| `municipality_city` | 966 | FK to province |
| `barangay` | 24,108 | FK to municipality. School place and "intend to stay" point here. |
| `staging_psgc` | 24,172 | MyISAM staging table with province, municipality, barangay text columns. Not used as a transactional parent. |

#### Certificates

| Table | Purpose | Key columns | Foreign keys |
|---|---|---|---|
| `type_of_certificate` | 8 types. Ids 1, 2, 3, 4, 6, 7, 8, 9. There is no id 5. | `type_of_certificate` varchar(45) | |
| `certificate` | The issued document. 5 rows. | purpose, representative name and relationship, `date_of_issue`. `resident_marital_status_id` and `resident_gender_id` are named like lookups and both foreign-key to `resident.resident_id`. | type, issuer `user`, resident, captain `barangay_personnel`, and those two resident self-links |
| `death_certificate` | Extra death fields. 0 rows. | ethnicity, date, place, cause | `certificate` |
| `low_income_certificate` | Amount and resident-since. 1 row. | `include_income_amount`, `stated_income_amount` decimal nullable | `certificate` |
| `certificate_solo_parent` | Affidavit extras. 1 row. PK is not auto-increment in the model (`$incrementing = false`). | circumstance, neighbor, president, kagawad | certificate, two personnel rows |
| `certificate_solo_parent_child` | Children named on the affidavit. 1 row. | `child_name`, `date_of_birth` | parent solo-parent row |

Live type names: 1 Certificate of Residency, 2 Barangay Clearance, 3 First Time Job Seeker, 4 Low Income Certification (with amount), 6 Affidavit of Solo Parent, 7 Low Income Certification, 8 Death Certificate, 9 Good Moral Certification.

### Quirks and how the code deals with them

**Circular foreign keys.** `household.head_resident_id` and `resident.household_id` are both NOT NULL. `HouseholdServices::createHousehold` sets `FOREIGN_KEY_CHECKS=0` on MySQL or MariaDB, inserts the household with `head_resident_id` 0, inserts the resident, updates the head id, and always sets checks back to 1 in a `finally` block. The 0 is temporary and is replaced before commit. It is not the permanent head.

**SQLSTATE 1364 (no default for a NOT NULL column).** The string `1364` does not appear in application code. The practical form of that error is a NOT NULL column with no default that the INSERT forgot. The fixes in this codebase are: fill the column, use a sentinel lookup id, or make the column nullable. Examples that are visible in code and schema:

- Temporary `head_resident_id` 0 during the household insert.
- `PrepareRbimDatabase` seeds id 0 "Not Applicable" for work status, health insurance, facility visited, facility-visit reason, family planning method ("None"), and source of FP method. Nationality, religion, and ethnicity are omitted from that list on purpose.
- CTC with no valid certificate stores `ctc_issued_here` false because the column is TINYINT NOT NULL.
- Women's health "None" method stores the Not Applicable source-of-FP row because `source_of_fp_method_id` is NOT NULL.

**Nationality, religion, ethnicity are nullable.** Live `resident` columns are `int NULL`. `ResidentServices` writes blank ids as null through `nullBlankDemographicLookups`. Do not tell the panel we store 0 for those three.

**`women_health.health_id`.** The live table has `health_id` NOT NULL with foreign key `women_health` to `health.health_id`. There is no `resident_id` on `women_health`. `WomenHealthService::create` loads the resident's health row first and copies `health_id`. If health does not exist, the save fails with a validation error on `health_id`. `Resident::womenHealth()` is `hasOneThrough` Health.

**`pwd_id_number`.** `ValidPwdIdNumber` requires exactly 16 digits and keeps a string so leading zeros survive. The live column is still `int NULL`. A signed INT cannot store a 16-digit number. `rbim:prepare-database` is the tool that widens it to VARCHAR. It has not changed this database. Same situation for `sociocivic.ncsc_rrn_id_number`, which the same command wants as VARCHAR and which is still `int NULL`. The sociocivic request accepts 4 to 12 digits as a string.

**`login_status` ids against the PHP constants.** The table has four rows. The model says `INVALID_CREDENTIALS = 4` and `ACCOUNT_LOCKED = 5`. Row 4 is labeled "Account Locked". There is no row 5. `handleFailedPasswordAttempt` writes status 5 when it locks the account. The live `user_log` table has only status 1 (45 rows) and status 2 (3 rows). The lock path has not successfully written a log row in this database. A future lockout insert of id 5 will hit the foreign key. Say this plainly if they ask. It is a real defect.

**`setting_value` is varchar(45).** The stored barangay address is exactly 45 characters and ends with a comma and a space. Long reason labels are cut at 45 characters. Audit `old_value` and `new_value` are also varchar(45), so the audit writer truncates.

**`certificate.resident_gender_id` and `resident_marital_status_id`.** Both foreign keys point at `resident.resident_id`, not at `sex` or `marital_status`. The certificate row stores the resident id in those columns. The model comments in `Certificate` describe that. Do not describe them as lookup ids.

**Column and namespace spellings you must say correctly.** `current_enrollement_status_id`. `perform_garbage_seggragation`. Controller namespace `HouseholdManagament`. Permission prefix `womanhealth`. Pet status label `Diseased`.

### What happened to household assessment, household questions, and pet census

Household questions are not dropped. The live table `household_questions` exists. The routes `POST /api/v1/households/{household}/questions` and `PATCH /api/v1/household-questions/{householdQuestions}` exist. The register page still shows `HouseholdQuestionsForm`. The table currently has 0 rows.

Pet census did not replace that questionnaire. It is a separate module: `pet_census`, routes under `/api/v1/pet-census`, page `HouseholdPetCensusPage.vue`. It also has 0 rows.

There is no table named household assessment. If the panel uses that phrase, map it to household questions and then say pet census is an additional registry of animals in the household.

Resident verification monitoring is not a backend module. `resources/js/router/index.js` redirects `/residents/verification` to the resident list. There is no verification table and no verification permission.

---

## 5. Authentication, sessions, security

This section is current behavior only.

### Stateful Sanctum, step by step

1. The SPA calls `GET /sanctum/csrf-cookie` through `ensureCsrfCookie()` in `resources/js/services/http.js`. Sanctum's controller returns 204 and the web middleware queues the `XSRF-TOKEN` cookie.
2. Axios sends that cookie back as `X-XSRF-TOKEN` on same-origin unsafe requests. The app does not set the header by hand. Axios defaults do. `withCredentials` is true. The Blade meta `csrf-token` is not what axios reads.
3. `POST /api/v1/auth/login` hits `AuthController::login` and `AuthenticationService::login`. There is no policy on login. `LoginRequest` says anyone may attempt it.
4. On success the service calls `Auth::login($user)`, regenerates the session, stores the user log id, touches activity, and replaces the active-session cache key. No bearer token is created.
5. Later requests use the session cookie. `auth:sanctum` on a stateful request uses the `web` guard.
6. Logout is `POST /api/v1/auth/logout`.

`SANCTUM_STATEFUL_DOMAINS` is the env value quoted in section 3. `config/sanctum.php` also appends the current request host so `php artisan serve` on `127.0.0.1:8000` still gets a session.

Session driver in the live `.env` is `file`. `config/session.php` defaults to `database`, and the env overrides it. Lifetime in `.env` is 120 minutes. That lifetime is the cookie and the cache TTL for the single-session key. It is not the idle timeout. Idle timeout is the setting `session_timeout_minutes`, which is 30 in the live row.

### Login gating, in order

`AuthenticationService::login` does this:

1. Missing username: login status Invalid Username, message "Invalid username."
2. If the account is Super Admin and already Locked, it is unlocked immediately. Super Admin is never moved to Locked.
3. If a lock window has elapsed, `attemptAutoUnlock` sets the user back to Active. A locked account with no recorded lock time stays locked.
4. If `user_status.can_login` is false, the attempt is refused. Inside the lock window the message says the account is locked and includes `lockout_remaining_seconds`. Otherwise the message says locked or disabled.
5. If `personnel_id` is set, the personnel row must exist and `personnel_status_id` must be Active (constant 1). Inactive, Resigned, Retired, and On Leave cannot sign in. A user with a null `personnel_id` is not blocked by this check.
6. A wrong password increments the failure count. `max_login_attempts` is 5 and `account_lockout_minutes` is 10 in the live settings. When the count reaches the max, and the account is not Super Admin, the user status becomes Locked and the code tries to write login status 5. `max_login_attempts` of 0 would disable locking. The setting request allows `account_lockout_minutes` from 1 to 1440.

Only Active has `can_login = 1` among the seeded statuses. Disabled, Locked, Suspended, and Inactive cannot sign in.

### What every authenticated request re-checks

`EnforceSessionTimeout` runs after `auth:sanctum` on every API route except login.

1. `enforceAccountAccess` reloads the user. If the account is gone, `can_login` is false, or personnel access is denied, it logs the user out and returns 401. Those two responses do not send a `reason` code.
2. `enforceConcurrentSession` compares this session id with cache key `user_active_session:{userId}`. If another session owns the key, this request is logged out and the JSON `reason` is `concurrent_login`. The message is "You have been logged out because your account was signed in on another device."
3. `enforceSessionTimeout` reads `session_timeout_minutes`. The session key is `last_activity`. A value of 0 or less disables the idle check. An expired session returns 401 with `reason` `idle_timeout` and "Session expired due to inactivity. Please log in again."

The Vue app also has its own timer in `App.vue`: `INACTIVITY_TIME = 5 * 60 * 1000`. That 5 minutes is hardcoded. It does not read `session_timeout_minutes`. When it fires, it logs out and sends the user to login with `reason=inactive`. So the screen can log you out at 5 minutes while the server setting says 30. Say that if they ask which timeout is real. Both exist. The server one is authoritative for the API. The client one fires first in the current UI.

### Single session

On login, `replaceActiveSession` stores the Laravel session id in the cache under a lock `user_session_claim:{userId}`. The TTL is `config('session.lifetime')` minutes, minimum 1, not the idle setting. Older open success logs are closed. An audit row records the reason `concurrent_login`.

The frontend listens for `rbim:unauthorized`. `App.vue` puts `reason=concurrent_login` on the login route. `LoginPage.vue` shows the same sentence in a red banner.

### Username lowercasing

`User::standardizeUsername` trims and lowercases with `mb_strtolower`. The mutator writes that on assignment. `LoginRequest` and `StoreUserRequest` lowercase before validation. `UserRepository::findByUsername` compares `LOWER(username)`. A migration file exists to lowercase rows already stored. It has not been recorded in a `migrations` table. The live usernames are already lowercase: ellen, laila, deborah. Display formatting capitalizes words and does not change the stored username.

### Password change and redaction

`POST /api/v1/auth/password/change` uses `ChangePasswordRequest` and then `PasswordController::change`, which authorizes `changePassword` on the user (`user.changepassword`). Minimum length is not in the request rules. `AuthenticationService::changePassword` reads `password_min_length`, which is 8. The audit row uses `old_value` and `new_value` `[REDACTED]`, target `password`, entity `user`, action Update. The hash is stored in `password_hash`, which is in `$hidden`.

New accounts are created with `must_change_password` true and the password taken from setting `default_password`. That setting is stored in plaintext in `system_setting`. That is a weakness. See section 13. The router will not let a user leave the change-password screen until the flag is clear.

### CSRF

Unsafe API calls need the XSRF cookie and header described above. A 419 response clears the "cookie already fetched" flag, fetches `/sanctum/csrf-cookie` again, and retries the same request once. The user does not see a 419 message unless the retry also fails.

### Validation

Rules live in Form Requests under `app/Http/Requests`. Controllers pass `validated()` into services. Custom rules include `ValidPwdIdNumber`, `ValidBarangayContactNumber`, `ValidDefaultPassword`, `CurrentAdministratorPassword`, and `ValidPersonnelName`. Duplicate person and duplicate house number are rejected in the service, with an optional `confirm_duplicate` for the same identity.

### SQL injection, XSS, mass assignment

- Queries go through Eloquent and the query builder. The search filters that use `LOWER(column) LIKE ?` bind the user text as a parameter. That is the injection control actually in use. There is no raw concatenation of request input into SQL in the paths reviewed for search.
- Vue text interpolation escapes HTML. Certificate and report PDFs are rendered by Blade with escaped output in the certificate views. Do not claim a separate HTML purifier. There isn't one in the app code.
- Models use `$fillable`. No `$guarded` arrays were found under `app`. Controllers do not pass `$request->all()` into `create()`. They pass `validated()` or a service-built array.
- Password hashes are hidden on the user model. Excel and PDF backups omit `password`, `password_hash`, and `remember_token`. The SQL backup keeps `password_hash` so a restore can bring the accounts back. That SQL file is sensitive.

### Personnel status is not a middleware class

There is no personnel-status middleware. The check is inside `AuthenticationService` on login and again inside `enforceAccountAccess` on each authenticated request. Disabling the personnel record, or setting the user status to Disabled, ends the next API call with 401 and a logout.

---

## 6. Custom RBAC

### Tables

| Table | What it holds | What it does not hold |
|---|---|---|
| `role` | `role_id`, `role_name` | no enable flag |
| `permission` | `permission_id`, `permission` (the string) | |
| `role_permission` | `role_id`, `permission_id` | no enable, no assigned_by |
| `user_role` | `user_id`, `role_id`, `assigned_at`, `assigned_by`, `enable` | the permission list |

`enable` means this assignment counts. `assigned_by` is the user id of the administrator who assigned it.

### How a permission is resolved

`User::permissions()` and `User::hasPermission()` use `enabledPermissionQuery()`:

- Start from `permission`.
- Keep permissions whose role has a `user_role` row for this user with `enable = 1`.
- A user with two enabled roles gets the union.
- `hasPermission` is an `exists()` on that query for the exact string.

`roles()` itself also filters `wherePivot('enable', 1)`.

`isSystemAdministrator()` is true for Super Admin, and also for Admin. `isGuest()` is Guest and not a system administrator. `isAdmin()` is only the role named Admin. Several policies use `isAdmin()` as a bypass on view and update, and do not use that bypass on create. Super Admin does not receive that bypass. Super Admin passes a policy only when one of their enabled roles actually has the string, or when the policy calls `isSystemAdministrator()`.

### Naming

Strings are `{module}.{action}` with no extra dot segments. Actions in the live data are `view`, `create`, `update`, `delete`, `updatestatus`, `resetpassword`, `changepassword`, `edit`, `export`, `restore`, `archive`.

### Spellings that must match exactly

Searched the repo, including both SQL dumps.

- `edcuation` does not occur. Education permissions are `education.view`, `education.create`, `education.update`. If a slide still says `edcuation.update`, the slide is wrong.
- `womenhealth` does not occur. The live strings are `womanhealth.view`, `womanhealth.create`, `womanhealth.update`. `WomenHealthPolicy` and `resources/js/utils/permissions.js` and `ResidentDetailPage.vue` all use `womanhealth`. A correctly spelled `womenhealth.view` would fail the check.
- A different typo, not a permission: column `current_enrollement_status_id`.

`householdquestion.view` and `householdquestion.create` are real rows in `permission` and are listed in the role-permission screen. `HouseholdQuestionsPolicy` does not read them. View uses `household.view`. Create uses `household.create` or `household.update` or `isAdmin()`. Update uses `householdquestion.update`. Say that if they point at the unused strings.

`report.update` is granted to Admin and the policy method exists. No controller calls `authorize('update')` on `Report`. Preview uses `filter`. Export uses `create`.

### Why custom, instead of Spatie

Spatie permission is not installed and is not mentioned in the application code. The model we needed is visible in the tables: an assignment can be disabled without deleting it (`user_role.enable`), we record who assigned it (`assigned_by`), and the effective set is the union of every enabled role. Policies then add a second rule, such as "Admin may update even when we also check a string" and "create does not get that bypass". A package would still have needed those two rules. We kept the four tables small enough to show on one diagram.

### How the screen hides actions

There is no `v-permission` directive. `useAuth.js` keeps the permission names from `/api/v1/auth/me` in a module-level ref. `hasPermission` is `permissions.includes(slug)`.

- The router `beforeEach` calls `canAccessRoute`. If the route's permission list fails, the user is sent to the dashboard, not to `/forbidden`. `/forbidden` exists and nothing in the guard navigates to it.
- The sidebar omits a tab when the permission is missing (`useSectionTabs.js`).
- Pages compute `canCreate`, `canUpdate`, and so on, and put `v-if` on the button. Example: the household Update button requires `household.update`.
- `canPerformUpdate` in `resources/js/utils/residentProfiling.js` returns true for the Admin role even without the section permission. `canPerformCreate` does not. That matches the policy split.
- `utils/permissions.js` is only the label catalog for the Role Permission page. It does not authorize anything.

### Full matrix from the live database

Query:

```sql
SELECT r.role_name, p.permission
FROM role r
JOIN role_permission rp ON rp.role_id = r.role_id
JOIN permission p ON p.permission_id = rp.permission_id
ORDER BY p.permission_id, r.role_id;
```

That query returns 175 rows. The matrix below is every permission (81) against every role (4). A blank cell means no `role_permission` row.

| Permission | Encoder | Admin | Super Admin | Guest |
|---|---|---|---|---|
| `user.create` |  |  | Yes |  |
| `user.view` |  |  | Yes |  |
| `user.resetpassword` |  |  | Yes |  |
| `user.updatestatus` |  |  | Yes |  |
| `userlog.view` |  |  | Yes |  |
| `userrole.create` |  |  | Yes |  |
| `userrole.view` |  |  | Yes |  |
| `userrole.updatestatus` |  |  | Yes |  |
| `personnel.create` |  |  | Yes |  |
| `personnel.view` |  |  | Yes |  |
| `personnel.update` |  |  | Yes |  |
| `pposition.create` |  |  | Yes |  |
| `pposition.view` |  |  | Yes |  |
| `pposition.delete` |  |  | Yes |  |
| `setting.view` |  | Yes | Yes |  |
| `setting.update` |  | Yes | Yes |  |
| `user.changepassword` | Yes | Yes | Yes | Yes |
| `auditlog.view` |  | Yes | Yes |  |
| `street.view` | Yes | Yes |  | Yes |
| `street.create` | Yes | Yes |  | Yes |
| `street.delete` |  | Yes |  |  |
| `household.view` | Yes | Yes |  | Yes |
| `household.create` | Yes | Yes |  | Yes |
| `household.update` | Yes | Yes |  |  |
| `householdquestion.view` | Yes | Yes |  | Yes |
| `householdquestion.create` | Yes | Yes |  | Yes |
| `nationality.view` | Yes | Yes |  | Yes |
| `nationality.create` | Yes | Yes |  | Yes |
| `nationality.delete` |  | Yes |  |  |
| `ethnicity.view` | Yes | Yes |  | Yes |
| `ethnicity.create` | Yes | Yes |  | Yes |
| `ethnicity.delete` |  | Yes |  |  |
| `resident.view` | Yes | Yes |  | Yes |
| `resident.create` | Yes | Yes |  | Yes |
| `resident.update` | Yes | Yes |  |  |
| `religion.view` | Yes | Yes |  | Yes |
| `religion.create` | Yes | Yes |  | Yes |
| `religion.delete` |  | Yes |  |  |
| `education.view` | Yes | Yes |  | Yes |
| `education.create` | Yes | Yes |  | Yes |
| `education.update` | Yes | Yes |  |  |
| `economic.view` | Yes | Yes |  | Yes |
| `economic.create` | Yes | Yes |  | Yes |
| `economic.update` | Yes | Yes |  |  |
| `infanthealth.view` | Yes | Yes |  | Yes |
| `infanthealth.create` | Yes | Yes |  | Yes |
| `infanthealth.update` | Yes | Yes |  |  |
| `health.view` | Yes | Yes |  | Yes |
| `health.create` | Yes | Yes |  | Yes |
| `health.update` | Yes | Yes |  |  |
| `womanhealth.view` | Yes | Yes |  | Yes |
| `womanhealth.create` | Yes | Yes |  | Yes |
| `womanhealth.update` | Yes | Yes |  |  |
| `sociocivic.view` | Yes | Yes |  | Yes |
| `sociocivic.create` | Yes | Yes |  | Yes |
| `sociocivic.update` | Yes | Yes |  |  |
| `migration.view` | Yes | Yes |  | Yes |
| `migration.create` | Yes | Yes |  | Yes |
| `migration.update` | Yes | Yes |  |  |
| `ctc.view` | Yes | Yes |  | Yes |
| `ctc.create` | Yes | Yes |  | Yes |
| `ctc.update` | Yes | Yes |  |  |
| `skills.view` | Yes | Yes |  | Yes |
| `skills.create` | Yes | Yes |  | Yes |
| `skills.update` | Yes | Yes |  |  |
| `report.view` |  | Yes |  |  |
| `report.create` |  | Yes |  |  |
| `report.update` |  | Yes |  |  |
| `petcensus.view` | Yes | Yes |  | Yes |
| `petcensus.update` | Yes | Yes |  |  |
| `petcensus.create` | Yes | Yes |  | Yes |
| `householdquestion.update` | Yes | Yes |  |  |
| `certificate.create` | Yes | Yes |  |  |
| `certificate.view` | Yes | Yes |  |  |
| `certificate.edit` | Yes | Yes |  |  |
| `backup.export` |  | Yes | Yes |  |
| `backup.restore` |  |  | Yes |  |
| `retention.view` |  | Yes | Yes |  |
| `retention.update` |  | Yes | Yes |  |
| `retention.archive` |  | Yes | Yes |  |
| `user.delete` |  |  | Yes |  |

Read the union before you answer "can ellen do this". ellen is Encoder plus Super Admin, so she has Encoder's registry and certificate grants and Super Admin's user-administration grants. She does not have `report.view`, because neither of her roles does. laila is Admin plus Super Admin, so she has reports, backup restore, and user administration. deborah is Encoder only.

---

## 7. Module-by-module breakdown

Routes below are under `/api/v1`. Unless the row says `system.admin`, the middleware is `auth:sanctum` and `session.timeout` only. Section policies follow one pattern: view and viewAny are `{perm}.view` or `isAdmin()`; create is `{perm}.create` only; update is `{perm}.update` or `isAdmin()`. Store also authorizes `view` on the resident.

Age and sex gates live on `Resident` and are copied in `resources/js/utils/residentProfiling.js`.

| Section | Applies when | Service rejects an ineligible save |
|---|---|---|
| Education | age 3 or older. Highest level is relevant from age 5. Enrollment is relevant from 3 through 24. | No. `EducationService` forces Not Applicable values outside those field gates. |
| Economic | age 15 or older | No |
| Infant health | `isInfant()`: 0 to 11 months | Yes |
| Health | always | No age gate |
| Women's health | female and age 10 to 54, and a health row must already exist | Yes |
| Sociocivic | age 10 or older. Solo parent from 10, voter from 15, senior IDs from 60. | Yes for the section. Under a field gate, the ids are cleared. |
| Migration | always | No |
| CTC | age 18 or older | Yes |
| Skills | age 15 or older | Yes |

`profilingCompleteness()` counts a section as done when the row exists. It does not score individual fields. The summary string is "N of M applicable sections completed". Resident show and list include `applicable_sections` and `profiling_completeness`.

### User management

Purpose. Create staff accounts, set status, reset the password to the default, and force a password change on first login.

Who. Route group `system.admin` (Admin or Super Admin). Policies still require the strings. From the matrix, only Super Admin has `user.create`, `user.view`, `user.updatestatus`, `user.resetpassword`, `user.delete`. Every role has `user.changepassword` for their own password.

Files. `UserController`, `StoreUserRequest`, `UserPolicy`, `UserService`, `UserRepository`, model `User`. Vue: `pages/users/UsersPage.vue`.

Endpoints. `GET/POST /users`, `GET/DELETE /users/{user}`, `PATCH /users/{user}/status`, `POST /users/{user}/reset-password`, `GET /users/create-options`, `GET /user-statuses`.

Rules. Username is lowercased. New users get `must_change_password` true, status Active, and the plaintext `default_password` from settings, hashed into `password_hash`. Super Admin cannot be moved to Locked. Delete is a real route.

Tables. `user`, `user_status`, `user_role`.

Audit. Create logs entity `user`, target `account`, `record_id` the new user id, `new_value` the username. Status changes log target `status`. Password reset and self-service password change log `[REDACTED]`.

Tricky. `getAuthIdentifierName()` returns `username`, so the session identifier is the username. There is no `remember_token`.

### Role assignment and the permission catalog

Purpose. Assign a role to a user, enable or disable that assignment, and show which permissions each role has. There is no endpoint that creates a new permission string or edits `role_permission`. The matrix is data, not a screen you can redesign from the UI.

Who. `system.admin` plus `userrole.view`, `userrole.create`, `userrole.updatestatus`. Those three are Super Admin only. The Vue routes also set `requiresSuperAdmin`.

Files. `UserRoleController`, `RolePermissionController`, `UserRolePolicy`, `UserRoleService`, `UserRoleRepository`, models `Role`, `Permission`, `UserRole`, `RolePermission`. Vue: `UserRolesPage.vue`, `RolePermissionsPage.vue`. Labels: `resources/js/utils/permissions.js`.

Endpoints. `GET/POST /users/{user}/roles`, `PATCH /user-roles/{userRole}/status`, `GET /role-permissions`.

Rules. Assign starts with `enable` true and stamps `assigned_by`. The status patch toggles `enable`. Disabling a role removes its permissions from the union on the next check. It does not delete the row.

Audit. Entity `user role`, target `status`, when enable changes.

### Barangay personnel and positions

Purpose. The people who work at the hall. A user may be linked to one personnel row. Certificate issuance requires the issuer to have a personnel row. The Punong Barangay name used on certificates is resolved from personnel, not typed into the certificate form (`punong_barangay_name` is prohibited on the certificate request).

Who. Personnel index, store, and update are inside `system.admin`. Strings: `personnel.view`, `personnel.create`, `personnel.update` (Super Admin only in the matrix). Position create and delete are also `system.admin` plus `pposition.create` and `pposition.delete`. Position index is outside that group so a form can list positions, and the Vue route still requires Super Admin plus `pposition.view`.

Files. `PersonnelController`, `BarangayPersonnelController` (this one is positions, despite the name), `PersonnelPolicy`, `BarangayPersonnelPolicy`, `BarangayPersonnelService`, `PunongBarangayName`. Vue: `PersonnelPage.vue`, `PersonnelPositionsPage.vue`.

Endpoints. `GET/POST /barangay-personnel`, `PATCH /barangay-personnel/{personnel}`, `GET/POST /personnel-positions`, `DELETE /personnel-positions/{position}`.

Rules. Personnel status Active is the only status that may log in when the user is linked. Names go through `ValidPersonnelName`.

Tables. `barangay_personnel`, `personnel_position`, `personnel_status`, `sex`, `suffix`.

Audit. Create logs entity `barangay personnel`.

### Lookups and geography

Purpose. Shared lists: PSGC place names, and the short code tables the forms use.

Who. `GET /lookups/{lookup}` and the dedicated GET routes are any authenticated user, then the policy for that model. Writable creates: streets, nationalities, religions, ethnicities use their own `.create` string. Deletes of those four, and of streets, sit behind `system.admin` and the `.delete` string (Admin in the matrix, not Super Admin, unless that user also has Admin). Health and pet lookup writes use the health or household permissions, not a dedicated delete. `ReferenceLookupPolicy` covers the seeded Increment 2 lists. `LookupType::isReadOnlyReference()` marks clan, household status, marital status, relationship, resident status, resident type, sex, specie, breed, pet status, suffix, and the Increment 2 education, health, sociocivic, migration, and housing lookups as lists without a general create/delete API. Some of those still have a narrow create path (health labels, pet labels, skill types) used while encoding.

Files. `LookupController`, `StreetController`, `NationalityController`, `ReligionController`, `EthnicityController`, `HealthLookupWriteController`, `DisabilityController`, `PetLookupWriteController`, `SkillTypeController`. Vue: `LookupManagementPage.vue`, `LookupTableManager.vue`.

Endpoints. The long GET list in `routes/api.php` from `clans` through `construction-material-outer-walls`, plus `POST` for streets, nationalities, ethnicities, religions, provinces, municipalities, barangays, species, breeds, sexes, skill types, disabilities, and the health label routes. `DELETE` for streets, nationalities, ethnicities, religions, personnel positions.

Rules. New labels are title-cased and matched with `LOWER(column) = ?` so "Catholic" and "catholic" cannot both be inserted. Delete of a lookup that is still referenced returns a conflict (SQLSTATE 23000). `canListResidentReferenceData()` lets an encoder load streets and similar lists while registering, even when they are not the administrator of that table.

Tables. Every lookup in section 4, plus `province`, `municipality_city`, `barangay`, `country`.

Audit. Create logs the lookup name as the target. Street delete is logged as action Update, entity `street`. Nationality, religion, and ethnicity follow the same pattern.

### System settings

Purpose. Barangay name, address, contact, email, password policy, lockout, idle timeout, retention days, and the Punong Barangay signature file.

Who. `system.admin` plus `setting.view` and `setting.update`. Both Admin and Super Admin have those two strings. The Vue settings page also requires a system administrator. The signature upload and delete routes are in the same group.

Files. `SystemSettingController`, `UpdateSettingRequest`, `SystemSettingPolicy`, `SystemSettingService`, `SettingRepository`, model `Setting` on table `system_setting`. Vue: `SettingsPage.vue`.

Endpoints. `GET /settings`, `PATCH /settings/{setting}`, `POST/DELETE /settings/punong-barangay-signature`, `GET /location-profile` (location profile is outside the admin group so certificates and the shell can read the place name).

Rules. `setting_value` is varchar(45). A longer address will not fit. `punong_barangay_signature` is prohibited on the generic update request. The file is uploaded separately to disk `local` (`config/certificates.php` `signature_disk`) at `signatures/punong_barangay.png`. Contact number uses `ValidBarangayContactNumber`.

Audit. Signature upload and delete log target `punong_barangay_signature`. Setting updates log the changed key.

### Logs, retention, backup

Purpose. See who signed in, see who changed which field, move old rows to archive tables, and export or restore the database.

Who.

- Audit log index: `system.admin` and `auditlog.view` (Admin and Super Admin).
- User log index: `system.admin` and `userlog.view` (Super Admin only in the matrix).
- Retention: `retention.view`, `retention.update`, `retention.archive` (Admin and Super Admin).
- Backup export: `backup.export` (Admin and Super Admin). Restore: `backup.restore` (Super Admin only). The Vue page also requires Super Admin for the restore control.

Files. `AuditLogController`, `UserLogController`, `LogRetentionController`, `DatabaseBackupController`, matching services, repositories, and policies. Vue: `LogsPage.vue`, `LogRetentionPage.vue`, `DatabaseBackupPage.vue`.

Endpoints. `GET /audit-logs`, `GET /user-logs`, `GET/PUT /log-retention`, `GET /log-retention/preview`, `POST /log-retention/archive`, `POST /database-backups/export`, `POST /database-backups/restore`.

Rules. Retention reads `audit_log_retention_days` and `user_log_retention_days` (both 365 in the live rows). Archive copies rows older than the cutoff into `audit_log_archive` or `user_log_archive` in batches, then deletes the live rows. Open user logs (`logout_time` null) are not archived. List endpoints take `source=archive` or the active table. Backup export writes SQL, Excel, or PDF. Restore accepts a `.sql` file this app produced, writes a local safety copy, replaces the listed tables inside a transaction, and resets auto-increment values. Excluded tables are in `config/database_backup.php` (sessions, cache, jobs, and the framework tables). A file that is not this system's backup is rejected.

Audit. Backup export writes an audit row. Archive writes `archived_by`.

Tricky. Excel and PDF omit password columns. The SQL dump keeps `password_hash` so restore can bring accounts back. The PDF backup stops at 300 rows per table (`pdf_row_limit`). Excel and SQL do not.

### Household registration, update, and view

Purpose. Register a household and its head as one action. List, open, and update address and status. The head is not edited by sending a new `head_resident_id` on the household update. That field is prohibited and the repository also unsets it.

Who. `household.view` (or Admin) to list and open. `household.create` to register. There is no Admin bypass on create. `household.update` (or Admin) to update. Guest has view and create, not update.

Files. `HouseholdController`, `StoreHouseholdRequest`, `UpdateHouseholdRequest`, `IndexHouseholdRequest`, `HouseholdPolicy`, `HouseholdServices`, `HouseholdRepository`, model `Household`. Vue: `HouseholdsPage.vue`, `HouseholdRegisterPage.vue`, `HouseholdDetailPage.vue`, `HouseholdIdentificationForm.vue`.

Endpoints. `GET/POST /households`, `GET/PATCH /households/{household}`.

Rules. Head age is at least 15. Relationship is forced to Head (`RelationshipToHouseholdHead::HEAD` is 1). Default status is Active. Duplicate house number becomes a validation error on `house_number`. The same person cannot be registered twice unless `confirm_duplicate` is sent. A head who leaves Active status (Moved Out, Deceased, Archive) needs a replacement head who is another member, at least 15, in the same active household. A household with only the head can be left without a replacement, and the household is then set Inactive because `head_resident_id` cannot be null. A head cannot be moved to another household. Update strips `head`, `head_resident_id`, and `has_basement`.

Filters on the index: `clan_id`, `street_id`, `household_status_id`. The household index does not search by person name. Person search is on the resident index.

Tables. `household`, `resident`, `street`, `clan`, `household_status`, `suffix`, `sex`.

Audit. One Create for the household (`new_value` is the head's name) and one Create for the head resident. Updates log each changed snapshot field as "Updated household {target}".

Tricky. The circular foreign key in `createHousehold`, described in section 4 and walked in section 11. `UpdateHouseholdRequest::householdId()` accepts the route value as either a bound `Household` model or a raw id, because Form Request rules can run before or after route-model binding.

### Household questions

Purpose. One questionnaire per household: tenure of the unit and the lot, lighting fuel, cooking fuel, drinking water, kitchen garbage, toilet, building type, outer wall, garbage segregation, common diseases, primary needs, where they intend to be in five years, and female and child deaths.

This module is live. It was not removed when pet census was added.

Who. View uses `household.view` or Admin, not `householdquestion.view`. Create uses Admin or `household.create` or `household.update`, not `householdquestion.create`. Update uses Admin or `householdquestion.update`.

Files. `HouseholdQuestionsController`, `ValidatesHouseholdQuestions`, `HouseholdQuestionsPolicy`, `HouseholdQuestionsService`, `HouseholdQuestionsRepository`, model `HouseholdQuestions`. Vue: `HouseholdQuestionsForm.vue`, `HouseholdQuestionsFields.vue`, used from the register page and the detail page.

Endpoints. `POST /households/{household}/questions`, `PATCH /household-questions/{householdQuestions}`. No index and no delete.

Tables. `household_questions` and the child tables in section 4. The service locks the household so two saves do not both insert. The live index named `household_id` on that table is not unique (`information_schema.STATISTICS`, NON_UNIQUE = 1). The database will not reject a second questionnaire by itself.

Audit. Create entity `household_questions`. Update goes through `LogsAuditableFieldChanges` with prefix "Updated household questions".

Tricky. Disease and need names are title-cased and matched case-insensitively. The segregation column is spelled `perform_garbage_seggragation`. `common_disease` has no declared foreign key.

### Pet census

Purpose. Animals kept by a household: breed, sex, birth date, spay or neuter, rabies date, status. Many pets per household.

Who. `petcensus.view`, `petcensus.create`, `petcensus.update`. The policy does not add an Admin bypass. Guest has view and create, not update.

Files. `PetCensusController`, `ValidatesPetCensus`, `PetCensusPolicy`, `PetCensusService`, `PetCensusRepository`, model `PetCensus`. Vue: `HouseholdPetCensusPage.vue`, `HouseholdPetCensusForm.vue`.

Endpoints. `GET/POST /pet-census`, `PATCH /pet-census/{petCensus}`.

Search. `search` covers pet id, species, breed, household id, house number, street, and head name, plus filters `pet_status_id`, `specie_id`, `breed_id`. Text uses `LOWER(...) LIKE`.

Tables. `pet_census`, `specie`, `breed`, `sex`, `pet_status`.

Audit. Create and update, entity `pet_census`.

Tricky. Updating a household rejects pet ids that are not already on that household. Live status label "Diseased" is what the database says.

### Resident registration, update, view, and search

Purpose. Add a member to a household that already exists. The head is created only with the household. List, open, and update demographics.

Who. `resident.view` or Admin. `resident.create` with no Admin bypass. `resident.update` or Admin. Guest has view and create, not update.

Files. `ResidentController`, `StoreResidentRequest`, `UpdateResidentRequest`, `IndexResidentRequest`, `ResidentPolicy`, `ResidentServices`, `ResidentRepository`, model `Resident`. Vue: `ResidentsPage.vue`, `ResidentRegisterPage.vue`, `ResidentDetailPage.vue`, `ResidentDemographicsFields.vue`, `SequentialResidentRegistration.vue`.

Endpoints. `GET/POST /residents`, `GET/PATCH /residents/{resident}`.

Rules. Blank nationality, religion, and ethnicity are stored as NULL. Clan defaults from the household. Status defaults to Active. Duplicate identity is last name, first name, middle name, suffix, and date of birth, case-insensitive, unless `confirm_duplicate`. Suffix labels that start with "not applic" are ignored in the identity match. A head cannot change household. Leaving Active as the head uses the replacement rule from the household module.

Search and filters, `ResidentRepository::matchingResidents`: `search`, `household_id`, `sex_id`, `resident_type_id` through the migration row, `resident_status_id`, `age_min`, `age_max` using `TIMESTAMPDIFF(YEAR, date_of_birth, CURDATE())`, `page`, `per_page` (default 50, max 100), `slim` for names only. Search is `LOWER(...) LIKE` on names, suffix, the concatenated name, household id, house number, street, and head name.

Tables. `resident` and the demographic lookups.

Audit. Create entity `resident`. Update logs each changed field.

Verification. There is no verification module. `/residents/verification` redirects to the resident list.

Shared UI. `HouseholdContinueMembersFlow` and `ResidentRegisterPage` both use `useSequentialResidentRegistration`. The count is 1 to 10. After the household wizard saves the head, the same flow adds more members. Pet census only imports the max constant.

### The nine sub-records

Shared write guard: `SerializesResidentSectionWrites::withResidentLock` takes the named lock `resident-section:{id}`, locks the resident row, and catches `UniqueConstraintViolationException` with the message "This record was already saved for this resident." The comment in that trait says a unique index is the backstop. Queried on 16 November 2026, the live indexes on `resident_id` for `education` (`resident_education`), `economic`, `infant_health`, `health`, `sociocivic`, `migration`, `community_tax_cert` (`residentctc`), and `skills_development` are not unique. `women_health.health` on `health_id` is not unique either. Migration `2026_10_29_150629_add_unique_indexes_for_one_record_per_parent.php` describes those unique indexes and has not been applied. Two encoders are still serialized by the named lock. A write that skips the lock can insert a second row, and the catch will not fire, because MySQL will accept it.

| Module | Permission prefix | Endpoints | Table | Audit entity | Rule that is easy to get wrong |
|---|---|---|---|---|---|
| Education | `education` | `POST /residents/{resident}/education`, `PATCH /educations/{education}` | `education` | `education` | Not Enrolled clears the school place and forces Not Applicable school level. Column is `current_enrollement_status_id`. |
| Economic | `economic` | `POST /residents/{resident}/economic`, `PATCH /economics/{economic}` | `economic` | `economic` | Some income sources skip work details and store Not Applicable status and a null place (`EconomicService::applyWorkDetailRules`). |
| Infant health | `infanthealth` | `POST /residents/{resident}/infant-health`, `PATCH /infant-health/{infantHealth}` | `infant_health` | `infant_health` | Place, attendant, and immunization labels are find-or-create. Only infants. |
| Health | `health` | `POST /residents/{resident}/health`, `PATCH /health-records/{health}` | `health` | `health` | Facility "None" stores the Not Applicable visit reason. PWD id is kept only when the disability is a real condition. Otherwise `pwd_id_number` is null. The validator wants 16 digits. The column is still INT. |
| Women's health | `womanhealth` | `POST /residents/{resident}/women-health`, `PATCH /women-health/{womenHealth}` | `women_health` | `women_health` | Requires a health row. Inserts `health_id`. "None" as the method stores the Not Applicable FP source and requires the intention flag. Any other method stores intention as true. |
| Sociocivic | `sociocivic` | `POST /residents/{resident}/sociocivic`, `PATCH /sociocivics/{sociocivic}` | `sociocivic` | `sociocivic` | Voter answer yes/no is not what is stored. A barangay name is kept. Non-registered solo parent clears the Solo Parent ID. Senior ids apply from age 60. |
| Migration | `migration` | `POST /residents/{resident}/migration`, `PATCH /migrations/{migration}` | `migration` | `migration` | "Since birth" becomes Non-Migrant (type 1), transfer date equals birth date, reasons become Not Applicable, will-return is false. Otherwise a stay of at least 6 months is Migrant (2) and under 6 months is Transient (3). Migrants need a leave reason, a transfer reason, and a return flag. If they will return, stay-until must be after the transfer date. |
| CTC | `ctc` | `POST /residents/{resident}/ctc`, `PATCH /ctcs/{ctc}` | `community_tax_cert` | `ctc` | No valid CTC forces `ctc_issued_here` false. The primary key column is named `community_tax_cert`. |
| Skills | `skills` | `POST /residents/{resident}/skills`, `PATCH /skills/{skillsDevelopment}` | `skills_development` | `skills_development` | Training and skill type are find-or-create. Age 15 or older. |

Disability create uses `DisabilityPolicy`: Admin, or `health.create`, or `health.update`, or the reference-list check. `delete` on that policy returns false. Health label creates use `HealthLookupWritePolicy`. Skill type create uses `SkillTypeWritePolicy` (`skills.create` or `skills.update` or Admin).

Controllers, form requests, policies, services, and repositories sit in matching folders under `app/Http/Controllers/ResidentManagement`, `app/Http/Requests/ResidentManagement`, `app/Policies/ResidentManagement`, `app/Services/ResidentManagement`, and `app/Repositories/ResidentManagement`. The detail screen is `ResidentDetailPage.vue` with `ResidentSectionWizard.vue`.

### Profiling completeness

Not a separate route. `Resident::applicableSections()` and `profilingCompleteness()` run when a resident is shown or listed. A missing date of birth makes `age()` null, so every age-gated section is not applicable, while health and migration stay applicable. Women's health also needs female (`sex_id` 2). LGBTQIA+ (sex id 3) does not satisfy `isFemale()`, so women's health does not apply.

Certificates do not call `profilingCompleteness()`. An incomplete profile can still be issued a certificate. That is deliberate. The hall issues clearances before every section is filled. Completeness is a monitoring aid on the resident screen, not an eligibility gate.

### Report generation

Purpose. One screen produces every census table the barangay asked for. Rows are not stored. `app/Models/Report.php` is a policy anchor only.

Who. The Vue route requires `report.view`, which only Admin has. `ReportPolicy::filter` returns true for any signed-in user, and preview calls `filter`. Export calls `create`, which is `report.create`, also Admin only. `report.update` is unused by the controllers. Encoder, Guest, and a Super Admin who is not also Admin cannot open the report page. ellen cannot. laila can.

Files. `ReportController`, `ReportPreviewRequest`, `ReportOptionsRequest`, `ReportPolicy`, `ReportService`, `ReportRepository`, `ReportSchema`, `config/report_categories.php`, `config/report_columns.php`. Vue: `pages/reports/ReportGenerationPage.vue`, `services/reportService.js`.

Endpoints.

- `GET /reports/categories` lists categories the policy allows the user to see.
- `GET /reports/options` loads choices for the selected category.
- `POST /reports/preview` returns a page of JSON.
- `POST /reports/export` returns the file.

How one stack serves every category. The request sends a `category` string. `ReportSchema::category()` reads `config/report_categories.php`. `level` chooses the root model: `household` or `resident`. `ReportRepository::buildReportQuery` ANDs the filters, applies the audience, eager-loads the relations, and sorts. Unknown keys throw "Unknown report category". Adding a category is a new key in that config, plus columns in `config/report_columns.php` if the column groups are new. Validation is `Rule::in(array_keys(config('report_categories')))`. No new controller is required.

Household-level categories use `$category()`. Resident-level categories use `$residentCategory()` or `$residentAttribute()`. Household-question categories set `questions: true`. Households with no questionnaire are included only while every sub-filter is still All. The moment a question filter is set, the query requires a `household_questions` row.

Audiences on resident categories, in `ReportRepository::applyAudience`:

- infant: 0 to 11 months
- women: female and age 10 to 54
- ctc: age 18 or older
- skills: age 15 or older

Gender and "Other". There is no choice hardcoded as Other. Filters with `choice_source: sex` keep All and then append every `sex` row. The comment in `ReportSchema::withSexChoices` says "Male, Female, and Other". The live `sex` rows are Male, Female, and LGBTQIA+. That third row is what the screen shows. The `gender` key is declared twice in `config/report_categories.php` (once before nationality and again after resident status). The two definitions are the same shape. PHP keeps the later one.

Preview versus export. Both call `assemble()`. Preview pages at `ReportSchema::PREVIEW_PER_PAGE` (25). Export loads all rows. `format` is `excel`, `csv`, or `pdf`. The default branch is Excel: `Excel::download(new ReportWorkbookExport(...), $filename.'.xlsx')`. PDF uses Dompdf on `reports.export`, landscape. CSV is built in the service. After the file is built, one audit row is written: action Export, `record_id` 0, description "Export report", `old_value` a filter summary clipped to 45 characters, `new_value` the format, target `format`, entity `report`. The logs screen prints record id 0 as N/A.

Category keys actually in the config (the second `gender` overwrites the first):

Household: `clan`, `street`, `house_story_basement`, `household_status`, `ownership`, `fuel`, `water_source`, `kitchen_garbage`, `segregate_garbage`, `toilet_facility`, `building_type`, `construction_material`, `female_died`, `child_died`, `common_disease`, `primary_need`, `pets`.

Resident: `gender`, `nationality`, `religion`, `ethnicity`, `marital_status`, `resident_status`, `relationship_to_hh`, `education`, `economic`, `health`, `infant_health`, `women_health`, `sociocivic`, `migration`, `ctc`, `skills`, `resident_cross_filter` (the label is Age).

Sociocivic topic checkboxes use `apply: none`, so the topic boxes themselves do not add a WHERE. The child filters (solo parent, senior, voter) do, when their `visible_when` matches.

### Certificate generation

Purpose. Issue the barangay's paper certificates from a resident record, keep a history, and allow a later edit of the text without changing who it was for.

Who. `certificate.view`, `certificate.create`, `certificate.edit` are on Encoder and Admin. Guest and a pure Super Admin do not have them. ellen can issue certificates because she is an Encoder. Overrides of the autofilled name, address, or requester require `certificate.edit`.

Files. `CertificateController`, requests under `app/Http/Requests/Certificate`, `CertificatePolicy`, `CertificateService`, `CertificateRepository`, models `Certificate`, `TypeOfCertificate`, `DeathCertificate`, `LowIncomeCertificate`, `CertificateSoloParent`, `CertificateSoloParentChild`. Config: `config/certificate_types.php`, `config/certificates.php`. Blade: the certificate views under `resources/views/certificates`. Vue: `CertificatesPage.vue`, `CertificatePreview.vue`, `CertificateHistoryPage.vue`, `CertificateHistoryDetailPage.vue`, `services/certificateService.js`.

Endpoints.

- `GET /certificates/types`
- `GET /certificates/residents` search plus eligibility
- `POST /certificates/preview` autofill, no signature embedded
- `POST /certificates` issue, PDF inline, response header `X-Certificate-Id`
- `PATCH /certificates/{certificate}` revise. Type, resident, issuer, and original issue date stay fixed.
- `GET /certificates/history` and `GET /certificates/residents/{resident}/history`
- `GET /certificates/signature` streams the Punong Barangay file

Types, config key to kind. Keys match `type_of_certificate_id`. There is no key 5. The `oath` key is config only and is printed as page 2 of type 3.

| Id | kind | Title in config |
|---|---|---|
| 1 | residency | Certificate of Residency |
| 2 | clearance | Barangay Clearance |
| 3 | first_time_job_seeker | Barangay Certification (RA 11261). `packet: true` adds the oath. |
| 4 | low_income_amount | Certificate of Low Income, with a stated amount |
| 6 | solo_parent | Affidavit of Solo Parent |
| 7 | low_income | Low Income Certification |
| 8 | death | Death certification |
| 9 | good_moral | Good Moral Certificate |

`listTypes()` returns database rows joined to this config. A database type with no config entry is rejected by `requireType`.

Flow you can say out loud. Pick the type. Search the requester. The service builds a document from the resident, the household address, and the barangay settings. The clerk checks purpose and the representative option, edits if they have `certificate.edit`, previews, then issues. Issue writes the certificate row, the side table when the type needs one, and the PDF, in one transaction, then the audit rows.

Eligibility, from `CertificateService::eligibility`. There is no completeness check.

- Deceased residents can receive only a death certificate.
- A death certificate requires status Deceased.
- Any other status that is not Active is blocked. The reason is "Resident status is {label}."
- If the latest migration row is Transient, the resident is blocked. The reason is "Transient residents are not eligible for certificates."
- If there is no migration row, the resident stays eligible and the warning is "Resident type is not recorded (no Migration record)."
- Solo parent recorded as "non-solo parent" adds a warning and does not block.

Preview still builds the document when `eligible` is false, so the clerk can see why. `issue` and `revise` throw a validation error when the resident is not eligible. The issuer must have a linked personnel row. The solo-parent type also requires an active Solo Parent president and a Social Services kagawad.

Representative line. When `representative_requested` is set, the service builds "This Certification was issued upon the request of {representative_name}..." and either replaces a paragraph that already says "issued upon the request", or inserts it before the issued line, or appends it. Death uses its own sentence.

Signature and letterhead. `allows_signature` is true for every type in the config. The file is `signatures/punong_barangay.png` on the local disk. Preview always passes `embedSignature = false`. If the clerk asks to attach the signature and the file is missing, the PDF still prints with a blank line and a warning that no signature file is on record. Letterhead variants are `standard` and `punong`. Logos come from `resources/certificates/logos`. A missing logo is recorded and generation still succeeds. Paper size comes from the type or from `config/certificates.php`. Type 3 is legal. Dompdf renders `certificates.show`.

Side tables. Death writes `death_certificate` (ethnicity, date, place, cause). Low income writes `low_income_certificate` (include amount, stated amount, resident since). Solo parent writes `certificate_solo_parent` and `certificate_solo_parent_child`.

Audit on issue, inside the same transaction: Create, `record_id` the certificate id, target `record`, `new_value` the type name. Then Print, target `signature`, `new_value` "With signature", "Without signature", or "Signature file missing". Revise writes one Update per changed field (purpose, representative, death fields, income, solo-parent fields, children) and then the same Print row. Values are clipped to 45 characters.

### Dashboard

Purpose. Two views of the same census. One is the chart dashboard. One is the tile and drill-down census statistics.

Who. Both route groups are any authenticated user. They do not check `report.view`. Sensitive census tiles and census export are hidden from encoders who are not Super Admin. Chart export on the category page uses `report.create`.

Files. `DashboardController`, `DashboardService`, `CensusDashboardController`, `CensusDashboardService`, `config/census_statistics.php`. Vue: `DashboardPage.vue`, `StatisticPage.vue`, `CategoryChartPage.vue`, components under `components/dashboard`.

Endpoints.

- `GET /dashboard/statistics` and `GET /dashboard/statistics/overview`
- `GET /dashboard/tiles`
- `GET /dashboard/stats/{statistic}`
- `GET /dashboard/stats/{statistic}/export` (CSV)

`statistics()` returns household, resident, clan, and street counts, plus charts for the housing questions, pets, and the resident sections. Slices beyond the top 5 become "Others". `overview()` pages the household or resident rows behind a chart. Tiles from config: `residents`, `households`, `clans`, `streets`, `seniors`, `voters`, `solo-parents`, `pwd` (`sensitive: true`), `youth`. Census CSV export writes an audit row, entity `census_statistic`, `record_id` 0, target the statistic id.

The live profiling tables are empty, so health, education, and similar charts will be empty even though 1,292 residents exist. Household and resident counts will not be empty. Say that before a demo.

---

## 8. Audit logging

### Two logs

`audit_log` is what a person did to a record. `user_log` is a sign-in session. They are different tables, different screens, and different retention settings.

`audit_log` columns: `audit_id`, `user_id` (who acted), `action_id`, `record_id` (the affected row, or 0 when there is no row), `description` varchar(255), `old_value` varchar(45) nullable, `new_value` varchar(45) NOT NULL, `performed_at`, `target` varchar(45), `entity` varchar(45).

`user_log` columns: `user_log_id`, `user_id` nullable, `login_status_id`, `login_time`, `logout_time` nullable, `ip_address`, `device`. `UserLogService` does not return a `record_id`. The user-log screen is a session list.

Actions: 1 Create, 2 Update, 3 View, 4 Print, 5 Export, 6 Backup, 7 Restore.

### What gets a row

- Creates of users, personnel, households, residents, section rows, lookups, pets, questions, and certificates.
- Updates as one row per changed field. `LogsAuditableFieldChanges::logFieldChanges` writes action Update, description `{prefix} {target}`, `target` equal to the field label, `old_value` and `new_value` as strings. Household and resident services log field changes themselves with the same shape.
- Certificate issue adds Create plus Print. Revise adds one Update per field plus Print.
- Report export, census export, and database backup write Export or Backup with `record_id` 0.
- Password changes write `[REDACTED]` for both values.
- Login attempts write `user_log`, not `audit_log`, except the concurrent-login takeover, which also writes an audit row whose new value is `concurrent_login`.

Viewing a resident does not write an audit row by itself. The View action exists in the `action` table. Do not claim every GET is audited.

### What the screen shows

`AuditLogService::formatAuditLog` returns `record_id` as an integer. `LogsPage.vue` `formatRecordId` prints 0 as N/A and prints any other id as the number. That is the Record ID column. Report, census, and backup exports show N/A because they stored 0.

Values longer than 45 characters are cut by `AuditLogRepository::log` to the column width. A long address change will not show the whole old and new text.

There is no general redaction of resident names or certificate purpose. Only the password path substitutes `[REDACTED]`. Backup Excel and PDF omit password columns. That is separate from the audit table.

Archive tables hold the same columns plus `archived_at` and `archived_by`. The log screen can request the archive source.

---

## 9. Frontend

### Structure

- `resources/views/app.blade.php` is the shell. Title "Barangay Happy Hallow Census". It loads `resources/css/app.css` and `resources/js/app.js` through Vite.
- `resources/js/app.js` creates the Vue app, registers Font Awesome, and uses the router. No store plugin.
- `resources/js/router/index.js` is the route table and the guard.
- `resources/js/layouts/AppLayout.vue` and `GuestLayout.vue`.
- `resources/js/pages/` grouped by households, residents, certificates, reports, users, personnel, settings, logs, dashboard, auth.
- `resources/js/services/` is the API layer. `http.js` is the axios instance.
- `resources/js/composables/` holds `useAuth`, notifications, the sequential registration wizard, theme, and section tabs.
- `resources/js/components/` holds the shared forms.
- There is no Pinia and no Vuex.

### Routing and guards

`beforeEach` in the router:

1. `auth.initialize()` once, which calls `GET /auth/me`.
2. A route with `requiresAuth` and no user goes to login, with `redirect` set to the path they wanted.
3. A guest-only route, when the user is logged in, goes to change-password if `must_change_password` is set, otherwise the dashboard.
4. A logged-in user who must change their password cannot open any other route that lacks `allowWhileMustChangePassword`.
5. If `canAccessRoute` fails, the user is sent to the dashboard.
6. Unknown paths redirect to `/login`.

`canAccessRoute` checks, in order: `requiresSuperAdmin`, `requiresSystemAdministrator`, then any one of `requiresPermissions`. An empty permission list means any signed-in user.

The route table in `resources/js/router/index.js` is the authority for screens. The ones you will be asked about:

| Path | Screen | Gate |
|---|---|---|
| `/login` | Login | guest only |
| `/change-password` | Change password | auth, allowed while the flag is set |
| `/dashboard` and the chart and statistic children | Dashboard | auth only |
| `/households`, `/households/:id` | List and detail | `household.view` |
| `/households/register` | Register | `household.create` |
| `/households/encode` | Redirects to register | |
| `/households/pet-census` and `/pet-census` | Pets | `petcensus.view` |
| `/households/streets` | Street lookup | `street.view` |
| `/residents`, `/residents/:id` | List and detail | `resident.view` |
| `/residents/register` | Register member | `resident.create` |
| `/residents/verification` | Redirects to the resident list | |
| `/reports` | Reports | `report.view` |
| `/certificates` and history | Certificates | `certificate.view` |
| `/users` | Accounts | `user.view` |
| `/users/roles`, `/users/role-permissions` | Roles | Super Admin and `userrole.view` |
| `/personnel` | Personnel | any of `personnel.view`, `personnel.create`, `personnel.update` |
| `/personnel/positions` | Positions | Super Admin and `pposition.view` |
| `/settings` | Settings | system administrator and `setting.view` |
| `/settings/audit-logs`, `/settings/user-logs` | Logs | system administrator plus `auditlog.view` or `userlog.view` |
| `/settings/log-retention` | Retention | `retention.view` |
| `/settings/database-backup` | Backup | system administrator and `backup.export` or `backup.restore` |

`HouseholdEncodingPage.vue` exists and is not imported by the router.

### State, API, errors

`useAuth.js` holds `user`, `roles`, and `permissions` at module scope. Logout clears them. Form drafts live in `sessionStorage` through `utils/formDraft.js` and are cleared on logout and on password change.

`http.js`:

- Base URL `/api/v1`, `withCredentials: true`.
- Non-GET requests call `ensureCsrfCookie()` until a 419 resets the flag.
- Successful writes show `response.data.message` in a toast, except login and logout.
- 419: refresh the CSRF cookie and retry once. No message.
- 401: dispatch `rbim:unauthorized` with `message` and `reason`, unless the call was login, logout, or `/auth/me` with the generic unauthenticated text. A flag stops a second dispatch until a later success.
- 403 is not specially handled. It rejects like any other error. Pages show `extractErrorMessage`.
- `concurrent_login` and `idle_timeout` are values of `reason` on a 401, not HTTP statuses.
- `extractValidationErrors` maps Laravel's `errors` object to the first message per field.

`App.vue` listens for `rbim:unauthorized`, calls logout, and opens login with:

- `reason=concurrent_login` when that reason arrives
- `reason=inactive` when the reason is `idle_timeout`
- otherwise `reason=unauthorized` and the API message, or "Your session is no longer valid. Please log in again."

`LoginPage.vue` prints those as a banner. `password_changed` is a green banner: "Password updated successfully. Please log in with your new password."

The client idle timer is 5 minutes of no mouse, key, scroll, or touch, and only while authenticated. It is not the 30-minute setting.

### Permission-aware UI

Buttons use `v-if` on a computed boolean. The sidebar drops the link. Log retention is the exception that still shows the form and a sentence that you cannot change the period. Database restore is shown only for Super Admin with `backup.restore`. Settings update in the UI is limited to Super Admin even though Admin has `setting.update` in the matrix. If they ask, say the API policy and the Vue condition are not identical on that button, and point at `SettingsPage.vue`.

### Shared household-member flow

`HouseholdRegisterPage` order: save household and head, `ResidentSectionWizard` for the head, `HouseholdQuestionsForm`, then `HouseholdContinueMembersFlow`. That component offers "Add More Members" or finish. Add More mounts `SequentialResidentRegistration`. `ResidentRegisterPage` mounts the same composable directly, with a household search slot. Both post through `residentService.createResident`. Server 422s fill the field errors.

### Validation on the client

Forms use `novalidate`. Checks live in `utils/validation.js` and `utils/residentForm.js`. Errors are a plain object. The field gets `rbim-input-error` and a `<p class="rbim-error">`. A non-validation failure uses a red banner.

### UI conventions we enforced

Defined in `resources/css/app.css`:

- `rbim-btn` primary, `rbim-btn-outline` secondary, `rbim-btn-action` for table actions, plus danger, gold, and collapse variants. Same radius and focus ring.
- Required fields use `<span class="rbim-required">*</span>`. Forms say fields marked with * are required.
- Labels are full words: Household Status, Relationship to Household Head, House Number.
- List pages use a labeled Search input and `rbim-filter` selects that default to "All ...". Filters apply from `v-model`, not from a Filter submit button. Refresh is `rbim-btn-outline` and calls `clearFilters()`.

Recent commits on this branch are mostly that visual QA: search bar placement, label alignment, dashboard spacing, certificate format, suffix as a dropdown.

---

## 10. Cross-cutting conventions

Validation stays in Form Requests. Services trust `validated()` and then apply rules that need the database: duplicates, age gates, head replacement, eligibility. Custom Rule classes are for formats that several requests share.

Text that is a lookup label or a place name is title-cased in the service, not in the database trigger. `TitleCasesAttributes::titleCaseValue` squishes whitespace and uses `Str::title()`. It is used for household intend-to-stay places, pet and health labels, disability, economic place of work, sociocivic voter barangay, and skill names. `MigrationClassifier::normalizePlace` uses `MB_CASE_TITLE`. Resident personal names are not run through that trait. Do not tell the panel that every name is title-cased. The lookup labels are.

Lookups and search are case-insensitive. The comparison is `LOWER(column) = ?` or `LIKE`, with the bound parameter already lowercased where the repository does that. That stops duplicate "Catholic" / "catholic" rows and makes search match regardless of how the encoder typed the name.

Identical creates are serialized with `IdenticalWriteLock` so two clicks cannot insert the same person or the same household head.

QA findings we kept hitting, and what the code does now:

| What kept breaking | What we did |
|---|---|
| Same person or same label saved twice with different capitalization | Case-insensitive lookup plus `confirm_duplicate` for people |
| NOT NULL columns with no default (SQL 1364) | Fill the column, store a sentinel lookup, or make the demographic id nullable |
| Household and head could not be inserted in either order | One transaction with foreign key checks off, then the real head id |
| Form requests saw the route id as a string or as a model | `instanceof` checks, as in `UpdateHouseholdRequest::householdId()` |
| Login on `127.0.0.1:8000` had no session | `config/sanctum.php` appends the request host to `SANCTUM_STATEFUL_DOMAINS` |
| Two browsers stayed logged in | Cache key `user_active_session:{id}` and reason `concurrent_login` |
| Permission checks failed after a rename | The string in the policy, the Vue check, and the `permission` row must be identical. `womanhealth` is the one that looks like a typo and is intentional in the data. |
| Buttons and labels looked inconsistent in client feedback | `rbim-btn` variants, full-word labels, required asterisks, search plus refresh |
| Certificate wording did not match the barangay forms | `config/certificate_types.php` holds the paragraphs per type, including the RA 11261 packet |
| Session died with a generic error | 401 carries `reason`, and the login page has a sentence for inactivity, concurrent login, and a dead session |
| Username case caused a second account | Lowercase on write and on lookup |

A formal written QA script with the client is not in the repo. The evidence of client passes is the commit history on `I4_CGM/SAM_Module` ("feedback", certificate format fixes, report SQL fix, search bar placement). Who sat in the room for each pass is UNVERIFIED.

---

## 11. Data flow walkthroughs

### a) A user logs in

1. `LoginPage.vue` submits username and password.
2. `authService.login` calls `ensureCsrfCookie()` then `POST /api/v1/auth/login`.
3. `LoginRequest` lowercases the username and requires both fields.
4. `AuthController::login` calls `AuthenticationService::login`. No policy.
5. The service looks up `LOWER(username)`. It checks Super Admin auto-unlock, the lock window, `can_login`, personnel status, then the password.
6. A failure writes `user_log` with status 2 (Invalid Password) or, if the threshold locks the account, status 5 (`LoginStatus::ACCOUNT_LOCKED`). Status 5 is not in the live `login_status` table. See section 13.
7. Success calls `Auth::login`, `session()->regenerate()`, writes a success `user_log`, touches `last_activity`, and `replaceActiveSession` so this session id owns `user_active_session:{userId}`.
8. The JSON includes the user, roles, and `enabledPermissionNames()`.
9. `useAuth` stores that payload. If `must_change_password` is true, the router sends the user to `/change-password`. Otherwise the guard sends them to the dashboard, or to the `redirect` path if they were bounced from a deep link.

### b) Register a household and its head

1. `HouseholdRegisterPage.vue` validates the head (age at least 15) and the address.
2. `householdService.createHousehold` posts to `/households`.
3. `EnforceSessionTimeout` runs.
4. `StoreHouseholdRequest` validates.
5. `HouseholdController::store` calls `authorize('create', Household::class)`.
6. `HouseholdPolicy::create` requires `household.create`.
7. `HouseholdServices::createHousehold` takes `IdenticalWriteLock` for the head's identity, then `DB::transaction`.
8. Inside the transaction, foreign key checks are turned off. `HouseholdRepository::create` inserts `head_resident_id` 0. `ResidentRepository::create` inserts the head with `household_id` set and relationship Head. `updateHeadResident` writes the real resident id. The `finally` block turns foreign key checks on.
9. Audit rows are written for the household and the resident.
10. HTTP 201 returns `item`. The page opens `ResidentSectionWizard` for the head, then household questions, then `HouseholdContinueMembersFlow`.

### c) Add a resident sub-record

Example: education, which is the same shape as the other eight.

1. On `ResidentDetailPage.vue` the section is shown only when `applicableSections` says education applies and the user has `education.create` or `education.update`.
2. The form posts to `/residents/{id}/education` or patches `/educations/{id}`.
3. `EducationController::store` authorizes `view` on the resident and `create` on `Education`.
4. `EducationPolicy::create` requires the exact string `education.create`.
5. `StoreEducationRequest` validates the lookup ids, including the misspelled column `current_enrollement_status_id`.
6. `EducationService` applies the age thresholds. Under the field gates it stores Not Applicable instead of rejecting the whole save.
7. `SerializesResidentSectionWrites` locks the resident. `EducationRepository` inserts one row.
8. The service writes a Create audit row, entity `education`. An update writes one audit row per changed field.
9. The JSON returns the section. The detail page refreshes `profiling_completeness`.

Women's health adds one step before the insert: load `health` by `resident_id`, copy `health_id`, and fail if that row is missing.

### d) Generate a report and export Excel

1. `ReportGenerationPage.vue` loads `GET /reports/categories`. The route guard already required `report.view`.
2. The user picks a category, filters, and columns. Options come from `GET /reports/options`.
3. Preview posts to `/reports/preview`. `ReportController::preview` authorizes `filter` on `Report`, which returns true for any signed-in user. `ReportService::preview` calls `assemble` with pagination. `ReportSchema` reads the category. `ReportRepository::buildReportQuery` builds the SQL.
4. Export posts to `/reports/export` with `format` excel. `ReportController::export` authorizes `create`, which is `report.create`.
5. `ReportService::export` calls `assemble` without pagination, then `Excel::download` with `ReportWorkbookExport`.
6. After the file response is built, `auditLogRepository->log` writes action Export, record id 0, entity `report`, target `format`, new value `excel`.
7. The browser downloads the xlsx. The audit screen will show Record ID as N/A.

### e) Generate a certificate PDF

1. `CertificatesPage.vue` loads `GET /certificates/types`.
2. The clerk searches `GET /certificates/residents`. Each row includes `CertificateService::eligibility`.
3. Preview posts to `/certificates/preview`. The service autofills the document and does not embed the signature. Ineligible residents still get a preview plus the reason.
4. Issue posts to `/certificates`. `issue` refuses an ineligible resident. It requires the issuer's personnel row. It writes `certificate`, the side table for death, low income, or solo parent, renders Dompdf from `certificates.show`, and writes the Create and Print audit rows in the same transaction.
5. The response is the PDF, with header `X-Certificate-Id`.
6. A later edit is `PATCH /certificates/{id}`. Type, resident, issuer, and the original issue date do not change. Changed fields get their own audit rows, then another Print row.

### f) An account is disabled mid-session

1. A Super Admin calls `PATCH /users/{user}/status` with Disabled (user_status_id 2, `can_login` 0). `UserService` updates the row and writes an audit row, target `status`.
2. The disabled user's browser still holds the session cookie. The 5-minute client timer has not fired.
3. Their next API call hits `EnforceSessionTimeout::enforceAccountAccess`. The reloaded user has `can_login` false. The middleware logs them out and returns 401.
4. That 401 does not include `reason` `idle_timeout` or `concurrent_login`. `App.vue` treats it as `unauthorized` and the login page shows the API message, or "Your session is no longer valid. Please log in again."
5. The same path runs if their personnel status is changed away from Active and they have a `personnel_id`.

A status change does not push a websocket event. Enforcement is the next request. Say "real-time" only in that sense: every request re-reads the account. There is no broadcast channel.

---

## 12. Challenges and how we solved them

**Circular foreign key between household and resident**

- Problem. `head_resident_id` and `household_id` are both NOT NULL, and each foreign key points at the other table. MySQL will not insert either row first.
- Root cause. The registry says a household has a head and a person belongs to a household, and the schema made both ends mandatory. MySQL checks foreign keys immediately. It has no deferred constraint we could turn on for one transaction.
- Solution. `HouseholdServices::createHousehold` turns `FOREIGN_KEY_CHECKS` off, inserts the household with head id 0, inserts the resident, updates the head id, and turns checks on in a `finally` block so a failure cannot leave checks disabled.
- Lesson. A temporary sentinel is acceptable only inside a transaction that replaces it before commit, and the cleanup has to be in `finally`.

**SQLSTATE 1364, NOT NULL and no default**

- Problem. Inserts failed because a column such as a lookup id or `ctc_issued_here` had no default and the payload omitted it.
- Root cause. The dump declares many lookup foreign keys as NOT NULL without a default. "Does not apply" is not NULL in those columns.
- Solution. The service fills the column. Where the question can be skipped, it stores a Not Applicable lookup row (the id-0 plan in `PrepareRbimDatabase`) or, for nationality, religion, and ethnicity, the column was made nullable and the service writes NULL. CTC with no valid certificate stores `ctc_issued_here` false.
- Lesson. Decide per column whether "blank" is NULL or a real lookup row, and make the schema and the service agree. On this database the id-0 widen for PWD and NCSC has not been applied. See section 13.

**Route-model binding inside `rules()`**

- Problem. A Form Request that calls `$this->route('household')` sometimes received the `Household` model and sometimes the raw id string, so unique-rule ignores and comparisons broke depending on when validation ran.
- Root cause. Laravel may resolve the implicit binding before or after the Form Request builds its rules.
- Solution. `UpdateHouseholdRequest::householdId()` uses `instanceof Household`. The same pattern is in `UpdateSettingRequest`, `StoreEducationRequest`, and `UpdateWomenHealthRequest`.
- Lesson. Never assume the type of a route parameter inside `rules()`. Normalize it.

**Sanctum stateful domain**

- Problem. Login through `php artisan serve` at `127.0.0.1:8000` did not keep a session.
- Root cause. An explicit `SANCTUM_STATEFUL_DOMAINS` list replaces Sanctum's default host list. If the host that received the request is missing, Sanctum does not start the session middleware, and `Auth::login` has nowhere to store the user.
- Solution. `config/sanctum.php` appends `Sanctum::currentRequestHost()` after the env list, and the comment in that file records why. The `.env` list also includes localhost and 127.0.0.1 with ports 5173 and 8000.
- Lesson. When you set the stateful list yourself, include every host you actually use, and keep the "current host" append so a new local URL does not silently drop sessions.

**Duplicate classes during refactors**

- Problem. Renames of controllers and namespaces (the household folder is still spelled `HouseholdManagament`) left two classes claiming the same name, and Composer failed to load a deterministic one.
- Root cause. A move that copied the file instead of moving it, or a namespace that was updated in one file and not the other.
- Solution. One class per file, PSR-4 under `App\`, and the bindings in `RepositoryServiceProvider` and `AuthServiceProvider` point at the surviving class. The misspelled namespace was kept so existing imports did not split into two folders.
- Lesson. After a rename, search for the old class name and the old namespace before you trust the autoloader. The surviving spelling is part of the system now. Say `HouseholdManagament` if they ask you to open the folder.

**Permission-scope mistakes**

- Problem. A button called one string and the policy called another, or Super Admin was assumed to have every permission because of the role name.
- Root cause. `hasPermission` is an exact string match against the union of enabled roles. `isAdmin()` is only the role named Admin. Super Admin is a different set of rows. `womanhealth` does not equal `womenhealth`.
- Solution. The policy, `permissions.js`, and the Vue `v-if` use the same literal. The matrix in section 6 is the data. Admin bypass is only on the policy methods that call `isAdmin()`, and create methods usually do not.
- Lesson. Answer "can this role do this" from the matrix plus the union, not from the role's prestige.

**Two sessions at once**

- Problem. The same account stayed signed in on two browsers. The second login did not end the first.
- Root cause. Laravel's session cookie is per browser. Nothing in the default session driver tracks "the one valid session for this user id".
- Solution. Cache key `user_active_session:{userId}` stores the session id. Login replaces it. `EnforceSessionTimeout` rejects any other session with `reason` `concurrent_login`. The login page has a sentence for that reason.
- Lesson. "Log out other devices" is an application rule. The session driver will not do it for you. The cache driver is `file` today, so two app servers would not share that key. See section 14.

**Orphan foreign key 0**

- Problem. A failed household insert, or a row that kept `head_resident_id` 0, points at a resident that does not exist. Lookups that were supposed to use id 0 have no row 0 in this database, so a later insert of that sentinel fails the foreign key.
- Root cause. Checks were turned off to break the circle. If the process died before the update, or if a sentinel id was written without the lookup row, the 0 stayed.
- Solution. The successful path updates the head id before commit and restores checks in `finally`. `PrepareRbimDatabase` is the command that inserts the id-0 lookup rows. It has not been confirmed as applied here: `pwd_id_number` is still INT, which is the other half of that command.
- Lesson. A sentinel is a data contract. The row must exist before any request uses it, and the temporary 0 on `head_resident_id` must not survive the transaction.

**Login status 4 and 5**

- Problem. The PHP constants and the `login_status` labels do not describe the same ids.
- Root cause. The model says `INVALID_CREDENTIALS = 4` and `ACCOUNT_LOCKED = 5`. The live table's id 4 is labeled "Account Locked", and there is no id 5. The lock path writes 5.
- Solution. Not solved in the current database. The code comment in `handleFailedPasswordAttempt` still says it logs Account Locked (5). The live `user_log` rows only use ids 1 and 2, so this path has not completed a write here.
- Lesson. Constants that mirror a lookup table have to be checked against the rows, not against the comment.

**varchar(45) cutting real labels**

- Problem. "Presence of relatives and friends in other places" is stored cut off at "other pl". The barangay address fills all 45 characters and ends with a comma and a space.
- Root cause. `reason_for_leaving`, `reason_for_transfer`, and `system_setting.setting_value` are varchar(45). Audit old and new values are the same width.
- Solution. Migration `2026_11_12_133700_expand_reason_for_transfer_label.php` widens the two reason columns to varchar(100) and repairs the truncated label. It has not run, because there is no `migrations` table. The address column is unchanged by that migration.
- Lesson. A dump's column widths are part of the product. A migration file that is not applied is only a note.

**Certificate columns that look like lookups**

- Problem. `resident_gender_id` and `resident_marital_status_id` sound like sex and marital status.
- Root cause. Both foreign keys point at `resident.resident_id`. The certificate stores the resident id there.
- Solution. The `Certificate` model documents that, and the service writes the resident id. Do not join those columns to `sex` or `marital_status`.
- Lesson. Read the foreign key before you read the column name.

---

## 13. Known limitations and honest weaknesses

Say these in this shape: what is true, why it is still acceptable for the defense, what you would do next. Do not pretend they are fixed.

**Automated tests exist, and they do not cover the whole system.** `tests/Unit` and `tests/Feature` contain tests for login and session, lockout, household encoding and policies, personnel, dashboard routes, census statistics, database backup, settings validators, migration classification, and resident policy. `phpunit/phpunit` is a dev dependency (`^12.5.12`). There is no test that walks every module, and this guide did not execute the suite. If they say "you have no tests", correct them, then show the folders, then admit the gaps: certificates, reports, and the nine section services are thinner than auth and household.

**File cache and file sessions are the local configuration.** `php artisan about` reports cache `file` and session `file`. `.env` sets `CACHE_STORE=file` and `SESSION_DRIVER=file`. That is correct for one machine. The single-session key and the idle timestamp live in that cache and in that session. Two servers would not agree. The answer: this deployment is one local app server. A second server would move cache and session to a shared store. We did not change that for the defense machine.

**Avatars and the signature are on the local disk.** Avatars go to `storage/app/private/avatars/{user_id}.{ext}` through `Storage::disk('local')`. The signature is `signatures/punong_barangay.png` on the same disk. `php artisan about` reports the `public/storage` link as missing. These files are not in a public bucket. The avatar is served only by the authenticated `GET /auth/profile/avatar` route. The answer: local disk is the development store. A hosted barangay PC can keep that if there is one server and a backup of `storage/app/private`. A cloud host would move the disk to S3 or a mounted volume. The code already takes the disk name from config for the signature.

**Sentinel values and columns that disagree with the validators.** `pwd_id_number` and `ncsc_rrn_id_number` are still INT. The validators accept long digit strings. `rbim:prepare-database` is the unapplied fix. Id 0 "Not Applicable" rows are part of the design and are not confirmed as present for every lookup listed in that command. The answer: we would run that command on a copy of the database, check the new types, and only then point the app at it. We do not run it blindly on the defense database.

**`login_status` id 5 does not exist.** A lockout that tries to insert `user_log.login_status_id = 5` will fail the foreign key. Failed-password rows that do not lock the account use id 2, which exists, so ordinary bad passwords still log. The answer: add the missing lookup row, or point `ACCOUNT_LOCKED` at the existing id 4, and make the label and the constant describe the same event. Until then, do not demo a fifth bad password as if the log row is guaranteed.

**One-row-per-resident is a lock, not a unique index.** `SerializesResidentSectionWrites` expects a unique index to reject a second education, health, migration, or similar row. Those indexes are not on the live tables. The named lock still stops two concurrent saves that go through the service. The answer: the migration that adds the unique indexes is unapplied, same as the other dump-versus-migration gaps. Do not tell the panel the database itself forbids a second row.

**`setting_value` and several labels are varchar(45).** The live address is already at the limit. Reason labels are truncated. Audit values are truncated. The answer: widen those columns in the dump, not only in an unapplied migration, and accept that the audit trail stores a short before-and-after, not a full document diff.

**Household questions, pets, and all nine section tables are empty in the live database.** 324 households and 1,292 residents are loaded. The modules are built and the tables exist. A demo of education or pet census starts from an empty list. The answer: the population import covered the demographic registry. Profiling is entered in the system after import. Emptiness is data, not a missing module.

**Guest can create registry rows.** The matrix gives Guest `household.create`, `resident.create`, and the section `.create` strings, and not the `.update` strings. If the panel thinks Guest is read-only, the matrix says otherwise. The answer: that is the current grant. A read-only guest would be a change to `role_permission`, which this build does not edit from the UI.

**Super Admin does not own the registry permissions.** The role is the account administrator. ellen can encode only because she also has Encoder. A pure Super Admin cannot open households. The answer: we split "who may manage accounts" from "who may encode residents" on purpose, and the seeded super users hold both roles so the hall is not locked out.

**Admin bypass is inconsistent, by design and easy to misquote.** Create usually needs the string. Update often allows `isAdmin()` even without the string. The Vue `canPerformUpdate` copies that. `isAdmin()` does not include Super Admin. The answer: show `HouseholdPolicy` and `EducationPolicy` side by side.

**`householdquestion.view` and `householdquestion.create` are unused by the policy.** They appear on the role screen and do nothing at the gate. The real checks are the household strings and `householdquestion.update`. The answer: leftover strings from when the questionnaire had its own permission names. The behavior is the policy, not the unused rows.

**`report.update` is unused.** Preview is `filter`. Export is `create`. The answer: the string is reserved and not wired.

**Database backup and restore are built, and restore is dangerous.** `DatabaseBackupController` is not a stub. Restore replaces tables from an uploaded SQL file after writing a local safety copy (the service keeps a small number of those copies). The answer: only Super Admin has `backup.restore`. The file must be a backup this app wrote. It is still a full replace. We do not demo restore on the only copy of the database.

**No `migrations` table.** Anyone who runs `php artisan migrate` against this database would try to create tables that already exist, and would not be replaying the history the dump already applied. The answer: the dump is the schema. The migration files are notes and a few unapplied alters. We do not migrate this database as if it were a fresh Laravel app.

**Default password stored in plaintext.** `system_setting.default_password` is the initial password for new accounts, stored as text, then hashed into `password_hash` when the user is created. The answer: the setting is the hall's temporary password, the user is forced through `must_change_password`, and a production hall should change that setting and restrict who can read `GET /settings`. The hash is what login checks. The setting is still sensitive.

**Login status, user status id 8, and pet status "Diseased".** Extra or oddly named lookup rows are in the data. Inactive on `user_status` is id 8, not 5, and the model has no constant for it. `can_login` is 0, so it still cannot sign in. "Diseased" is the pet label. The answer: we display the label the table holds. We would rename it in the lookup if the barangay wants "Deceased", and we would not do that by guessing during the defense.

**Client timeout and server timeout disagree.** The browser logs out at 5 minutes. The setting says 30. The answer: the client timer is a hardcoded UX choice in `App.vue`. The server still enforces `session_timeout_minutes` on the API. They should be one number. They are not, today.

**403 is not handled in the interceptor.** A forbidden action becomes a generic error message. The router sends unauthorized pages to the dashboard rather than `/forbidden`. The answer: the user does not see a raw stack trace. The dedicated 403 page is unused. That is a UX gap, not an authorization gap. The policy still returns 403.

**Privacy of the SQL backup.** Excel and PDF drop password hashes. The SQL file keeps them so restore works. Resident names, birth dates, and health fields are in all three formats. The answer is in section 15 under the Data Privacy Act.

**Debug is on.** `APP_DEBUG=true` and `APP_ENV=local`. The answer: this is the development and defense machine. Production would turn debug off. We are not changing that file as part of the documentation.

---

## 14. Deployment status

What is true today, from `php artisan about` and `.env`:

- Environment `local`, debug on, URL `localhost:8000`, timezone `Asia/Manila`.
- One MySQL database, `brgy_rbim`, on `127.0.0.1:3306`, MySQL 8.0.46.
- Session and cache are files. Queue driver is `database`. Mail is `log`. The public storage link is not created.
- The SPA is the Blade shell plus Vite. `routes/web.php` returns that shell for every non-API path.
- There is no host name, Forge recipe, Docker compose, or cloud account in the application code. A production server name is UNVERIFIED. Do not invent one.

The checked-out branch is `I4_CGM/SAM_Module`.

What would change if the barangay hosted it, as a description only:

- `APP_ENV=production`, `APP_DEBUG=false`, and a real `APP_URL` on HTTPS.
- `SANCTUM_STATEFUL_DOMAINS` would include that host. The config already appends the request host, which covers a single host that serves both the page and the API.
- Session and cache would move to a shared store if more than one PHP process must agree on `user_active_session`. One barangay PC can stay on files.
- `storage/app/private` (avatars and the signature) would be backed up with the database. The SQL backup from the app does not include those files.
- The queue worker would be running if mail or slow exports were moved onto the queue. Exports currently run inside the HTTP request.
- `php artisan migrate` would still not be the way to create this schema. The dump, plus any reviewed alters such as the reason-label widen and `rbim:prepare-database`, would be applied by hand on a copy first.
- Debug pages, the sample contact number, and the plaintext default password would be reviewed before the hall used the machine for real residents.

None of that has been applied here. The defense build is the local one.

---

## 15. Defense Q&A prep

Answer in one or two sentences, then point at the file or the table if they want proof.

### The 40 questions

1. What problem does this solve? The barangay keeps inhabitants, migrants, households, certificates, and reports in one registry instead of separate lists that drift apart.

2. Who is the client? Barangay Happy Hallow, Baguio City. The live settings store that name, the city, and PSGC `1430300006`.

3. Why Laravel? The rules are server-side: validation, policies, transactions, and audit. Laravel gives those without a second framework. Version 13.42.0.

4. Why Vue instead of Blade pages? The encoding flow is one long session with wizards, dialogs, and buttons that appear and disappear by permission. Vue Router and components fit that. Blade only serves the shell.

5. Why not a single Blade app? We still use Blade for the certificate and report PDFs. The staff UI is an API client so the same endpoints can be called from Postman.

6. Why MySQL? The data is relational and the foreign keys are the business rules: a resident belongs to a household, women's health belongs to a health row, a role grant is a row in `role_permission`.

7. Why Sanctum cookies instead of tokens? The SPA is first-party. Cookies give us CSRF, server logout, and idle timeout. The code never calls `createToken`.

8. Walk the request. Vue service, `/api/v1`, middleware, controller, Form Request, policy, service, repository interface, repository, model, JSON. Section 3 has the household example.

9. Why so many layers? So the transaction and the permission are not buried in the controller, and so a query can change without rewriting the rule. `RepositoryServiceProvider` is the wiring.

10. Why policies instead of middleware? Middleware is a good fit for "is logged in", "is an administrator", and "is the session still alive". Those three exist. "May this user update this education row, and does Admin bypass update but not create" is a policy. The `permission` middleware alias is registered and unused.

11. Why a custom RBAC? `user_role.enable` and `assigned_by`, plus the union of every enabled role, plus policy bypasses that are not the same on create and update. Spatie is not installed.

12. How does a user get a permission? `User::hasPermission` loads permissions whose role has an enabled `user_role` for that user. Two roles mean the union. ellen is the example.

13. Why is Super Admin missing `household.view`? Because account administration and encoding are different grants. ellen can encode through her Encoder role. A pure Super Admin cannot.

14. Why no migrations on this database? The core tables come from the SQL dump. There is no `migrations` table. The PHP migration files document alters that have not been applied. Running migrate here would fight the dump.

15. Which dump is current? `database/brgy_defense-U.sql`, generated 11 November 2026, database name `brgy_rbim`. `brgy_deployment.sql` is an older export of a different database name. There is no `v5_brgy_rbim-U.sql` in the repo.

16. How do you stop SQL injection? Eloquent and bound parameters, including the `LOWER(column) LIKE ?` searches. We do not concatenate request text into SQL.

17. How do you stop XSS? Vue escapes interpolations. PDF Blade output is escaped. There is no extra HTML purifier library. Do not claim one.

18. How do you stop mass assignment? `$fillable` on the models, and controllers pass `validated()` or a service-built array.

19. How does CSRF work? `GET /sanctum/csrf-cookie`, axios sends `X-XSRF-TOKEN`, a 419 retries once.

20. What happens after five bad passwords? `max_login_attempts` is 5 and the window is 10 minutes. The account becomes Locked unless it is Super Admin. The log write uses login status 5, which is not in the lookup table. Say the defect if they push.

21. Can two people use one account? The second login replaces `user_active_session:{id}`. The first browser's next request gets 401 `concurrent_login`.

22. What if someone is disabled while they are still clicking? The next API call re-reads `can_login`, logs them out, and returns 401. There is no websocket.

23. How do you keep household and head consistent? One transaction. Foreign key checks off only around the two inserts and the head update, then checks back on. The head id 0 does not remain.

24. Why can nationality be empty? Those three columns are nullable on purpose. Skipped means NULL, not id 0. The other NOT NULL lookups use a Not Applicable row.

25. Why is women's health not a child of resident? The live foreign key is `women_health.health_id` to `health`. The service refuses to save women's health until health exists. That keeps family planning attached to the health record.

26. Who may receive a certificate? An Active resident who is not Transient. A Deceased resident may receive only a death certificate, and a death certificate requires Deceased. Missing migration is a warning, not a block. Incomplete profiling is allowed.

27. Why allow an incomplete profile on a certificate? The hall issues clearances before every section is encoded. Completeness is shown on the resident. It is not an eligibility rule. `CertificateService::eligibility` does not read `profilingCompleteness()`.

28. How are reports one program? `config/report_categories.php` describes each category. `ReportController` and `ReportService::assemble` do not have a method per category. A new category is a config entry.

29. What is the "Other" gender? The code comment says Other. The live sex row is LGBTQIA+, id 3. The filter appends whatever is in `sex`. There is no separate Other choice.

30. How is an export audited? One `audit_log` row, action Export, record id 0, entity `report`, new value the format. The screen shows Record ID as N/A.

31. How does the PDF get the signature? The file `signatures/punong_barangay.png` on the local disk, uploaded from settings. Preview does not embed it. A missing file still prints, with a warning and a Print audit value of "Signature file missing".

32. What does the representative line do? If the clerk says someone else requested the paper, the service inserts or replaces the "issued upon the request of" sentence. It is stored on `certificate.representative_name` and the relationship.

33. Is the system scalable? For one barangay, 1,292 residents and 24,108 PSGC barangay rows are comfortable on one MySQL server. The limit is the single file session and the synchronous PDF and Excel work, not the row count. A second server needs shared cache and session. We have not load-tested. Say UNVERIFIED if they ask for a requests-per-second number.

34. What would you do differently? Apply the column widens before encoding PWD ids. Point login status 5 at a real row. Drive the 5-minute client timer from `session_timeout_minutes`. Remove or honor `householdquestion.view`. I would not throw away the policy layer or the dump.

35. What was the hardest part you built? The household and head transaction, because the schema forbids the insert order, and getting it wrong orphans `head_resident_id` 0. Certificates are the largest service. Reports are the most config-driven. Pick the one you actually wrote, and use this paragraph only for the part you can defend line by line.

36. How did the team contribute? Git history on this repo, not a guess about roles: PAULENE SANCHEZ 53 commits, Leon Neil 34, Mark 34, Daniel-Linus-Torres 32, Daniel Linus Torres 23, VICTOR ADRIAN BALLESTEROS 18, plus smaller counts under NEIL, vic, CRISTINE GALPAO, Danielle Lamong, and Paulene Sanchez. Two author strings can be one person. Who owned which module beyond those names is UNVERIFIED. The increment branches are `I1_UM/SM_Module`, `I2_RRM/SM_Module`, `I2.1_RRM/SM_Module`, `I3_RGM/SAM_Module`, and `I4_CGM/SAM_Module`.

37. Data Privacy Act. Resident rows are personal information: name, birth date, address, health, solo parent, disability. The system is for authorized barangay staff, not a public portal. Access is permission-checked. Passwords are redacted in the audit log. Excel and PDF backups omit password hashes. The SQL backup and the audit log still contain resident data and, for SQL, password hashes. Health and PWD are sensitive. The census dashboard marks PWD as `sensitive: true` and hides that tile from a plain encoder. We do not have a consent screen, a retention period for resident rows, or encryption at rest beyond what MySQL and the disk provide. Say that. The defensible next step is a written privacy notice, a limit on who can export, and treating the SQL backup as a confidential file. `backup.export` is already Admin and Super Admin only.

38. How was it tested with the client? Commit messages show repeated feedback passes on labels, search placement, dashboard layout, report SQL, and certificate wording for Good Moral, Low Income, First Time Jobseeker, and Solo Parent. Automated tests cover auth, household, personnel, dashboard, backup, and several policies. A signed test script is not in the repo. Do not invent a test count from a ceremony you cannot show.

39. What does profiling completeness mean? `Resident::applicableSections()` drops sections the person cannot have. A present row counts as complete. The sentence on the screen is "N of M applicable sections completed". It does not block certificates.

40. What replaced household assessment? Nothing removed household questions. Pet census is a separate module for animals. Both tables exist. Both are empty in the live data. Resident verification is only a redirect.

41. Why is the household controller folder misspelled? `HouseholdManagament` is the namespace that the routes and the classes use. Renaming it mid-defense is how you get the duplicate-class failure. We kept the spelling.

42. What is record id on the audit screen? The `record_id` column. Zero is printed as N/A. A household create stores the household id. A report export stores 0.

43. Can Guest change a resident? No. Guest has `resident.create` and `resident.view`, not `resident.update`. The Update button is behind `resident.update` or the Admin bypass.

44. Does Admin bypass create? No, on household, resident, and the section policies. Admin bypass is on view and update. Create still needs the string. Admin has those strings in the matrix anyway.

45. Where is Postman? `Brgy-RBIM-API.postman_collection.json`. First call is the CSRF cookie, then login. There is no bearer token to paste.

### Ten trap questions

1. "You have no automated tests." We do. They live under `tests/Unit` and `tests/Feature`, and they are concentrated on auth, household, personnel, settings, dashboard, and backup. They are not a full regression suite. I will not claim we ran them in this documentation pass.

2. "Super Admin can do everything." The Super Admin role cannot. The matrix has no household, resident, report, or certificate grants on that role. ellen can encode because she is also an Encoder. `isAdmin()` does not return true for Super Admin.

3. "The permission is `edcuation.update`." It is not. The string is `education.update`. The typo that is real is `womanhealth`, and `womenhealth.view` will not match.

4. "You dropped household questions and replaced them with pet census." Both are in the schema, the routes, and the Vue pages. Pet census is additional. The question table has zero rows. That is data, not a deletion.

5. "Certificates require a complete profile." They do not. Eligibility is status and transient. A missing migration row is a warning. Completeness is a separate helper on `Resident`.

6. "You use migrations, so the schema is whatever is in `database/migrations`." Those files do not create household or resident. The live database has no `migrations` table. The schema is the dump plus whatever was altered by hand. Several migration files describe changes that are not in the live columns, including the reason-label widen and the PWD id type.

7. "Gender Other is a value you hardcoded." The filter copies the `sex` table. The third live value is LGBTQIA+. The word Other appears in a comment in `ReportSchema`, not as a row.

8. "The session timeout is 30 minutes, so the screen waits 30 minutes." The setting is 30. `App.vue` logs the browser out at 5 minutes. Both are real. The server is the one that returns `idle_timeout`.

9. "Restore and backup are not built yet." They are built. `DatabaseBackupController` exports SQL, Excel, and PDF, and restore replaces tables from a SQL file this app produced. It is Super Admin only for restore. It is also the most dangerous button in the system, which is why I will not demo it on the only database.

10. "Women's health is saved against the resident id." The table's foreign key is `health_id`. There is no `resident_id` on `women_health`. The service looks up health first and fails with a message on `health_id` if it is missing.

---

## 16. Quick reference cheat sheet

**Stack.** PHP 8.4.15, Laravel 13.42.0, Vue 3.5.44, Vue Router 5.2.0, Vite 8.3.5, Tailwind 4.3.3, Axios 1.20.0, MySQL 8.0.46, Sanctum 4.4.0, Dompdf 3.1.2, Maatwebsite Excel 4.0.6. No Pinia, no Vuex, no Spatie.

**Chain.** Vue service, `/api/v1`, `auth:sanctum` + `session.timeout`, controller, Form Request, `$this->authorize`, service, repository interface, repository, model, JSON.

**Roles.** Encoder, Admin, Super Admin, Guest. Effective permissions are the union of enabled `user_role` rows. Live users: ellen (Encoder + Super Admin), laila (Admin + Super Admin), deborah (Encoder).

**Modules on this branch.** Login and password, users, role assignment, personnel and positions, settings, lookups, audit log, user log, log retention, database backup, households, household questions, pet census, residents, nine profiling sections, reports, certificates, two dashboards. Resident verification is a redirect. Household questions were not removed.

**Numbers, from the live database on 16 November 2026.**

| Fact | Value |
|---|---|
| Tables in `brgy_rbim` | 88 |
| API route records (`route:list --path=api`) | 148 |
| Unique API URI paths | 119 |
| Permissions | 81 |
| Role grants | 175 |
| Roles | 4 |
| Households | 324 |
| Residents | 1,292 |
| Users | 3 |
| Certificates issued | 5 |
| Profiling section rows | 0 |
| Household question rows | 0 |
| Pet rows | 0 |
| PSGC barangay rows | 24,108 |

**Ten facts you must not get wrong.**

1. The permission column is `permission`, and women's health is `womanhealth`, not `womenhealth` and not `edcuation`.
2. Super Admin's own grants are administration. Registry access comes from Encoder or Admin on the same user.
3. Household and head are saved in one transaction with foreign key checks toggled, and head id 0 is temporary.
4. Nationality, religion, and ethnicity are nullable. They are not stored as 0.
5. `women_health` points at `health_id`.
6. Certificates block non-Active residents and Transients. They do not block an incomplete profile. Death is the deceased exception.
7. Reports are config plus one controller. Export writes one audit row with record id 0.
8. The schema source is the SQL dump. There is no `migrations` table. The newest dump file is `database/brgy_defense-U.sql`.
9. Idle timeout in settings is 30 minutes. The Vue timer is 5 minutes. Single session uses the cache key `user_active_session:{userId}` and the reason `concurrent_login`.
10. `pwd_id_number` is still INT, `login_status` has no id 5, and `setting_value` is varchar(45). Those are open defects, not features.

