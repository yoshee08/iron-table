<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Feature;

use App\Models\IrPlan;
use App\Models\Scenario;
use App\Models\User;
use App\Services\Ai\Provider;
use App\Services\ScenarioChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\FakeAi;
use Tests\TestCase;

class AiScenarioTest extends TestCase
{
    use RefreshDatabase;

    private User $moderator;

    protected function setUp(): void
    {
        parent::setUp();
        config(['iron-table.ai.enabled' => true]);
        $this->moderator = User::factory()->moderator()->withTwoFactor()->create();
    }

    /**
     * @param  list<array<string, mixed>|string>  $answers
     */
    private function ai(array $answers): FakeAi
    {
        $ai = new FakeAi($answers);
        $this->app->instance(Provider::class, $ai);

        return $ai;
    }

    /**
     * The current IR plan, with or without plan concepts.
     */
    private function plan(bool $concepts = true): IrPlan
    {
        $plan = IrPlan::query()->forceCreate(['version' => 1, 'title' => 'Example Corp IR Plan', 'file_name' => 'plan.md', 'file_path' => 'plans/plan.md']);
        foreach (['Reporting' => 'reporting_procedure', 'Containment' => 'containment', 'Plan maintenance' => null] as $title => $concept) {
            $plan->sections()->forceCreate([
                'position' => $plan->sections()->count(), 'title' => $title, 'body' => "Text about $title.", 'concept' => $concepts ? $concept : null,
            ]);
        }

        return $plan;
    }

    private function draft(): Scenario
    {
        if (IrPlan::current() === null) {
            $this->plan();
        }
        $this->ai([ScenarioDrafterTest::OUTLINE, ScenarioDrafterTest::FACTS]);
        $this->actingAs($this->moderator)->post('/scenarios/draft', ['incident' => 'ransomware', 'difficulty' => 'beginner', 'injects' => 3]);

        return Scenario::query()->latest('id')->firstOrFail();
    }

    public function test_ai_is_off_by_default(): void
    {
        config(['iron-table.ai.enabled' => false]);

        $this->actingAs($this->moderator)->get('/scenarios/draft')->assertForbidden();
        $this->actingAs($this->moderator)->get('/scenarios')->assertOk()->assertDontSee('Draft with AI');
    }

    public function test_a_moderator_drafts_a_scenario_and_writes_an_inject(): void
    {
        $this->ai([]);
        $this->actingAs($this->moderator)->get('/scenarios/draft')->assertOk()->assertSee('Test AI. The scenario text stays in the test.');

        $scenario = $this->draft();
        $this->assertSame(['ransomware-on-the-file-server', '0.1.0'], [$scenario->slug, $scenario->version]);
        $this->assertStringStartsWith('# Draft written with AI assistance.', $scenario->source);

        $this->ai([['body' => 'Files on FS-01 cannot be opened.', 'questions' => ['Who do you tell?'], 'expected_plan' => ['reporting_procedure']]]);
        $this->actingAs($this->moderator)->post("/scenarios/{$scenario->id}/ai/inj-1/inject")
            ->assertRedirect("/scenarios/{$scenario->id}#inj-1");

        $data = (new ScenarioChecker)->read($scenario->fresh()->source);
        $this->assertSame('Files on {{facts.file_server}} cannot be opened.', $data['injects'][0]['body']);
        $this->actingAs($this->moderator)->get("/scenarios/{$scenario->id}")->assertOk()
            ->assertSee('Files on FS-01 cannot be opened.')
            ->assertSee('Storyline (moderators only)')
            ->assertSee('Moderator notes:')
            ->assertSee('Write the rubric with AI');
    }

    public function test_the_ai_needs_the_ir_plan_and_gives_it_plan_concepts_first(): void
    {
        $this->ai(['The AI must not be called.']);
        $this->actingAs($this->moderator)->get('/scenarios/draft')->assertOk()->assertSee('There is no IR plan.');
        $this->actingAs($this->moderator)->post('/scenarios/draft', ['incident' => 'ransomware', 'difficulty' => 'beginner', 'injects' => 3])
            ->assertSessionHasErrors(['incident' => 'Upload the IR plan first. The AI builds the scenario on the plan.']);

        $plan = $this->plan(concepts: false);
        $ai = $this->ai([
            ['sections' => [['n' => 1, 'concept' => 'reporting_procedure'], ['n' => 2, 'concept' => 'containment'], ['n' => 3, 'concept' => 'none']]],
            ScenarioDrafterTest::OUTLINE,
            ScenarioDrafterTest::FACTS,
        ]);
        $this->actingAs($this->moderator)->post('/scenarios/draft', ['incident' => 'ransomware', 'difficulty' => 'beginner', 'injects' => 3])
            ->assertSessionHas('status', fn (string $status) => str_starts_with($status, 'The AI gave plan concepts to 2 sections of the IR plan.'));

        $this->assertSame(['reporting_procedure', 'containment'], $plan->fresh()->concepts());
        $this->assertStringContainsString('Text about Containment.', $ai->requests[1]);
        $this->assertStringContainsString('(plan concept: containment)', $ai->requests[1]);
    }

    public function test_a_moderator_gives_plan_concepts_with_ai(): void
    {
        $plan = $this->plan(concepts: false);
        $plan->sections()->where('title', 'Reporting')->update(['concept' => 'reporting_by_hand']);
        $ai = $this->ai([['sections' => [['n' => 1, 'concept' => 'containment'], ['n' => 2, 'concept' => 'lessons_learned']]]]);

        $this->actingAs($this->moderator)->get("/plans/{$plan->id}")->assertOk()->assertSee('Give plan concepts with AI');
        $this->actingAs($this->moderator)->post("/plans/{$plan->id}/concepts")
            ->assertRedirect("/plans/{$plan->id}")
            ->assertSessionHas('status', 'The AI gave plan concepts to 2 sections. Check them. To change one, select "Correct this section".');

        // A concept that a moderator set stays, and the AI does not see that section.
        $this->assertSame(['Reporting' => 'reporting_by_hand', 'Containment' => 'containment', 'Plan maintenance' => 'lessons_learned'], $plan->sections()->pluck('concept', 'title')->all());
        $this->assertStringNotContainsString('Text about Reporting.', $ai->requests[0]);
        $this->assertStringContainsString("1. Containment\nText about Containment.", $ai->requests[0]);

        $this->ai(['The AI is down.']);
        $plan->sections()->update(['concept' => null]);
        $this->actingAs($this->moderator)->post("/plans/{$plan->id}/concepts")->assertSessionHas('ai_error', 'The AI is down.');
        $this->actingAs(User::factory()->create())->post("/plans/{$plan->id}/concepts")->assertForbidden();
        $this->actingAs(User::factory()->create())->get("/plans/{$plan->id}")->assertOk()->assertDontSee('Give plan concepts with AI');
    }

    public function test_the_same_title_gets_a_new_id(): void
    {
        $this->draft();
        $this->assertSame('ransomware-on-the-file-server-2', $this->draft()->slug);
    }

    public function test_an_ai_error_changes_nothing(): void
    {
        $scenario = $this->draft();
        $this->ai(['IRon Table cannot reach the local AI.']);

        $this->actingAs($this->moderator)->post("/scenarios/{$scenario->id}/ai/inj-2/artifact")
            ->assertSessionHas('ai_error', 'IRon Table cannot reach the local AI.');
        $this->assertSame($scenario->source, $scenario->fresh()->source);

        $this->ai(['The AI is down.']);
        $this->actingAs($this->moderator)->post('/scenarios/draft', ['incident' => 'phishing', 'difficulty' => 'beginner', 'injects' => 3])
            ->assertSessionHasErrors(['incident' => 'The AI is down.']);
    }

    public function test_only_moderators_use_ai_and_only_on_real_injects(): void
    {
        $scenario = $this->draft();

        $this->actingAs($this->moderator)->post("/scenarios/{$scenario->id}/ai/inj-9/inject")->assertNotFound();
        $this->actingAs($this->moderator)->post("/scenarios/{$scenario->id}/ai/inj-1/delete")->assertNotFound();
        $this->actingAs(User::factory()->create())->post("/scenarios/{$scenario->id}/ai/inj-1/inject")->assertForbidden();
    }
}
