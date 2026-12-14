<?php

namespace App\Models\Certificate;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LowIncomeCertificate extends Model
{
    protected $table = 'low_income_certificate';

    protected $primaryKey = 'low_income_certificate_id';

    public $timestamps = false;

    protected $fillable = [
        'certificate_id',
        'include_income_amount',
        'stated_income_amount',
        'resident_since',
        'family_size',
        'annual_income',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'include_income_amount' => 'boolean',
        'stated_income_amount' => 'decimal:2',
        'resident_since' => 'date',
        'family_size' => 'integer',
        'annual_income' => 'decimal:2',
    ];

    /**
     * @return BelongsTo<Certificate, $this>
     */
    public function certificate(): BelongsTo
    {
        return $this->belongsTo(Certificate::class, 'certificate_id', 'certificate_id');
    }

    /**
     * @return HasMany<LowIncomeCertificateDependent, $this>
     */
    public function dependents(): HasMany
    {
        return $this->hasMany(LowIncomeCertificateDependent::class, 'low_income_certificate_id', 'low_income_certificate_id')
            ->orderBy('low_income_certificate_dependent_id');
    }
}
