<?php

namespace App\Models\HouseholdManagement;

use Illuminate\Database\Eloquent\Model;

/**
 * Document types presented to support a household head assignment, for
 * example a parent's death certificate or a last will and testament.
 */
class SupportingDocument extends Model
{
    protected $table = 'supporting_document';

    protected $primaryKey = 'supporting_document_id';

    public $timestamps = false;

    protected $fillable = [
        'supporting_document_name',
    ];
}
