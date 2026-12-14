<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Keeps generations in order inside a household. Relationships are recorded
 * relative to the household head, so a child or grandchild of the head must be
 * born after the head, and a parent of the head must be born before the head.
 *
 * Step-children and in-laws are left out because they can legitimately be
 * older than the head.
 */
class HouseholdAgeOrder
{
    /** Son, Daughter, Grandson, Granddaughter. */
    public const YOUNGER_THAN_HEAD = [3, 4, 9, 10];

    /** Father, Mother. */
    public const OLDER_THAN_HEAD = [11, 12];

    private const LABELS = [
        3 => 'son',
        4 => 'daughter',
        9 => 'grandson',
        10 => 'granddaughter',
        11 => 'father',
        12 => 'mother',
    ];

    /**
     * Error for a member (not the head) with the given relationship and birth date.
     */
    public static function memberViolation(int $householdId, int $relationshipId, mixed $dateOfBirth): ?string
    {
        $born = self::date($dateOfBirth);

        if ($born === null) {
            return null;
        }

        $headBorn = self::date(
            DB::table('household')
                ->join('resident', 'resident.resident_id', '=', 'household.head_resident_id')
                ->where('household.household_id', $householdId)
                ->value('resident.date_of_birth')
        );

        if ($headBorn === null) {
            return null;
        }

        $label = self::LABELS[$relationshipId] ?? null;

        if (in_array($relationshipId, self::YOUNGER_THAN_HEAD, true) && ! $born->gt($headBorn)) {
            return "A {$label} of the household head must be born after the household head ({$headBorn->format('m/d/Y')}).";
        }

        if (in_array($relationshipId, self::OLDER_THAN_HEAD, true) && ! $born->lt($headBorn)) {
            return "The {$label} of the household head must be born before the household head ({$headBorn->format('m/d/Y')}).";
        }

        return null;
    }

    /**
     * Error for a household head whose birth date would change to the given value.
     */
    public static function headViolation(int $householdId, int $headResidentId, mixed $dateOfBirth): ?string
    {
        $headBorn = self::date($dateOfBirth);

        if ($headBorn === null) {
            return null;
        }

        $members = DB::table('resident')
            ->where('household_id', $householdId)
            ->where('resident_id', '<>', $headResidentId)
            ->whereIn('relationship_to_hh_id', [...self::YOUNGER_THAN_HEAD, ...self::OLDER_THAN_HEAD])
            ->whereNotNull('date_of_birth')
            ->get(['first_name', 'last_name', 'relationship_to_hh_id', 'date_of_birth']);

        foreach ($members as $member) {
            $born = self::date($member->date_of_birth);
            $relationshipId = (int) $member->relationship_to_hh_id;

            if ($born === null) {
                continue;
            }

            $name = trim($member->first_name.' '.$member->last_name);
            $label = self::LABELS[$relationshipId] ?? 'member';

            if (in_array($relationshipId, self::YOUNGER_THAN_HEAD, true) && ! $born->gt($headBorn)) {
                return "The household head must be born before their {$label}, {$name} ({$born->format('m/d/Y')}).";
            }

            if (in_array($relationshipId, self::OLDER_THAN_HEAD, true) && ! $born->lt($headBorn)) {
                return "The household head must be born after their {$label}, {$name} ({$born->format('m/d/Y')}).";
            }
        }

        return null;
    }

    private static function date(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }
}
