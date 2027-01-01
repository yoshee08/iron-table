{{-- SPDX-License-Identifier: AGPL-3.0-or-later --}}
<x-layouts.app :title="$plan->title">
    <p class="mb-4 text-sm text-zinc-600 dark:text-zinc-400">
        Version {{ $plan->version }}{{ $isCurrent ? ' (current)' : '' }} · {{ $plan->file_name }} ·
        <a href="{{ route('plans.download', $plan) }}" class="underline underline-offset-4">Download the original</a> ·
        <a href="{{ route('plans.index') }}" class="underline underline-offset-4">All versions</a>
        @can('moderate')
            · <a href="{{ route('plans.profile.edit', $plan) }}" class="underline underline-offset-4">Organization profile</a>
        @endcan
    </p>

    @if (session('status'))
        <p role="status" class="mb-4 rounded border border-green-300 bg-green-50 p-3 text-sm dark:border-green-700 dark:bg-green-950">{{ session('status') }}</p>
    @endif
    @if (session('ai_error'))
        <p role="alert" class="mb-4 rounded border border-red-300 bg-red-50 p-3 text-sm dark:border-red-700 dark:bg-red-950">{{ session('ai_error') }}</p>
    @endif
    @can('use-ai')
        <form method="POST" action="{{ route('plans.concepts', $plan) }}" class="mb-4">
            @csrf
            <p class="mb-2 text-sm">Scenarios name the parts of the plan that they test with plan concepts, for example <span class="font-mono">containment</span>. The AI can read the sections that have no concept and give each one a concept. {{ $notice }}</p>
            <button type="submit" class="rounded border border-zinc-300 px-2 py-1 text-xs hover:bg-zinc-100 dark:border-zinc-700 dark:hover:bg-zinc-800">Give plan concepts with AI</button>
        </form>
    @endcan

    <form method="GET" action="{{ route('plans.show', $plan) }}" class="mb-6 flex max-w-md gap-2" role="search">
        <label for="q" class="sr-only">Search the plan</label>
        <input id="q" name="q" type="search" value="{{ $terms }}" placeholder="Search the plan, for example: severity" class="w-full rounded border border-zinc-300 bg-white px-3 py-2 dark:border-zinc-700 dark:bg-zinc-950">
        <x-button>Search</x-button>
    </form>

    @if ($terms !== '')
        <p class="mb-4 text-sm">{{ $sections->count() }} sections match "{{ $terms }}". <a href="{{ route('plans.show', $plan) }}" class="underline underline-offset-4">Show all sections</a></p>
    @endif

    <ol class="space-y-2">
        @foreach ($sections as $section)
            <li class="rounded border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900">
                <details @if ($terms !== '') open @endif>
                    <summary class="cursor-pointer px-3 py-2 font-medium">{{ $section->number ? $section->number.' ' : '' }}{{ $section->title }}@if ($section->concept) <span class="ml-2 rounded bg-zinc-100 px-2 py-0.5 font-mono text-xs dark:bg-zinc-800">{{ $section->concept }}</span>@endif</summary>
                    <div class="border-t border-zinc-200 px-3 py-2 text-sm dark:border-zinc-800">
                        <p class="whitespace-pre-line">{{ $section->body }}</p>
                        @can('moderate')
                            <p class="mt-2"><a href="{{ route('plans.sections.edit', [$plan, $section]) }}" class="underline underline-offset-4">Correct this section</a></p>
                        @endcan
                    </div>
                </details>
            </li>
        @endforeach
    </ol>
</x-layouts.app>
