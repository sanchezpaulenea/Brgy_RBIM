<?php

namespace App\Http\Requests\BarangayPersonnel;

use App\Models\BarangayPersonnel\PersonnelPosition;
use App\Models\ResidentManagement\Demographic\Resident;
use App\Models\ResidentManagement\Demographic\Suffix;
use App\Services\BarangayPersonnel\PersonnelEligibility;
use Illuminate\Validation\Validator;
use App\Rules\ValidPersonnelName;
use App\Rules\ValidPositionName;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StorePersonnelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // Personnel are picked from the registered residents: their name,
        // birth date and sex come from the resident record.
        $resident = is_numeric($this->input('resident_id'))
            ? Resident::query()->find((int) $this->input('resident_id'))
            : null;

        if ($resident instanceof Resident) {
            $this->merge([
                'personnel_last_name' => $resident->last_name,
                'personnel_first_name' => $resident->first_name,
                'personnel_middle_name' => $resident->middle_name,
                'personnel_suffix_id' => $resident->suffix_id ?: Suffix::idMatchingLabel(null),
                'personnel_date_of_birth' => $resident->date_of_birth?->toDateString(),
                'sex_id' => $resident->sex_id,
            ]);
        }

        $this->merge([
            'personnel_last_name' => $this->titleCaseName($this->input('personnel_last_name')),
            'personnel_first_name' => $this->titleCaseName($this->input('personnel_first_name')),
            'personnel_middle_name' => $this->titleCaseName($this->input('personnel_middle_name')),
            'position_name' => $this->normalizePositionName($this->input('position_name')),
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'resident_id' => ['required', 'integer', Rule::exists('resident', 'resident_id')],
            'personnel_last_name' => ['required', 'string', 'max:45', new ValidPersonnelName],
            'personnel_first_name' => ['required', 'string', 'max:45', new ValidPersonnelName],
            'personnel_middle_name' => ['nullable', 'string', 'max:45', new ValidPersonnelName],
            'personnel_suffix_id' => ['required', 'integer', Rule::exists('suffix', 'suffix_id')],
            'personnel_date_of_birth' => ['required', 'date', 'before_or_equal:today'],
            'sex_id' => ['required', 'integer', Rule::exists('sex', 'sex_id')],
            'personnel_status_id' => ['sometimes', 'integer', Rule::exists('personnel_status', 'personnel_status_id')],
            'confirm_duplicate' => ['sometimes', 'boolean'],
            'position_id' => [
                'required_without:position_name',
                'nullable',
                'integer',
                Rule::exists('personnel_position', 'position_id'),
            ],
            'position_name' => [
                'required_without:position_id',
                'nullable',
                'string',
                'max:45',
                new ValidPositionName,
                Rule::unique('personnel_position', 'position_name'),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'resident_id.required' => 'Search and select the resident to register as personnel.',
            'resident_id.exists' => 'The selected resident does not exist.',
            'personnel_last_name.required' => 'Last name is required.',
            'personnel_first_name.required' => 'First name is required.',
            'personnel_date_of_birth.required' => 'Date of birth is required.',
            'personnel_date_of_birth.before_or_equal' => 'Date of birth cannot be in the future.',
            'sex_id.required' => 'Gender is required.',
            'sex_id.exists' => 'The selected gender does not exist.',
            'personnel_status_id.exists' => 'The selected personnel status does not exist.',
            'position_id.required_without' => 'Select an existing position or enter a new position name.',
            'position_id.exists' => 'The selected personnel position does not exist.',
            'position_name.required_without' => 'Select an existing position or enter a new position name.',
            'position_name.unique' => 'This position name already exists.',
            'position_name.max' => 'Position name must not exceed 45 characters.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $resident = Resident::query()->find((int) $this->input('resident_id'));

            if (! $resident instanceof Resident) {
                return;
            }

            $positionName = $this->input('position_name');

            if (blank($positionName) && is_numeric($this->input('position_id'))) {
                $positionName = PersonnelPosition::query()->whereKey((int) $this->input('position_id'))->value('position_name');
            }

            $issues = app(PersonnelEligibility::class)->issuesFor($resident, is_string($positionName) ? $positionName : null);

            if ($issues !== []) {
                $validator->errors()->add('resident_id', 'This resident cannot be registered for this position: '.implode(' ', $issues));
            }
        });
    }

    private function titleCaseName(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $formatted = Str::of($value)->squish()->title()->toString();

        return $formatted === '' ? null : $formatted;
    }

    private function normalizePositionName(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $formatted = PersonnelPosition::standardizeName($value);

        return $formatted === '' ? null : $formatted;
    }
}
