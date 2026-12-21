<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Controllers;

use App\Models\Finding;
use App\Services\Csv;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * The corrective actions of all exercises (backlog B5): one page with the open and
 * overdue actions, and an export of all actions as POA&M rows.
 */
class ActionController
{
    public function index(): View
    {
        return view('actions', ['actions' => $this->actions()->where('status', 'open')->get()]);
    }

    public function export(): Response
    {
        $rows = $this->actions()->get()->map(fn (Finding $finding) => [
            'IRT-'.$finding->id,
            Finding::TYPES[$finding->type].': '.$finding->text,
            $finding->control,
            $finding->action,
            $finding->owner,
            $finding->created_at->toDateString(),
            $finding->due_date?->toDateString(),
            $finding->isOverdue() ? 'Overdue' : ucfirst($finding->status),
            $finding->exercise->title,
            $finding->documents,
            $finding->retest?->label(),
        ]);
        $csv = Csv::write(['id', 'weakness', 'control', 'corrective_action', 'owner', 'identified_on', 'due_date', 'status', 'source_exercise', 'documents_to_update', 'retested_in'], $rows);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="poam-'.today()->toDateString().'.csv"',
        ]);
    }

    /**
     * Findings with a corrective action, the earliest due date first.
     *
     * @return Builder<Finding>
     */
    private function actions(): Builder
    {
        return Finding::query()->with(['exercise', 'retest'])->whereNotNull('action')->orderBy('due_date')->orderBy('id');
    }
}
