@extends('card.student-portal.layout')
@section('title', 'My Routine')

@section('content')
@php
    $t = fn ($time) => $time ? \Carbon\Carbon::parse($time)->format('g:i') : '';
    $firstDay = in_array($today, $days, true) ? $today : ($days[0] ?? null);
    $level = $student->semester ? 'Semester '.$student->semester : ($student->year_level ? 'Year '.$student->year_level : null);
    $weekCount = collect($classes)->flatten(1)->count();
@endphp

<div class="space-y-5" x-data="{ day: @js($firstDay) }">
    <section class="rounded-2xl bg-gradient-to-br from-[#0b2415] to-[#1a5632] p-5 text-white shadow-sm sm:p-6">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div class="min-w-0">
                <p class="text-xs font-extrabold uppercase tracking-[0.2em] text-[#e2a024]">Class routine</p>
                <h1 class="mt-2 text-2xl font-extrabold sm:text-3xl">My Routine</h1>
                <p class="mt-1 text-sm font-medium text-white/65">{{ collect([$student->stream, $level, $student->section ? 'Section '.$student->section : null, $student->labGroup?->name ? 'Lab group '.$student->labGroup->name : null])->filter()->implode(' · ') }}</p>
            </div>
            @if($days)
                <div class="grid grid-cols-2 gap-2 text-center">
                    <div class="rounded-2xl bg-white/10 px-4 py-2.5"><p class="text-2xl font-black">{{ count($classes[$today] ?? []) }}</p><p class="text-[10px] font-extrabold uppercase tracking-widest text-white/60">Today</p></div>
                    <div class="rounded-2xl bg-white/10 px-4 py-2.5"><p class="text-2xl font-black">{{ $weekCount }}</p><p class="text-[10px] font-extrabold uppercase tracking-widest text-white/60">This week</p></div>
                </div>
            @endif
        </div>
    </section>

    @if(! $days)
        <section class="rounded-2xl border border-dashed border-gray-300 bg-white px-5 py-12 text-center">
            <p class="text-3xl">🗓️</p>
            <p class="mt-2 text-sm font-extrabold text-gray-800">Your routine is not published yet</p>
            <p class="mt-1 text-xs font-semibold text-gray-400">It shows here as soon as the campus publishes the routine for your section{{ $level ? ' and '.strtolower($level) : '' }}.</p>
        </section>
    @else
        {{-- Day picker — wraps instead of scrolling horizontally. --}}
        <div class="flex flex-wrap gap-2">
            @foreach($days as $d)
                <button type="button" @click="day = @js($d)" :class="day === @js($d) ? 'bg-[#1a5632] text-white shadow-md shadow-green-900/20' : 'bg-white text-gray-600 ring-1 ring-gray-200'"
                        class="relative flex min-w-[4.25rem] flex-col items-center rounded-2xl px-3 py-2">
                    <span class="text-[10px] font-extrabold uppercase tracking-wider opacity-70">{{ substr($d, 0, 3) }}</span>
                    <span class="text-base font-black">{{ count($classes[$d] ?? []) }}</span>
                    @if($d === $today)<span class="absolute -top-1 right-1 rounded-full bg-[#e2a024] px-1.5 text-[8px] font-black text-[#0b2415]">TODAY</span>@endif
                </button>
            @endforeach
        </div>

        @foreach($days as $d)
            <div x-show="day === @js($d)" class="space-y-2.5" @if($d !== $firstDay) style="display:none" @endif>
                @forelse($classes[$d] ?? [] as $c)
                    @php $now = $d === $today && now()->format('H:i:s') >= $c['from'] && now()->format('H:i:s') <= $c['to']; @endphp
                    <article class="flex gap-3 rounded-2xl border bg-white p-3.5 shadow-sm {{ $now ? 'border-emerald-400 ring-2 ring-emerald-100' : 'border-gray-200' }}">
                        <div class="flex w-16 shrink-0 flex-col items-center justify-center rounded-xl {{ $c['practical'] ? 'bg-amber-50 text-amber-800' : 'bg-green-50 text-[#1a5632]' }} py-2">
                            <span class="text-sm font-black">{{ $t($c['from']) }}</span>
                            <span class="text-[10px] font-bold opacity-60">to {{ $t($c['to']) }}</span>
                            <span class="mt-1 text-[9px] font-extrabold opacity-70">{{ $c['periods'] }}</span>
                        </div>
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-1.5">
                                @if($now)<span class="rounded-full bg-emerald-500 px-2 py-0.5 text-[9px] font-black uppercase text-white">Now</span>@endif
                                @if($c['practical'])<span class="rounded-full bg-amber-100 px-2 py-0.5 text-[9px] font-black uppercase text-amber-800">Practical{{ $c['group'] ? ' · Group '.$c['group'] : '' }}</span>@endif
                                @if($c['elective'])<span class="rounded-full bg-purple-100 px-2 py-0.5 text-[9px] font-black uppercase text-purple-800">Elective</span>@endif
                            </div>
                            <h3 class="mt-1 text-sm font-extrabold leading-snug text-gray-900">{{ $c['subject'] }}</h3>
                            <p class="mt-0.5 text-[11px] font-semibold text-gray-500">{{ collect([$c['code'], $c['teachers'] ? implode(', ', $c['teachers']) : null, $c['room'] ? 'Room '.$c['room'] : null])->filter()->implode(' · ') }}</p>
                            @if($c['notes'])<p class="mt-1 text-[10px] font-semibold text-gray-400">{{ $c['notes'] }}</p>@endif
                        </div>
                    </article>
                @empty
                    <div class="rounded-2xl border border-dashed border-gray-300 bg-white px-5 py-10 text-center">
                        <p class="text-sm font-extrabold text-gray-700">No class on {{ $d }}</p>
                    </div>
                @endforelse
            </div>
        @endforeach
        <p class="text-[11px] font-semibold text-gray-400">Shown from the published routine. A practical class shows only your own lab group.</p>
    @endif
</div>
@endsection
