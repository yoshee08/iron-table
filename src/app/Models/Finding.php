<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A strength, a weakness or a plan gap, with an optional corrective action (backlog B5).
 */
class Finding extends Model
{
    public const TYPES = ['strength' => 'Strength', 'weakness' => 'Weakness', 'plan_gap' => 'Plan gap'];

    protected function casts(): array
    {
        return ['due_date' => 'date'];
    }

    /**
     * @return BelongsTo<Exercise, $this>
     */
    public function exercise(): BelongsTo
    {
        return $this->belongsTo(Exercise::class);
    }

    /**
     * The later exercise that tested the corrective action again.
     *
     * @return BelongsTo<Exercise, $this>
     */
    public function retest(): BelongsTo
    {
        return $this->belongsTo(Exercise::class, 'retest_exercise_id');
    }

    /**
     * An open action is overdue from the day after its due date.
     */
    public function isOverdue(): bool
    {
        return $this->status === 'open' && $this->due_date?->lt(today()) === true;
    }
}
