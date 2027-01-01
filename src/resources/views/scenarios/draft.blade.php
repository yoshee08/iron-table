{{-- SPDX-License-Identifier: AGPL-3.0-or-later --}}
<x-layouts.app title="Draft a scenario with AI">
    <p class="mb-4 rounded border border-amber-300 bg-amber-50 p-3 text-sm dark:border-amber-700 dark:bg-amber-950">{{ $notice }}</p>

    <form method="POST" action="{{ route('scenarios.draft.store') }}" class="max-w-md">
        @csrf
        @if ($plan)
            <p class="mb-4 text-sm">The AI reads IR plan version {{ $plan->version }} and designs one incident. It follows the incident from the first sign through containment, recovery, reporting and lessons learned. First it writes the storyline, the facts and one step for each inject. Then you write each inject, artifact and rubric with the AI buttons on the scenario page, in order. If no plan section has a plan concept, the AI gives the concepts first. A small local model can take up to a minute for each step. Check every part: the AI makes mistakes.</p>
        @else
            <p role="alert" class="mb-4 rounded border border-red-300 bg-red-50 p-3 text-sm dark:border-red-700 dark:bg-red-950">There is no IR plan. The AI builds the scenario on the plan. <a href="{{ route('plans.create') }}" class="underline underline-offset-4">Upload the plan</a> first.</p>
        @endif
        <x-field name="incident" label="Incident type (for example: ransomware on a file server, phishing, lost laptop)" required />
        <div class="mb-4">
            <label for="difficulty" class="mb-1 block text-sm font-medium">Difficulty</label>
            <select id="difficulty" name="difficulty" class="w-full rounded border border-zinc-300 bg-white px-3 py-2 dark:border-zinc-700 dark:bg-zinc-950">
                @foreach (['beginner', 'intermediate', 'advanced'] as $level)
                    <option value="{{ $level }}" @selected(old('difficulty', 'beginner') === $level)>{{ ucfirst($level) }}</option>
                @endforeach
            </select>
        </div>
        <x-field name="injects" label="Number of injects (3 to 10)" type="number" min="3" max="10" :value="6" required />
        <x-button>Write the storyline and the facts</x-button>
    </form>
</x-layouts.app>
