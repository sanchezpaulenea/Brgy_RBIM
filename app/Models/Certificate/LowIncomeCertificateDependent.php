<?php

namespace App\Models\Certificate;

use Illuminate\Database\Eloquent\Model;

/**
 * A dependent named on a Low Income certificate: a household member
 * (resident_id set) or someone typed in who is not a resident.
 */
class LowIncomeCertificateDependent extends Model
{
    protected $table = 'low_income_certificate_dependent';

    protected $primaryKey = 'low_income_certificate_dependent_id';

    public $timestamps = false;

    protected $fillable = [
        'low_income_certificate_id',
        'resident_id',
        'dependent_name',
    ];
}
