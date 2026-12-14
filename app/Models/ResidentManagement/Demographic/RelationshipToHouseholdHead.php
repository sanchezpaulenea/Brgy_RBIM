<?php

namespace App\Models\ResidentManagement\Demographic;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RelationshipToHouseholdHead extends Model
{
    public const HEAD = 1;

    public const SPOUSE = 2;

    public const OTHER_RELATIVE = 19;

    public const NON_RELATIVE = 20;

    /** Non-relative, Boarder, Domestic Helper. */
    public const NON_RELATIVES = [20, 21, 22];

    /**
     * The former head's relationship to the new head, inferred from the new
     * head's relationship to the former head (used when the former head is
     * deceased, so staff are not asked). Ids follow relationship_to_hh.
     */
    public static function inverseOf(int $newHeadRelationshipId, ?string $formerHeadSex): int
    {
        $male = mb_strtolower(trim((string) $formerHeadSex)) === 'male';

        return match ($newHeadRelationshipId) {
            2 => self::SPOUSE,
            3, 4, 5, 6 => $male ? 11 : 12,           // child -> father/mother
            7, 8 => self::OTHER_RELATIVE,            // child-in-law -> parent-in-law
            9, 10, 25, 26 => self::OTHER_RELATIVE,   // grandchild -> grandparent
            11, 12 => $male ? 3 : 4,                 // parent -> son/daughter
            13, 14 => $male ? 13 : 14,               // sibling -> brother/sister
            23, 24 => $male ? 24 : 23,               // sibling-in-law
            15, 16 => $male ? 17 : 18,               // uncle/aunt -> nephew/niece
            17, 18 => $male ? 15 : 16,               // nephew/niece -> uncle/aunt
            20, 21, 22 => self::NON_RELATIVE,
            default => self::OTHER_RELATIVE,
        };
    }

    protected $table = 'relationship_to_hh';

    protected $primaryKey = 'relationship_to_hh_id';

    public $timestamps = false;

    protected $fillable = [
        'relationship_to_hh',
    ];

    /**
     * @return HasMany<Resident, $this>
     */
    public function residents(): HasMany
    {
        return $this->hasMany(Resident::class, 'relationship_to_hh_id', 'relationship_to_hh_id');
    }
}
