<?php

namespace App\Services;

use App\Models\Card\Section;
use App\Models\Card\Student;
use App\Models\TeachingLearning\RoutineLesson;
use App\Models\TeachingLearning\RoutinePlan;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A student's weekly class routine, from the PUBLISHED Routine Builder plan of their
 * section and semester / year. In a practical class the student sees only their own
 * lab group (when the roster knows it); in a parallel elective, only the elective
 * they take.
 */
class StudentRoutineService
{
    public const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    /**
     * @return array{days: array, classes: array}
     *   classes: day => [entry with from/to times, …] (for the day list)
     */
    public function build(Student $student): array
    {
        $empty = ['days' => [], 'classes' => []];
        $section = $this->sectionOf($student);
        if (! $section) {
            return $empty;
        }
        $today = now()->toDateString();

        $plans = RoutinePlan::with(['shift.periods', 'academicYear'])
            ->where('status', 'published')
            ->whereHas('sections', fn ($q) => $q->where('sections.id', $section->id))
            ->when($student->semester, fn ($q) => $q->where('semester', $student->semester))
            ->when(! $student->semester && $student->year_level, fn ($q) => $q->where('year_level', $student->year_level))
            ->whereHas('academicYear', fn ($y) => $y
                ->where(fn ($q) => $q->whereNull('starts_on')->orWhereDate('starts_on', '<=', $today))
                ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today)))
            ->get();
        if ($plans->isEmpty()) {
            return $empty;
        }

        $workingDays = $plans->pluck('shift')->filter()->flatMap(fn ($s) => $s->working_days ?? [])->unique();
        $days = collect(self::DAYS)->filter(fn ($d) => $workingDays->contains($d))->values()->all();

        $lessons = RoutineLesson::with(['period', 'endPeriod', 'groups.offering.subject', 'groups.teachers', 'groups.teacher', 'groups.room'])
            ->whereIn('routine_plan_id', $plans->pluck('id'))
            ->where('section_id', $section->id)
            ->get();
        $myGroupIds = DB::table('routine_lesson_group_students')->where('student_id', $student->id)
            ->pluck('routine_lesson_group_id')->map(fn ($id) => (int) $id)->all();

        $classes = [];
        foreach ($lessons as $lesson) {
            if (! $lesson->period) {
                continue;
            }
            $from = $lesson->period;
            $to = $lesson->endPeriod ?: $lesson->period;
            foreach ($this->groupsFor($lesson, $myGroupIds) as $group) {
                $subject = $group->offering?->subject;
                $teachers = $group->teachers->pluck('name')->whenEmpty(fn ($c) => $c->push($group->teacher?->name))->filter()->unique()->values()->all();
                $entry = [
                    'subject' => $subject?->name ?? 'Class',
                    'code' => $subject?->code,
                    'teachers' => $teachers,
                    'room' => $group->room?->code ?: $group->room?->name,
                    'group' => $lesson->mode === 'practical_split' ? preg_replace('/^Group\s+/i', '', (string) $group->group_label) : null,
                    'practical' => $lesson->mode === 'practical_split',
                    'elective' => (bool) $group->offering?->is_elective,
                    'notes' => $lesson->notes,
                ];
                $classes[$lesson->day_of_week][] = $entry + ['from' => $from->starts_at, 'to' => $to->ends_at, 'periods' => $from->position === $to->position ? 'P'.$from->position : 'P'.$from->position.'–'.$to->position];
            }
        }
        foreach ($classes as $day => $list) {
            $classes[$day] = collect($list)->sortBy('from')->values()->all();
        }

        return compact('days', 'classes');
    }

    /** The groups of a lesson this student attends. */
    private function groupsFor(RoutineLesson $lesson, array $myGroupIds): Collection
    {
        $mine = $lesson->groups->filter(fn ($g) => in_array((int) $g->id, $myGroupIds, true))->values();
        if ($lesson->mode === 'elective_parallel') {
            return $mine; // only the elective the student takes
        }
        if ($lesson->mode === 'single') {
            return $lesson->groups->take(1);
        }

        // Practical class: the student's own lab group; if the roster has not placed them yet, show every group.
        return $mine->isNotEmpty() ? $mine : $lesson->groups;
    }

    private function sectionOf(Student $student): ?Section
    {
        if ($student->section_id && ($section = Section::find($student->section_id))) {
            return $section;
        }
        if (blank($student->section)) {
            return null;
        }

        return Section::where('name', $student->section)
            ->when($student->department_id ?? null, fn ($q) => $q->where('department_id', $student->department_id))
            ->first();
    }
}
