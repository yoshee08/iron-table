<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Feature;

use App\Services\Ai\ImageProvider;
use App\Services\Ai\Provider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\FakeAi;
use Tests\FakeImages;
use Tests\TestCase;

class CheckAiTest extends TestCase
{
    use RefreshDatabase;

    private function inject(string $body): array
    {
        return ['body' => $body, 'questions' => ['Who do you call?'], 'expected_plan' => ['reporting_procedure']];
    }

    public function test_the_ai_check_runs_all_steps_and_makes_a_picture(): void
    {
        $ai = new FakeAi([
            ScenarioDrafterTest::OUTLINE,
            ScenarioDrafterTest::FACTS,
            $this->inject('Staff cannot open files.'),
            $this->inject('A ransom note appears on the screens.'),
            ['type' => 'email', 'title' => 'Help desk email', 'content' => 'Files do not open.'],
            ['title' => 'Locked screen', 'prompt' => 'A laptop screen in a dark office, seen from a distance.'],
            ['items' => [['item' => 'The team reports to security', 'points' => 2]]],
        ]);
        $images = new FakeImages;
        $this->app->instance(Provider::class, $ai);
        $this->app->instance(ImageProvider::class, $images);
        config(['iron-table.ai.enabled' => true, 'iron-table.images.provider' => 'local']);

        $this->artisan('iron-table:ai-check')
            ->expectsOutputToContain('Outline and facts')
            ->expectsOutputToContain('Check: There is no IR plan.')
            ->expectsOutputToContain('Corrections needed: 1.')
            ->expectsOutputToContain('Picture: image/png')
            ->expectsOutputToContain('OK: the AI settings work.')
            ->assertSuccessful();

        $this->assertCount(7, $ai->requests);
        $this->assertSame(['A laptop screen in a dark office, seen from a distance.'], $images->prompts);
    }

    public function test_an_ai_error_fails_the_check(): void
    {
        $this->app->instance(Provider::class, new FakeAi(['IRon Table cannot reach the local AI.']));
        config(['iron-table.ai.enabled' => false, 'iron-table.images.provider' => '']);

        $this->artisan('iron-table:ai-check')
            ->expectsOutputToContain('AI_ENABLED is false')
            ->expectsOutputToContain('The AI failed: IRon Table cannot reach the local AI.')
            ->assertFailed();
    }
}
