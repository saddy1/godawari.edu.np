<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Models\Card\Department as CardDepartment;
use App\Models\Card\Organization as CardOrganization;
use App\Models\Card\Section as CardSection;
use App\Models\Card\Student;
use App\Models\User;
use App\Models\Hajiri\Department as HajiriDepartment;
use App\Models\Hajiri\Designation;
use App\Models\Hajiri\EmploymentType;
use App\Models\Hajiri\WorkAssigned;
use App\Models\TeachingLearning\AcademicYear;
use App\Services\LibraryClearanceService;
use App\Services\MemberAccountService;
use App\Services\SubjectEnrollmentService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

class MemberController extends Controller
{
    // Grouped for the "tick the attributes you want" export picker. Keys are
    // read straight off the Student model (or a getter below for the few that
    // need formatting/lookup), values are the CSV column headers.
    private const EXPORT_ATTRIBUTES = [
        'Identity' => [
            'full_name' => 'Full Name',
            'first_name' => 'First Name',
            'middle_name' => 'Middle Name',
            'last_name' => 'Last Name',
            'member_type' => 'Member Type',
            'gender' => 'Gender',
            'dob' => 'Date of Birth (AD)',
            'dob_bs' => 'Date of Birth (BS)',
            'blood_group' => 'Blood Group',
            'citizenship_no' => 'Citizenship No.',
        ],
        'Academic' => [
            'organization' => 'Organization',
            'stream' => 'Faculty / Department',
            'section' => 'Section',
            'batch' => 'Batch',
            'semester' => 'Semester',
            'year_level' => 'Year Level',
            'roll_number' => 'Roll Number',
            'registration_no' => 'Registration No.',
        ],
        'Contact' => [
            'mobile' => 'Mobile',
            'email' => 'Email',
            'parent_contact' => 'Parent Contact',
            'emergency_contact_name' => 'Emergency Contact Name',
            'emergency_contact_phone' => 'Emergency Contact Phone',
            'guardian_name' => 'Guardian Name',
            'guardian_relation' => 'Guardian Relation',
            'guardian_contact' => 'Guardian Contact',
            'father_name' => "Father's Name",
            'mother_name' => "Mother's Name",
            'grandfather_name' => "Grandfather's Name",
        ],
        'Permanent Address' => [
            'permanent_province' => 'Province',
            'permanent_district' => 'District',
            'permanent_municipality' => 'Municipality',
            'permanent_ward' => 'Ward',
            'permanent_tole' => 'Tole',
        ],
        'Temporary Address' => [
            'temporary_province' => 'Province',
            'temporary_district' => 'District',
            'temporary_municipality' => 'Municipality',
            'temporary_ward' => 'Ward',
            'temporary_tole' => 'Tole',
        ],
        'Employment' => [
            'designation' => 'Designation',
            'employment_type' => 'Employment Type',
            'employee_category' => 'Employee Category',
            'joining_date' => 'Joining Date (AD)',
            'joining_date_bs' => 'Joining Date (BS)',
            'valid_till' => 'Valid Till (AD)',
            'valid_till_bs' => 'Valid Till (BS)',
        ],
        'Bank & IDs' => [
            'bank_name' => 'Bank Name',
            'bank_branch' => 'Bank Branch',
            'bank_account_name' => 'Bank Account Name',
            'bank_account_number' => 'Bank Account Number',
            'pan_number' => 'PAN No.',
            'ssf_number' => 'SSF No.',
            'cit_number' => 'CIT No.',
        ],
        'Other' => [
            'library_id' => 'Library ID',
            'has_library_card' => 'Has Library Card',
            'bus_route' => 'Bus Route',
            'bus_stop' => 'Bus Stop',
            'has_bus_pass' => 'Has Bus Pass',
            'is_active' => 'Active',
        ],
    ];

    public function __construct(private LibraryClearanceService $libraryClearance)
    {
    }

    // Shared by the listing (paginated, with eager loads for the table) and the
    // CSV export (chunked, no eager loads) so filters never drift apart.
    private function filteredMembersQuery(Request $request)
    {
        // The model's global scope already excludes inactive members by default.
        // Explicitly asking for them (or "all") bypasses it for this listing only —
        // every other page that reads Student still never sees them.
        $status = $request->input('status');

        return Student::query()
            ->when($status === 'inactive', fn ($q) => $q->withInactive()->where('is_active', false))
            ->when($status === 'all', fn ($q) => $q->withInactive())
            ->when($request->filled('type'), fn ($q) => $q->where('member_type', $request->type))
            ->when($request->filled('search'), function ($q) use ($request) {
                $search = preg_replace('/\s+/', ' ', trim((string) $request->input('search')));
                $nameTerms = preg_split('/\s+/', $search, -1, PREG_SPLIT_NO_EMPTY);

                $q->where(function ($inner) use ($search, $nameTerms) {
                    $inner->whereRaw(
                        "CONCAT_WS(' ', NULLIF(TRIM(first_name), ''), NULLIF(TRIM(middle_name), ''), NULLIF(TRIM(last_name), '')) LIKE ?",
                        ["%{$search}%"]
                    )
                        ->orWhere(function ($nameQuery) use ($nameTerms) {
                            foreach ($nameTerms as $term) {
                                $nameQuery->where(function ($partQuery) use ($term) {
                                    $partQuery->where('first_name', 'like', "%{$term}%")
                                        ->orWhere('middle_name', 'like', "%{$term}%")
                                        ->orWhere('last_name', 'like', "%{$term}%");
                                });
                            }
                        })
                        ->orWhere('roll_number', 'like', "%{$search}%")
                        ->orWhere('registration_no', 'like', "%{$search}%")
                        ->orWhere('designation', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('mobile', 'like', "%{$search}%")
                        ->orWhereHas('user', fn ($userQuery) => $userQuery->where('email', 'like', "%{$search}%"));
                });
            })
            ->when($request->filled('organization'), fn ($q) => $q->where('organization', $request->organization))
            ->when($request->filled('stream'), fn ($q) => $q->where('stream', $request->stream))
            ->when($request->filled('gender'), fn ($q) => $q->where('gender', $request->gender))
            ->when($request->filled('section'), fn ($q) => $q->where('section', $request->section))
            ->when($request->filled('semester'), fn ($q) => $q->where('semester', $request->integer('semester')))
            ->when($request->filled('year_level'), fn ($q) => $q->where('year_level', $request->integer('year_level')))
            ->when($request->filled('batch'), fn ($q) => $q->where('batch', $request->batch))
            ->when($request->filled('permanent_district'), fn ($q) => $q->where('permanent_district', $request->permanent_district))
            ->when($request->filled('permanent_municipality'), fn ($q) => $q->where('permanent_municipality', $request->permanent_municipality));
    }

    public function exportForm(Request $request)
    {
        return view('hr.members.export', [
            'attributeGroups' => self::EXPORT_ATTRIBUTES,
            'filters' => $request->query(),
            'matchCount' => $this->filteredMembersQuery($request)->count(),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $data = $request->validate([
            'attributes' => ['required', 'array', 'min:1'],
            'attributes.*' => ['string'],
        ], [
            'attributes.required' => 'Tick at least one attribute to export.',
        ]);

        $validKeys = collect(self::EXPORT_ATTRIBUTES)->collapse()->keys();
        $selected = $validKeys->intersect($data['attributes'])->values();

        if ($selected->isEmpty()) {
            return back()->withErrors(['attributes' => 'Tick at least one attribute to export.']);
        }

        $labels = collect(self::EXPORT_ATTRIBUTES)->collapse();
        $query = $this->filteredMembersQuery($request)->orderBy('first_name')->orderBy('last_name');
        $filename = 'students-export-' . now()->format('Ymd-His') . '.csv';

        return response()->streamDownload(function () use ($query, $selected, $labels) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $selected->map(fn ($key) => $labels[$key])->all(), ',', '"', '\\');

            $query->chunk(200, function ($members) use ($out, $selected) {
                foreach ($members as $member) {
                    fputcsv($out, $selected->map(fn ($key) => $this->exportAttributeValue($member, $key))->all(), ',', '"', '\\');
                }
            });

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function exportAttributeValue(Student $member, string $key): string
    {
        $value = match ($key) {
            'full_name' => $member->full_name,
            'has_library_card', 'has_bus_pass', 'is_active' => $member->{$key} ? 'Yes' : 'No',
            'dob', 'joining_date', 'valid_till' => $member->{$key}?->format('Y-m-d'),
            default => $member->{$key},
        };

        return (string) ($value ?? '');
    }

    public function index(Request $request)
    {
        $perPage = (int) $request->input('per_page', 20);
        if (! in_array($perPage, [10, 20, 50, 100], true)) {
            $perPage = 20;
        }

        $academicYear = AcademicYear::orderByDesc('is_active')->latest('starts_on')->latest('id')->first();
        $query = $this->filteredMembersQuery($request)
            ->with([
            'user.roles',
            'academicSection',
            'subjectEnrollments' => fn ($query) => $query
                ->when($academicYear, fn ($query) => $query->where('academic_year', $academicYear->name))
                ->where('assignment_source', 'manual')
                ->whereNotNull('subject_offering_id'),
            'subjectEnrollments.offering',
        ]);

        $members = $query->latest()->paginate($perPage)->withQueryString();
        $this->attachLibraryClearanceStatus($members->getCollection());

        if ($request->ajax()) {
            return response()->json([
                'html' => view('hr.members._table', compact('members'))->render(),
            ]);
        }

        $counts = [
            'all' => Student::count(),
            'student' => Student::where('member_type', 'student')->count(),
            'teacher' => Student::where('member_type', 'teacher')->count(),
            'staff' => Student::where('member_type', 'staff')->count(),
        ];

        // Teacher/staff users created via Hajiri that have no HR (students) record yet
        $typeFilter = $request->input('type');
        $showOrphans = ! $typeFilter || $typeFilter === 'teacher' || $typeFilter === 'staff';
        $orphanUsers = $showOrphans
            ? User::query()
                ->where(function ($q) {
                    $q->whereNotNull('device_id')
                        ->orWhereHas('roles', fn ($r) => $r->whereIn('name', ['teacher', 'staff']));
                })
                ->whereDoesntHave('student')
                ->when($typeFilter, fn ($q) => $q->whereHas('roles', fn ($r) => $r->where('name', $typeFilter)))
                ->when($request->filled('search'), function ($q) use ($request) {
                    $search = $request->input('search');
                    $q->where(function ($inner) use ($search) {
                        $inner->where('name', 'like', "%{$search}%")
                              ->orWhere('email', 'like', "%{$search}%");
                    });
                })
                ->orderBy('name')
                ->get()
            : collect();
        $this->attachLibraryClearanceStatus($orphanUsers, true);

        // Filter options for the UI — same Organization → Department (stream) → Section
        // tree, with each department's semester/year system, as the Add/Edit form uses.
        $formOptions = $this->buildFormOptions();
        $districts = Student::query()->whereNotNull('permanent_district')->where('permanent_district', '!=', '')->distinct()->orderBy('permanent_district')->pluck('permanent_district');
        $municipalities = Student::query()->whereNotNull('permanent_municipality')->where('permanent_municipality', '!=', '')->distinct()->orderBy('permanent_municipality')->pluck('permanent_municipality');
        $batches = Student::query()->where('member_type', 'student')->whereNotNull('batch')->where('batch', '!=', '')->distinct()->orderByDesc('batch')->pluck('batch');

        return view('hr.members.index', compact('members', 'counts', 'orphanUsers', 'formOptions', 'districts', 'municipalities', 'batches'));
    }

    public function create(Request $request)
    {
        $prefillUser = $this->orphanStaffUserFromRequest($request);

        return view('hr.members.form', [
            'member'      => null,
            'prefillUser' => $prefillUser,
            'formOptions' => $this->buildFormOptions(),
            'hajiriOptions' => $this->hajiriOptions(),
        ]);
    }

    public function store(Request $request, SubjectEnrollmentService $subjectEnrollments)
    {
        $prefillUser = $this->orphanStaffUserFromRequest($request);
        $data = $this->validated($request, null, $prefillUser);
        $password = $request->input('password');
        $loginUserId = $request->input('login_user_id');
        $loginEmail = $request->input('login_email');
        $deviceId = $request->input('device_id');
        $hajiriData = $this->hajiriData($request);
        unset($data['login_user_id'], $data['login_email'], $data['password'], $data['password_confirmation'], $data['device_id'], $data['designation_id'], $data['employment_type_id'], $data['work_assigned_id'], $data['hajiri_department_id']);

        // Email and Login Email are the same address — keep them in sync
        // server-side too, in case the client-side mirroring didn't run.
        if (filled($loginEmail)) {
            $data['email'] = $loginEmail;
        }

        if (($data['member_type'] ?? null) === 'student') {
            $data['program'] = $data['stream'] ?? null;
        }

        if ($request->hasFile('photo')) {
            $data['photo'] = $this->storePhoto($request, $data['roll_number']);
        } elseif ($request->filled('photo_capture')) {
            $data['photo'] = $this->storeBase64Photo($request->input('photo_capture'), $data['roll_number']);
        }

        $emailConflictMessage = null;

        DB::transaction(function () use ($data, $password, $loginUserId, $loginEmail, $deviceId, $hajiriData, $prefillUser, $subjectEnrollments, &$emailConflictMessage) {
            $member = Student::create($data);

            if ($prefillUser) {
                $member->forceFill(['user_id' => $prefillUser->id])->save();
            }

            $accountService = app(MemberAccountService::class);
            $user = $accountService->sync($member, $password, $loginUserId, $loginEmail);
            $emailConflictMessage = $accountService->lastEmailConflictMessage;

            $userData = [
                'device_id' => filled($deviceId) ? (string) $deviceId : $user->device_id,
            ];

            if (in_array($member->member_type, ['teacher', 'staff'], true)) {
                $userData = array_merge($hajiriData, $userData);
            }

            $user->forceFill($userData)->save();
            $subjectEnrollments->syncStudent($member);
        });

        if ($emailConflictMessage) {
            return redirect()->route('admin.hr.members.index')->with('warning', 'Member created, but the email could not be used for login: '.$emailConflictMessage);
        }

        return redirect()->route('admin.hr.members.index')->with('success', 'Member created and synced across ERP modules.');
    }

    public function edit(Student $member)
    {
        return view('hr.members.form', [
            'member'      => $member->load('user'),
            'prefillUser' => null,
            'formOptions' => $this->buildFormOptions(),
            'hajiriOptions' => $this->hajiriOptions(),
            'pendingUpdateRequest' => $member->updateRequests()
                ->where('status', 'pending')
                ->latest()
                ->first(),
        ]);
    }

    public function show(Student $member)
    {
        $member->load([
            'user.roles',
            'user.designation',
            'user.employment',
            'user.working_at',
            'user.hajiriDepartment',
            'academicSection',
            'subjectEnrollments' => fn ($query) => $query->whereNotNull('subject_offering_id'),
            'subjectEnrollments.offering.subject',
        ]);
        $academicYear = AcademicYear::orderByDesc('is_active')->latest('starts_on')->latest('id')->first();
        $electiveEnrollments = $member->subjectEnrollments
            ->when($academicYear, fn ($enrollments) => $enrollments->where('academic_year', $academicYear->name))
            ->filter(fn ($enrollment) => $enrollment->offering?->is_elective)
            ->values();

        // A quick at-a-glance performance snapshot for students only — the
        // full attendance year and every exam live on their own tabs; this is
        // just enough for a front-desk answer without clicking through.
        $performanceSnapshot = null;
        if ($member->member_type === 'student') {
            $attendanceSummary = app(\App\Services\StudentAttendanceCalendarService::class)->forAcademicYear($member)['summary'];

            $latestExamId = \App\Models\Examination\ExaminationSymbolNumber::where('student_id', $member->id)->latest('id')->value('examination_id');
            $latestExam = $latestExamId ? \App\Models\Examination\Examination::find($latestExamId) : null;
            $latestResult = null;
            if ($latestExam) {
                $symbolNo = (int) \App\Models\Examination\ExaminationSymbolNumber::where('examination_id', $latestExam->id)->where('student_id', $member->id)->value('symbol_no');
                $latestResult = app(\App\Services\ExamResultService::class)->resultFor($latestExam, $member, $symbolNo);
            }

            $performanceSnapshot = [
                'attendance_rate' => $attendanceSummary['rate'],
                'latest_exam' => $latestExam,
                'latest_result' => $latestResult,
            ];
        }

        return view('hr.members.show', [
            'member' => $member,
            'academicYear' => $academicYear,
            'electiveEnrollments' => $electiveEnrollments,
            'performanceSnapshot' => $performanceSnapshot,
        ]);
    }

    // ── Student 360: so a front-desk admin fielding a guardian's question can
    // see attendance, exam results, and counselling history for one student
    // without hopping between modules. Same attendance format the student
    // sees on their own portal — reuses the same service, not a rebuild.
    public function activityAttendance(Student $member, Request $request)
    {
        abort_unless($member->member_type === 'student', 404);
        $data = app(\App\Services\StudentAttendanceCalendarService::class)->forAcademicYear($member, $request->integer('academic_year_id') ?: null);

        return view('hr.members.activity-attendance', array_merge($data, ['member' => $member]));
    }

    // Unlike the student's own "My Exams" page, nothing here is gated on
    // publish status — an admin answering a guardian's question needs to see
    // marks as they stand, published or not. The publish badge is shown so
    // the admin knows what the student/guardian can currently see themselves.
    public function activityExams(Student $member)
    {
        abort_unless($member->member_type === 'student', 404);
        $departmentId = $member->department_record?->id;

        $symbolNumbers = \App\Models\Examination\ExaminationSymbolNumber::where('student_id', $member->id)->pluck('symbol_no', 'examination_id');
        $examinations = \App\Models\Examination\Examination::with(['academicYear', 'organization'])
            ->whereIn('id', $symbolNumbers->keys())
            ->orderByDesc('starts_on')
            ->get();

        $resultService = app(\App\Services\ExamResultService::class);
        $results = $examinations->map(function ($examination) use ($member, $symbolNumbers, $resultService, $departmentId) {
            $symbolNo = (int) $symbolNumbers->get($examination->id, 0);

            return (object) [
                'examination' => $examination,
                'symbol_no' => $symbolNo,
                'published' => $examination->isPublishedForDepartment($departmentId),
                'result' => $resultService->resultFor($examination, $member, $symbolNo),
            ];
        })->values();

        return view('hr.members.activity-exams', compact('member', 'results'));
    }

    // The session's private `report` column is only ever shown through
    // CounsellingSession::canViewReport() — same gate the Counselling module
    // itself uses, so this page can't leak a report to an admin who
    // shouldn't see it.
    public function activityCounselling(Student $member)
    {
        abort_unless($member->member_type === 'student', 404);
        $sessions = \App\Models\Counselling\CounsellingSession::with(['counsellor', 'requestedBy'])
            ->where('student_id', $member->id)
            ->orderByDesc('scheduled_at')
            ->get();

        return view('hr.members.activity-counselling', [
            'member' => $member,
            'sessions' => $sessions,
            'viewer' => auth()->user(),
        ]);
    }

    public function update(Request $request, Student $member, SubjectEnrollmentService $subjectEnrollments)
    {
        // Converting the record's member_type itself stays locked server-side too
        // (defense in depth — the form disables the radio, but a raw request
        // shouldn't be able to flip it). Faculty/section/roll number are no longer
        // forced back to the old value: students can move class or section here.
        if ($member->member_type === 'student') {
            $request->merge(['member_type' => $member->member_type]);
        }

        $data = $this->validated($request, $member);
        $this->preserveOmittedDateFields($request, $member, $data);
        $password = $request->input('password');
        $loginUserId = $request->input('login_user_id');
        $loginEmail = $request->input('login_email');
        $deviceId = $request->input('device_id');
        $hajiriData = $this->hajiriData($request);
        unset($data['login_user_id'], $data['login_email'], $data['password'], $data['password_confirmation'], $data['device_id'], $data['designation_id'], $data['employment_type_id'], $data['work_assigned_id'], $data['hajiri_department_id']);

        // Email and Login Email are the same address — keep them in sync
        // server-side too, in case the client-side mirroring didn't run.
        if (filled($loginEmail)) {
            $data['email'] = $loginEmail;
        }

        if (($data['member_type'] ?? null) === 'student') {
            $data['program'] = $data['stream'] ?? null;
        }

        if ($request->hasFile('photo')) {
            $this->deletePhoto($member->photo);
            $data['photo'] = $this->storePhoto($request, $data['roll_number']);
        } elseif ($request->filled('photo_capture')) {
            $this->deletePhoto($member->photo);
            $data['photo'] = $this->storeBase64Photo($request->input('photo_capture'), $data['roll_number']);
        }

        $emailConflictMessage = null;

        try {
            DB::transaction(function () use ($member, $data, $password, $loginUserId, $loginEmail, $deviceId, $hajiriData, $subjectEnrollments, &$emailConflictMessage) {
                $member->update($data);
                $accountService = app(MemberAccountService::class);
                $user = $accountService->sync($member, $password, $loginUserId, $loginEmail);
                $emailConflictMessage = $accountService->lastEmailConflictMessage;

                $oldDeviceId = $user->device_id;
                $newDeviceId = filled($deviceId) ? (string) $deviceId : null;
                $userData = ['device_id' => $newDeviceId];

                if (in_array($member->member_type, ['teacher', 'staff'], true)) {
                    $userData = array_merge($hajiriData, $userData);
                }

                $user->forceFill($userData)->save();

                if ($oldDeviceId && $newDeviceId && (string) $oldDeviceId !== (string) $newDeviceId) {
                    DB::table('attendacelogs')
                        ->where('user_id', (int) $oldDeviceId)
                        ->update(['user_id' => (int) $newDeviceId]);
                }

                $subjectEnrollments->syncStudent($member->fresh());
            });
        } catch (\Illuminate\Database\QueryException $e) {
            return back()->withInput()->withErrors([
                'email' => 'The email address is already in use by another account.',
            ]);
        }

        if ($emailConflictMessage) {
            return redirect()->route('admin.hr.members.index')->with('warning', 'Member updated, but the email could not be used for login: '.$emailConflictMessage);
        }

        return redirect()->route('admin.hr.members.index')->with('success', 'Member updated and synced across ERP modules.');
    }

    // Shared by validated() (the main Add/Edit form) and resetPassword() (the
    // quick "reset login" modal) so the uniqueness rule can't drift between
    // the two places that are allowed to set these fields.
    private function loginUserIdUniqueRule(?int $ignoredUserId): \Closure
    {
        return function ($attr, $value, $fail) use ($ignoredUserId) {
            if (blank($value)) return;
            $conflict = User::where('student_code', $value)
                ->when($ignoredUserId, fn ($q) => $q->where('id', '!=', $ignoredUserId))
                ->with('student')
                ->first();
            if ($conflict) {
                $name = $conflict->student?->full_name ?? $conflict->name ?? 'another member';
                $fail("User ID \"{$value}\" is already linked to {$name}. Please choose a different login ID.");
            }
        };
    }

    private function loginEmailUniqueRule(?int $ignoredUserId): \Closure
    {
        return function ($attr, $value, $fail) use ($ignoredUserId) {
            if (blank($value)) return;
            $conflict = User::where('email', $value)
                ->when($ignoredUserId, fn ($q) => $q->where('id', '!=', $ignoredUserId))
                ->with('student')
                ->first();
            if ($conflict) {
                $name = $conflict->student?->full_name ?? $conflict->name ?? 'another member';
                $fail("Login email \"{$value}\" is already used by {$name}. Please choose a different login email.");
            }
        };
    }

    public function resetPassword(Request $request, Student $member)
    {
        $data = $request->validate([
            'password' => ['nullable', 'string', 'min:8', 'confirmed'],
            'login_user_id' => ['nullable', 'string', 'max:100', $this->loginUserIdUniqueRule($member->user_id)],
            'login_email' => ['nullable', 'email', 'max:150', $this->loginEmailUniqueRule($member->user_id)],
        ]);

        if (blank($data['password'] ?? null) && blank($data['login_user_id'] ?? null) && blank($data['login_email'] ?? null)) {
            return back()->with('error', 'Enter a new password, login ID, or login email to update.');
        }

        $user = $member->user;
        if (! $user) {
            return back()->with('error', 'This member does not have a login account yet.');
        }

        if ($user->isSuperAdmin() && ! auth()->user()->isSuperAdmin()) {
            return back()->with('error', 'Cannot reset login credentials for a Super Admin.');
        }

        // Same login_user_id/login_email conflict handling and password hashing
        // as the main Edit form — reused here instead of duplicated so the two
        // places can never drift apart.
        $accountService = app(MemberAccountService::class);
        $accountService->sync($member, $data['password'] ?? null, $data['login_user_id'] ?? null, $data['login_email'] ?? null);

        $changed = array_filter([
            filled($data['password'] ?? null) ? 'password' : null,
            filled($data['login_user_id'] ?? null) ? 'login ID' : null,
            filled($data['login_email'] ?? null) ? 'login email' : null,
        ]);

        $message = $member->full_name . "'s " . implode(' and ', $changed) . ' updated successfully.';
        if ($accountService->lastEmailConflictMessage) {
            $message .= ' ' . $accountService->lastEmailConflictMessage;
        }

        return back()->with('success', $message);
    }

    // Marking a member inactive hides them everywhere the Student model is
    // queried (a global scope on the model does the hiding) — HR search,
    // routine rosters, attendance, subject assignments, dashboards — without
    // deleting anything. Their own profile page stays reachable by direct URL
    // so this can be reversed.
    public function toggleActive(Student $member)
    {
        $member->update(['is_active' => ! $member->is_active]);

        return back()->with('success', $member->is_active
            ? "{$member->full_name} is active again and will reappear in listings, routines and attendance."
            : "{$member->full_name} is now inactive and will no longer appear in listings, routines or attendance.");
    }

    private function preserveOmittedDateFields(Request $request, Student $member, array &$data): void
    {
        foreach (['dob', 'dob_bs', 'valid_till', 'valid_till_bs', 'joining_date', 'joining_date_bs', 'permanent_date', 'permanent_date_bs'] as $field) {
            if (! $request->exists($field) && filled($member->{$field})) {
                $data[$field] = $member->{$field};
            }
        }
    }

    public function destroy(Student $member)
    {
        $clearance = $this->libraryClearanceSummary($member->id, $member->user_id);

        if ($clearance['has_hold']) {
            return back()->with('error', "\"{$member->full_name}\" cannot be deleted until library clearance is complete. {$clearance['message']}");
        }

        DB::transaction(function () use ($member) {
            $linkedUser = $member->user;
            $shouldDeleteLinkedLogin = $linkedUser
                && ! $linkedUser->isSuperAdmin()
                && ! $linkedUser->is(auth()->user());

            $this->deletePhoto($member->photo);
            $member->delete();

            if ($shouldDeleteLinkedLogin) {
                $this->deleteLinkedUserAccount($linkedUser);
            }
        });

        return back()->with('success', 'Member removed from HR master.');
    }

    // Deleting an HR profile removes the whole login account with it — leaving
    // it behind orphans the login row and lets it silently squat on the email,
    // blocking that same email from being reused on the next HR profile.
    private function deleteLinkedUserAccount(User $user): void
    {
        // routine_lesson_groups.teacher_id is a restrict-on-delete FK — it must
        // be cleared (the column is nullable) before the user row can be deleted,
        // same as the co-teacher pivot below.
        DB::table('routine_lesson_groups')
            ->where('teacher_id', $user->id)
            ->update(['teacher_id' => null]);

        DB::table('routine_lesson_group_teachers')
            ->where('teacher_id', $user->id)
            ->delete();

        $user->delete();
    }

    public function destroyOrphanUser(User $user)
    {
        if ($user->student()->exists()) {
            return back()->with('error', "\"{$user->name}\" already has an HR profile. Delete the HR member record instead.");
        }

        if ($user->isSuperAdmin()) {
            return back()->with('error', 'Super admin accounts cannot be deleted here.');
        }

        if ($user->is(auth()->user())) {
            return back()->with('error', 'You cannot delete the account currently being used.');
        }

        $clearance = $this->libraryClearanceSummary(null, $user->id);
        if ($clearance['has_hold']) {
            return back()->with('error', "\"{$user->name}\" cannot be deleted until library clearance is complete. {$clearance['message']}");
        }

        $name = $user->name;
        DB::transaction(fn () => $this->deleteLinkedUserAccount($user));

        return back()->with('success', "User account \"{$name}\" deleted.");
    }

    // ── Bulk edit page: search-and-select members, then update in one go ───
    public function bulkEdit()
    {
        $academicOptions = $this->academicOptionsForBulkEdit();

        $batchOptions = Student::query()
            ->where('member_type', 'student')
            ->whereNotNull('batch')
            ->where('batch', '!=', '')
            ->distinct()
            ->orderBy('batch')
            ->pluck('batch');

        return view('hr.members.bulk-edit', compact('academicOptions', 'batchOptions'));
    }

    // Dedicated "Assign Lab Group" page — same student search as Bulk Edit,
    // but the only action available is assigning the group of the currently
    // filtered section (no organization/class/section re-selection needed).
    public function labGroupAssign()
    {
        $academicOptions = $this->academicOptionsForBulkEdit();

        return view('hr.members.lab-groups', compact('academicOptions'));
    }

    private function academicOptionsForBulkEdit(): array
    {
        return CardOrganization::query()
            ->with('departments.sections')
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (CardOrganization $organization) => [
                $organization->slug => [
                    'label' => $organization->name,
                    'streams' => $organization->departments
                        ->where('is_active', true)
                        ->mapWithKeys(fn ($department) => [
                            $department->name => $department->sections
                                ->where('is_active', true)
                                ->map(fn ($section) => [
                                    'id' => $section->id,
                                    'name' => $section->name,
                                    'group' => $section->group_name,
                                ])
                                ->values()
                                ->all(),
                        ])
                        ->all(),
                ],
            ])
            ->all();
    }

    // Groups are defined per section (Student Settings) — this feeds the
    // dynamic "Set Lab Group" dropdown on the Bulk Edit page.
    public function bulkEditLabGroups(CardSection $section)
    {
        return response()->json([
            'groups' => $section->labGroups()->get(['id', 'name']),
        ]);
    }

    // Filters specific to the Bulk Edit picker's live search box (param names
    // `q`/`type`/... differ from the HR listing's filteredMembersQuery above,
    // which the Bulk Password Reset panel below uses instead).
    private function bulkEditSearchQuery(Request $request)
    {
        $q = trim((string) $request->input('q', ''));
        $type = $request->input('type');
        $organization = $request->input('organization');
        $stream = $request->input('stream');
        $section = $request->input('section');
        $gender = $request->input('gender');
        $batch = $request->input('batch');

        return Student::query()
            ->when($type, fn ($query) => $query->where('member_type', $type))
            ->when($gender, fn ($query) => $query->where('gender', $gender))
            ->when($organization, fn ($query) => $query->where('organization', $organization))
            ->when($stream, fn ($query) => $query->where('stream', $stream))
            ->when($section, fn ($query) => $query->where('section', $section))
            ->when($batch === '__none__', fn ($query) => $query->where(fn ($batchQuery) => $batchQuery->whereNull('batch')->orWhere('batch', '')))
            ->when($batch && $batch !== '__none__', fn ($query) => $query->where('batch', $batch))
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($inner) use ($q) {
                    $inner->where('first_name', 'like', "%{$q}%")
                        ->orWhere('middle_name', 'like', "%{$q}%")
                        ->orWhere('last_name', 'like', "%{$q}%")
                        ->orWhere('roll_number', 'like', "%{$q}%")
                        ->orWhere('email', 'like', "%{$q}%")
                        ->orWhere('mobile', 'like', "%{$q}%");
                });
            });
    }

    private function bulkEditSearchFiltersBlank(Request $request): bool
    {
        return trim((string) $request->input('q', '')) === ''
            && !$request->input('type') && !$request->input('organization')
            && !$request->input('stream') && !$request->input('section')
            && !$request->input('gender') && !$request->input('batch');
    }

    public function bulkEditSearch(Request $request)
    {
        if ($this->bulkEditSearchFiltersBlank($request)) {
            return response()->json(['members' => []]);
        }

        // "Show all" still caps at 2000 — a safety ceiling, not a real-world
        // limit (the largest single filter match today is ~1500 students).
        $limitInput = $request->input('limit', '100');
        $limit = $limitInput === 'all' ? 2000 : max(1, min(2000, (int) $limitInput));

        $members = $this->bulkEditSearchQuery($request)
            ->orderBy('first_name')
            ->limit($limit)
            ->get(['id', 'first_name', 'middle_name', 'last_name', 'roll_number', 'member_type', 'stream', 'section', 'section_id', 'batch', 'gender', 'lab_group_id', 'photo'])
            ->load('labGroup')
            ->map(fn (Student $s) => [
                'id'          => $s->id,
                'name'        => trim("{$s->first_name} {$s->middle_name} {$s->last_name}"),
                'roll_number' => $s->roll_number,
                'member_type' => $s->member_type,
                'stream'      => $s->stream,
                'section'     => $s->section,
                'section_id'  => $s->section_id,
                'batch'       => $s->batch,
                'gender'      => $s->gender,
                'lab_group_id'   => $s->lab_group_id,
                'lab_group_name' => $s->labGroup?->name,
                'photo_url'   => $s->photo_url,
            ]);

        return response()->json(['members' => $members]);
    }

    // At least one real filter must be set — this endpoint is not meant to
    // reset every single login in the system in one call.
    private function passwordResetFiltersBlank(Request $request): bool
    {
        return !$request->filled('search') && !$request->filled('type') && !$request->filled('organization')
            && !$request->filled('stream') && !$request->filled('section') && !$request->filled('gender')
            && !$request->filled('batch') && !$request->filled('semester') && !$request->filled('year_level');
    }

    // Uncapped count for the Bulk Password Reset panel — the search above is
    // intentionally capped to 250 for the interactive picker, but a password
    // reset acts on every matching member, however many that is.
    public function bulkPasswordResetCount(Request $request)
    {
        if ($this->passwordResetFiltersBlank($request)) {
            return response()->json(['count' => 0, 'with_login' => 0, 'missing_login' => 0]);
        }

        $query = $this->filteredMembersQuery($request);
        $total = $query->count();
        $withLogin = (clone $query)->whereNotNull('user_id')->count();
        $creatable = $this->creatableLoginsQuery($request)->count();

        return response()->json([
            'count' => $total,
            'with_login' => $withLogin,
            'missing_login' => $total - $withLogin,
            'creatable' => $creatable,
        ]);
    }

    // Super admin only: every matching member without a login account yet gets
    // one — roll number becomes the login ID (same rule MemberAccountService
    // already uses for a single member), with the given password.
    // Only members that can actually get a login (a roll number or an email
    // to build one from) — kept as its own query so a batch never re-fetches
    // a member it can't process, which would spin forever instead of finishing.
    private function creatableLoginsQuery(Request $request)
    {
        return $this->filteredMembersQuery($request)->whereNull('user_id')
            ->where(fn ($q) => $q->where(fn ($r) => $r->whereNotNull('roll_number')->where('roll_number', '!=', ''))
                ->orWhere(fn ($r) => $r->whereNotNull('email')->where('email', '!=', '')));
    }

    // Called repeatedly by the browser (one batch per call) instead of doing
    // everyone in a single request — bcrypt is deliberately slow, and a few
    // hundred members in one request used to blow past PHP's execution time
    // limit. Hashing the password once per batch (not once per member, as
    // sync() alone would do) is what makes even a 200-member batch fast.
    public function bulkCreateLogins(Request $request, MemberAccountService $accountService)
    {
        $request->validate([
            'password' => ['required', 'string', 'min:8'],
        ]);

        if ($this->passwordResetFiltersBlank($request)) {
            return response()->json(['error' => 'Choose at least one filter (e.g. organization) before creating login accounts.'], 422);
        }

        set_time_limit(120);
        $batchSize = 200;
        $batch = $this->creatableLoginsQuery($request)->limit($batchSize)->get();
        $hashedPassword = Hash::make($request->input('password'));

        $created = 0;
        $emailConflicts = 0;
        foreach ($batch as $member) {
            $accountService->sync($member, preHashedPassword: $hashedPassword);
            $created++;
            if ($accountService->lastEmailConflictMessage) {
                $emailConflicts++;
            }
        }

        $remaining = $this->creatableLoginsQuery($request)->count();

        return response()->json([
            'processed' => $created,
            'email_conflicts' => $emailConflicts,
            'remaining' => $remaining,
            'done' => $remaining === 0,
        ]);
    }

    // Super admin only: reset the login password for every member matching the
    // current filter (not a hand-picked list — the whole point is to cover
    // members beyond the 250-row interactive picker, e.g. a whole school).
    public function bulkPasswordReset(Request $request)
    {
        $request->validate([
            'password' => ['required', 'string', 'min:8'],
        ]);

        if ($this->passwordResetFiltersBlank($request)) {
            return response()->json(['error' => 'Choose at least one filter (e.g. organization) before resetting passwords — this is not meant to reset everyone at once.'], 422);
        }

        set_time_limit(60);
        $userIds = $this->filteredMembersQuery($request)
            ->whereNotNull('user_id')
            ->with('user')
            ->get(['id', 'user_id'])
            ->filter(fn (Student $member) => $member->user && ! $member->user->isSuperAdmin())
            ->pluck('user_id')
            ->unique();

        if ($userIds->isEmpty()) {
            return response()->json(['error' => 'No matching member has a login account to reset.'], 422);
        }

        $count = User::whereIn('id', $userIds)->update(['password' => Hash::make($request->input('password'))]);

        return response()->json(['processed' => $count, 'done' => true]);
    }

    // ── Bulk update gender / class / section / valid till ────────────────────
    public function bulkUpdate(Request $request, SubjectEnrollmentService $subjectEnrollments)
    {
        $request->validate([
            'ids'        => 'required|array|min:1',
            'ids.*'      => 'integer|exists:students,id',
            'gender'     => ['nullable', Rule::in(['Male', 'Female', 'Other'])],
            'batch'      => ['nullable', 'string', 'max:20'],
            'valid_till' => 'nullable|date',
            'section_id'  => 'nullable|integer|exists:sections,id',
            'lab_group_id' => ['nullable', function ($attr, $value, $fail) {
                if ($value !== '__clear__' && ! \App\Models\Card\SectionLabGroup::whereKey($value)->exists()) {
                    $fail('The selected lab group is invalid.');
                }
            }],
        ]);

        $data = array_filter($request->only(['gender', 'batch', 'valid_till']), fn ($value) => filled($value));

        if ($request->filled('lab_group_id')) {
            $data['lab_group_id'] = $request->input('lab_group_id') === '__clear__' ? null : (int) $request->input('lab_group_id');
        }

        if ($request->filled('batch')) {
            $containsNonStudents = Student::whereIn('id', $request->ids)
                ->where('member_type', '!=', 'student')
                ->exists();

            if ($containsNonStudents) {
                return back()->with('error', 'A batch can only be assigned to students. Remove teachers or staff from the selection first.');
            }
        }

        if ($request->filled('section_id')) {
            $containsNonStudents = Student::whereIn('id', $request->ids)
                ->where('member_type', '!=', 'student')
                ->exists();

            if ($containsNonStudents) {
                return back()->with('error', 'A class section can only be assigned to students. Remove teachers or staff from the selection first.');
            }

            $section = CardSection::with('department.organization')->findOrFail($request->integer('section_id'));

            // The target organization/faculty/section picker here is independent of
            // the search filters used to select students, so this assignment is
            // always a deliberate choice — including moving students into a
            // different faculty than they currently belong to.
            $data['organization'] = $section->department->organization->slug;
            $data['stream'] = $section->department->name;
            $data['section'] = $section->name;
            $data['section_id'] = $section->id;
        }

        if (empty($data)) {
            return back()->with('error', 'Choose at least one field to update before applying to the selected members.');
        }

        $count = Student::whereIn('id', $request->ids)->update($data);

        Student::whereIn('id', $request->ids)
            ->where('member_type', 'student')
            ->with('academicSection')
            ->get()
            ->each(fn (Student $student) => $subjectEnrollments->syncStudent($student));

        return back()->with('success', "{$count} member(s) updated.");
    }

    public function bulkDestroy(Request $request)
    {
        $ids = array_values(array_filter(array_map('intval', (array) $request->input('ids', []))));

        if (empty($ids)) {
            return back()->with('error', 'No members selected.');
        }

        $members = Student::with('user.roles')->whereIn('id', $ids)->get();

        // Block deletion if any selected member has pending library clearance.
        $blocked = $members->filter(fn ($member) => $this
            ->libraryClearanceSummary($member->id, $member->user_id)['has_hold']);

        if ($blocked->isNotEmpty()) {
            $names = $blocked->pluck('full_name')->implode(', ');
            return back()->with('error', "Cannot delete the following members because library clearance is pending: {$names}. Return issued books and settle outstanding fines first.");
        }

        $count = 0;

        DB::transaction(function () use ($members, &$count) {
            foreach ($members as $member) {
                $linkedUser = $member->user;
                $shouldDeleteLinkedLogin = $linkedUser
                    && ! $linkedUser->isSuperAdmin()
                    && ! $linkedUser->is(auth()->user());

                $this->deletePhoto($member->photo);
                $member->delete();

                if ($shouldDeleteLinkedLogin) {
                    $this->deleteLinkedUserAccount($linkedUser);
                }
                $count++;
            }
        });

        return back()->with('success', "{$count} member(s) removed from HR master.");
    }

    /**
     * Add one batched library-clearance status to each member on the HR page.
     * A hold applies to issued/lost books or any unpaid fine. Loans may be
     * linked through either the HR member id or its associated user id.
     */
    private function attachLibraryClearanceStatus(Collection $members, bool $usersOnly = false): void
    {
        $this->libraryClearance->attachTo($members, $usersOnly);
    }

    private function libraryClearanceSummary(?int $studentId, ?int $userId): array
    {
        return $this->libraryClearance->summaryFor($studentId, $userId);
    }

    private function validated(Request $request, ?Student $member = null, ?User $prefillUser = null): array
    {
        if ($request->filled('roll_number') && blank($request->input('login_user_id'))) {
            $request->merge(['login_user_id' => $request->input('roll_number')]);
        }

        // Split full_name → first / middle / last before validation
        if ($request->filled('full_name')) {
            $parts = preg_split('/\s+/', trim($request->input('full_name')), 3);
            $request->merge([
                'first_name'  => $parts[0] ?? '',
                'middle_name' => count($parts) === 3 ? $parts[1] : '',
                'last_name'   => count($parts) >= 2 ? end($parts) : ($parts[0] ?? ''),
            ]);
        }

        $memberType = $request->input('member_type');
        $org        = $request->input('organization');
        $stream     = $request->input('stream') ?: null;
        $section    = $request->input('section') ?: null;
        $ignoredUserId = $member?->user_id ?: $prefillUser?->id;
        $academicSystem = $memberType === 'student'
            ? (CardDepartment::query()
                ->where('name', $stream)
                ->whereHas('organization', fn ($query) => $query->where('slug', $org))
                ->value('academic_system') ?? 'none')
            : 'none';

        $data = $request->validate([
            'organization' => ['required', 'string', 'max:100'],
            'member_type' => ['required', Rule::in(['student', 'teacher', 'staff'])],
            'stream' => ['required_if:member_type,student', 'nullable', 'string', 'max:100'],
            'section' => ['nullable', 'string', 'max:50'],

            // Roll number is unique within (org, member_type, stream, section).
            // A student and a teacher can share the same roll number.
            // Null and empty-string are treated the same for stream/section.
            'roll_number' => [
                'required',
                'string',
                'max:100',
                function ($attr, $value, $fail) use ($org, $memberType, $stream, $section, $member) {
                    $conflict = Student::where('roll_number', $value)
                        ->where('organization', $org)
                        ->where('member_type', $memberType)
                        ->where(function ($q) use ($stream) {
                            $stream
                                ? $q->where('stream', $stream)
                                : $q->where(fn ($q2) => $q2->whereNull('stream')->orWhere('stream', ''));
                        })
                        ->where(function ($q) use ($section) {
                            $section
                                ? $q->where('section', $section)
                                : $q->where(fn ($q2) => $q2->whereNull('section')->orWhere('section', ''));
                        })
                        ->when($member, fn ($q) => $q->where('id', '!=', $member->id))
                        ->first();

                    if ($conflict) {
                        $typeLabel = ucfirst($memberType);
                        $fail("{$typeLabel} ID \"{$value}\" is already taken by {$conflict->full_name}. Please use a different ID.");
                    }
                },
            ],

            // Login user ID (student_code) must be globally unique across all users.
            'login_user_id' => ['nullable', 'string', 'max:100', $this->loginUserIdUniqueRule($ignoredUserId)],

            // Login email (teacher/staff sign in with this) must be globally unique across all users.
            'login_email' => ['nullable', 'email', 'max:150', $this->loginEmailUniqueRule($ignoredUserId)],
            'first_name' => ['required', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'guardian_name' => ['nullable', 'string', 'max:150'],
            'guardian_relation' => ['nullable', Rule::in(['father', 'mother', 'grandfather', 'guardian', 'other'])],
            'guardian_contact' => ['nullable', 'string', 'max:30'],
            'father_name' => ['nullable', 'string', 'max:150'],
            'mother_name' => ['nullable', 'string', 'max:150'],
            'grandfather_name' => ['nullable', 'string', 'max:150'],
            'registration_no' => ['nullable', 'string', 'max:100'],
            'dob' => ['nullable', 'date'],
            'dob_bs' => ['nullable', 'regex:/^\d{4}-\d{2}-\d{2}$/'],
            'gender' => ['nullable', 'string', 'max:30'],
            'blood_group' => ['nullable', 'string', 'max:10'],
            'citizenship_no' => ['nullable', 'string', 'max:50'],
            'mobile' => ['nullable', 'string', 'max:20'],
            'parent_contact' => ['nullable', 'string', 'max:30'],
            'emergency_contact_name' => ['nullable', 'string', 'max:150'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email'],
            'photo' => ['nullable', 'image', 'max:2048'],
            'designation' => ['nullable', 'string', 'max:100'],
            'employment_type' => ['nullable', 'string', 'max:100'],
            'employee_category' => ['nullable', Rule::in(['academic', 'administrative'])],
            'joining_date' => ['nullable', 'date'],
            'joining_date_bs' => ['nullable', 'string', 'max:20'],
            'permanent_date' => ['nullable', 'date'],
            'permanent_date_bs' => ['nullable', 'string', 'max:20'],
            'bank_name' => ['nullable', 'string', 'max:150'],
            'bank_branch' => ['nullable', 'string', 'max:150'],
            'bank_account_name' => ['nullable', 'string', 'max:150'],
            'bank_account_number' => ['nullable', 'string', 'max:80'],
            'pan_number' => ['nullable', 'string', 'max:80'],
            'ssf_number' => ['nullable', 'string', 'max:80'],
            'cit_number' => ['nullable', 'string', 'max:80'],
            'valid_till' => ['nullable', 'date'],
            'valid_till_bs' => ['nullable', 'string', 'max:20'],
            'program' => ['nullable', 'string', 'max:100'],
            'batch' => ['nullable', 'string', 'max:20'],
            'semester' => [Rule::requiredIf($academicSystem === 'semester'), 'nullable', 'integer', 'min:1', 'max:8'],
            'year_level' => [Rule::requiredIf($academicSystem === 'year'), 'nullable', 'integer', 'min:1', 'max:6'],
            'zone' => ['nullable', 'string', 'max:50'],
            'district' => ['nullable', 'string', 'max:50'],
            'municipality' => ['nullable', 'string', 'max:100'],
            'permanent_province' => ['nullable', 'string', 'max:100'],
            'permanent_district' => ['nullable', 'string', 'max:100'],
            'permanent_municipality' => ['nullable', 'string', 'max:150'],
            'permanent_ward' => ['nullable', 'string', 'max:20'],
            'permanent_tole' => ['nullable', 'string', 'max:150'],
            'address_en' => ['nullable', 'string', 'max:300'],
            'temporary_province' => ['nullable', 'string', 'max:100'],
            'temporary_district' => ['nullable', 'string', 'max:100'],
            'temporary_municipality' => ['nullable', 'string', 'max:150'],
            'temporary_ward' => ['nullable', 'string', 'max:20'],
            'temporary_tole' => ['nullable', 'string', 'max:150'],
            'bus_route' => ['nullable', 'string', 'max:100'],
            'bus_stop' => ['nullable', 'string', 'max:100'],
            'has_bus_pass' => ['boolean'],
            'library_id' => ['nullable', 'string', 'max:50'],
            'has_library_card' => ['boolean'],
            'password' => [$member ? 'nullable' : 'nullable', 'confirmed', Password::min(8)],
            'device_id' => [
                Rule::requiredIf(in_array($memberType, ['teacher', 'staff'], true)),
                'nullable',
                'integer',
                'min:1',
                function ($attr, $value, $fail) use ($ignoredUserId) {
                    if (blank($value)) return;
                    $conflict = User::where('device_id', (int) $value)
                        ->when($ignoredUserId, fn ($q) => $q->where('id', '!=', $ignoredUserId))
                        ->with('student')
                        ->first();
                    if ($conflict) {
                        $name = $conflict->student?->full_name ?? $conflict->name ?? 'another member';
                        $fail("Device ID {$value} is already assigned to {$name}. Each device can only be linked to one member.");
                    }
                },
            ],
            'designation_id' => $this->optionalForeignIdRules((new Designation())->getTable()),
            'employment_type_id' => $this->optionalForeignIdRules((new EmploymentType())->getTable()),
            'work_assigned_id' => $this->optionalForeignIdRules((new WorkAssigned())->getTable()),
            'hajiri_department_id' => $this->optionalForeignIdRules((new HajiriDepartment())->getTable()),
        ]);

        if ($memberType === 'student') {
            if ($academicSystem === 'semester') {
                $data['year_level'] = null;
            } elseif ($academicSystem === 'year') {
                $data['semester'] = null;
            } else {
                $data['semester'] = null;
                $data['year_level'] = null;
            }

            // The form only ever collects plain-text organization/stream/section —
            // section_id was never resolved from it, so every student relied on a
            // later Bulk Edit pass to get one. Resolving it here (scoped to this
            // organization, so a same-named section in a different department can't
            // match) means every save gets a correct section_id, not just ones that
            // happened to go through Bulk Edit.
            $data['section_id'] = $section
                ? CardSection::where('name', $section)
                    ->whereHas('department', fn ($query) => $query->where('name', $stream)
                        ->whereHas('organization', fn ($query) => $query->where('slug', $org)))
                    ->value('id')
                : null;
        } else {
            $data['semester'] = null;
            $data['year_level'] = null;
        }

        return $data;
    }

    private function orphanStaffUserFromRequest(Request $request): ?User
    {
        if (! $request->filled('prefill_user')) {
            return null;
        }

        return User::with('roles')
            ->where(function ($q) {
                $q->whereNotNull('device_id')
                    ->orWhereHas('roles', fn ($r) => $r->whereIn('name', ['teacher', 'staff']));
            })
            ->whereDoesntHave('student')
            ->find((int) $request->input('prefill_user'));
    }

    // Maps normalised IEMIS/Excel column names to internal field names.
    private array $xlsxColumnMap = [
        'sn'                      => 'roll_number',
        's_n'                     => 'roll_number',
        'roll_number'             => 'roll_number',
        'student_id'              => 'registration_no',
        'registration_no'         => 'registration_no',
        'fullname'                => '_fullname',
        'full_name'               => '_fullname',
        'first_name'              => 'first_name',
        'middle_name'             => 'middle_name',
        'last_name'               => 'last_name',
        'gender'                  => 'gender',
        'father_name'             => 'father_name',
        'mother_name'             => 'mother_name',
        'grandfather_name'        => 'grandfather_name',
        'dob'                     => 'dob_bs',
        'dob_bs'                  => 'dob_bs',
        'permanent_address'       => 'address_en',
        'address_en'              => 'address_en',
        'guardian_name'           => 'guardian_name',
        'guardian_contact_number' => 'guardian_contact',
        'guardian_contact'        => 'guardian_contact',
        'mobile'                  => 'mobile',
        'email'                   => 'email',
        'citizenship_no'          => 'citizenship_no',
        'year'                    => 'batch',
        'batch'                   => 'batch',
        'program'                 => 'program',
        'stream'                  => 'stream',
        'section'                 => 'section',
        'member_type'             => 'member_type',
        'designation'             => 'designation',
        'employment_type'         => 'employment_type',
        'blood_group'             => 'blood_group',
        'parent_contact'          => 'parent_contact',
        'joining_date'            => 'joining_date',
        'permanent_date'          => 'permanent_date',
        'bank_name'               => 'bank_name',
        'bank_branch'             => 'bank_branch',
        'bank_account_name'       => 'bank_account_name',
        'bank_account_number'     => 'bank_account_number',
        'pan_number'              => 'pan_number',
        'device_id'               => 'device_id',
        'password'                => 'password',
        'login_user_id'           => 'login_user_id',
    ];

    public function importForm()
    {
        return view('hr.members.import', [
            'formOptions'   => $this->buildFormOptions(),
            'hajiriOptions' => $this->hajiriOptions(),
        ]);
    }

    // ── CSV Preview ───────────────────────────────────────────────────────
    public function importCsvPreview(Request $request)
    {
        $request->validate([
            'csv_file'           => ['required', 'file', 'mimes:csv,txt', 'max:5120'],
            'organization'       => ['required', 'string', 'max:100'],
            'member_type'        => ['required', Rule::in(['student', 'teacher', 'staff'])],
            'stream'             => [Rule::requiredIf($request->member_type === 'student'), 'nullable', 'string', 'max:100'],
            'section'            => [Rule::requiredIf($request->member_type === 'student'), 'nullable', 'string', 'max:50'],
            'batch'              => [Rule::requiredIf($request->member_type === 'student'), 'nullable', 'string', 'max:20'],
            'semester'           => ['nullable', 'integer', 'min:1', 'max:8'],
            'year_level'         => ['nullable', 'integer', 'min:1', 'max:6'],
            'employee_category'  => ['nullable', Rule::in(['academic', 'administrative'])],
            'designation_id'     => $this->optionalForeignIdRules((new Designation())->getTable()),
            'employment_type_id' => $this->optionalForeignIdRules((new EmploymentType())->getTable()),
            'work_assigned_id'   => $this->optionalForeignIdRules((new WorkAssigned())->getTable()),
            'hajiri_department_id' => $this->optionalForeignIdRules((new HajiriDepartment())->getTable()),
        ]);

        $academicSystem = CardDepartment::query()
            ->whereHas('organization', fn ($query) => $query->where('slug', $request->organization))
            ->where('name', $request->stream)
            ->value('academic_system') ?? 'none';

        if ($request->member_type === 'student' && $academicSystem === 'semester' && ! $request->filled('semester')) {
            return back()->withInput()->withErrors(['semester' => 'Semester is required for this department.']);
        }
        if ($request->member_type === 'student' && $academicSystem === 'year' && ! $request->filled('year_level')) {
            return back()->withInput()->withErrors(['year_level' => 'Study year is required for this department.']);
        }

        $handle  = fopen($request->file('csv_file')->getRealPath(), 'r');
        $headers = array_map(fn ($h) => $this->normalizeSpreadsheetHeader($h), fgetcsv($handle) ?: []);

        $hasFullName = in_array('full_name', $headers, true) || in_array('name', $headers, true);
        $hasSeparateName = in_array('first_name', $headers, true) && in_array('last_name', $headers, true);
        if (! in_array('roll_number', $headers, true) || (! $hasFullName && ! $hasSeparateName)) {
            fclose($handle);
            return back()->withErrors(['csv_file' => 'CSV must include roll_number and either full_name or both first_name and last_name.']);
        }

        $rows   = [];
        $lineNo = 1;
        while (($raw = fgetcsv($handle)) !== false) {
            $lineNo++;
            if (count($raw) !== count($headers)) continue;
            $data = array_combine($headers, array_map('trim', $raw));
            if (empty(array_filter($data))) continue;
            if (blank($data['full_name'] ?? null) && filled($data['name'] ?? null)) {
                $data['full_name'] = $data['name'];
            }
            if (blank($data['mobile'] ?? null)) {
                $data['mobile'] = $data['contact_no'] ?? ($data['contact_number'] ?? ($data['mobile_no'] ?? ''));
            }
            if (filled($data['full_name'] ?? null)) {
                [$data['first_name'], $data['middle_name'], $data['last_name']] = $this->splitImportName($data['full_name']);
            }
            $data['gender'] = $this->normalizeImportGender($data['gender'] ?? '');
            $row = $this->buildImportRow($lineNo, $data, $request->organization, $request->stream, $request->section);
            $rowType = in_array($row['member_type'], ['student', 'teacher', 'staff'], true)
                ? $row['member_type']
                : $request->member_type;
            if ($rowType !== 'student' && blank($row['device_id'])) {
                $row['error'] = trim(($row['error'] ? $row['error'].' • ' : '').'Device ID / Staff ID is required for teachers and staff.');
            } elseif ($rowType !== 'student' && filled($row['device_id']) && ! ctype_digit((string) $row['device_id'])) {
                $row['error'] = trim(($row['error'] ? $row['error'].' • ' : '').'Device ID / Staff ID must contain numbers only.');
            }
            $rows[] = $row;
        }
        fclose($handle);

        if (empty($rows)) {
            return back()->withErrors(['csv_file' => 'No data rows found.']);
        }

        $rollGroups = collect($rows)->groupBy(fn ($row) => strtolower(trim((string) $row['roll_number'])));
        foreach ($rollGroups as $roll => $matchingRows) {
            if ($roll === '' || $matchingRows->count() < 2) continue;
            foreach ($matchingRows as $matchingRow) {
                foreach ($rows as $index => $row) {
                    if ($row['line'] === $matchingRow['line']) {
                        $rows[$index]['error'] = trim(($row['error'] ? $row['error'].' • ' : '')."Duplicate roll number {$matchingRow['roll_number']} in this CSV. Correct the file before importing.");
                        break;
                    }
                }
            }
        }

        $request->merge([
            'import_kind' => 'csv',
            'academic_system' => $academicSystem,
            'employee_category' => $request->member_type === 'student' ? null : $request->employee_category,
        ]);

        return $this->showImportPreview($rows, $request);
    }

    // ── Excel / IEMIS Preview ─────────────────────────────────────────────
    public function importXlsxPreview(Request $request)
    {
        $request->validate([
            'xlsx_file'          => ['required', 'file', 'mimes:xlsx,xls,ods,csv,txt', 'max:10240'],
            'organization'       => ['required', 'string', 'max:100'],
            'member_type'        => ['required', Rule::in(['student', 'teacher', 'staff'])],
            'stream'             => ['required', 'string', 'max:100'],
            'section'            => ['required', 'string', 'max:50'],
            'employee_category'  => ['nullable', Rule::in(['academic', 'administrative'])],
            'designation_id'     => $this->optionalForeignIdRules((new Designation())->getTable()),
            'employment_type_id' => $this->optionalForeignIdRules((new EmploymentType())->getTable()),
            'work_assigned_id'   => $this->optionalForeignIdRules((new WorkAssigned())->getTable()),
            'hajiri_department_id' => $this->optionalForeignIdRules((new HajiriDepartment())->getTable()),
        ]);

        try {
            $spreadsheet = IOFactory::load($request->file('xlsx_file')->getRealPath());
        } catch (\Throwable $e) {
            return back()->withErrors(['xlsx_file' => 'Could not read file: ' . $e->getMessage()]);
        }

        $sheetData = $spreadsheet->getActiveSheet()->toArray(null, true, true, false);
        if (empty($sheetData)) {
            return back()->withErrors(['xlsx_file' => 'The file is empty.']);
        }

        $rawHeaders = array_shift($sheetData);
        $normalized = array_map(function ($h) {
            $h = strtolower(trim((string) $h));
            $h = str_replace([' ', '-'], '_', $h);
            $h = preg_replace('/[^a-z0-9_]/', '_', $h);
            return preg_replace('/_+/', '_', trim($h, '_'));
        }, $rawHeaders);

        // Build column index → internal field name map
        $fieldMap     = [];
        $hasRollCol   = false;
        foreach ($normalized as $i => $h) {
            $field = $this->xlsxColumnMap[$h] ?? null;
            $fieldMap[$i] = $field;
            if ($field === 'roll_number') $hasRollCol = true;
        }

        $rows     = [];
        $lineNo   = 1;
        $autoRoll = 0;

        foreach ($sheetData as $rawRow) {
            $lineNo++;
            if (empty(array_filter(array_map('strval', $rawRow)))) continue;

            $data = [];
            foreach ($rawRow as $i => $val) {
                $field = $fieldMap[$i] ?? null;
                if (!$field) continue;
                $val = trim((string) $val);

                if ($field === '_fullname') {
                    $parts = preg_split('/\s+/', $val, 3);
                    $data['first_name']  = ucfirst(strtolower($parts[0] ?? ''));
                    $data['last_name']   = ucfirst(strtolower(end($parts)));
                    $data['middle_name'] = count($parts) === 3 ? ucwords(strtolower($parts[1])) : '';
                } else {
                    $data[$field] = $val;
                }
            }

            if (!$hasRollCol || empty($data['roll_number'])) {
                $autoRoll++;
                $data['roll_number'] = (string) $autoRoll;
            }

            $rows[] = $this->buildImportRow($lineNo, $data, $request->organization, $request->stream, $request->section);
        }

        if (empty($rows)) {
            return back()->withErrors(['xlsx_file' => 'No data rows found in the file.']);
        }

        return $this->showImportPreview($rows, $request);
    }

    // ── School Class List Preview ─────────────────────────────────────────
    // Supports class exports that contain school details above the headings.
    // In this format "Admission No" is the HR/Card roll_number.
    public function importClassListPreview(Request $request)
    {
        $request->validate([
            'class_list_file' => ['required', 'file', 'mimes:xlsx,xls,ods,csv,txt', 'max:10240'],
            'organization'    => ['required', 'string', 'max:100'],
            'stream'          => ['required', 'string', 'max:100'],
            'section'         => ['required', 'string', 'max:50'],
        ]);

        try {
            $spreadsheet = IOFactory::load($request->file('class_list_file')->getRealPath());
            $sheetData = $spreadsheet->getActiveSheet()->toArray(null, true, true, false);
        } catch (\Throwable $e) {
            return back()->withInput()->withErrors([
                'class_list_file' => 'Could not read the class-list file: '.$e->getMessage(),
            ]);
        }

        if (empty($sheetData)) {
            return back()->withInput()->withErrors(['class_list_file' => 'The class-list file is empty.']);
        }

        $headerIndex = null;
        $normalizedHeaders = [];

        // Search rather than assuming row 1. School exports commonly put their
        // name, address, PAN and contact details before the actual table.
        foreach (array_slice($sheetData, 0, 50, true) as $index => $candidate) {
            $headers = array_map(fn ($value) => $this->normalizeSpreadsheetHeader($value), $candidate);
            if (in_array('name', $headers, true)
                && (in_array('admission_no', $headers, true) || in_array('admission_number', $headers, true))) {
                $headerIndex = $index;
                $normalizedHeaders = $headers;
                break;
            }
        }

        if ($headerIndex === null) {
            return back()->withInput()->withErrors([
                'class_list_file' => 'Could not find the heading row. The sheet must contain “Name” and “Admission No” columns (headings may appear after school-information rows).',
            ]);
        }

        $columnAliases = [
            'sn'               => '_serial',
            's_n'              => '_serial',
            'serial_no'        => '_serial',
            'name'             => '_fullname',
            'student_name'     => '_fullname',
            'full_name'        => '_fullname',
            'admission_no'     => 'roll_number',
            'admission_number' => 'roll_number',
            'roll_no'          => '_source_roll',
            'roll_number'      => '_source_roll',
            'date_of_birth_bs' => 'dob_bs',
            'birth_date_bs'    => 'dob_bs',
            'dob_bs'           => 'dob_bs',
            'date_of_birth_ad' => 'dob',
            'birth_date_ad'    => 'dob',
            'dob_ad'           => 'dob',
            'gender'           => 'gender',
            'sex'              => 'gender',
            'house'            => '_house',
            'fee_category'     => '_fee_category',
            'student_category' => '_student_category',
            'contact_no'       => 'mobile',
            'contact_number'   => 'mobile',
            'mobile'           => 'mobile',
            'mobile_no'        => 'mobile',
        ];

        $fieldMap = [];
        foreach ($normalizedHeaders as $column => $heading) {
            $fieldMap[$column] = $columnAliases[$heading] ?? null;
        }

        $rows = [];
        $seenAdmissions = [];
        $generatedLoginIds = [];
        foreach (array_slice($sheetData, $headerIndex + 1, null, true) as $rowIndex => $rawRow) {
            if (empty(array_filter($rawRow, fn ($value) => trim((string) $value) !== ''))) {
                continue;
            }

            $data = [];
            foreach ($rawRow as $column => $value) {
                $field = $fieldMap[$column] ?? null;
                if ($field) {
                    $data[$field] = trim((string) $value);
                }
            }

            // Ignore footer/summary rows that have neither a name nor admission number.
            if (blank($data['_fullname'] ?? null) && blank($data['roll_number'] ?? null)) {
                continue;
            }

            [$firstName, $middleName, $lastName] = $this->splitImportName($data['_fullname'] ?? '');
            $data['first_name'] = $firstName;
            $data['middle_name'] = $middleName;
            $data['last_name'] = $lastName;
            $data['gender'] = $this->normalizeImportGender($data['gender'] ?? '');
            do {
                $data['login_user_id'] = $this->generateLoginIdCandidate($request->organization);
            } while (isset($generatedLoginIds[$data['login_user_id']]));
            $generatedLoginIds[$data['login_user_id']] = true;

            $sourceDob = trim($data['dob'] ?? '');
            $sourceDobBs = trim($data['dob_bs'] ?? '');
            $normalizedDob = $this->normalizeDate($sourceDob);
            $normalizedDobBs = $this->normalizeBsDate($sourceDobBs);
            $data['dob'] = $normalizedDob ?? '';
            $data['dob_bs'] = $normalizedDobBs ?? '';

            $lineNumber = $rowIndex + 1;
            $row = $this->buildImportRow(
                $lineNumber,
                $data,
                $request->organization,
                $request->stream,
                $request->section,
                false
            );

            $problems = $row['error'] ? [$row['error']] : [];
            $admissionNo = trim($row['roll_number']);

            if ($sourceDob !== '' && $normalizedDob === null) {
                $problems[] = "Invalid DOB (AD) “{$sourceDob}”; use YYYY-MM-DD";
            }
            if ($sourceDobBs !== '' && $normalizedDobBs === null) {
                $problems[] = "Invalid DOB (BS) “{$sourceDobBs}”; use YYYY-MM-DD";
            }
            if ($admissionNo !== '' && isset($seenAdmissions[strtolower($admissionNo)])) {
                $problems[] = "Duplicate Admission No; first appears on row {$seenAdmissions[strtolower($admissionNo)]}";
            } elseif ($admissionNo !== '') {
                $seenAdmissions[strtolower($admissionNo)] = $lineNumber;
            }

            $row['source_roll_number'] = $data['_source_roll'] ?? '';
            $row['house'] = $data['_house'] ?? '';
            $row['fee_category'] = $data['_fee_category'] ?? '';
            $row['student_category'] = $data['_student_category'] ?? '';
            $row['error'] = $problems ? implode(' • ', array_unique($problems)) : null;
            $rows[] = $row;
        }

        if (empty($rows)) {
            return back()->withInput()->withErrors([
                'class_list_file' => 'The headings were found, but no student rows were found below them.',
            ]);
        }

        // Two batched lookups replace three database queries for every row.
        $admissionNumbers = collect($rows)->pluck('roll_number')->filter()->unique()->values();
        $loginIds = collect($rows)->pluck('login_user_id')->filter()->unique()->values();
        $existingAdmissions = Student::query()
            ->where('organization', $request->organization)
            ->where('member_type', 'student')
            ->where('stream', $request->stream)
            ->where('section', $request->section)
            ->whereIn('roll_number', $admissionNumbers)
            ->pluck('roll_number')
            ->mapWithKeys(fn ($roll) => [strtolower((string) $roll) => true]);
        $existingLoginIds = User::query()
            ->whereIn('student_code', $loginIds)
            ->pluck('student_code')
            ->mapWithKeys(fn ($loginId) => [strtolower((string) $loginId) => true]);

        foreach ($rows as &$row) {
            $problems = $row['error'] ? explode(' • ', $row['error']) : [];
            if (isset($existingAdmissions[strtolower((string) $row['roll_number'])])) {
                $problems[] = "Admission No {$row['roll_number']} already exists in the selected class and section";
            }
            if (isset($existingLoginIds[strtolower((string) $row['login_user_id'])])) {
                $problems[] = "Generated Login ID {$row['login_user_id']} already exists; preview the file again";
            }
            $row['error'] = $problems ? implode(' • ', array_unique($problems)) : null;
        }
        unset($row);

        $request->merge([
            'member_type' => 'student',
            'employee_category' => null,
            'designation_id' => null,
            'employment_type_id' => null,
            'work_assigned_id' => null,
            'hajiri_department_id' => null,
            'import_kind' => 'class_list',
        ]);

        return $this->showImportPreview($rows, $request);
    }

    // ── Confirm Import (shared by CSV and Excel) ──────────────────────────
    public function confirmImport(Request $request)
    {
        $rows    = session('hr_import_rows', []);
        $context = session('hr_import_context');

        if (!$rows || !$context) {
            return redirect()->route('admin.hr.members.import')
                ->withErrors(['error' => 'Session expired. Please re-upload.']);
        }

        $valid   = array_filter($rows, fn($r) => !$r['error']);
        $created = 0;

        if (($context['import_kind'] ?? null) === 'class_list') {
            $created = $this->confirmClassListImport($valid, $context);
            session()->forget(['hr_import_rows', 'hr_import_context']);

            return redirect()->route('admin.hr.members.index')
                ->with('success', "{$created} students imported and synced.");
        }

        DB::transaction(function () use ($valid, $context, &$created) {
            foreach ($valid as $row) {
                $rowOrg     = $row['organization']  ?? $context['organization'];
                $rowStream  = ($row['stream']  ?? '') ?: $context['stream'];
                $rowSection = ($row['section'] ?? '') ?: $context['section'];

                $loginUserId = trim($row['login_user_id'] ?? '')
                    ?: $this->generateLoginId($rowOrg, $rowStream, $rowSection, $row['roll_number']);

                if (Student::where('roll_number', $row['roll_number'])
                        ->where('organization', $rowOrg)
                        ->when($rowStream,  fn ($q) => $q->where('stream',  $rowStream))
                        ->when($rowSection, fn ($q) => $q->where('section', $rowSection))
                        ->exists()
                    || User::where('student_code', $loginUserId)->exists()) {
                    continue;
                }

                $memberType = in_array($row['member_type'] ?? '', ['student', 'teacher', 'staff'], true)
                    ? $row['member_type']
                    : $context['member_type'];

                $dobAd = $row['dob'] ?: ($row['dob_bs'] ? $this->bsToAdDate($row['dob_bs']) : null);

                $member = Student::create([
                    'organization'        => $row['organization'] ?? $context['organization'],
                    'member_type'         => $memberType,
                    'stream'              => ($row['stream'] ?? '') ?: $context['stream'],
                    'section'             => ($row['section'] ?? '') ?: $context['section'],
                    'roll_number'         => $row['roll_number'],
                    'registration_no'     => $row['registration_no']     ?: null,
                    'first_name'          => $row['first_name'],
                    'middle_name'         => $row['middle_name']          ?: null,
                    'last_name'           => $row['last_name'],
                    'gender'              => $row['gender']               ?: null,
                    'dob'                 => $dobAd,
                    'dob_bs'              => $row['dob_bs']               ?: null,
                    'mobile'              => $row['mobile']               ?: null,
                    'email'               => $row['email']                ?: null,
                    'father_name'         => $row['father_name']          ?: null,
                    'mother_name'         => $row['mother_name']          ?: null,
                    'grandfather_name'    => $row['grandfather_name']     ?: null,
                    'guardian_name'       => $row['guardian_name']        ?: null,
                    'guardian_contact'    => $row['guardian_contact']     ?: null,
                    'parent_contact'      => $row['parent_contact']       ?: null,
                    'address_en'          => $row['address_en']           ?: null,
                    'citizenship_no'      => $row['citizenship_no']       ?: null,
                    'blood_group'         => $row['blood_group']          ?: null,
                    'designation'         => $row['designation']          ?: null,
                    'employment_type'     => $row['employment_type']      ?: null,
                    'employee_category'   => $context['employee_category'] ?: null,
                    'joining_date'        => blank($row['joining_date'] ?? null) ? null : $row['joining_date'],
                    'permanent_date'      => blank($row['permanent_date'] ?? null) ? null : $row['permanent_date'],
                    'bank_name'           => $row['bank_name']            ?: null,
                    'bank_branch'         => $row['bank_branch']          ?: null,
                    'bank_account_name'   => $row['bank_account_name']   ?: null,
                    'bank_account_number' => $row['bank_account_number'] ?: null,
                    'pan_number'          => $row['pan_number']           ?: null,
                    'program'             => $memberType === 'student'
                        ? (($row['stream'] ?? '') ?: $context['stream'])
                        : ($row['program'] ?? null),
                    'batch'               => $memberType === 'student' ? (($row['batch'] ?? '') ?: ($context['batch'] ?? null)) : null,
                    'semester'            => $memberType === 'student' && ($context['academic_system'] ?? 'none') === 'semester'
                        ? (($row['semester'] ?? '') ?: ($context['semester'] ?? null))
                        : null,
                    'year_level'          => $memberType === 'student' && ($context['academic_system'] ?? 'none') === 'year'
                        ? (($row['year_level'] ?? '') ?: ($context['year_level'] ?? null))
                        : null,
                    'has_bus_pass'        => false,
                    'has_library_card'    => false,
                ]);

                $user = app(MemberAccountService::class)->sync($member, $row['password'] ?: null, $loginUserId);

                $importedUserData = [
                    'device_id' => $row['device_id'] ?: null,
                ];

                if (in_array($memberType, ['teacher', 'staff'], true)) {
                    $importedUserData = array_merge($importedUserData, [
                        'designation_id'       => $context['designation_id']   ?: null,
                        'employment_type_id'   => $context['employment_type_id'] ?: null,
                        'work_assigned_id'     => $context['work_assigned_id'] ?: null,
                        'hajiri_department_id' => $context['hajiri_department_id'] ?: null,
                    ]);
                }

                $user->forceFill($importedUserData)->save();

                $created++;
            }
        });

        session()->forget(['hr_import_rows', 'hr_import_context']);

        return redirect()->route('admin.hr.members.index')
            ->with('success', "{$created} members imported and synced.");
    }

    /**
     * Fast path for class-list uploads.
     *
     * It performs duplicate checks, user creation, student creation and role
     * assignment in batches instead of invoking the account synchronizer (and
     * its many database queries) once for every student.
     */
    private function confirmClassListImport(array $rows, array $context): int
    {
        if (empty($rows)) {
            return 0;
        }

        @set_time_limit(300);

        $organizationSlug = (string) $context['organization'];
        $stream = (string) $context['stream'];
        $section = (string) $context['section'];
        $rollNumbers = collect($rows)->pluck('roll_number')->filter()->unique()->values();
        $loginIds = collect($rows)->pluck('login_user_id')->filter()->unique()->values();

        $existingRolls = Student::query()
            ->where('organization', $organizationSlug)
            ->where('member_type', 'student')
            ->where('stream', $stream)
            ->where('section', $section)
            ->whereIn('roll_number', $rollNumbers)
            ->pluck('roll_number')
            ->mapWithKeys(fn ($roll) => [strtolower((string) $roll) => true]);
        $existingLogins = User::query()
            ->whereIn('student_code', $loginIds)
            ->pluck('student_code')
            ->mapWithKeys(fn ($loginId) => [strtolower((string) $loginId) => true]);

        $rows = array_values(array_filter($rows, fn ($row) => ! isset(
            $existingRolls[strtolower((string) $row['roll_number'])]
        ) && ! isset(
            $existingLogins[strtolower((string) $row['login_user_id'])]
        )));

        if (empty($rows)) {
            return 0;
        }

        $organization = CardOrganization::query()->where('slug', $organizationSlug)->first();
        $department = $organization
            ? CardDepartment::query()
                ->where('organization_id', $organization->id)
                ->where('name', $stream)
                ->first()
            : null;
        $studentRole = Role::findOrCreate('student', 'web');
        $now = now();
        // Imported accounts remain unusable until a real password is generated.
        // Reusing one discarded random hash avoids one expensive bcrypt call per row.
        $provisionedPasswordHash = Hash::make(Str::random(64));

        DB::transaction(function () use (
            $rows,
            $organizationSlug,
            $stream,
            $section,
            $organization,
            $department,
            $studentRole,
            $now,
            $provisionedPasswordHash
        ) {
            $userRows = [];
            foreach ($rows as $row) {
                $loginId = (string) $row['login_user_id'];
                $userRows[] = [
                    'name' => trim("{$row['first_name']} {$row['middle_name']} {$row['last_name']}"),
                    'email' => strtolower($loginId).'@student.local',
                    'password' => $provisionedPasswordHash,
                    'student_code' => $loginId,
                    'class_grade' => $stream,
                    'section' => $section,
                    'organization_id' => $organization?->id,
                    'department_id' => $department?->id,
                    'phone' => $row['mobile'] ?: null,
                    'is_active' => true,
                    'status' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($userRows, 200) as $chunk) {
                DB::table('users')->insert($chunk);
            }

            $usersByLogin = User::query()
                ->whereIn('student_code', collect($rows)->pluck('login_user_id'))
                ->get(['id', 'student_code'])
                ->keyBy('student_code');

            $studentRows = [];
            $roleRows = [];
            foreach ($rows as $row) {
                $user = $usersByLogin->get($row['login_user_id']);
                if (! $user) {
                    continue;
                }

                $dobAd = $row['dob'] ?: ($row['dob_bs'] ? $this->bsToAdDate($row['dob_bs']) : null);
                $studentRows[] = [
                    'user_id' => $user->id,
                    'organization' => $organizationSlug,
                    'member_type' => 'student',
                    'stream' => $stream,
                    'section' => $section,
                    'program' => $stream,
                    'roll_number' => $row['roll_number'],
                    'registration_no' => $row['registration_no'] ?: null,
                    'first_name' => $row['first_name'],
                    'middle_name' => $row['middle_name'] ?: null,
                    'last_name' => $row['last_name'],
                    'gender' => $row['gender'] ?: null,
                    'dob' => $dobAd,
                    'dob_bs' => $row['dob_bs'] ?: null,
                    'mobile' => $row['mobile'] ?: null,
                    'email' => $row['email'] ?: null,
                    'father_name' => $row['father_name'] ?: null,
                    'mother_name' => $row['mother_name'] ?: null,
                    'grandfather_name' => $row['grandfather_name'] ?: null,
                    'guardian_name' => $row['guardian_name'] ?: null,
                    'guardian_contact' => $row['guardian_contact'] ?: null,
                    'parent_contact' => $row['parent_contact'] ?: null,
                    'address_en' => $row['address_en'] ?: null,
                    'citizenship_no' => $row['citizenship_no'] ?: null,
                    'blood_group' => $row['blood_group'] ?: null,
                    'has_bus_pass' => false,
                    'has_library_card' => false,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $roleRows[] = [
                    'role_id' => $studentRole->id,
                    'model_type' => User::class,
                    'model_id' => $user->id,
                ];
            }

            foreach (array_chunk($studentRows, 200) as $chunk) {
                DB::table('students')->insert($chunk);
            }
            foreach (array_chunk($roleRows, 500) as $chunk) {
                DB::table('model_has_roles')->insertOrIgnore($chunk);
            }
        });

        return count($rows);
    }

    // ── Photo ZIP Preview ─────────────────────────────────────────────────
    public function importPhotosPreview(Request $request)
    {
        $request->validate([
            'zip_file'     => ['required', 'file', 'mimes:zip', 'max:102400'],
            'organization' => ['required', 'string', 'max:100'],
            'stream'       => ['nullable', 'string', 'max:100'],
            'section'      => ['nullable', 'string', 'max:50'],
        ]);

        $org     = $request->organization;
        $stream  = $request->stream ?: null;
        $section = $request->section ?: null;

        $students = Student::where('organization', $org)
            ->when($stream,  fn($q) => $q->where('stream', $stream))
            ->when($section, fn($q) => $q->where('section', $section))
            ->get()->keyBy('roll_number');

        if ($students->isEmpty()) {
            return back()->withErrors(['zip_file' => 'No members found for the selected filters.']);
        }

        $uuid    = Str::uuid()->toString();
        $tempDir = public_path("temp_photos/{$uuid}");
        if (!is_dir($tempDir)) mkdir($tempDir, 0755, true);

        $zip     = new ZipArchive();
        if ($zip->open($request->file('zip_file')->getRealPath()) !== true) {
            return back()->withErrors(['zip_file' => 'Could not open ZIP file.']);
        }

        $imageExts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
        $photoRows = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (str_ends_with($name, '/') || str_starts_with(basename($name), '.')) continue;
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (!in_array($ext, $imageExts)) continue;

            $roll = pathinfo(basename($name), PATHINFO_FILENAME);
            file_put_contents("{$tempDir}/{$roll}.{$ext}", $zip->getFromIndex($i));

            $student     = $students->get($roll);
            $photoRows[] = [
                'roll'          => $roll,
                'filename'      => basename($name),
                'ext'           => $ext,
                'temp_url'      => asset("temp_photos/{$uuid}/{$roll}.{$ext}"),
                'student_id'    => $student?->id,
                'student_name'  => $student?->full_name,
                'current_photo' => $student?->photo_url,
                'has_photo'     => $student && !empty($student->photo),
                'action'        => $student ? ($student->photo ? 'replace' : 'add') : 'no_match',
            ];
        }
        $zip->close();

        usort($photoRows, fn($a, $b) => strcmp(
            ['add' => 0, 'replace' => 1, 'no_match' => 2][$a['action']],
            ['add' => 0, 'replace' => 1, 'no_match' => 2][$b['action']]
        ));

        $photoContext = compact('org', 'stream', 'section', 'uuid');
        session(['hr_photo_rows' => $photoRows, 'hr_photo_context' => $photoContext]);

        return view('hr.members.import', [
            'photoRows'     => $photoRows,
            'photoContext'  => $photoContext,
            'formOptions'   => $this->buildFormOptions(),
            'hajiriOptions' => $this->hajiriOptions(),
        ]);
    }

    // ── Photo ZIP Confirm ─────────────────────────────────────────────────
    public function importPhotosConfirm(Request $request)
    {
        $photoRows    = session('hr_photo_rows', []);
        $photoContext = session('hr_photo_context');

        if (!$photoRows || !$photoContext) {
            return redirect()->route('admin.hr.members.import')
                ->withErrors(['error' => 'Session expired. Please re-upload the ZIP.']);
        }

        $uuid    = $photoContext['uuid'];
        $tempDir = public_path("temp_photos/{$uuid}");
        $destDir = public_path('photos');
        if (!is_dir($destDir)) mkdir($destDir, 0755, true);

        $skip     = array_flip($request->input('skip', []));
        $added    = 0;
        $replaced = 0;

        foreach ($photoRows as $row) {
            if ($row['action'] === 'no_match') continue;
            if (isset($skip[$row['roll']])) continue;

            $tempFile = "{$tempDir}/{$row['roll']}.{$row['ext']}";
            if (!file_exists($tempFile)) continue;

            $destFile = "{$destDir}/{$row['roll']}.{$row['ext']}";
            copy($tempFile, $destFile);
            Student::where('id', $row['student_id'])->update(['photo' => "photos/{$row['roll']}.{$row['ext']}"]);
            $row['action'] === 'replace' ? $replaced++ : $added++;
        }

        if (is_dir($tempDir)) File::deleteDirectory($tempDir);
        session()->forget(['hr_photo_rows', 'hr_photo_context']);

        return redirect()->route('admin.hr.members.index')
            ->with('success', "{$added} photo(s) added, {$replaced} replaced.");
    }

    // ── Shared helpers ────────────────────────────────────────────────────
    private function buildImportRow(int $lineNo, array $data, string $defaultOrg, ?string $defaultStream, ?string $defaultSection): array
    {
        $dob    = $this->normalizeDate($data['dob'] ?? '');
        $dobBs  = $data['dob_bs'] ?? '';
        $mobile = ($data['mobile'] ?? '') ?: ($data['guardian_contact'] ?? '');

        $rollNumber = $data['roll_number'] ?? '';

        $effectiveStream  = ($data['stream']  ?? '') ?: ($defaultStream  ?? '');
        $effectiveSection = ($data['section'] ?? '') ?: ($defaultSection ?? '');

        $loginUserId = trim($data['login_user_id'] ?? '')
            ?: $this->generateLoginId($defaultOrg, $effectiveStream, $effectiveSection, $rollNumber);

        $rollExists = $rollNumber && Student::where('roll_number', $rollNumber)
            ->where('organization', $defaultOrg)
            ->when($effectiveStream,  fn ($q) => $q->where('stream',  $effectiveStream))
            ->when($effectiveSection, fn ($q) => $q->where('section', $effectiveSection))
            ->exists();
        $loginExists = $loginUserId && User::where('student_code', $loginUserId)->exists();

        $error = null;
        if (empty($rollNumber))          $error = 'Roll number is empty';
        elseif (empty($data['first_name'])) $error = 'First name is empty';
        elseif (empty($data['last_name']))  $error = 'Last name is empty';
        elseif (filled($data['gender'] ?? null) && ! in_array($data['gender'], ['Male', 'Female', 'Other'], true)) $error = 'Gender must be Male, Female, or Other';
        elseif ($rollExists)             $error = "Roll #{$rollNumber} already exists";
        elseif ($loginExists)            $error = "Login ID '{$loginUserId}' already taken";

        return [
            'line'             => $lineNo,
            'roll_number'      => $rollNumber,
            'login_user_id'    => $loginUserId,
            'first_name'       => $data['first_name']       ?? '',
            'middle_name'      => $data['middle_name']      ?? '',
            'last_name'        => $data['last_name']        ?? '',
            'gender'           => $data['gender']           ?? '',
            'dob'              => $dob ?? ($data['dob']     ?? ''),
            'dob_bs'           => $dobBs,
            'mobile'           => $mobile,
            'email'            => $data['email']            ?? '',
            'father_name'      => $data['father_name']      ?? '',
            'mother_name'      => $data['mother_name']      ?? '',
            'grandfather_name' => $data['grandfather_name'] ?? '',
            'guardian_name'    => $data['guardian_name']    ?? '',
            'guardian_contact' => $data['guardian_contact'] ?? '',
            'parent_contact'   => $data['parent_contact']   ?? '',
            'address_en'       => $data['address_en']       ?? '',
            'registration_no'  => $data['registration_no']  ?? '',
            'citizenship_no'   => $data['citizenship_no']   ?? '',
            'blood_group'      => $data['blood_group']      ?? '',
            'member_type'      => $data['member_type']      ?? '',
            'stream'           => $data['stream']           ?? '',
            'section'          => $data['section']          ?? '',
            'batch'            => $data['batch']            ?? '',
            'semester'         => $data['semester']         ?? '',
            'year_level'       => $data['year_level']       ?? '',
            'designation'      => $data['designation']      ?? '',
            'employment_type'  => $data['employment_type']  ?? '',
            'joining_date'     => $data['joining_date']     ?? '',
            'permanent_date'   => $data['permanent_date']   ?? '',
            'bank_name'        => $data['bank_name']        ?? '',
            'bank_branch'      => $data['bank_branch']      ?? '',
            'bank_account_name'   => $data['bank_account_name']   ?? '',
            'bank_account_number' => $data['bank_account_number'] ?? '',
            'pan_number'       => $data['pan_number']       ?? '',
            'device_id'        => $data['device_id']        ?? '',
            'program'          => $data['program']          ?? '',
            'password'         => $data['password']         ?? '',
            'organization'     => $defaultOrg,
            'error'            => $error,
        ];
    }

    private function showImportPreview(array $rows, Request $request): \Illuminate\View\View
    {
        $context = [
            'organization'         => $request->organization,
            'member_type'          => $request->member_type,
            'stream'               => $request->stream,
            'section'              => $request->section,
            'employee_category'    => $request->employee_category,
            'designation_id'       => $request->designation_id,
            'employment_type_id'   => $request->employment_type_id,
            'work_assigned_id'     => $request->work_assigned_id,
            'hajiri_department_id' => $request->hajiri_department_id,
            'batch'                => $request->batch,
            'semester'             => $request->semester,
            'year_level'           => $request->year_level,
            'academic_system'      => $request->input('academic_system', 'none'),
            'import_kind'          => $request->input('import_kind', 'standard'),
        ];

        session(['hr_import_rows' => $rows, 'hr_import_context' => $context]);

        return view('hr.members.import', [
            'rows'          => $rows,
            'context'       => $context,
            'formOptions'   => $this->buildFormOptions(),
            'hajiriOptions' => $this->hajiriOptions(),
        ]);
    }

    private function bsToAdDate(string $bsDate): ?string
    {
        if (!preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', trim($bsDate), $m)) return null;
        [$bsYear, $bsMonth, $bsDay] = [(int)$m[1], (int)$m[2], (int)$m[3]];
        if ($bsMonth <= 9) { $adYear = $bsYear - 57; $adMonth = $bsMonth + 3; }
        else               { $adYear = $bsYear - 56; $adMonth = $bsMonth - 9; }
        try {
            $maxDay = (int) Carbon::createFromDate($adYear, $adMonth, 1)->endOfMonth()->day;
            return sprintf('%04d-%02d-%02d', $adYear, $adMonth, min($bsDay, $maxDay));
        } catch (\Throwable) { return null; }
    }

    private function generateLoginId(string $org, string $stream, string $section, string $roll): string
    {
        do {
            $id = $this->generateLoginIdCandidate($org);
        } while (User::where('student_code', $id)->exists());

        return $id;
    }

    /**
     * Generate a login ID without a database query. Import previews keep an
     * in-memory set and perform one batched database lookup after parsing.
     */
    private function generateLoginIdCandidate(string $org): string
    {
        // Org slug → abbreviation: "godawari-college" → "GC"
        $orgCode = strtoupper(implode('', array_map(
            fn ($w) => $w[0] ?? '',
            preg_split('/[-_ ]+/', $org)
        )));
        if (\strlen($orgCode) < 2) {
            $orgCode = strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', $org), 0, 4));
        }

        // Unambiguous charset — no O/0 or I/1 confusion when read on paper
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $len   = \strlen($chars);

        $random = '';
        for ($i = 0; $i < 6; $i++) {
            $random .= $chars[random_int(0, $len - 1)];
        }

        return $orgCode . '-' . $random;
    }

    private function normalizeDate(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') return null;
        foreach (['Y-m-d', 'd/m/Y', 'm/d/Y', 'd-m-Y', 'd.m.Y', 'Y/m/d'] as $fmt) {
            try { return Carbon::createFromFormat($fmt, $value)->format('Y-m-d'); } catch (\Throwable) {}
        }
        try { return Carbon::parse($value)->format('Y-m-d'); } catch (\Throwable) { return null; }
    }

    private function normalizeSpreadsheetHeader(mixed $value): string
    {
        $header = strtolower(trim((string) $value));
        $header = str_replace(['&', '/', '-'], ['and', ' ', ' '], $header);
        $header = preg_replace('/[^a-z0-9]+/', '_', $header);

        return trim(preg_replace('/_+/', '_', $header), '_');
    }

    private function splitImportName(string $fullName): array
    {
        $parts = preg_split('/\s+/u', trim($fullName), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (count($parts) === 0) {
            return ['', '', ''];
        }
        if (count($parts) === 1) {
            // The HR schema requires both names; retain a single-part name
            // verbatim in both fields instead of silently rejecting it.
            return [$parts[0], '', $parts[0]];
        }

        return [
            array_shift($parts),
            count($parts) > 1 ? implode(' ', array_slice($parts, 0, -1)) : '',
            end($parts),
        ];
    }

    private function normalizeImportGender(string $gender): string
    {
        $normalized = strtolower(trim($gender));

        return match ($normalized) {
            'm', 'male', 'boy' => 'Male',
            'f', 'female', 'girl' => 'Female',
            'o', 'other', 'others' => 'Other',
            default => trim($gender),
        };
    }

    private function normalizeBsDate(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (! preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})$/', $value, $matches)) {
            return null;
        }

        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $day = (int) $matches[3];
        if ($year < 1900 || $year > 2200 || $month < 1 || $month > 12 || $day < 1 || $day > 32) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    public function template(Request $request)
    {
        $type = in_array($request->query('type'), ['teacher', 'staff'], true) ? $request->query('type') : 'student';
        $isEmployee = $type !== 'student';
        $headers = $isEmployee
            ? ['roll_number', 'full_name', 'gender', 'contact_no', 'email', 'device_id']
            : ['roll_number', 'full_name', 'gender', 'contact_no', 'email'];
        $rows = $isEmployee
            ? [
                ['DEMO-TEACHER', 'Demo Teacher', 'Male', '9800000011', 'demo-teacher@example.com', '1001'],
                ['DEMO-STAFF', 'Demo Staff', 'Female', '9800000012', 'demo-staff@example.com', '1002'],
            ]
            : [
                ['DEMO-MALE', 'Demo Student Male', 'Male', '9800000001', 'demo-male@example.com'],
                ['DEMO-FEMALE', 'Demo Student Female', 'Female', '9800000002', 'demo-female@example.com'],
                ['DEMO-OTHER', 'Demo Student Other', 'Other', '9800000003', 'demo-other@example.com'],
            ];

        $content = implode(',', $headers) . "\n";
        foreach ($rows as $row) {
            $content .= implode(',', $row) . "\n";
        }

        return response($content, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="hr-'.($isEmployee ? 'employee' : 'student').'-template.csv"',
        ]);
    }

    private function hajiriOptions(): array
    {
        return [
            'designations' => Designation::orderBy('label')->get(),
            'employmentTypes' => EmploymentType::orderBy('label')->get(),
            'workAssigned' => WorkAssigned::orderBy('label')->get(),
            'departments' => HajiriDepartment::orderBy('label')->get(),
        ];
    }

    private function hajiriData(Request $request): array
    {
        $workAreaLabel = match ($request->input('member_type')) {
            'teacher' => 'Academic',
            'staff' => 'Administration',
            default => null,
        };

        // Employee type already expresses this classification in HR. Mirror it
        // to Hajiri's legacy column so attendance reports remain compatible.
        $workAssignedId = $workAreaLabel
            ? WorkAssigned::where('label', $workAreaLabel)->value('id')
            : null;

        return [
            'designation_id' => $request->input('designation_id'),
            'employment_type_id' => $request->input('employment_type_id'),
            'work_assigned_id' => $workAssignedId,
            'hajiri_department_id' => $request->input('hajiri_department_id'),
        ];
    }

    private function optionalForeignIdRules(string $table): array
    {
        return array_filter([
            'nullable',
            'integer',
            Schema::hasTable($table) ? Rule::exists($table, 'id') : null,
        ]);
    }

    private function buildFormOptions(): array
    {
        $options = [];

        if (Schema::hasTable('organizations') && Schema::hasTable('departments') && Schema::hasTable('sections')) {
            $options = CardOrganization::query()
                ->with(['departments.sections'])
                ->where('is_active', true)
                ->orderBy('name')
                ->get()
                ->mapWithKeys(function (CardOrganization $organization) {
                    return [
                        $organization->slug => [
                            'label' => $organization->name,
                            'academic_systems' => $organization->departments
                                ->where('is_active', true)
                                ->mapWithKeys(fn ($department) => [$department->name => $department->academic_system ?? 'none'])
                                ->all(),
                            'streams' => $organization->departments
                                ->where('is_active', true)
                                ->mapWithKeys(fn ($department) => [
                                    $department->name => $department->sections
                                        ->where('is_active', true)
                                        ->pluck('name')
                                        ->values()
                                        ->all(),
                                ])
                                ->all(),
                        ],
                    ];
                })
                ->all();
        }

        $existingOptions = Student::query()
            ->select('organization', 'stream', 'section')
            ->whereNotNull('organization')
            ->where('organization', '!=', '')
            ->orderBy('organization')
            ->orderBy('stream')
            ->orderBy('section')
            ->get()
            ->groupBy('organization')
            ->map(fn (Collection $rows, string $organization) => [
                'label' => ucwords(str_replace(['-', '_'], ' ', $organization)),
                'streams' => $rows->groupBy('stream')
                    ->map(fn (Collection $streamRows) => $streamRows->pluck('section')->filter()->unique()->values()->all())
                    ->all(),
            ])
            ->all();

        foreach ($existingOptions as $organization => $organizationData) {
            $options[$organization]['label'] ??= $organizationData['label'];

            foreach ($organizationData['streams'] ?? [] as $stream => $sections) {
                if (blank($stream)) {
                    continue;
                }

                $currentSections = $options[$organization]['streams'][$stream] ?? [];
                $options[$organization]['streams'][$stream] = collect($currentSections)
                    ->merge($sections)
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();
            }
        }

        ksort($options);

        return $options;
    }

    private function storePhoto(Request $request, string $code): string
    {
        File::ensureDirectoryExists(public_path('photos'));
        $file = $request->file('photo');
        $filename = $code . '_' . time() . '.' . $file->getClientOriginalExtension();
        $file->move(public_path('photos'), $filename);

        return "photos/{$filename}";
    }

    private function deletePhoto(?string $path): void
    {
        if ($path && str_starts_with($path, 'photos/') && File::exists(public_path($path))) {
            File::delete(public_path($path));
        }
    }

    private function storeBase64Photo(string $base64, string $code): string
    {
        // Strip data URI prefix: "data:image/jpeg;base64,..."
        $data     = preg_replace('/^data:image\/\w+;base64,/', '', $base64);
        $decoded  = base64_decode($data);
        if ($decoded === false) {
            return '';
        }
        File::ensureDirectoryExists(public_path('photos'));
        $filename = $code . '_' . time() . '.jpg';
        File::put(public_path("photos/{$filename}"), $decoded);
        return "photos/{$filename}";
    }

    public function getMunicipalitiesByDistrict($district)
    {
        $municipalities = Student::query()
            ->where('permanent_district', $district)
            ->whereNotNull('permanent_municipality')
            ->where('permanent_municipality', '!=', '')
            ->distinct()
            ->orderBy('permanent_municipality')
            ->pluck('permanent_municipality');

        return response()->json($municipalities->values());
    }

    public function getSectionsByStream($stream)
    {
        $sections = CardSection::query()
            ->whereHas('department', fn ($d) => $d->where('name', $stream))
            ->orderBy('name')
            ->pluck('name')
            ->unique()
            ->values();

        return response()->json($sections);
    }
}
