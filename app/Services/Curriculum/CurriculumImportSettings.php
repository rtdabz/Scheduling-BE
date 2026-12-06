<?php

namespace App\Services\Curriculum;

use App\Models\Course;
use App\Models\CurriculumClassificationRule;
use App\Models\Departments;
use App\Services\Scheduling\Support\SchedulingPolicy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CurriculumImportSettings
{
    public const MAX_MINUTES_PER_UNIT = 600;

    public const MAX_RULES = 200;

    public const MAX_PREFIX_LENGTH = 64;

    public const MAX_EXACT_LENGTH = 255;

    public static function normalizeCode(mixed $code): string
    {
        return is_string($code) ? trim((string) preg_replace('/\s+/u', ' ', mb_strtoupper($code))) : '';
    }

    private static function prefixMatches(string $normalizedCode, string $prefix): bool
    {
        return $prefix !== '' && str_starts_with($normalizedCode, $prefix);
    }

    private static function matches(string $normalizedCode, object $rule): bool
    {
        return $rule->match_kind === CurriculumClassificationRule::KIND_EXACT
            ? $normalizedCode === $rule->match_value
            : self::prefixMatches($normalizedCode, $rule->match_value);
    }

    /** @return Collection<int, CurriculumClassificationRule> */
    public function rules(int $departmentId): Collection
    {
        return CurriculumClassificationRule::query()
            ->where('department_id', $departmentId)
            ->orderBy('match_value')
            ->orderBy('match_kind')
            ->get();
    }

    /**
     * An exact match wins, otherwise use the longest matching prefix.
     *
     * @param  Collection<int, object>  $rules
     * @return array{id: int|null, match_kind: string, match_value: string, category: string}|null
     */
    public static function classify(string $normalizedCode, Collection $rules): ?array
    {
        $prefix = null;
        foreach ($rules as $rule) {
            if (! self::matches($normalizedCode, $rule)) {
                continue;
            }
            if ($rule->match_kind === CurriculumClassificationRule::KIND_EXACT) {
                return self::ruleSummary($rule);
            }
            if ($prefix === null || strlen($rule->match_value) > strlen($prefix->match_value)) {
                $prefix = $rule;
            }
        }

        return $prefix === null ? null : self::ruleSummary($prefix);
    }

    /** @return array{id: int|null, match_kind: string, match_value: string, category: string} */
    private static function ruleSummary(object $rule): array
    {
        return [
            'id' => isset($rule->id) ? (int) $rule->id : null,
            'match_kind' => (string) $rule->match_kind,
            'match_value' => (string) $rule->match_value,
            'category' => (string) $rule->category,
        ];
    }

    /** @return array<string, mixed> */
    public function payload(Departments $department, bool $canManage): array
    {
        $rules = $this->rules((int) $department->id);
        $codes = Course::query()
            ->where('department_id', $department->id)
            ->orderBy('course_code')
            ->pluck('course_code')
            ->map(fn ($code): string => self::normalizeCode($code))
            ->unique()
            ->values();

        return [
            'department_id' => (int) $department->id,
            'revision' => (int) $department->curriculum_import_settings_revision,
            'lecture_minutes_per_unit' => (int) $department->lecture_minutes_per_unit,
            'laboratory_minutes_per_unit' => (int) $department->laboratory_minutes_per_unit,
            'slot_minutes' => SchedulingPolicy::SLOT_MINUTES,
            'max_minutes_per_unit' => self::MAX_MINUTES_PER_UNIT,
            'can_manage' => $canManage,
            'rules' => $rules->map(fn (CurriculumClassificationRule $rule): array => self::ruleSummary($rule) + [
                'sample_matches' => $codes
                    ->filter(fn (string $code): bool => self::matches($code, $rule))
                    ->take(5)
                    ->values()
                    ->all(),
            ])->values()->all(),
            'overlaps' => self::overlaps($rules->map->only(['match_kind', 'match_value', 'category'])->all()),
        ];
    }

    /**
     * Longer prefixes with a different category than a shorter prefix they fall under.
     *
     * @param  list<array{match_kind: string, match_value: string, category: string}>  $rules
     * @return list<array{broader: string, specific: string, broader_category: string, specific_category: string}>
     */
    private static function overlaps(array $rules): array
    {
        $prefixes = array_filter($rules, fn (array $rule): bool => $rule['match_kind'] === CurriculumClassificationRule::KIND_PREFIX);
        $overlaps = [];

        foreach ($prefixes as $specific) {
            foreach ($prefixes as $broader) {
                if ($specific['category'] === $broader['category']
                    || strlen($specific['match_value']) <= strlen($broader['match_value'])) {
                    continue;
                }
                if (self::prefixMatches($specific['match_value'], $broader['match_value'])) {
                    $overlaps[] = [
                        'broader' => $broader['match_value'],
                        'specific' => $specific['match_value'],
                        'broader_category' => $broader['category'],
                        'specific_category' => $specific['category'],
                    ];
                }
            }
        }

        return $overlaps;
    }

    /**
     * @param  list<array<string, mixed>>  $inputRules
     * @return list<array{match_kind: string, match_value: string, category: string, enabled: bool}>
     */
    public static function normalizeRules(array $inputRules, string $field = 'rules'): array
    {
        $rules = [];
        $errors = [];
        $seen = [];
        foreach ($inputRules as $index => $rule) {
            $kind = $rule['match_kind'] ?? CurriculumClassificationRule::KIND_PREFIX;
            $value = self::normalizeCode($rule['match_value'] ?? '');
            $maxLength = $kind === CurriculumClassificationRule::KIND_EXACT ? self::MAX_EXACT_LENGTH : self::MAX_PREFIX_LENGTH;
            $label = $kind === CurriculumClassificationRule::KIND_EXACT ? 'exact code' : 'prefix';
            if ($value === '' || mb_strlen($value) > $maxLength || preg_match('/\p{Cc}/u', $value)) {
                $errors["$field.$index.match_value"] = sprintf('Enter a %s of 1 to %d printable characters.', $label, $maxLength);

                continue;
            }
            if (isset($seen[$kind][$value])) {
                $errors["$field.$index.match_value"] = sprintf('The %s "%s" is listed more than once.', $label, $value);

                continue;
            }
            $seen[$kind][$value] = true;
            $rules[] = [
                'match_kind' => $kind,
                'match_value' => $value,
                'category' => (string) $rule['category'],
                'enabled' => true,
            ];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $rules;
    }

    /**
     * Replaces the department's default rates and rules atomically.
     *
     * @param  array{expected_revision: int, lecture_minutes_per_unit: int, laboratory_minutes_per_unit: int, rules: list<array<string, mixed>>, acknowledge_overlaps?: bool}  $input
     */
    public function update(Departments $department, array $input): Departments
    {
        $rules = self::normalizeRules($input['rules']);
        $overlaps = self::overlaps($rules);
        if ($overlaps !== [] && ! ($input['acknowledge_overlaps'] ?? false)) {
            throw ValidationException::withMessages([
                'acknowledge_overlaps' => 'Some specific rules classify codes differently from a broader prefix. Confirm these exceptions before saving.',
            ]);
        }

        $hasUntypedRules = count(array_column($input['rules'], 'match_kind')) !== count($input['rules']);

        return DB::transaction(function () use ($department, $input, $rules, $hasUntypedRules): Departments {
            $locked = Departments::query()->lockForUpdate()->findOrFail($department->id);
            if ((int) $locked->curriculum_import_settings_revision !== (int) $input['expected_revision']) {
                throw new CurriculumImportConflict('These import settings were changed by someone else. Reload them and apply your changes again.');
            }

            $departmentRules = CurriculumClassificationRule::query()->where('department_id', $locked->id);
            if ($hasUntypedRules && (clone $departmentRules)->where('match_kind', CurriculumClassificationRule::KIND_EXACT)->exists()) {
                throw new CurriculumImportConflict('These settings include exact course-code rules. Reload the page to edit match types.');
            }

            $departmentRules->delete();
            $now = now();
            if ($rules !== []) {
                CurriculumClassificationRule::query()->insert(array_map(fn (array $rule): array => $rule + [
                    'department_id' => $locked->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $rules));
            }

            $locked->forceFill([
                'lecture_minutes_per_unit' => (int) $input['lecture_minutes_per_unit'],
                'laboratory_minutes_per_unit' => (int) $input['laboratory_minutes_per_unit'],
                'curriculum_import_settings_revision' => (int) $locked->curriculum_import_settings_revision + 1,
            ])->save();
            SchedulingPolicy::clearFieldCourseCache();

            return $locked;
        });
    }
}
