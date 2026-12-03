<?php

namespace App\Services;

use App\Models\Designation;

final class DesignationHierarchy
{
    /** Serialize hierarchy changes and faculty assignments before checking the tree. */
    public static function lock(): void
    {
        Designation::withTrashed()->orderBy('id')->lockForUpdate()->get(['id']);
    }

    /** The passed records include their live children and faculty counts. */
    public static function parentProblem(?int $parentId, ?Designation $parent, ?Designation $child = null): ?string
    {
        if ($parentId === null) {
            return null;
        }
        if ($parentId === $child?->id) {
            return 'A designation cannot sit under itself.';
        }
        if ($parent === null || $parent->trashed()) {
            return 'The parent designation no longer exists.';
        }
        if ($parent->parent_id !== null) {
            return "{$parent->name} is itself a sub-designation. Sub-designations go one level deep.";
        }
        if ($child?->children_count > 0) {
            return "{$child->name} has sub-designations of its own, so it cannot become one.";
        }
        if ($parent->faculties_count > 0) {
            return "{$parent->name} is held by {$parent->faculties_count} instructor(s). Clear it from them before adding sub-designations under it.";
        }

        return null;
    }
}
