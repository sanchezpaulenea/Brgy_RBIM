<?php

namespace App\Models\HouseholdManagement;

use App\Models\Concerns\FindsOrCreatesLookupByLabel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class Specie extends Model
{
    use FindsOrCreatesLookupByLabel;

    protected $table = 'specie';

    protected $primaryKey = 'specie_id';

    public $timestamps = false;

    public const ALLOWED = ['Dog', 'Cat'];

    protected $fillable = [
        'specie',
    ];

    public function getRouteKeyName(): string
    {
        return 'specie_id';
    }

    /**
     * Pets reach their species through the breed.
     *
     * @return HasManyThrough<PetCensus, Breed, $this>
     */
    public function pets(): HasManyThrough
    {
        return $this->hasManyThrough(PetCensus::class, Breed::class, 'specie_id', 'breed_id', 'specie_id', 'breed_id');
    }
}
