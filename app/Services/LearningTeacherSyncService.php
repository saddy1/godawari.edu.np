<?php

namespace App\Services;

use App\Models\Learning\LearningClass;
use App\Models\Learning\LearningSubject;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class LearningTeacherSyncService
{
    // A teacher's theory routine assignment (RoutineLessonGroup on a 'single'
    // mode lesson) already records exactly which faculty/section and subject
    // they teach — so Learning class/subject access can be derived straight
    // from the routine instead of needing a separate manual "teacher map"
    // step. This keeps the two in sync every time the teacher opens Learning.
    public function syncFromRoutine(User $teacher): void
    {
        app(LearningClassSyncService::class)->syncFromCardDepartments();

        $assignments = DB::table('routine_lesson_groups as g')
            ->join('routine_lessons as l', 'l.id', '=', 'g.routine_lesson_id')
            ->join('routine_plans as p', 'p.id', '=', 'l.routine_plan_id')
            ->join('departments as d', 'd.id', '=', 'p.department_id')
            ->join('subject_offerings as so', 'so.id', '=', 'g.subject_offering_id')
            ->join('subjects as subj', 'subj.id', '=', 'so.subject_id')
            ->leftJoin('routine_lesson_group_teachers as glt', 'glt.routine_lesson_group_id', '=', 'g.id')
            ->where('l.mode', 'single')
            ->where('p.status', '!=', 'archived')
            ->where(fn ($query) => $query->where('g.teacher_id', $teacher->id)->orWhere('glt.teacher_id', $teacher->id))
            ->select('d.name as department_name', 'subj.name as subject_name', 'subj.code as subject_code')
            ->distinct()
            ->get()
            ->unique(fn ($row) => $row->department_name.'|'.$row->subject_name);

        if ($assignments->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($teacher, $assignments) {
            foreach ($assignments as $row) {
                $class = LearningClass::firstOrCreate(
                    ['name' => $row->department_name],
                    ['is_active' => true, 'sort_order' => 999]
                );
                $subject = LearningSubject::firstOrCreate(
                    ['learning_class_id' => $class->id, 'name' => $row->subject_name],
                    ['code' => $row->subject_code, 'is_active' => true]
                );

                $teacher->assignedLearningClasses()->syncWithoutDetaching([$class->id => ['assigned_by' => null]]);
                $teacher->assignedLearningSubjects()->syncWithoutDetaching([$subject->id => ['assigned_by' => null]]);
            }
        });
    }
}
