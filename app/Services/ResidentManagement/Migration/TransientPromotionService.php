<?php

namespace App\Services\ResidentManagement\Migration;

use App\Models\ResidentManagement\Demographic\ResidentStatus;
use App\Models\ResidentManagement\Demographic\ResidentType;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The resident type is computed when a migration record is saved, so a
 * transient who has now stayed 6 months would stay "Transient" until someone
 * re-saved the record. This promotes them and records the day it happened.
 */
class TransientPromotionService
{
    /**
     * @return int Number of residents promoted.
     */
    public function promoteDue(?Carbon $today = null): int
    {
        $today ??= Carbon::today();
        $cutoff = $today->copy()->startOfMonth()->subMonths(MigrationClassifier::MIGRANT_THRESHOLD_MONTHS)->toDateString();

        $due = $this->latestMigrations()
            ->where('migration.resident_type_id', ResidentType::TRANSIENT)
            ->whereDate('migration.date_of_transfer_in_brgy', '<=', $cutoff)
            ->pluck('migration.migration_id')
            ->all();

        if ($due === []) {
            return 0;
        }

        return DB::table('migration')
            ->whereIn('migration_id', $due)
            ->update([
                'resident_type_id' => ResidentType::MIGRANT,
                'promoted_to_migrant_on' => $today->toDateString(),
            ]);
    }

    /**
     * Active residents promoted from transient to migrant on the given day.
     *
     * @return list<object>
     */
    public function promotedOn(Carbon $day): array
    {
        return $this->latestMigrations()
            ->join('resident', 'resident.resident_id', '=', 'migration.resident_id')
            ->where('resident.resident_status_id', ResidentStatus::ACTIVE)
            ->where('migration.resident_type_id', ResidentType::MIGRANT)
            ->whereDate('migration.promoted_to_migrant_on', $day->toDateString())
            ->orderBy('resident.last_name')
            ->orderBy('resident.first_name')
            ->get(['resident.resident_id', 'resident.last_name', 'resident.first_name', 'resident.middle_name'])
            ->all();
    }

    private function latestMigrations(): Builder
    {
        $latest = DB::table('migration')
            ->selectRaw('max(migration_id) as migration_id')
            ->groupBy('resident_id');

        return DB::table('migration')
            ->joinSub($latest, 'latest', 'latest.migration_id', '=', 'migration.migration_id');
    }
}
