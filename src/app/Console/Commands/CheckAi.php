<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Console\Commands;

use App\Models\IrPlan;
use App\Services\Ai\AiException;
use App\Services\Ai\ImageProvider;
use App\Services\Ai\PlanTagger;
use App\Services\Ai\Provider;
use App\Services\Ai\ScenarioDrafter;
use App\Services\ScenarioChecker;
use Illuminate\Console\Command;

/**
 * Tests the AI settings: gives plan concepts to some plan sections (not saved),
 * writes one small scenario draft with all AI steps,
 * checks it, and makes one picture if an image provider is set (spec section 9).
 * It saves nothing.
 */
class CheckAi extends Command
{
    protected $signature = 'iron-table:ai-check';

    protected $description = 'Write a test scenario draft with the AI settings and check it';

    public function handle(Provider $ai, ScenarioChecker $checker): int
    {
        $this->line('Text AI: '.$ai->notice());
        if (! config('iron-table.ai.enabled')) {
            $this->warn('AI_ENABLED is false, so moderators do not see the AI buttons.');
        }

        $drafter = new ScenarioDrafter($ai);
        $plan = IrPlan::current();
        $concepts = $plan?->concepts() ?? [];
        $org = $plan?->profileValues() ?? [];
        if ($plan === null) {
            $this->warn('There is no IR plan, so the AI drafts without one.');
        }

        try {
            if ($plan !== null) {
                $tags = $this->step('Plan concepts', fn () => (new PlanTagger($ai))->tag($plan->sections->take(5)));
                $this->line('Plan concepts for the first 5 sections: '.(implode(', ', $tags) ?: 'none').' (not saved).');
            }
            $scenario = $this->step('Storyline, facts', fn () => $drafter->start('A phishing email leads to a stolen mailbox', 'beginner', 2, $plan));
            foreach (array_keys($scenario['injects']) as $n) {
                $scenario = $this->step('Inject '.($n + 1).' text', fn () => $drafter->inject($scenario, $n, $plan));
            }
            $scenario = $this->step('Artifact', fn () => $drafter->artifact($scenario, 0));
            $scenario = $this->step('Picture prompt', fn () => $drafter->picture($scenario, 0));
            $scenario = $this->step('Rubric', fn () => $drafter->rubric($scenario, 0, $plan));
        } catch (AiException $e) {
            $this->error('The AI failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $yaml = ScenarioChecker::dump($scenario);
        $this->newLine();
        $this->line($yaml);

        // A draft can need corrections: the moderator checks every step. Report, do not fail.
        $errors = $checker->check($checker->read($yaml), $org, $plan ? $concepts : null)['errors'];
        foreach ($errors as $error) {
            $this->warn('Check: '.$error);
        }
        $this->line('Corrections needed: '.count($errors).'.');

        if (ImageProvider::enabled()) {
            $images = app(ImageProvider::class);
            $this->line('Pictures: '.$images->notice());
            try {
                $prompt = (string) end($scenario['injects'][0]['artifacts'])['prompt'];
                $picture = $this->step('Picture', fn () => $images->generate($prompt));
            } catch (AiException $e) {
                $this->error('The picture failed: '.$e->getMessage());

                return self::FAILURE;
            }
            $type = finfo_buffer(finfo_open(FILEINFO_MIME_TYPE), $picture);
            if (! in_array($type, ['image/png', 'image/jpeg', 'image/webp'], true)) {
                $this->error("The picture is not an image ($type).");

                return self::FAILURE;
            }
            $this->line("Picture: $type, ".strlen($picture).' bytes.');
        }

        $this->info('OK: the AI settings work.');

        return self::SUCCESS;
    }

    /**
     * Run one AI step and show how long it took.
     *
     * @template T
     *
     * @param  callable(): T  $step
     * @return T
     */
    private function step(string $name, callable $step): mixed
    {
        $start = microtime(true);
        $result = $step();
        $this->line(sprintf('%-18s %5.1f s', $name, microtime(true) - $start));

        return $result;
    }
}
