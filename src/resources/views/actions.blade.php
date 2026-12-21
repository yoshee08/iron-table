{{-- SPDX-License-Identifier: AGPL-3.0-or-later --}}
{{-- Open corrective actions of all exercises, with the POA&M export (backlog B5). --}}
<x-layouts.app title="Corrective actions">
    <p class="mb-4 max-w-3xl text-sm">
        This page shows the open corrective actions of all exercises. To close an action, open its exercise.
        The POA&amp;M file has the open actions and the completed actions.
    </p>
    <p class="mb-6"><a href="{{ route('actions.export') }}" class="rounded bg-zinc-900 px-4 py-2 text-sm font-medium text-white hover:bg-zinc-700 dark:bg-zinc-100 dark:text-zinc-900">Download the POA&amp;M (CSV)</a></p>

    @if ($actions->isEmpty())
        <p>There are no open corrective actions.</p>
    @else
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-zinc-300 dark:border-zinc-700">
                    <tr>
                        <th scope="col" class="py-2 pr-4">Due</th>
                        <th scope="col" class="py-2 pr-4">Action</th>
                        <th scope="col" class="py-2 pr-4">Owner</th>
                        <th scope="col" class="py-2">Exercise</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($actions as $finding)
                        <tr class="border-b border-zinc-200 align-top dark:border-zinc-800">
                            <td class="py-2 pr-4 whitespace-nowrap">{{ $finding->due_date?->toDateString() }}@if ($finding->isOverdue()) <strong class="block text-red-700 dark:text-red-400">Overdue</strong>@endif</td>
                            <td class="py-2 pr-4">{{ $finding->action }}@if ($finding->control) <span class="block text-xs text-zinc-600 dark:text-zinc-400">Control or process: {{ $finding->control }}</span>@endif</td>
                            <td class="py-2 pr-4">{{ $finding->owner }}</td>
                            <td class="py-2"><a href="{{ route('exercises.review', $finding->exercise) }}#findings" class="underline underline-offset-4">{{ $finding->exercise->title }}</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-layouts.app>
