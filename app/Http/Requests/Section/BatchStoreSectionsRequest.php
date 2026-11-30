<?php

namespace App\Http\Requests\Section;

use App\Services\Scheduling\Support\SchedulingPolicy;
use Illuminate\Foundation\Http\FormRequest;

class BatchStoreSectionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'expected_active_semester_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'sections' => 'required|array|min:1|max:50',
            'sections.*.section_name' => 'required|string|max:255',
            'sections.*.year_level' => SchedulingPolicy::allowedYearLevelsRule('required'),
            'sections.*.department_id' => 'required|exists:departments,id,deleted_at,NULL',
            'sections.*.program_id' => 'required|integer|exists:programs,id,deleted_at,NULL',
            'sections.*.curriculum_id' => 'nullable|integer|exists:curriculum,id',
        ];
    }
}
