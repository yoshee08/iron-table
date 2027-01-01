<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Feature;

use App\Models\IrPlan;
use App\Models\PlanSection;
use App\Services\Ai\AiException;
use App\Services\Ai\ScenarioDrafter;
use App\Services\ScenarioChecker;
use Symfony\Component\Yaml\Yaml;
use Tests\FakeAi;
use Tests\TestCase;

class ScenarioDrafterTest extends TestCase
{
    public const OUTLINE = [
        'title' => 'Ransomware on the file server',
        'briefing' => 'It is Monday morning. Staff start work.',
        'storyline' => 'A stolen VPN password lets an attacker encrypt the file server. The team contains it and restores the files.',
        'objectives' => [['text' => 'Report the incident.', 'plan' => ['reporting_procedure']], ['text' => 'Contain the server.', 'plan' => []]],
        'injects' => [
            ['phase' => 'detection', 'title' => 'Files cannot be opened', 'notes' => 'Staff call the help desk.', 'plan' => ['reporting_procedure']],
            ['phase' => 'containment', 'title' => 'A ransom note appears', 'notes' => 'The encryption reaches the shares.', 'plan' => ['containment']],
            ['phase' => 'post-incident', 'title' => 'Backups are old', 'notes' => 'The recovery is slow.', 'plan' => []],
        ],
    ];

    public const FACTS = [
        'facts' => [
            ['name' => 'File Server', 'value' => 'FS-01'],
            ['name' => 'attacker_ip', 'value' => '198.51.100.7'],
            ['name' => 'bad name!', 'value' => ''],
        ],
        'times' => ['08:10', '08:45', '09:30'],
    ];

    /**
     * @return array<string, mixed>
     */
    private function started(): array
    {
        return (new ScenarioDrafter(new FakeAi([self::OUTLINE, self::FACTS])))->start('ransomware', 'beginner', 3);
    }

    /**
     * An IR plan that is not saved: a profile and three sections.
     */
    private function plan(): IrPlan
    {
        $plan = new IrPlan;
        $plan->profile = "role:\n  ciso:\n    name: Pat Example\n";
        $plan->setRelation('sections', collect([
            new PlanSection(['number' => '3', 'title' => 'Reporting', 'body' => 'Call the ISSO within 1 hour.', 'concept' => 'reporting_procedure']),
            new PlanSection(['number' => '4', 'title' => 'Containment', 'body' => 'Isolate the host from the network.', 'concept' => 'containment']),
            new PlanSection(['number' => '9', 'title' => 'Plan maintenance', 'body' => 'Review this plan each year.', 'concept' => null]),
        ]));

        return $plan;
    }

    public function test_the_first_steps_write_one_storyline_and_the_facts(): void
    {
        $scenario = $this->started();

        $this->assertSame('ransomware-on-the-file-server', $scenario['meta']['id']);
        $this->assertSame('0.1.0', $scenario['meta']['version']);
        $this->assertSame(['file_server' => 'FS-01', 'attacker_ip' => '198.51.100.7', 'inject_1_time' => '08:10', 'inject_2_time' => '08:45', 'inject_3_time' => '09:30'], $scenario['facts']);
        $this->assertSame(self::OUTLINE['storyline'], $scenario['storyline']);
        $this->assertSame([['text' => 'Report the incident.', 'plan' => ['reporting_procedure']], 'Contain the server.'], $scenario['objectives']);
        $this->assertSame([
            'id' => 'inj-2', 'phase' => 'containment', 'at' => '{{facts.inject_2_time}}', 'title' => 'A ransom note appears',
            'notes' => 'The encryption reaches the shares.', 'expected_plan' => ['containment'],
        ], $scenario['injects'][1]);
        $this->assertArrayNotHasKey('expected_plan', $scenario['injects'][2]);

        // The draft is a valid scenario and passes the consistency check.
        $checker = new ScenarioChecker;
        $this->assertSame([], $checker->check($checker->read(Yaml::dump($scenario, 10, 2)), [], ['reporting_procedure', 'containment'])['errors']);
    }

    public function test_the_storyline_is_built_on_the_ir_plan(): void
    {
        $outline = self::OUTLINE;
        $outline['injects'][2]['plan'] = ['lessons_learned'];
        $ai = new FakeAi([$outline]);

        // Only the concepts of the plan are allowed: lessons_learned is not in this plan.
        try {
            (new ScenarioDrafter($ai))->start('ransomware', 'beginner', 3, $this->plan());
            $this->fail('The answer with a concept that is not in the plan was accepted.');
        } catch (AiException) {
        }

        // The AI reads the plan text and the facts step gets the storyline.
        $this->assertStringContainsString("## 3 Reporting (plan concept: reporting_procedure)\nCall the ISSO within 1 hour.", $ai->requests[0]);
        $this->assertStringContainsString('## 9 Plan maintenance', $ai->requests[0]);
        $this->assertStringContainsString('detection, analysis, containment, eradication, recovery, post-incident', $ai->requests[0]);

        $ai = new FakeAi([self::OUTLINE, self::FACTS]);
        (new ScenarioDrafter($ai))->start('ransomware', 'beginner', 3, $this->plan());
        $this->assertStringContainsString('Storyline: '.self::OUTLINE['storyline'], $ai->requests[1]);
        $this->assertStringContainsString('2. [containment] A ransom note appears: The encryption reaches the shares.', $ai->requests[1]);
    }

    public function test_an_inject_follows_the_story_and_uses_the_tested_plan_sections(): void
    {
        $ai = new FakeAi([[
            'body' => 'Staff cannot open files on FS-01. The help desk calls {{org.role.ciso.name}}.',
            'questions' => ['Who do you call, and by when?', 'What severity is this?'],
            'expected_plan' => ['reporting_procedure'],
        ]]);
        $scenario = (new ScenarioDrafter($ai))->inject($this->started(), 0, $this->plan());

        // The fact value FS-01 goes back to its placeholder.
        $this->assertSame('Staff cannot open files on {{facts.file_server}}. The help desk calls {{org.role.ciso.name}}.', $scenario['injects'][0]['body']);
        $this->assertSame(['reporting_procedure'], $scenario['injects'][0]['expected_plan']);

        $request = $ai->requests[0];
        foreach ([
            '{{facts.file_server}} = FS-01',
            '{{org.role.ciso.name}}',
            'Storyline (for the moderators only, do not tell it): '.self::OUTLINE['storyline'],
            "[detection] Files cannot be opened\nWhat happens (moderator notes): Staff call the help desk.",
            'The next inject is: A ransom note appears.',
            'Call the ISSO within 1 hour.',
        ] as $text) {
            $this->assertStringContainsString($text, $request);
        }
        // Only the tested sections of the plan, and never the profile values.
        $this->assertStringNotContainsString('Isolate the host', $request);
        $this->assertStringNotContainsString('Pat Example', $request);
    }

    public function test_an_artifact_and_a_rubric_are_added(): void
    {
        $ai = new FakeAi([
            ['type' => 'log', 'title' => 'Firewall log', 'content' => "08:09 allow 198.51.100.7 -> FS-01 port 445\n"],
            ['items' => [['item' => 'The team reports to security', 'points' => 5], ['item' => 'The team isolates the server', 'points' => 0]]],
        ]);
        $drafter = new ScenarioDrafter($ai);
        $result = $drafter->rubric($drafter->artifact($this->started(), 0), 0, $this->plan());

        $this->assertSame("08:09 allow {{facts.attacker_ip}} -> {{facts.file_server}} port 445\n", $result['injects'][0]['artifacts'][0]['content']);
        $this->assertSame([['item' => 'The team reports to security', 'points' => 3], ['item' => 'The team isolates the server', 'points' => 1]], $result['rubric']['inj-1']);
        // The rubric checks what the plan requires.
        $this->assertStringContainsString('Call the ISSO within 1 hour.', end($ai->requests));
    }

    public function test_an_answer_in_the_wrong_format_is_refused(): void
    {
        $this->expectException(AiException::class);

        (new ScenarioDrafter(new FakeAi([['title' => 'Only a title']])))->start('phishing', 'beginner', 3);
    }
}
