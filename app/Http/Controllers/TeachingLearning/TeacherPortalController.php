<?php

namespace App\Http\Controllers\TeachingLearning;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Hajiri\NepaliCalendarController;
use App\Models\TeachingLearning\RoutineAttendanceSession;
use App\Models\TeachingLearning\RoutineLesson;
use App\Models\TeachingLearning\RoutineLessonGroup;
use App\Models\TeachingLearning\RoutinePlan;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Teacher app: "My Routine" (this teacher's own weekly classes, published
 * routines only) and "Class Records" (every class attendance they've taken —
 * day by day, by subject, and each student's attendance in a subject).
 */
class TeacherPortalController extends Controller
{
    public const STATUSES = ['present', 'late', 'absent'];
    private const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    public function routine(Request $request)
    {
        $user = $this->teacher($request);
        $today = now()->toDateString();

        $lessons = RoutineLesson::with(['period', 'endPeriod', 'section', 'plan.department', 'groups.offering.subject', 'groups.teachers', 'groups.teacher', 'groups.room'])
            ->whereHas('plan', fn ($q) => $q->where('status', 'published')
                ->whereHas('academicYear', fn ($y) => $y
                    ->where(fn ($w) => $w->whereNull('starts_on')->orWhereDate('starts_on', '<=', $today))
                    ->where(fn ($w) => $w->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))))
            ->whereHas('groups', fn ($g) => $g->where(fn ($q) => $q->where('teacher_id', $user->id)
                ->orWhereHas('teachers', fn ($t) => $t->whereKey($user->id))))
            ->get();

        $shifts = $lessons->pluck('plan.shift')->filter()->unique('id');
        $workingDays = $shifts->flatMap(fn ($s) => $s->working_days ?? [])->unique();
        $days = collect(self::DAYS)->filter(fn ($d) => $workingDays->contains($d))->values()->all();

        $classes = [];
        foreach ($lessons as $lesson) {
            if (! $lesson->period) {
                continue;
            }
            $mine = $lesson->groups->filter(fn (RoutineLessonGroup $g) => (int) $g->teacher_id === (int) $user->id || $g->teachers->contains('id', $user->id));
            $from = $lesson->period;
            $to = $lesson->endPeriod ?: $lesson->period;
            $plan = $lesson->plan;
            $level = $plan?->semester ? 'Sem '.$plan->semester : ($plan?->year_level ? 'Year '.$plan->year_level : null);
            foreach ($mine as $group) {
                $subject = $group->offering?->subject;
                $classes[$lesson->day_of_week][] = [
                    'subject' => $subject?->name ?? 'Class',
                    'code' => $subject?->code,
                    'class' => trim(implode(' · ', array_filter([$plan?->department?->name, $level, $lesson->section ? 'Sec '.$lesson->section->name : null]))),
                    'room' => $group->room?->code ?: $group->room?->name,
                    'group' => $lesson->mode === 'practical_split' ? preg_replace('/^Group\s+/i', '', (string) $group->group_label) : null,
                    'practical' => $lesson->mode === 'practical_split',
                    'elective' => (bool) $group->offering?->is_elective,
                    'from' => $from->starts_at,
                    'to' => $to->ends_at,
                    'periods' => $from->position === $to->position ? 'P'.$from->position : 'P'.$from->position.'–'.$to->position,
                ];
            }
        }
        foreach ($classes as $day => $list) {
            $classes[$day] = collect($list)->unique(fn ($e) => $e['subject'].$e['from'])->sortBy('from')->values()->all();
        }

        return view('teaching_learning.teacher-portal.routine', compact('days', 'classes', 'user'));
    }

    public function records(Request $request)
    {
        $user = $this->teacher($request);
        [$year, $month, $from, $to, $monthNames, $years] = $this->bsMonth($request);

        $sessions = $this->sessionsFor($user)
            ->whereBetween('attendance_date', [$from->toDateString(), $to->toDateString()])
            ->get();
        $rows = $sessions->map(fn ($s) => $this->sessionRow($s, $user))->filter()
            ->sortByDesc(fn ($r) => $r->date->toDateString().' '.$r->starts_at)->values();

        $calendar = new NepaliCalendarController();
        $days = $rows->groupBy(fn ($r) => $r->date->toDateString())->map(function ($list, $date) use ($calendar) {
            $d = Carbon::parse($date);
            $bs = $calendar->ad_2_bs($d->year, $d->month, $d->day);

            return (object) ['date' => $d, 'bs' => is_array($bs) ? sprintf('%04d-%02d-%02d', $bs['year'], $bs['month'], $bs['date']) : $date, 'rows' => $list->sortBy('starts_at')->values()];
        })->values();

        // By subject: this month and the whole academic year so far.
        $allRows = $this->sessionsFor($user)->get()->map(fn ($s) => $this->sessionRow($s, $user))->filter();
        $subjects = $allRows->groupBy('subject_key')->map(function ($list) use ($rows) {
            $first = $list->first();
            $month = $rows->where('subject_key', $first->subject_key);

            return (object) [
                'key' => $first->subject_key, 'offering_id' => $first->offering_id, 'section_id' => $first->section_id,
                'subject' => $first->subject, 'code' => $first->code, 'class' => $first->class,
                'held' => $list->count(), 'month_held' => $month->count(),
                'rate' => $this->rate($list->sum(fn ($r) => $r->counts['present'] + $r->counts['late']), $list->sum('total')),
                'last' => $list->max(fn ($r) => $r->date),
            ];
        })->sortBy('subject')->values();

        $stats = (object) [
            'classes' => $rows->count(),
            'marked' => $rows->sum('total'),
            'rate' => $this->rate($rows->sum(fn ($r) => $r->counts['present'] + $r->counts['late']), $rows->sum('total')),
            'late' => $rows->where('late_submission', true)->count(),
        ];
        $tab = $request->query('tab') === 'subjects' ? 'subjects' : 'daily';

        return view('teaching_learning.teacher-portal.records', compact('days', 'subjects', 'stats', 'year', 'month', 'monthNames', 'years', 'tab'));
    }

    public function show(Request $request, RoutineAttendanceSession $session)
    {
        $user = $this->teacher($request);
        $session->load(['lesson.plan.department', 'lesson.section', 'lesson.period', 'lesson.endPeriod', 'lesson.groups.offering.subject', 'lesson.groups.teachers', 'attendances.student', 'attendances.markedBy:id,name']);
        $row = $this->sessionRow($session, $user);
        abort_unless($row, 403, 'This class is not yours.');
        $students = $session->attendances->sortBy(fn ($a) => sprintf('%010s-%s', $a->student?->roll_number, $a->student?->full_name))->values();

        $calendar = new NepaliCalendarController();
        $bs = $calendar->ad_2_bs($row->date->year, $row->date->month, $row->date->day);
        $bsDate = is_array($bs) ? sprintf('%04d-%02d-%02d', $bs['year'], $bs['month'], $bs['date']) : $row->date->toDateString();

        return view('teaching_learning.teacher-portal.session', compact('session', 'row', 'students', 'bsDate'));
    }

    /** Each student's attendance in one subject (one section) across the academic year. */
    public function subject(Request $request)
    {
        $user = $this->teacher($request);
        $offeringId = $request->integer('offering');
        $sectionId = $request->integer('section');
        $rows = $this->sessionsFor($user)
            ->whereHas('lesson', fn ($l) => $l->where('section_id', $sectionId)->whereHas('groups', fn ($g) => $g->where('subject_offering_id', $offeringId)))
            ->with(['attendances:id,routine_attendance_session_id,student_id,status', 'attendances.student:id,first_name,middle_name,last_name,roll_number'])->get()
            ->map(fn ($s) => ($r = $this->sessionRow($s, $user)) ? tap($r, fn ($r) => $r->session = $s) : null)
            ->filter(fn ($r) => $r && $r->offering_id === $offeringId && $r->section_id === $sectionId)
            ->sortBy(fn ($r) => $r->date->toDateString().' '.$r->starts_at)->values();
        abort_if($rows->isEmpty(), 404, 'No attendance taken for this subject yet.');

        $first = $rows->first();
        $students = $rows->flatMap(fn ($r) => $r->session->attendances)->groupBy('student_id')->map(function ($marks) {
            $student = $marks->first()->student;
            $counts = collect(self::STATUSES)->mapWithKeys(fn ($s) => [$s => $marks->where('status', $s)->count()]);

            return (object) [
                'student' => $student, 'held' => $marks->count(), 'counts' => $counts,
                'rate' => $this->rate($counts['present'] + $counts['late'], $marks->count()),
                'by_session' => $marks->keyBy('routine_attendance_session_id')->map->status,
            ];
        })->sortBy(fn ($s) => sprintf('%010s-%s', $s->student?->roll_number, $s->student?->full_name))->values();
        $threshold = 80;

        return view('teaching_learning.teacher-portal.subject', compact('rows', 'first', 'students', 'threshold'));
    }

    private function teacher(Request $request): User
    {
        $user = $request->user();
        abort_unless($user->isAdmin() || $user->isTeacher() || $user->canAccess([
            'examinations.manage', 'examinations.marks.enter', 'teaching-learning.routine.manage',
        ]), 403);

        return $user;
    }

    /** Attendance sessions of classes this teacher teaches (their own groups only). */
    private function sessionsFor(User $user)
    {
        return RoutineAttendanceSession::query()
            ->with(['lesson.plan.department', 'lesson.section', 'lesson.period', 'lesson.endPeriod', 'lesson.groups.offering.subject', 'lesson.groups.teachers:id'])
            // Counted in the database: loading every student's mark of the year ran out of memory.
            ->withCount(collect(self::STATUSES)->mapWithKeys(fn ($s) => ["attendances as {$s}_count" => fn ($q) => $q->where('status', $s)])->all())
            ->whereHas('lesson.groups', fn ($g) => $g->where(fn ($q) => $q->where('teacher_id', $user->id)
                ->orWhereHas('teachers', fn ($t) => $t->whereKey($user->id))));
    }

    /** One taken class, seen from this teacher; null when it is not theirs. */
    private function sessionRow(RoutineAttendanceSession $session, User $user): ?object
    {
        $lesson = $session->lesson;
        if (! $lesson) {
            return null;
        }
        $mine = $lesson->groups->filter(fn (RoutineLessonGroup $g) => (int) $g->teacher_id === (int) $user->id || $g->teachers->contains('id', $user->id));
        $group = $mine->first();
        if (! $group) {
            return null;
        }
        $subject = $group->offering?->subject;
        $plan = $lesson->plan;
        $counted = array_key_exists('present_count', $session->getAttributes());
        $counts = collect(self::STATUSES)->mapWithKeys(fn ($s) => [$s => $counted ? (int) $session->{$s.'_count'} : $session->attendances->where('status', $s)->count()]);
        $total = $counts->sum();
        $end = $lesson->endPeriod ?: $lesson->period;
        $endsAt = $end?->ends_at ? Carbon::parse($session->attendance_date->toDateString().' '.$end->ends_at)->addMinutes(15) : null;
        $level = $plan?->semester ? 'Sem '.$plan->semester : ($plan?->year_level ? 'Year '.$plan->year_level : null);

        return (object) [
            'id' => $session->id,
            'date' => $session->attendance_date,
            'starts_at' => $lesson->period?->starts_at,
            'ends_at' => $end?->ends_at,
            'subject' => $subject?->name ?? 'Class',
            'code' => $subject?->code,
            'offering_id' => (int) $group->subject_offering_id,
            'section_id' => (int) $lesson->section_id,
            'subject_key' => $group->subject_offering_id.'-'.$lesson->section_id,
            'class' => trim(implode(' · ', array_filter([$plan?->department?->name, $level, $lesson->section ? 'Sec '.$lesson->section->name : null]))),
            'group' => $lesson->mode === 'practical_split' ? $group->group_label : null,
            'practical' => $lesson->mode === 'practical_split',
            'counts' => $counts,
            'total' => $total,
            'rate' => $this->rate($counts['present'] + $counts['late'], $total),
            'submitted_at' => $session->submitted_at,
            'late_submission' => $session->submitted_at && $endsAt && $session->submitted_at->gt($endsAt),
        ];
    }

    private function rate(int $attended, int $counted): ?float
    {
        return $counted > 0 ? round($attended / $counted * 100, 1) : null;
    }

    /** The chosen Nepali month (default: this month) and its AD range. */
    private function bsMonth(Request $request): array
    {
        $calendar = new NepaliCalendarController();
        $today = Carbon::today();
        $todayBs = $calendar->ad_2_bs($today->year, $today->month, $today->day);
        $year = $request->integer('year', (int) $todayBs['year']);
        $month = $request->integer('month', (int) $todayBs['month']);
        if ($year < $calendar->minBsYear() || $year > $calendar->maxBsYear()) $year = (int) $todayBs['year'];
        if ($month < 1 || $month > 12) $month = (int) $todayBs['month'];
        $days = (int) ($calendar->getBSCal($year)[$month] ?? 30);
        $a = $calendar->bs_2_ad($year, $month, 1);
        $b = $calendar->bs_2_ad($year, $month, $days);
        $from = Carbon::createFromDate((int) $a['year'], (int) $a['month'], (int) $a['date'])->startOfDay();
        $to = Carbon::createFromDate((int) $b['year'], (int) $b['month'], (int) $b['date'])->endOfDay();
        $monthNames = [1 => 'Baisakh', 'Jestha', 'Ashadh', 'Shrawan', 'Bhadra', 'Ashwin', 'Kartik', 'Mangsir', 'Poush', 'Magh', 'Falgun', 'Chaitra'];
        $years = range((int) $todayBs['year'], max($calendar->minBsYear(), (int) $todayBs['year'] - 3));

        return [$year, $month, $from, $to, $monthNames, $years];
    }
}
