<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class TeachingHistoryArchive
{
    public const ARCHIVE_ACTION = 'schedule_semester_archived';

    /**
     * @param  list<int>  $facultyIds
     * @return Collection<int, object{semester_id: int, academic_year: string|null, semester: string|null, is_active: bool, faculty_id: int, course_id: int, section_id: int, course_code: string|null, course_name: string|null, units: int, section_name: string|null}>
     */
    public function rows(array $facultyIds, ?int $courseId = null, bool $missingOnly = false): Collection
    {
        if ($facultyIds === []) {
            return collect();
        }

        $items = DB::table('schedule_history_items')
            ->join('schedule_history_versions', 'schedule_history_versions.id', '=', 'schedule_history_items.history_version_id')
            ->join('semesters', 'semesters.id', '=', 'schedule_history_versions.semester_id')
            ->where('schedule_history_versions.action', self::ARCHIVE_ACTION)
            ->whereIn('schedule_history_versions.id', DB::table('schedule_history_versions as versions')
                ->join('semesters as period_records', 'period_records.id', '=', 'versions.semester_id')
                ->selectRaw('MAX(versions.id)')->where('versions.action', self::ARCHIVE_ACTION)
                ->groupBy('versions.semester_id', 'versions.department_id')
                ->groupByRaw('COALESCE(versions.academic_year, period_records.academic_year), COALESCE(versions.semester, period_records.semester)'))
            // A retained class is authoritative even if its instructor has changed or been cleared.
            ->when($missingOnly, fn ($history) => $history->whereNotExists(fn ($query) => $query->selectRaw('1')->from('schedules as retained')
                ->whereColumn('retained.semester_id', 'schedule_history_versions.semester_id')
                ->where(fn ($retained) => $retained->whereColumn('retained.id', 'schedule_history_items.original_schedule_id')
                    ->orWhere(fn ($class) => $class->whereColumn('retained.section_id', 'schedule_history_items.after_snapshot->section_id')
                        ->whereColumn('retained.course_id', 'schedule_history_items.after_snapshot->course_id')
                        ->whereRaw('COALESCE(schedule_history_versions.academic_year, semesters.academic_year) = semesters.academic_year')
                        ->whereRaw('COALESCE(schedule_history_versions.semester, semesters.semester) = semesters.semester')))
                ->whereNull('retained.deleted_at')))
            ->where(fn ($query) => $query
                ->whereIn('schedule_history_items.after_snapshot->faculty_id', $facultyIds)
                ->orWhereIn('schedule_history_items.after_snapshot->faculty_id', array_map('strval', $facultyIds)))
            ->when($courseId !== null, fn ($query) => $query->where(fn ($course) => $course
                ->where('schedule_history_items.after_snapshot->course_id', $courseId)
                ->orWhere('schedule_history_items.after_snapshot->course_id', (string) $courseId)))
            ->get([
                'schedule_history_versions.id as version_id',
                'schedule_history_versions.department_id',
                'semesters.id as semester_id',
                DB::raw('COALESCE(schedule_history_versions.academic_year, semesters.academic_year) AS academic_year'),
                DB::raw('COALESCE(schedule_history_versions.semester, semesters.semester) AS semester'),
                DB::raw('CASE WHEN semesters.deleted_at IS NULL
                    AND COALESCE(schedule_history_versions.academic_year, semesters.academic_year) = semesters.academic_year
                    AND COALESCE(schedule_history_versions.semester, semesters.semester) = semesters.semester
                    THEN semesters.is_active ELSE 0 END AS is_active'),
                'schedule_history_items.after_snapshot',
                'schedule_history_items.snapshot_metadata',
            ]);

        return $items
            ->map(static function ($item): object {
                $snapshot = json_decode((string) $item->after_snapshot, true) ?: [];
                $metadata = json_decode((string) $item->snapshot_metadata, true) ?: [];

                return (object) [
                    'semester_id' => (int) $item->semester_id,
                    'academic_year' => $item->academic_year,
                    'semester' => $item->semester,
                    'is_active' => (bool) $item->is_active,
                    'faculty_id' => (int) ($snapshot['faculty_id'] ?? 0),
                    'course_id' => (int) ($snapshot['course_id'] ?? 0),
                    'section_id' => (int) ($snapshot['section_id'] ?? 0),
                    'course_code' => $metadata['course_code'] ?? null,
                    'course_name' => $metadata['course_name'] ?? null,
                    'units' => (int) ($metadata['units'] ?? 0),
                    'section_name' => $metadata['section_name'] ?? null,
                ];
            })
            ->unique(static fn (object $row): string => "{$row->semester_id}|{$row->academic_year}|{$row->semester}|{$row->faculty_id}|{$row->course_id}|{$row->section_id}")
            ->values();
    }
}
