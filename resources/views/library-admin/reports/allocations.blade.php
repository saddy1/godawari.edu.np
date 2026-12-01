@extends('library-admin.layouts.app')

@section('title', 'Resource Allocation Register')

@section('library-content')
@php
    $query = request()->only(['organization_id', 'department_id', 'semester', 'member_type']);
    $scope = collect([
        $organization?->name,
        $department?->name,
        $semester ? 'Semester '.$semester : null,
        $memberType === 'student' ? 'Students' : ($memberType === 'faculty' ? 'Faculty & Staff' : null),
    ])->filter()->implode(' · ');
@endphp

<div class="mx-auto max-w-7xl space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-3 print:hidden">
        <div>
            <h1 class="text-2xl font-black text-slate-950">Resource Allocation Register</h1>
            <p class="mt-0.5 text-sm font-semibold text-slate-400">Faculty, class and semester-wise book/resource allocation data.</p>
        </div>
        <a href="{{ route('admin.library.reports.index') }}" class="rounded-xl border border-slate-200 px-4 py-2 text-sm font-black text-slate-700 hover:bg-slate-50">← Reports</a>
    </div>

    <form method="GET" action="{{ route('admin.library.reports.allocations') }}" class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm print:hidden" x-data="{ organizationId: @js((string) $organization?->id), departmentId: @js((string) $department?->id), semester: @js((string) $semester) }">
        <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
            <label class="text-xs font-black uppercase tracking-widest text-slate-500">Organization
                <select name="organization_id" x-model="organizationId" @change="departmentId=''; semester=''; $el.form.submit()" class="mt-1.5 block w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm font-bold outline-none focus:border-emerald-700">
                    <option value="">All organizations</option>
                    @foreach($organizations as $item)<option value="{{ $item->id }}">{{ $item->name }}</option>@endforeach
                </select>
            </label>
            <label class="text-xs font-black uppercase tracking-widest text-slate-500">Faculty / Class
                <select name="department_id" x-model="departmentId" @change="semester=''; $el.form.submit()" :disabled="!organizationId" class="mt-1.5 block w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm font-bold outline-none focus:border-emerald-700 disabled:bg-slate-50">
                    <option value="">All faculties / classes</option>
                    @foreach($departments as $item)<option value="{{ $item->id }}">{{ $item->name }}</option>@endforeach
                </select>
            </label>
            @if($department?->academic_system === 'semester')
                <label class="text-xs font-black uppercase tracking-widest text-slate-500">Semester
                    <select name="semester" x-model="semester" class="mt-1.5 block w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm font-bold outline-none focus:border-emerald-700">
                        <option value="">All semesters</option>
                        @for($number = 1; $number <= 8; $number++)<option value="{{ $number }}">Semester {{ $number }}</option>@endfor
                    </select>
                </label>
            @endif
            <label class="text-xs font-black uppercase tracking-widest text-slate-500">Member type
                <select name="member_type" class="mt-1.5 block w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm font-bold outline-none focus:border-emerald-700">
                    <option value="all" @selected($memberType === 'all')>Students, faculty & staff</option>
                    <option value="student" @selected($memberType === 'student')>Students only</option>
                    <option value="faculty" @selected($memberType === 'faculty')>Faculty & staff only</option>
                </select>
            </label>
        </div>
        <div class="mt-4 flex flex-wrap gap-2">
            <button class="rounded-xl bg-[#1a5632] px-4 py-2.5 text-sm font-black text-white hover:opacity-90">View register</button>
            <a href="{{ route('admin.library.reports.allocations') }}" class="rounded-xl border border-slate-200 px-4 py-2.5 text-sm font-black text-slate-600 hover:bg-slate-50">Clear filters</a>
        </div>
    </form>

    <section id="allocation-register" class="rounded-xl border border-slate-300 bg-white shadow-sm print:border-0 print:shadow-none">
        <div class="grid grid-cols-1 gap-3 border-b border-slate-200 px-5 py-4 sm:grid-cols-3 print:hidden">
            <div class="rounded-xl border border-blue-100 bg-blue-50 px-4 py-3">
                <p class="text-[10px] font-black uppercase tracking-widest text-blue-600">Borrowers</p>
                <p class="mt-1 text-2xl font-black text-blue-900">{{ $allocationStats['borrowers'] }}</p>
            </div>
            <div class="rounded-xl border border-emerald-100 bg-emerald-50 px-4 py-3">
                <p class="text-[10px] font-black uppercase tracking-widest text-emerald-600">Books allocated</p>
                <p class="mt-1 text-2xl font-black text-emerald-900">{{ $allocationStats['issued'] }}</p>
            </div>
            <div class="rounded-xl border border-red-100 bg-red-50 px-4 py-3">
                <p class="text-[10px] font-black uppercase tracking-widest text-red-600">Books overdue</p>
                <p class="mt-1 text-2xl font-black text-red-900">{{ $allocationStats['overdue'] }}</p>
            </div>
        </div>
        <header class="border-b border-slate-200 px-5 py-5 text-center print:border-slate-900 print:px-0">
            <p class="text-xs font-bold uppercase tracking-[0.18em] text-slate-500">Library Department</p>
            <h2 class="mt-1 text-xl font-black uppercase text-slate-950">Resource Allocation Register</h2>
            <p class="mt-1 text-sm font-bold text-slate-600">{{ $scope ?: 'All faculties, classes and semesters' }}</p>
            <p class="mt-1 text-xs text-slate-500">Currently issued resources only · Printed: {{ now()->format('d M Y, h:i A') }} · {{ $allocations->count() }} allocation(s)</p>
        </header>

        <div class="flex flex-wrap justify-end gap-2 border-b border-slate-200 px-5 py-3 print:hidden">
            <a href="{{ route('admin.library.reports.download', array_merge($query, ['type' => 'allocations'])) }}" class="rounded-lg border border-slate-300 px-3 py-2 text-xs font-black text-slate-700 hover:bg-slate-50">Download CSV</a>
            <button type="button" onclick="window.print()" class="rounded-lg bg-slate-900 px-3 py-2 text-xs font-black text-white hover:bg-slate-700">Print register</button>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full min-w-[850px] border-collapse text-left text-xs print:min-w-0">
                <thead>
                    <tr class="bg-slate-100 text-[11px] font-black uppercase tracking-wide text-slate-700 print:bg-white">
                        <th class="border border-slate-300 px-3 py-2 text-center print:border-slate-900">SN</th>
                        <th class="border border-slate-300 px-3 py-2 print:border-slate-900">Student / Faculty Name</th>
                        <th class="border border-slate-300 px-3 py-2 print:border-slate-900">Roll No.</th>
                        <th class="border border-slate-300 px-3 py-2 print:border-slate-900">Contact No.</th>
                        <th class="border border-slate-300 px-3 py-2 print:border-slate-900">Resource Allocation</th>
                        <th class="border border-slate-300 px-3 py-2 print:border-slate-900">Accession No.</th>
                        <th class="border border-slate-300 px-3 py-2 print:border-slate-900">Allocated On</th>
                        <th class="border border-slate-300 px-3 py-2 print:border-slate-900">Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($allocationGroups->values() as $borrowerIndex => $loans)
                        @php $member = $loans->first()->student; $rowCount = $loans->count(); @endphp
                        @foreach($loans as $resourceIndex => $loan)
                            <tr class="{{ $borrowerIndex % 2 ? 'bg-slate-50/60 print:bg-white' : '' }}">
                                @if($resourceIndex === 0)
                                    <td rowspan="{{ $rowCount }}" class="border border-slate-200 px-3 py-2 text-center align-top font-bold print:border-slate-900">{{ $borrowerIndex + 1 }}</td>
                                    <td rowspan="{{ $rowCount }}" class="border border-slate-200 px-3 py-2 align-top font-bold text-slate-900 print:border-slate-900">{{ $member?->full_name ?: $loan->borrower_name }}</td>
                                    <td rowspan="{{ $rowCount }}" class="border border-slate-200 px-3 py-2 align-top print:border-slate-900">{{ $member?->roll_number ?: '—' }}</td>
                                    <td rowspan="{{ $rowCount }}" class="border border-slate-200 px-3 py-2 align-top print:border-slate-900">{{ $member?->mobile ?: ($member?->guardian_contact ?: ($loan->user?->phone ?: '—')) }}</td>
                                @endif
                                <td class="border border-slate-200 px-3 py-2 print:border-slate-900">{{ $loan->copy?->book?->title ?: 'Resource unavailable' }}</td>
                                <td class="border border-slate-200 px-3 py-2 print:border-slate-900">{{ $loan->copy?->accession_no ?: '—' }}</td>
                                <td class="border border-slate-200 px-3 py-2 print:border-slate-900">{{ $loan->issued_at?->format('d M Y') ?: '—' }}</td>
                                @php $overdue = $loan->due_date?->isPast(); @endphp
                                <td class="border border-slate-200 px-3 py-2 font-bold print:border-slate-900 {{ $overdue ? 'text-red-700' : 'text-emerald-700' }}">{{ $overdue ? 'OVERDUE' : 'Issued' }}</td>
                            </tr>
                        @endforeach
                    @empty
                        <tr><td colspan="8" class="border border-slate-200 px-4 py-10 text-center font-bold text-slate-400 print:border-slate-900">No resource allocations match the selected filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <footer class="grid grid-cols-2 gap-12 px-8 py-10 text-center text-xs font-bold text-slate-600 print:pt-14">
            <div class="border-t border-slate-400 pt-2">Prepared by</div>
            <div class="border-t border-slate-400 pt-2">Authorized signature</div>
        </footer>
    </section>
</div>

@push('styles')
<style>
@media print {
    @page { size: A4 landscape; margin: 12mm; }
    html, body {
        height: auto !important;
        min-height: 0 !important;
        overflow: visible !important;
        background: #fff !important;
        color: #000 !important;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }
    /* The admin layout uses a fixed viewport and an internal scroller. Reset
       both for printing so every allocation flows onto subsequent pages. */
    body > div { display: block !important; height: auto !important; min-height: 0 !important; overflow: visible !important; }
    body > div > aside,
    [data-page-scroll-root] > header,
    /* The shared module header is sticky; target it directly as a fallback. */
    body header.sticky,
    .print\\:hidden { display: none !important; }
    [data-page-scroll-root], [data-page-scroll-root] > main {
        display: block !important;
        height: auto !important;
        min-height: 0 !important;
        overflow: visible !important;
        padding: 0 !important;
    }
    #allocation-register, #allocation-register > div {
        width: 100% !important;
        height: auto !important;
        max-height: none !important;
        overflow: visible !important;
    }
    #allocation-register,
    #allocation-register header,
    #allocation-register footer,
    #allocation-register table,
    #allocation-register th,
    #allocation-register td,
    #allocation-register p,
    #allocation-register h2 {
        color: #000 !important;
        opacity: 1 !important;
    }
    #allocation-register table { font-size: 10px !important; line-height: 1.25 !important; }
    #allocation-register th,
    #allocation-register td {
        padding: 5px !important;
        border-color: #000 !important;
        border-width: 1px !important;
    }
    #allocation-register th { font-weight: 800 !important; }
    thead { display: table-header-group; }
    tr { break-inside: avoid; page-break-inside: avoid; }
}
</style>
@endpush
@endsection
