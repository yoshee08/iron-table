<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Controllers;

use App\Models\IrPlan;
use App\Models\PlanSection;
use App\Services\Ai\AiException;
use App\Services\Ai\PlanTagger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Moderators correct the sections that the import found (spec section 5.1, step 3).
 * The AI can give each section a plan concept (spec section 9.2).
 */
class PlanSectionController
{
    public function edit(IrPlan $plan, PlanSection $section): View
    {
        return view('plans.section-edit', ['plan' => $plan, 'section' => $section]);
    }

    public function update(Request $request, IrPlan $plan, PlanSection $section): RedirectResponse
    {
        $data = $request->validate([
            'number' => ['nullable', 'string', 'max:20', 'regex:/^\d+(\.\d+)*$/'],
            'title' => ['required', 'string', 'max:255'],
            'body' => ['nullable', 'string'],
            'concept' => ['nullable', 'string', 'max:50', 'regex:/^[a-z][a-z0-9_]*$/'],
        ]);

        $section->update([
            'number' => $data['number'] ?? null,
            'title' => $data['title'],
            'body' => $data['body'] ?? '',
            'concept' => $data['concept'] ?? null,
        ]);

        return redirect()->route('plans.show', $plan)->with('status', 'Section saved.');
    }

    public function destroy(IrPlan $plan, PlanSection $section): RedirectResponse
    {
        $section->delete();

        return redirect()->route('plans.show', $plan)->with('status', 'Section deleted.');
    }

    /**
     * The AI reads the sections without a plan concept and gives each one a concept.
     */
    public function tag(IrPlan $plan, PlanTagger $tagger): RedirectResponse
    {
        set_time_limit(0);
        try {
            $tagged = $tagger->tagUntagged($plan);
        } catch (AiException $e) {
            return redirect()->route('plans.show', $plan)->with('ai_error', $e->getMessage());
        }

        return redirect()->route('plans.show', $plan)
            ->with('status', "The AI gave plan concepts to $tagged sections. Check them. To change one, select \"Correct this section\".");
    }
}
