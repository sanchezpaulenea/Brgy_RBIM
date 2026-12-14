<?php

use App\Http\Controllers\Authentication\AuthController;
use App\Http\Controllers\Authentication\PasswordController;
use App\Http\Controllers\BarangayPersonnel\BarangayPersonnelController;
use App\Http\Controllers\BarangayPersonnel\PersonnelController;
use App\Http\Controllers\CensusDashboardController;
use App\Http\Controllers\CertificateController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DatabaseBackup\DatabaseBackupController;
use App\Http\Controllers\HouseholdManagament\HouseholdController;
use App\Http\Controllers\HouseholdManagament\HouseholdQuestionsController;
use App\Http\Controllers\HouseholdManagament\PetCensusController;
use App\Http\Controllers\HouseholdManagament\PetLookupWriteController;
use App\Http\Controllers\HouseholdManagament\StreetController;
use App\Http\Controllers\LogRetention\LogRetentionController;
use App\Http\Controllers\Logs\AuditLogController;
use App\Http\Controllers\Logs\UserLogController;
use App\Http\Controllers\Lookups\LookupController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ResidentFlagController;
use App\Http\Controllers\ResidentManagement\Ctc\CtcController;
use App\Http\Controllers\ResidentManagement\Demographic\EthnicityController;
use App\Http\Controllers\ResidentManagement\Demographic\NationalityController;
use App\Http\Controllers\ResidentManagement\Demographic\ReligionController;
use App\Http\Controllers\ResidentManagement\Demographic\ResidentController;
use App\Http\Controllers\ResidentManagement\Economic\EconomicController;
use App\Http\Controllers\ResidentManagement\Education\EducationController;
use App\Http\Controllers\ResidentManagement\Education\SchoolController;
use App\Http\Controllers\ResidentManagement\Demographic\SupportingDocumentController;
use App\Http\Controllers\ResidentManagement\Health\DisabilityController;
use App\Http\Controllers\ResidentManagement\Health\HealthController;
use App\Http\Controllers\ResidentManagement\Health\HealthLookupWriteController;
use App\Http\Controllers\ResidentManagement\Health\InfantHealthController;
use App\Http\Controllers\ResidentManagement\Health\WomenHealthController;
use App\Http\Controllers\ResidentManagement\Migration\MigrationController;
use App\Http\Controllers\ResidentManagement\Skill\SkillController;
use App\Http\Controllers\ResidentManagement\Skill\SkillTypeController;
use App\Http\Controllers\ResidentManagement\Sociocivic\SociocivicController;
use App\Http\Controllers\SystemSetting\SystemSettingController;
use App\Http\Controllers\UserManagement\RolePermissionController;
use App\Http\Controllers\UserManagement\UserController;
use App\Http\Controllers\UserManagement\UserRoleController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::prefix('auth')->group(function () {
        Route::post('login', [AuthController::class, 'login'])->name('auth.login');

        Route::middleware(['auth:sanctum', 'session.timeout'])->group(function () {
            Route::post('logout', [AuthController::class, 'logout'])->name('auth.logout');
            Route::get('me', [AuthController::class, 'me'])->name('auth.me');
            Route::post('profile/avatar', [AuthController::class, 'updateAvatar'])->name('auth.profile.avatar.update');
            Route::get('profile/avatar', [AuthController::class, 'avatar'])->name('auth.profile.avatar.show');
            Route::get('password/policy', [PasswordController::class, 'policy'])->name('auth.password.policy');
            Route::post('password/change', [PasswordController::class, 'change'])->name('auth.password.change');
        });
    });

    Route::middleware(['auth:sanctum', 'session.timeout'])->group(function () {
        Route::get('personnel-positions', [BarangayPersonnelController::class, 'index'])->name('personnel-positions.index');
        Route::get('households', [HouseholdController::class, 'index'])->name('households.index');
        Route::post('households', [HouseholdController::class, 'store'])->name('households.store');
        Route::get('households/{household}', [HouseholdController::class, 'show'])->name('households.show');
        Route::patch('households/{household}', [HouseholdController::class, 'update'])->name('households.update');
        Route::post('households/{household}/questions', [HouseholdQuestionsController::class, 'store'])->name('households.questions.store');
        Route::patch('household-questions/{householdQuestions}', [HouseholdQuestionsController::class, 'update'])->name('household-questions.update');
        Route::get('pet-census', [PetCensusController::class, 'index'])->name('pet-census.index');
        Route::post('pet-census', [PetCensusController::class, 'store'])->name('pet-census.store');
        Route::patch('pet-census/{petCensus}', [PetCensusController::class, 'update'])->name('pet-census.update');
        Route::post('species', [PetLookupWriteController::class, 'store'])->defaults('lookup', 'specie')->name('species.store');
        Route::post('breeds', [PetLookupWriteController::class, 'store'])->defaults('lookup', 'breed')->name('breeds.store');
        Route::post('sexes', [PetLookupWriteController::class, 'store'])->defaults('lookup', 'sex')->name('sexes.store');

        Route::get('residents', [ResidentController::class, 'index'])->name('residents.index');
        Route::post('residents', [ResidentController::class, 'store'])->name('residents.store');
        Route::get('residents/verifier-options', [ResidentController::class, 'verifierOptions'])->name('residents.verifier-options');
        Route::patch('residents/{resident}/verification', [ResidentController::class, 'updateVerification'])->name('residents.verification.update');
        Route::get('residents/{resident}', [ResidentController::class, 'show'])->name('residents.show');
        Route::patch('residents/{resident}', [ResidentController::class, 'update'])->name('residents.update');

        Route::post('residents/{resident}/education', [EducationController::class, 'store'])->name('residents.education.store');
        Route::patch('educations/{education}', [EducationController::class, 'update'])->name('educations.update');
        Route::get('schools', [SchoolController::class, 'index'])->name('schools.index');
        Route::post('schools', [SchoolController::class, 'store'])->name('schools.store');
        Route::get('supporting-documents', [SupportingDocumentController::class, 'index'])->name('supporting-documents.index');
        Route::post('supporting-documents', [SupportingDocumentController::class, 'store'])->name('supporting-documents.store');
        Route::post('residents/{resident}/economic', [EconomicController::class, 'store'])->name('residents.economic.store');
        Route::patch('economics/{economic}', [EconomicController::class, 'update'])->name('economics.update');
        Route::post('residents/{resident}/infant-health', [InfantHealthController::class, 'store'])->name('residents.infant-health.store');
        Route::patch('infant-health/{infantHealth}', [InfantHealthController::class, 'update'])->name('infant-health.update');
        Route::post('residents/{resident}/health', [HealthController::class, 'store'])->name('residents.health.store');
        Route::patch('health-records/{health}', [HealthController::class, 'update'])->name('health-records.update');
        Route::post('disabilities', [DisabilityController::class, 'store'])->name('disabilities.store');
        Route::post('places-of-delivery', [HealthLookupWriteController::class, 'store'])->defaults('lookup', 'place-of-delivery')->name('places-of-delivery.store');
        Route::post('birth-attendants', [HealthLookupWriteController::class, 'store'])->defaults('lookup', 'birth-attendant')->name('birth-attendants.store');
        Route::post('immunizations', [HealthLookupWriteController::class, 'store'])->defaults('lookup', 'immunization')->name('immunizations.store');
        Route::post('health-insurances', [HealthLookupWriteController::class, 'store'])->defaults('lookup', 'health-insurance')->name('health-insurances.store');
        Route::post('facilities-visited-past-12mos', [HealthLookupWriteController::class, 'store'])->defaults('lookup', 'facility-visited-past-12mos')->name('facilities-visited-past-12mos.store');
        Route::post('facility-visit-reasons', [HealthLookupWriteController::class, 'store'])->defaults('lookup', 'facility-visit-reason')->name('facility-visit-reasons.store');
        Route::post('residents/{resident}/women-health', [WomenHealthController::class, 'store'])->name('residents.women-health.store');
        Route::patch('women-health/{womenHealth}', [WomenHealthController::class, 'update'])->name('women-health.update');
        Route::post('residents/{resident}/sociocivic', [SociocivicController::class, 'store'])->name('residents.sociocivic.store');
        Route::patch('sociocivics/{sociocivic}', [SociocivicController::class, 'update'])->name('sociocivics.update');
        Route::post('residents/{resident}/migration', [MigrationController::class, 'store'])->name('residents.migration.store');
        Route::patch('migrations/{migration}', [MigrationController::class, 'update'])->name('migrations.update');
        Route::post('residents/{resident}/ctc', [CtcController::class, 'store'])->name('residents.ctc.store');
        Route::patch('ctcs/{ctc}', [CtcController::class, 'update'])->name('ctcs.update');
        Route::post('residents/{resident}/skills', [SkillController::class, 'store'])->name('residents.skills.store');
        Route::patch('skills/{skillsDevelopment}', [SkillController::class, 'update'])->name('skills.update');
        Route::post('skill-types', [SkillTypeController::class, 'store'])->name('skill-types.store');

        Route::get('reports/categories', [ReportController::class, 'index'])->name('reports.index');
        Route::get('reports/options', [ReportController::class, 'options'])->name('reports.options');
        Route::post('reports/preview', [ReportController::class, 'preview'])->name('reports.preview');
        Route::post('reports/export', [ReportController::class, 'export'])->name('reports.export');

        Route::get('certificates/types', [CertificateController::class, 'types'])->name('certificates.types');
        Route::get('certificates/history', [CertificateController::class, 'historyIndex'])->name('certificates.history');
        Route::get('certificates/residents', [CertificateController::class, 'residents'])->name('certificates.residents');
        Route::get('certificates/candidates', [CertificateController::class, 'candidates'])->name('certificates.candidates');
        Route::get('certificates/residents/{resident}/history', [CertificateController::class, 'history'])->name('certificates.residents.history');
        Route::get('certificates/residents/{resident}/eligibility', [CertificateController::class, 'eligibility'])->name('certificates.residents.eligibility');
        Route::get('certificates/residents/{resident}/related', [CertificateController::class, 'related'])->name('certificates.residents.related');
        Route::post('certificates/preview', [CertificateController::class, 'preview'])->name('certificates.preview');
        Route::post('certificates', [CertificateController::class, 'store'])->name('certificates.store');
        Route::patch('certificates/{certificate}', [CertificateController::class, 'update'])->name('certificates.update');
        Route::get('certificates/signature', [CertificateController::class, 'signature'])->name('certificates.signature');

        Route::get('streets', [StreetController::class, 'index'])->name('streets.index');
        Route::post('streets', [StreetController::class, 'store'])->name('streets.store');
        Route::get('nationalities', [NationalityController::class, 'index'])->name('nationalities.index');
        Route::post('nationalities', [NationalityController::class, 'store'])->name('nationalities.store');
        Route::get('ethnicities', [EthnicityController::class, 'index'])->name('ethnicities.index');
        Route::post('ethnicities', [EthnicityController::class, 'store'])->name('ethnicities.store');
        Route::get('religions', [ReligionController::class, 'index'])->name('religions.index');
        Route::post('religions', [ReligionController::class, 'store'])->name('religions.store');

        Route::get('location-profile', [SystemSettingController::class, 'locationProfile'])->name('location-profile.show');
        Route::get('lookups/provinces', [LookupController::class, 'provinces'])->name('lookups.provinces');
        Route::post('lookups/provinces', [LookupController::class, 'storeProvince'])->name('lookups.provinces.store');
        Route::get('lookups/municipalities', [LookupController::class, 'municipalities'])->name('lookups.municipalities');
        Route::post('lookups/municipalities', [LookupController::class, 'storeMunicipality'])->name('lookups.municipalities.store');
        Route::get('lookups/barangays', [LookupController::class, 'searchBarangays'])->name('lookups.barangays');
        Route::post('lookups/barangays', [LookupController::class, 'storeBarangay'])->name('lookups.barangays.store');
        Route::get('lookups/{lookup}', [LookupController::class, 'index'])->name('lookups.index');
        Route::get('clans', [LookupController::class, 'index'])->defaults('lookup', 'clan')->name('clans.index');
        Route::get('household-statuses', [LookupController::class, 'index'])->defaults('lookup', 'household-status')->name('household-statuses.index');
        Route::get('marital-statuses', [LookupController::class, 'index'])->defaults('lookup', 'marital-status')->name('marital-statuses.index');
        Route::get('relationships-to-hh', [LookupController::class, 'index'])->defaults('lookup', 'relationship-to-hh')->name('relationships-to-hh.index');
        Route::get('resident-statuses', [LookupController::class, 'index'])->defaults('lookup', 'resident-status')->name('resident-statuses.index');
        Route::get('resident-types', [LookupController::class, 'index'])->defaults('lookup', 'resident-type')->name('resident-types.index');
        Route::get('sexes', [LookupController::class, 'index'])->defaults('lookup', 'sex')->name('sexes.index');
        Route::get('highest-lvls-of-educ', [LookupController::class, 'index'])->defaults('lookup', 'highest-lvl-of-educ')->name('highest-lvls-of-educ.index');
        Route::get('current-enrollment-statuses', [LookupController::class, 'index'])->defaults('lookup', 'current-enrollment-status')->name('current-enrollment-statuses.index');
        Route::get('school-lvls', [LookupController::class, 'index'])->defaults('lookup', 'school-lvl')->name('school-lvls.index');
        Route::get('sources-of-income', [LookupController::class, 'index'])->defaults('lookup', 'source-of-income')->name('sources-of-income.index');
        Route::get('statuses-of-work-business', [LookupController::class, 'index'])->defaults('lookup', 'status-of-work-business')->name('statuses-of-work-business.index');
        Route::get('places-of-delivery', [LookupController::class, 'index'])->defaults('lookup', 'place-of-delivery')->name('places-of-delivery.index');
        Route::get('birth-attendants', [LookupController::class, 'index'])->defaults('lookup', 'birth-attendant')->name('birth-attendants.index');
        Route::get('immunizations', [LookupController::class, 'index'])->defaults('lookup', 'immunization')->name('immunizations.index');
        Route::get('health-insurances', [LookupController::class, 'index'])->defaults('lookup', 'health-insurance')->name('health-insurances.index');
        Route::get('facilities-visited-past-12mos', [LookupController::class, 'index'])->defaults('lookup', 'facility-visited-past-12mos')->name('facilities-visited-past-12mos.index');
        Route::get('facility-visit-reasons', [LookupController::class, 'index'])->defaults('lookup', 'facility-visit-reason')->name('facility-visit-reasons.index');
        Route::get('disabilities', [LookupController::class, 'index'])->defaults('lookup', 'disability')->name('disabilities.index');
        Route::get('family-planning-methods', [LookupController::class, 'index'])->defaults('lookup', 'family-planning-method')->name('family-planning-methods.index');
        Route::get('sources-of-fp-method', [LookupController::class, 'index'])->defaults('lookup', 'source-of-fp-method')->name('sources-of-fp-method.index');
        Route::get('solo-parent-statuses', [LookupController::class, 'index'])->defaults('lookup', 'solo-parent-status')->name('solo-parent-statuses.index');
        Route::get('reasons-for-leaving', [LookupController::class, 'index'])->defaults('lookup', 'reason-for-leaving')->name('reasons-for-leaving.index');
        Route::get('reasons-for-transfer', [LookupController::class, 'index'])->defaults('lookup', 'reason-for-transfer')->name('reasons-for-transfer.index');
        Route::get('skill-types', [LookupController::class, 'index'])->defaults('lookup', 'skill-type')->name('skill-types.index');
        Route::get('ownership-types', [LookupController::class, 'index'])->defaults('lookup', 'ownership-type')->name('ownership-types.index');
        Route::get('fuel-types', [LookupController::class, 'index'])->defaults('lookup', 'fuel-type')->name('fuel-types.index');
        Route::get('water-sources', [LookupController::class, 'index'])->defaults('lookup', 'water-source')->name('water-sources.index');
        Route::get('kitchen-garbage-disposals', [LookupController::class, 'index'])->defaults('lookup', 'kitchen-garbage-disposal')->name('kitchen-garbage-disposals.index');
        Route::get('toilet-facility-types', [LookupController::class, 'index'])->defaults('lookup', 'toilet-facility-type')->name('toilet-facility-types.index');
        Route::get('building-house-types', [LookupController::class, 'index'])->defaults('lookup', 'building-house-type')->name('building-house-types.index');
        Route::get('construction-material-outer-walls', [LookupController::class, 'index'])->defaults('lookup', 'construction-material-outer-wall')->name('construction-material-outer-walls.index');

        Route::get('dashboard/tiles', [CensusDashboardController::class, 'tiles'])->name('dashboard.tiles');
        Route::get('dashboard/stats/{statistic}/export', [CensusDashboardController::class, 'export'])->name('dashboard.stats.export');
        Route::get('dashboard/stats/{statistic}', [CensusDashboardController::class, 'show'])->name('dashboard.stats.show');
        Route::get('dashboard/statistics/overview', [DashboardController::class, 'overview'])->name('dashboard.statistics.overview');
        Route::get('dashboard/statistics', [DashboardController::class, 'statistics'])->name('dashboard.statistics');
        Route::patch('dashboard/preferences', [CensusDashboardController::class, 'preferences'])->name('dashboard.preferences');

        Route::get('flags', [ResidentFlagController::class, 'index'])->name('flags.index');
        Route::post('flags/snooze', [ResidentFlagController::class, 'snooze'])->name('flags.snooze');
        Route::delete('flags/snooze', [ResidentFlagController::class, 'unsnooze'])->name('flags.unsnooze');

        Route::middleware('system.admin')->group(function () {
            Route::get('users/create-options', [UserController::class, 'createOptions'])->name('users.create-options');
            Route::get('user-statuses', [UserController::class, 'statusOptions'])->name('users.status-options');
            Route::get('users', [UserController::class, 'index'])->name('users.index');
            Route::post('users', [UserController::class, 'store'])->name('users.store');
            Route::get('users/{user}', [UserController::class, 'show'])->name('users.show');
            Route::delete('users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
            Route::patch('users/{user}/status', [UserController::class, 'updateStatus'])->name('users.update-status');
            Route::post('users/{user}/reset-password', [UserController::class, 'resetPassword'])->name('users.reset-password');

            Route::get('users/{user}/roles', [UserRoleController::class, 'index'])->name('users.roles.index');
            Route::post('users/{user}/roles', [UserRoleController::class, 'store'])->name('users.roles.store');
            Route::patch('user-roles/{userRole}/status', [UserRoleController::class, 'updateStatus'])->name('user-roles.update-status');
            Route::get('role-permissions', [RolePermissionController::class, 'index'])->name('role-permissions.index');

            Route::get('barangay-personnel', [PersonnelController::class, 'index'])->name('barangay-personnel.index');
            Route::get('barangay-personnel/resident-candidates', [PersonnelController::class, 'residentCandidates'])->name('barangay-personnel.resident-candidates');
            Route::post('barangay-personnel', [PersonnelController::class, 'store'])->name('barangay-personnel.store');
            Route::patch('barangay-personnel/{personnel}', [PersonnelController::class, 'update'])->name('barangay-personnel.update');

            Route::post('personnel-positions', [BarangayPersonnelController::class, 'store'])->name('personnel-positions.store');
            Route::delete('personnel-positions/{position}', [BarangayPersonnelController::class, 'destroy'])->name('personnel-positions.destroy');

            Route::delete('streets/{street}', [StreetController::class, 'destroy'])->name('streets.destroy');
            Route::delete('nationalities/{nationality}', [NationalityController::class, 'destroy'])->name('nationalities.destroy');
            Route::delete('ethnicities/{ethnicity}', [EthnicityController::class, 'destroy'])->name('ethnicities.destroy');
            Route::delete('religions/{religion}', [ReligionController::class, 'destroy'])->name('religions.destroy');

            Route::get('log-retention', [LogRetentionController::class, 'index'])->name('log-retention.index');
            Route::put('log-retention', [LogRetentionController::class, 'update'])->name('log-retention.update');
            Route::get('log-retention/preview', [LogRetentionController::class, 'preview'])->name('log-retention.preview');
            Route::post('log-retention/archive', [LogRetentionController::class, 'archive'])->name('log-retention.archive');

            Route::post('database-backups/export', [DatabaseBackupController::class, 'export'])->name('database-backups.export');
            Route::post('database-backups/restore', [DatabaseBackupController::class, 'restore'])->name('database-backups.restore');

            Route::get('settings', [SystemSettingController::class, 'index'])->name('settings.index');
            Route::post('settings/punong-barangay-signature', [SystemSettingController::class, 'storePunongBarangaySignature'])->name('settings.punong-barangay-signature.store');
            Route::delete('settings/punong-barangay-signature', [SystemSettingController::class, 'destroyPunongBarangaySignature'])->name('settings.punong-barangay-signature.destroy');
            Route::patch('settings/{setting}', [SystemSettingController::class, 'update'])->name('settings.update');

            Route::get('audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');
            Route::get('user-logs', [UserLogController::class, 'index'])->name('user-logs.index');
        });
    });
});
