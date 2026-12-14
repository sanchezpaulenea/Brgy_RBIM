<?php

namespace App\Http\Requests\ResidentManagement\Demographics;

use App\Models\HouseholdManagement\Household;
use App\Models\ResidentManagement\Demographic\RelationshipToHouseholdHead;
use App\Services\ResidentManagement\Demographic\ResidentVerificationService;
use App\Rules\ValidPersonnelName;
use App\Support\HouseholdAgeOrder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreResidentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'last_name' => $this->titleCaseName($this->input('last_name')),
            'first_name' => $this->titleCaseName($this->input('first_name')),
            'middle_name' => $this->titleCaseName($this->input('middle_name')),
            'suffix' => $this->titleCaseName($this->input('suffix')),
            'nationality_id' => $this->blankLookupId($this->input('nationality_id')),
            'religion_id' => $this->blankLookupId($this->input('religion_id')),
            'ethnicity_id' => $this->blankLookupId($this->input('ethnicity_id')),
            'id_type' => $this->squishText($this->input('id_type')),
            'id_number' => $this->squishText($this->input('id_number')),
            'verifier_resident_id' => $this->blankLookupId($this->input('verifier_resident_id')),
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'last_name' => ['required', 'string', 'max:45', new ValidPersonnelName],
            'first_name' => ['required', 'string', 'max:45', new ValidPersonnelName],
            'middle_name' => ['nullable', 'string', 'max:45', new ValidPersonnelName],
            'suffix' => ['nullable', 'string', 'max:45', new ValidPersonnelName],
            'relationship_to_hh_id' => [
                'required',
                'integer',
                Rule::exists('relationship_to_hh', 'relationship_to_hh_id'),
                Rule::notIn([RelationshipToHouseholdHead::HEAD]),
            ],
            'sex_id' => ['required', 'integer', Rule::exists('sex', 'sex_id')],
            'date_of_birth' => ['required', 'date', 'before_or_equal:today'],
            'birth_barangay_id' => ['nullable', 'integer', Rule::exists('barangay', 'barangay_id')],
            'birth_city_municipality_id' => ['nullable', 'integer', Rule::exists('municipality_city', 'municipality_city_id')],
            'birth_province_id' => ['nullable', 'integer', Rule::exists('province', 'province_id')],
            'birth_country_id' => ['nullable', 'integer', Rule::exists('country', 'country_id')],
            'nationality_id' => ['nullable', 'integer', Rule::exists('nationality', 'nationality_id')],
            'religion_id' => ['nullable', 'integer', Rule::exists('religion', 'religion_id')],
            'ethnicity_id' => ['nullable', 'integer', Rule::exists('ethnicity', 'ethnicity_id')],
            'marital_status_id' => ['required', 'integer', Rule::exists('marital_status', 'marital_status_id')],
            'clan_id' => ['sometimes', 'nullable', 'integer', Rule::exists('clan', 'clan_id')],
            'resident_status_id' => [
                'sometimes',
                'integer',
                Rule::exists('resident_status', 'resident_status_id'),
            ],
            'household_id' => ['required', 'integer', Rule::exists('household', 'household_id')],
            'confirm_duplicate' => ['sometimes', 'boolean'],
            'id_type' => ['required', 'string', 'max:45'],
            'id_number' => ['required', 'string', 'max:45'],
            'verifier_resident_id' => ['nullable', 'integer'],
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
            'relationship_to_hh_id.required' => 'Relationship to household head is required.',
            'relationship_to_hh_id.exists' => 'The selected relationship does not exist.',
            'relationship_to_hh_id.not_in' => 'Additional residents cannot be registered as the household head. Register a new household instead.',
            'sex_id.required' => 'Gender is required.',
            'sex_id.exists' => 'The selected gender does not exist.',
            'date_of_birth.required' => 'Date of birth is required.',
            'date_of_birth.before_or_equal' => 'Date of birth cannot be in the future.',
            'nationality_id.exists' => 'The selected nationality does not exist.',
            'religion_id.exists' => 'The selected religion does not exist.',
            'ethnicity_id.exists' => 'The selected ethnicity does not exist.',
            'marital_status_id.required' => 'Marital status is required.',
            'marital_status_id.exists' => 'The selected marital status does not exist.',
            'clan_id.exists' => 'The selected clan does not exist.',
            'resident_status_id.exists' => 'The selected resident status does not exist.',
            'household_id.required' => 'Household is required.',
            'household_id.exists' => 'The selected household does not exist.',
            'id_type.required' => 'Type of ID presented is required.',
            'id_number.required' => 'ID number is required.',
            'id_type.max' => 'Type of ID must not exceed 45 characters.',
            'id_number.max' => 'ID number must not exceed 45 characters.',
        ];
    }

    /**
     * @return array<int, \Closure>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $error = HouseholdAgeOrder::memberViolation(
                    (int) $this->input('household_id'),
                    (int) $this->input('relationship_to_hh_id'),
                    $this->input('date_of_birth'),
                );

                if ($error !== null) {
                    $validator->errors()->add('date_of_birth', $error);
                }
            },
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $household = Household::query()->find((int) $this->input('household_id'));

                if (! $household instanceof Household) {
                    return;
                }

                $verification = app(ResidentVerificationService::class);
                $verifierId = $this->input('verifier_resident_id');

                if ($verifierId === null) {
                    if ($verification->hasEligibleVerifier($household)) {
                        $validator->errors()->add(
                            'verifier_resident_id',
                            'Select the household member who verifies this resident, or a clan member if nobody in the household is available.',
                        );
                    }

                    return;
                }

                $error = $verification->verifierError($household, $verifierId);

                if ($error !== null) {
                    $validator->errors()->add('verifier_resident_id', $error);
                }
            },
        ];
    }

    private function blankLookupId(mixed $value): mixed
    {
        return $value === '' || $value === null ? null : $value;
    }

    private function squishText(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $formatted = Str::of($value)->squish()->toString();

        return $formatted === '' ? null : $formatted;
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
