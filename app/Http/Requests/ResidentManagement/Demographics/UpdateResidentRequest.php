<?php

namespace App\Http\Requests\ResidentManagement\Demographics;

use App\Models\ResidentManagement\Demographic\RelationshipToHouseholdHead;
use App\Models\ResidentManagement\Demographic\ResidentStatus;
use App\Models\ResidentManagement\Demographic\Resident;
use App\Rules\ValidPersonnelName;
use App\Support\HouseholdAgeOrder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateResidentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        foreach (['last_name', 'first_name', 'middle_name', 'suffix'] as $field) {
            if ($this->exists($field)) {
                $merge[$field] = $this->titleCaseName($this->input($field));
            }
        }

        foreach (['nationality_id', 'religion_id', 'ethnicity_id'] as $field) {
            if ($this->exists($field)) {
                $merge[$field] = $this->blankLookupId($this->input($field));
            }
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'last_name' => ['sometimes', 'required', 'string', 'max:45', new ValidPersonnelName],
            'first_name' => ['sometimes', 'required', 'string', 'max:45', new ValidPersonnelName],
            'middle_name' => ['sometimes', 'nullable', 'string', 'max:45', new ValidPersonnelName],
            'suffix' => ['sometimes', 'nullable', 'string', 'max:45', new ValidPersonnelName],
            'relationship_to_hh_id' => [
                'sometimes',
                'required',
                'integer',
                Rule::exists('relationship_to_hh', 'relationship_to_hh_id'),
                Rule::notIn([RelationshipToHouseholdHead::HEAD]),
            ],
            'sex_id' => ['sometimes', 'required', 'integer', Rule::exists('sex', 'sex_id')],
            'date_of_birth' => ['sometimes', 'required', 'date', 'before_or_equal:today'],
            'birth_barangay_id' => ['sometimes', 'nullable', 'integer', Rule::exists('barangay', 'barangay_id')],
            'birth_city_municipality_id' => ['sometimes', 'nullable', 'integer', Rule::exists('municipality_city', 'municipality_city_id')],
            'birth_province_id' => ['sometimes', 'nullable', 'integer', Rule::exists('province', 'province_id')],
            'birth_country_id' => ['sometimes', 'nullable', 'integer', Rule::exists('country', 'country_id')],
            'nationality_id' => ['sometimes', 'nullable', 'integer', Rule::exists('nationality', 'nationality_id')],
            'religion_id' => ['sometimes', 'nullable', 'integer', Rule::exists('religion', 'religion_id')],
            'ethnicity_id' => ['sometimes', 'nullable', 'integer', Rule::exists('ethnicity', 'ethnicity_id')],
            'marital_status_id' => ['sometimes', 'required', 'integer', Rule::exists('marital_status', 'marital_status_id')],
            'clan_id' => ['sometimes', 'nullable', 'integer', Rule::exists('clan', 'clan_id')],
            'resident_status_id' => [
                'sometimes',
                'required',
                'integer',
                Rule::exists('resident_status', 'resident_status_id'),
            ],
            'household_id' => ['sometimes', 'required', 'integer', Rule::exists('household', 'household_id')],
            'new_head_resident_id' => [
                'sometimes',
                'required',
                'integer',
                Rule::exists('resident', 'resident_id'),
            ],
            'former_head_relationship_to_hh_id' => [
                // Inferred from the new head's relationship when the head is Deceased.
                Rule::requiredIf(fn (): bool => $this->filled('new_head_resident_id')
                    && (int) $this->input('resident_status_id') !== ResidentStatus::DECEASED),
                'nullable',
                'integer',
                Rule::exists('relationship_to_hh', 'relationship_to_hh_id'),
                Rule::notIn([RelationshipToHouseholdHead::HEAD]),
            ],
            'new_head_supporting_document_id' => [
                'nullable',
                'integer',
                Rule::exists('supporting_document', 'supporting_document_id'),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'last_name.required' => 'Last name is required.',
            'first_name.required' => 'First name is required.',
            'relationship_to_hh_id.exists' => 'The selected relationship does not exist.',
            'relationship_to_hh_id.not_in' => 'A resident cannot be changed to household head on this update.',
            'sex_id.exists' => 'The selected gender does not exist.',
            'date_of_birth.before_or_equal' => 'Date of birth cannot be in the future.',
            'nationality_id.exists' => 'The selected nationality does not exist.',
            'religion_id.exists' => 'The selected religion does not exist.',
            'ethnicity_id.exists' => 'The selected ethnicity does not exist.',
            'marital_status_id.exists' => 'The selected marital status does not exist.',
            'clan_id.exists' => 'The selected clan does not exist.',
            'resident_status_id.exists' => 'The selected resident status does not exist.',
            'household_id.exists' => 'The selected household does not exist.',
            'new_head_resident_id.required' => 'Select a new household head from the household members.',
            'new_head_resident_id.exists' => 'The selected household member does not exist.',
            'former_head_relationship_to_hh_id.required_with' => 'Select this resident\'s relationship to the new household head.',
            'former_head_relationship_to_hh_id.not_in' => 'The former household head cannot remain recorded as Head.',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $updatable = [
                    'last_name',
                    'first_name',
                    'middle_name',
                    'suffix',
                    'relationship_to_hh_id',
                    'sex_id',
                    'date_of_birth',
                    'birth_barangay_id',
                    'birth_city_municipality_id',
                    'birth_province_id',
                    'birth_country_id',
                    'nationality_id',
                    'religion_id',
                    'ethnicity_id',
                    'marital_status_id',
                    'clan_id',
                    'resident_status_id',
                    'household_id',
                    'new_head_resident_id',
                    'former_head_relationship_to_hh_id',
                ];

                foreach ($updatable as $field) {
                    if ($this->exists($field)) {
                        return;
                    }
                }

                $validator->errors()->add(
                    'resident',
                    'Provide at least one resident field to update.',
                );
            },
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty() || $this->filled('new_head_resident_id')) {
                    return;
                }

                $resident = $this->route('resident');

                if (! $resident instanceof Resident) {
                    $resident = Resident::query()->find((int) $resident);
                }

                if (! $resident instanceof Resident) {
                    return;
                }

                $householdId = (int) ($this->input('household_id') ?? $resident->household_id);
                $dateOfBirth = $this->input('date_of_birth') ?? $resident->date_of_birth;
                $isHead = (int) $resident->relationship_to_hh_id === RelationshipToHouseholdHead::HEAD
                    && ! $this->exists('relationship_to_hh_id');

                $error = $isHead
                    ? HouseholdAgeOrder::headViolation($householdId, (int) $resident->resident_id, $dateOfBirth)
                    : HouseholdAgeOrder::memberViolation(
                        $householdId,
                        (int) ($this->input('relationship_to_hh_id') ?? $resident->relationship_to_hh_id),
                        $dateOfBirth,
                    );

                if ($error !== null) {
                    $validator->errors()->add('date_of_birth', $error);
                }
            },
        ];
    }

    private function blankLookupId(mixed $value): mixed
    {
        return $value === '' || $value === null ? null : $value;
    }

    private function titleCaseName(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $formatted = Str::of($value)->squish()->title()->toString();

        return $formatted === '' ? null : $formatted;
    }

    private function titleCasePlace(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $formatted = Str::of($value)->squish()->title()->toString();

        return $formatted === '' ? null : $formatted;
    }
}
