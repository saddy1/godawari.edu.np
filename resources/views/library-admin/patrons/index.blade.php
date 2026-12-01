@extends('library-admin.layouts.app')

@section('title', 'HR Patrons')

@section('library-content')
@php
    $typeStyles = [
        'student' => 'bg-blue-50 text-blue-700 border-blue-100',
        'teacher' => 'bg-emerald-50 text-emerald-700 border-emerald-100',
        'staff' => 'bg-amber-50 text-amber-700 border-amber-100',
    ];
    $organizationNames = $organizations->pluck('name', 'slug');
@endphp
<div class="mx-auto max-w-7xl space-y-4" x-data="{ dialog: null }" @keydown.escape.window="dialog = null">
    <div class="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <p class="text-xs font-black uppercase tracking-widest text-emerald-700">Library Members</p>
            <h1 class="mt-1 text-2xl font-black text-slate-950">HR Patrons</h1>
            <p class="mt-1 text-sm font-semibold text-slate-500">{{ number_format($patrons->total()) }} matching HR members available for library circulation.</p>
        </div>
    </div>

    {{-- Clearance: the full clearance workflow (student requests, approvals) will be added here later. --}}
    <section class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h2 class="text-sm font-black text-slate-950">Library Clearance</h2>
                <p class="text-xs font-semibold text-slate-500">When a member has returned every book and paid every fine, make their library account inactive. Clearance requests from students will appear here.</p>
            </div>
            <span class="rounded-full bg-amber-100 px-2.5 py-1 text-[11px] font-black text-amber-800">Clearance requests — coming soon</span>
        </div>
        <div class="mt-3 grid gap-3 sm:grid-cols-3">
            <a href="{{ route('admin.library.patrons.index', ['status' => 'library_inactive']) }}" class="rounded-xl bg-slate-50 px-4 py-3 hover:bg-slate-100">
                <p class="text-[10px] font-black uppercase tracking-widest text-slate-500">Library inactive</p>
                <p class="text-xl font-black text-slate-900">{{ number_format($clearanceCounts['library_inactive']) }}</p>
            </a>
            <div class="rounded-xl bg-emerald-50 px-4 py-3">
                <p class="text-[10px] font-black uppercase tracking-widest text-emerald-700">Cleared (clearance done)</p>
                <p class="text-xl font-black text-emerald-900">{{ number_format($clearanceCounts['cleared']) }}</p>
            </div>
            <a href="{{ route('admin.library.patrons.index', ['status' => 'hr_inactive']) }}" class="rounded-xl px-4 py-3 {{ $clearanceCounts['hr_inactive_with_books'] ? 'bg-red-50 hover:bg-red-100' : 'bg-slate-50 hover:bg-slate-100' }}">
                <p class="text-[10px] font-black uppercase tracking-widest {{ $clearanceCounts['hr_inactive_with_books'] ? 'text-red-700' : 'text-slate-500' }}">Inactive in HR, books still out</p>
                <p class="text-xl font-black {{ $clearanceCounts['hr_inactive_with_books'] ? 'text-red-800' : 'text-slate-900' }}">{{ number_format($clearanceCounts['hr_inactive_with_books']) }}</p>
            </a>
        </div>
        @if($recentlyCleared->isNotEmpty())
            <div class="mt-3 flex flex-wrap gap-2 text-xs">
                <span class="font-black text-slate-500">Recently made inactive:</span>
                @foreach($recentlyCleared as $cleared)
                    <span class="rounded-full bg-slate-100 px-2.5 py-0.5 font-bold text-slate-700">{{ $cleared->full_name }} ({{ $cleared->roll_number }}) · {{ $cleared->library_inactive_reason_label }}</span>
                @endforeach
            </div>
        @endif
    </section>

    <form method="GET" class="grid gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-sm md:grid-cols-3 xl:grid-cols-[2fr_1fr_1fr_1fr_1fr_1fr_auto]">
        <input name="search" value="{{ request('search') }}" placeholder="Search name, roll, registration, mobile..." class="w-full rounded-xl border border-slate-200 px-4 py-3 text-sm font-bold outline-none focus:border-emerald-700">
        <select name="type" class="w-full rounded-xl border border-slate-200 px-3 py-3 text-sm font-bold outline-none focus:border-emerald-700">
            <option value="">All member types</option>
            @foreach(['student' => 'Student', 'teacher' => 'Teacher', 'staff' => 'Staff'] as $value => $label)
                <option value="{{ $value }}" @selected(request('type') === $value)>{{ $label }}</option>
            @endforeach
        </select>
        <select name="organization" class="w-full rounded-xl border border-slate-200 px-3 py-3 text-sm font-bold outline-none focus:border-emerald-700">
            <option value="">All organizations</option>
            @foreach($organizations as $organization)
                <option value="{{ $organization->slug }}" @selected(request('organization') === $organization->slug)>{{ $organization->name }}</option>
            @endforeach
        </select>
        <select name="stream" class="w-full rounded-xl border border-slate-200 px-3 py-3 text-sm font-bold outline-none focus:border-emerald-700">
            <option value="">All classes / faculties</option>
            @foreach($classes as $class)
                <option value="{{ $class }}" @selected(request('stream') === $class)>{{ $class }}</option>
            @endforeach
        </select>
        <select name="semester" class="w-full rounded-xl border border-slate-200 px-3 py-3 text-sm font-bold outline-none focus:border-emerald-700">
            <option value="">All semesters</option>
            @foreach($semesters as $semester)
                <option value="{{ $semester }}" @selected((string) request('semester') === (string) $semester)>Semester {{ $semester }}</option>
            @endforeach
        </select>
        <select name="status" class="w-full rounded-xl border border-slate-200 px-3 py-3 text-sm font-bold outline-none focus:border-emerald-700">
            <option value="">Any status</option>
            <option value="active" @selected(request('status') === 'active')>Can borrow</option>
            <option value="library_inactive" @selected(request('status') === 'library_inactive')>Library inactive</option>
            <option value="hr_inactive" @selected(request('status') === 'hr_inactive')>Inactive in HR</option>
        </select>
        <button class="rounded-xl bg-emerald-700 px-5 py-3 text-sm font-black text-white hover:bg-emerald-800">Search</button>
    </form>

    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="overflow-x-auto">
        <table class="w-full min-w-[1200px] text-left text-sm">
            <thead class="bg-slate-50 text-xs font-black uppercase tracking-widest text-slate-500">
                <tr>
                    <th class="px-5 py-3">Member</th>
                    <th class="px-5 py-3">Type / Organization</th>
                    <th class="px-5 py-3">Roll / Identifier</th>
                    <th class="px-5 py-3">Faculty / Class</th>
                    <th class="px-5 py-3">Contact</th>
                    <th class="px-5 py-3">Loans</th>
                    <th class="px-5 py-3">Library status</th>
                    <th class="px-5 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse($patrons as $patron)
                    <tr class="hover:bg-slate-50/70">
                        <td class="px-5 py-3">
                            <div class="flex items-center gap-3">
                                <img src="{{ $patron->photo_url }}" alt="" class="h-10 w-10 rounded-full object-cover ring-1 ring-slate-200">
                                <div>
                                    <p class="font-black text-slate-950">{{ $patron->full_name }}</p>
                                    @if($patron->batch)<p class="text-xs font-semibold text-slate-400">Batch {{ $patron->batch }}</p>@endif
                                </div>
                            </div>
                        </td>
                        <td class="px-5 py-3">
                            <span class="inline-flex rounded-full border px-2.5 py-1 text-xs font-black {{ $typeStyles[$patron->member_type] ?? 'bg-slate-50 text-slate-600 border-slate-200' }}">{{ ucfirst($patron->member_type) }}</span>
                            <p class="mt-1 text-xs font-semibold text-slate-500">{{ $organizationNames->get($patron->organization, ucfirst((string) $patron->organization)) }}</p>
                        </td>
                        <td class="px-5 py-3">
                            <p class="font-black text-slate-700">{{ $patron->roll_number ?: '-' }}</p>
                            @if($patron->registration_no)<p class="text-xs font-semibold text-slate-400">Reg: {{ $patron->registration_no }}</p>@endif
                        </td>
                        <td class="px-5 py-3 font-semibold text-slate-600">
                            <p>{{ $patron->stream ?: $patron->program ?: $patron->designation ?: 'Not assigned' }}</p>
                            <p class="text-xs text-slate-400">{{ $patron->section ? 'Section '.$patron->section : 'No section' }}{{ $patron->semester ? ' · Semester '.$patron->semester : '' }}</p>
                        </td>
                        <td class="px-5 py-3 text-xs font-semibold text-slate-500">
                            <p>{{ $patron->mobile ?: 'No mobile' }}</p>
                            <p class="mt-0.5 max-w-48 truncate">{{ $patron->email ?: 'No email' }}</p>
                        </td>
                        <td class="px-5 py-3">
                            <p class="font-black text-slate-700">{{ $patron->active_loans_count }} active</p>
                            <p class="text-xs font-semibold text-slate-400">{{ $patron->library_loans_count }} total</p>
                        </td>
                        <td class="px-5 py-3">
                            @if($patron->isHrInactive())
                                <span class="inline-flex rounded-full bg-red-100 px-2.5 py-1 text-xs font-black text-red-700">Inactive in HR</span>
                            @elseif($patron->library_inactive)
                                <span class="inline-flex rounded-full bg-slate-200 px-2.5 py-1 text-xs font-black text-slate-700">Library inactive</span>
                                <p class="mt-1 text-xs font-semibold text-slate-500">{{ $patron->library_inactive_reason_label }}</p>
                                @if($patron->library_inactive_remarks)<p class="max-w-48 truncate text-xs text-slate-400" title="{{ $patron->library_inactive_remarks }}">{{ $patron->library_inactive_remarks }}</p>@endif
                            @else
                                <span class="inline-flex rounded-full bg-emerald-100 px-2.5 py-1 text-xs font-black text-emerald-800">Active</span>
                            @endif
                        </td>
                        <td class="px-5 py-3 text-right">
                            <div class="flex flex-wrap items-center justify-end gap-2">
                                @if(! $patron->isHrInactive() && ! $patron->library_inactive)
                                    <a href="{{ route('admin.library.issue.index', ['borrower' => 'student:'.$patron->id]) }}" class="whitespace-nowrap rounded-lg bg-emerald-700 px-3 py-2 text-xs font-black text-white hover:bg-emerald-800">Issue Book</a>
                                @endif
                                @if(auth()->user()?->canAccess('library.issue'))
                                    @if($patron->library_inactive && ! $patron->isHrInactive())
                                        <button type="button" @click="dialog = @js(['active' => true, 'name' => $patron->full_name, 'roll' => $patron->roll_number, 'loans' => 0, 'url' => route('admin.library.patrons.status', $patron)])"
                                                class="whitespace-nowrap rounded-lg bg-emerald-100 px-3 py-2 text-xs font-black text-emerald-800 hover:bg-emerald-200">Reactivate</button>
                                    @elseif(! $patron->library_inactive && ! $patron->isHrInactive())
                                        <button type="button" @click="dialog = @js(['active' => false, 'name' => $patron->full_name, 'roll' => $patron->roll_number, 'loans' => (int) $patron->active_loans_count, 'url' => route('admin.library.patrons.status', $patron)])"
                                                class="whitespace-nowrap rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs font-black text-red-700 hover:bg-red-100">Make inactive</button>
                                    @endif
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="px-5 py-12 text-center font-bold text-slate-400">No HR patrons match the selected search and filters.</td></tr>
                @endforelse
            </tbody>
        </table>
        </div>
        @if($patrons->hasPages())
            <div class="border-t border-slate-200 bg-slate-50 px-4 py-3">{{ $patrons->links() }}</div>
        @endif
    </div>

    {{-- Make library-inactive / reactivate: reason + remarks --}}
    <template x-teleport="body">
    <div x-show="dialog" x-cloak class="fixed inset-0 z-[100] flex items-center justify-center bg-slate-900/60 p-4" @click.self="dialog = null">
        <template x-if="dialog">
            <form method="POST" :action="dialog.url" class="w-full max-w-md space-y-3 rounded-2xl bg-white p-5 shadow-xl">
                @csrf @method('PATCH')
                <input type="hidden" name="active" :value="dialog.active ? 1 : 0">
                <div>
                    <h2 class="text-base font-black text-slate-950" x-text="dialog.active ? 'Reactivate library account' : 'Make library account inactive'"></h2>
                    <p class="text-sm font-bold text-slate-600"><span x-text="dialog.name"></span> <span class="font-mono" x-text="dialog.roll ? '(' + dialog.roll + ')' : ''"></span></p>
                    <p class="mt-1 text-xs font-semibold text-slate-500" x-text="dialog.active ? 'They will be able to borrow and renew books again.' : 'They will not be able to borrow or renew books. They can still return books, and their portal shows the status.'"></p>
                </div>
                <p x-show="!dialog.active && dialog.loans > 0" class="rounded-lg bg-red-50 px-3 py-2 text-xs font-bold text-red-700">This member still has <span x-text="dialog.loans"></span> book(s) out. Collect them (and any fine) first — the library cannot be cleared until then.</p>
                <label class="block text-[10px] font-black uppercase tracking-widest text-slate-600">Reason <span class="text-red-500">*</span>
                    <select name="reason" required class="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm font-bold normal-case tracking-normal outline-none focus:border-emerald-700">
                        <option value="">Choose reason</option>
                        <template x-for="(label, value) in (dialog.active ? @js(\App\Models\Card\Student::LIBRARY_REACTIVATE_REASONS) : @js(\App\Models\Card\Student::LIBRARY_INACTIVE_REASONS))" :key="value">
                            <option :value="value" x-text="label"></option>
                        </template>
                    </select>
                </label>
                <label class="block text-[10px] font-black uppercase tracking-widest text-slate-600">Remarks
                    <textarea name="remarks" rows="2" maxlength="500" :placeholder="dialog.active ? 'e.g. Re-admitted' : 'e.g. Clearance for transcript, all books returned'" class="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm font-bold normal-case tracking-normal outline-none focus:border-emerald-700"></textarea>
                </label>
                <div class="flex justify-end gap-2">
                    <button type="button" @click="dialog = null" class="rounded-xl border border-slate-200 px-4 py-2.5 text-sm font-black text-slate-600 hover:bg-slate-50">Cancel</button>
                    <button class="rounded-xl px-4 py-2.5 text-sm font-black text-white" :class="dialog.active ? 'bg-emerald-700 hover:bg-emerald-800' : 'bg-red-600 hover:bg-red-700'" x-text="dialog.active ? 'Reactivate' : 'Make inactive'">Make inactive</button>
                </div>
            </form>
        </template>
    </div>
    </template>
</div>
@endsection
