<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Services\Ai;

use App\Models\IrPlan;
use Illuminate\Support\Str;

/**
 * Writes a scenario draft from the IR plan (spec section 9.2). First the AI
 * writes one storyline: a single incident from the first sign to the lessons
 * learned, with one inject for each step. Then the facts, then the text of
 * each inject, an artifact or a rubric, one small step at a time, so that a
 * small local model can do it. The moderator checks each step.
 *
 * The AI reads the text of the IR plan. It gets only the names of the
 * {{org.*}} placeholders, never the organization profile values.
 */
class ScenarioDrafter
{
    private const INSTRUCTIONS = <<<'TEXT'
        You write one part of an incident response tabletop exercise for IRon Table.
        The exercise tests the organization's own IR plan.
        Rules:
        - Write short, clear sentences in the present tense.
        - Use only fictional people, systems and addresses. Never use a real company name.
        - Do only the task in the request. Answer only with JSON.
        TEXT;

    private const ARTIFACT_TYPES = ['email', 'log', 'ticket', 'chat', 'report'];

    /** The IR phases of the storyline, in order (NIST SP 800-61). */
    public const PHASES = ['detection', 'analysis', 'containment', 'eradication', 'recovery', 'post-incident'];

    /** The most plan text in one request (characters): the whole plan for the storyline, the tested parts for one step. */
    private const PLAN_LIMIT = 40000;

    private const STEP_PLAN_LIMIT = 12000;

    public function __construct(private Provider $ai) {}

    /**
     * Steps 1 and 2: the storyline and the facts. Returns a new scenario.
     *
     * @return array<string, mixed>
     */
    public function start(string $incident, string $difficulty, int $injects, ?IrPlan $plan = null): array
    {
        $concepts = $this->concepts($plan);
        $phases = implode(', ', self::PHASES);

        $story = $this->ai->json(self::INSTRUCTIONS, <<<TEXT
            Task: design ONE incident for a tabletop exercise and follow it from the first sign to the lessons learned.
            Incident type: $incident
            Difficulty: $difficulty
            The IR plan of the organization:
            <plan>
            {$this->planText($plan, null, self::PLAN_LIMIT)}
            </plan>
            Rules for the story:
            - It is one incident with one cause. Each inject follows from the inject before it: it shows what happens next,
              partly because of what the team did or did not do.
            - The injects go through these IR phases in this order: $phases. A phase can have more than one inject,
              and short exercises can join phases. The last inject is post-incident: external reporting and lessons learned.
            - Make the team use its plan: internal reporting, the severity rating, the roles, the containment decisions,
              the evidence, the external reports and their deadlines, the recovery and the lessons-learned review.
              Use the names of the roles, steps, severity levels and deadlines in the plan. Do not copy the names of people.
            Give:
            - title
            - briefing: 2 or 3 sentences that the participants read at the start: the normal situation before the first sign.
              Do not tell the cause.
            - storyline: for the moderators only, 4 to 8 sentences: the cause, what the attacker or the fault does,
              how the incident grows and how it ends.
            - objectives: 2 to 4 things that the exercise tests, each with the plan concepts that it tests.
            - injects: exactly $injects, in time order. Each has its phase, a title, notes for the moderators
              (1 to 3 sentences: what happens, why it follows from the inject before it, and what the plan expects the team to do)
              and the plan concepts that it tests.
            TEXT, [
            'type' => 'object',
            'properties' => [
                'title' => ['type' => 'string'],
                'briefing' => ['type' => 'string'],
                'storyline' => ['type' => 'string'],
                'objectives' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => ['text' => ['type' => 'string'], 'plan' => $this->conceptSchema($concepts)],
                    'required' => ['text', 'plan'],
                ]],
                'injects' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'phase' => ['type' => 'string', 'enum' => self::PHASES],
                        'title' => ['type' => 'string'],
                        'notes' => ['type' => 'string'],
                        'plan' => $this->conceptSchema($concepts),
                    ],
                    'required' => ['phase', 'title', 'notes', 'plan'],
                ]],
            ],
            'required' => ['title', 'briefing', 'storyline', 'objectives', 'injects'],
        ]);

        $steps = array_slice($story['injects'], 0, $injects);
        $list = implode("\n", array_map(
            fn ($n, $step) => ($n + 1).". [{$step['phase']}] {$step['title']}: {$step['notes']}",
            array_keys($steps), $steps,
        ));

        $answer = $this->ai->json(self::INSTRUCTIONS, <<<TEXT
            Task: write the facts of this exercise. Facts are the single source of truth: host names, IP addresses,
            account names, people (by job title) and the root cause.
            Title: {$story['title']}
            Storyline: {$story['storyline']}
            Injects:
            $list
            Give 5 to 8 facts. Each name uses lowercase letters and underscores, for example victim_host.
            Also give one time (HH:MM, 24-hour clock) for each inject, in the same order. Each time is later than the time before it.
            TEXT, [
            'type' => 'object',
            'properties' => [
                'facts' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => ['name' => ['type' => 'string'], 'value' => ['type' => 'string']],
                    'required' => ['name', 'value'],
                ]],
                'times' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
            'required' => ['facts', 'times'],
        ]);

        $facts = [];
        foreach ($answer['facts'] as $fact) {
            $name = trim((string) preg_replace('/[^a-z0-9_]+/', '_', strtolower($fact['name'])), '_');
            if (preg_match('/^[a-z]/', $name) && ! isset($facts[$name]) && trim($fact['value']) !== '') {
                $facts[$name] = trim($fact['value']);
            }
        }

        $scenario = [
            'meta' => [
                'id' => Str::limit(Str::slug($story['title']), 80, '') ?: 'ai-draft',
                'title' => Str::limit($story['title'], 200, ''),
                'version' => '0.1.0',
                'author' => 'AI draft - check every part',
                'duration_minutes' => 60,
                'difficulty' => $difficulty,
            ],
            'objectives' => array_map(fn (array $objective) => $objective['plan'] === []
                ? $objective['text']
                : ['text' => $objective['text'], 'plan' => array_values(array_unique($objective['plan']))], $story['objectives']),
            'facts' => $facts,
            'briefing' => $story['briefing'],
            'storyline' => $story['storyline'],
            'injects' => [],
        ];
        foreach ($steps as $n => $step) {
            $time = 'inject_'.($n + 1).'_time';
            $scenario['facts'][$time] = $answer['times'][$n] ?? '';
            $scenario['injects'][] = array_filter([
                'id' => 'inj-'.($n + 1),
                'phase' => $step['phase'],
                'at' => '{{facts.'.$time.'}}',
                'title' => $step['title'],
                'notes' => $step['notes'],
                'expected_plan' => array_values(array_unique(array_slice($step['plan'], 0, 3))),
            ], fn ($value) => $value !== [] && $value !== '');
        }

        return $scenario;
    }

    /**
     * Step 3: the text, the questions and the expected plan concepts of one inject.
     * The AI reads the storyline, the earlier injects and the parts of the plan that the inject tests.
     *
     * @param  array<string, mixed>  $scenario
     * @return array<string, mixed>
     */
    public function inject(array $scenario, int $n, ?IrPlan $plan = null): array
    {
        $inject = $scenario['injects'][$n];
        $before = implode("\n", array_map(
            fn (array $earlier) => '- '.$earlier['title'].(isset($earlier['body']) ? ': '.$earlier['body'] : ''),
            array_slice($scenario['injects'], 0, $n),
        )) ?: '(none - this is the first inject)';
        $next = isset($scenario['injects'][$n + 1]) ? 'The next inject is: '.$scenario['injects'][$n + 1]['title'].'. Lead to it, but do not tell it.' : 'This is the last inject.';
        $placeholders = array_keys($plan?->profileValues() ?? []);
        $org = $placeholders === [] ? '(none)' : implode(', ', array_map(fn ($name) => '{{'.$name.'}}', $placeholders));
        $concepts = $this->concepts($plan);
        $conceptList = implode(', ', $concepts);

        $answer = $this->ai->json(self::INSTRUCTIONS, <<<TEXT
            Task: write the text that participants see for one inject, and 2 or 3 questions for them.
            Scenario: {$scenario['meta']['title']}
            Briefing: {$scenario['briefing']}
            {$this->story($scenario)}
            Facts:
            {$this->factList($scenario)}
            Earlier injects (the participants know these):
            $before
            This inject: {$this->about($inject)}
            $next
            The parts of the IR plan that this inject tests:
            <plan>
            {$this->planText($plan, $inject['expected_plan'] ?? null, self::STEP_PLAN_LIMIT)}
            </plan>
            Write 2 to 4 sentences that follow from the earlier injects. Tell only what the participants can know now.
            To use a fact, write its placeholder, for example {{facts.victim_host}}. Do not write the value.
            To name the organization or a person in it, use one of these placeholders: $org
            The questions make the team use its plan: its steps, roles, severity levels and deadlines. Use the words of the plan.
            Also choose 1 or 2 plan concepts that the participants must use, from: $conceptList
            TEXT, [
            'type' => 'object',
            'properties' => [
                'body' => ['type' => 'string'],
                'questions' => ['type' => 'array', 'items' => ['type' => 'string']],
                'expected_plan' => $this->conceptSchema($concepts),
            ],
            'required' => ['body', 'questions', 'expected_plan'],
        ]);

        $scenario['injects'][$n]['body'] = $this->useFacts($scenario, $answer['body']);
        $scenario['injects'][$n]['questions'] = array_slice($answer['questions'], 0, 3);
        $scenario['injects'][$n]['expected_plan'] = array_values(array_unique(array_slice($answer['expected_plan'], 0, 3)));

        return $scenario;
    }

    /**
     * Step 4: one artifact (email, log, ticket, chat or report) for one inject.
     *
     * @param  array<string, mixed>  $scenario
     * @return array<string, mixed>
     */
    public function artifact(array $scenario, int $n): array
    {
        $inject = $scenario['injects'][$n];
        $body = $inject['body'] ?? '(no text yet)';

        $answer = $this->ai->json(self::INSTRUCTIONS, <<<TEXT
            Task: write one artifact that participants receive with this inject: an email, a log extract, a help desk ticket,
            a chat message or a short report. Keep it under 15 lines. It must agree with the storyline and the facts.
            {$this->story($scenario)}
            Facts:
            {$this->factList($scenario)}
            Inject: {$this->about($inject)}
            Inject text: $body
            To use a fact, write its placeholder, for example {{facts.victim_host}}. Do not write the value.
            TEXT, [
            'type' => 'object',
            'properties' => [
                'type' => ['type' => 'string', 'enum' => self::ARTIFACT_TYPES],
                'title' => ['type' => 'string'],
                'content' => ['type' => 'string'],
            ],
            'required' => ['type', 'title', 'content'],
        ]);

        $scenario['injects'][$n]['artifacts'][] = [
            'type' => $answer['type'],
            'title' => $answer['title'],
            'content' => $this->useFacts($scenario, $answer['content']),
        ];

        return $scenario;
    }

    /**
     * A picture artifact for one inject: the AI writes the title and the image prompt.
     * The image provider makes the picture later.
     *
     * @param  array<string, mixed>  $scenario
     * @return array<string, mixed>
     */
    public function picture(array $scenario, int $n): array
    {
        $inject = $scenario['injects'][$n];
        $body = $inject['body'] ?? '(no text yet)';

        $answer = $this->ai->json(self::INSTRUCTIONS, <<<TEXT
            Task: describe one photo that participants see with this inject, for example a door that is open,
            a USB stick on the ground or a laptop screen from a distance.
            Facts:
            {$this->factList($scenario)}
            Inject: {$this->about($inject)}
            Inject text: $body
            Give a short title and an image prompt of 1 to 3 sentences: the scene, the place, the light and the camera view.
            The photo must not contain readable text, logos, real brands or recognizable people.
            TEXT, [
            'type' => 'object',
            'properties' => ['title' => ['type' => 'string'], 'prompt' => ['type' => 'string']],
            'required' => ['title', 'prompt'],
        ]);

        $scenario['injects'][$n]['artifacts'][] = ['type' => 'image', 'title' => $answer['title'], 'prompt' => $answer['prompt']];

        return $scenario;
    }

    /**
     * Step 5: the rubric items of one inject, from what the plan requires.
     *
     * @param  array<string, mixed>  $scenario
     * @return array<string, mixed>
     */
    public function rubric(array $scenario, int $n, ?IrPlan $plan = null): array
    {
        $inject = $scenario['injects'][$n];
        $body = $inject['body'] ?? '(no text yet)';
        $concepts = implode(', ', $inject['expected_plan'] ?? []) ?: '(none)';

        $answer = $this->ai->json(self::INSTRUCTIONS, <<<TEXT
            Task: write 2 or 3 scoring items for this inject. Each item is one action that a moderator can see the team do.
            Each item checks one thing that the IR plan requires, for example the role to tell, the channel,
            the severity level or a deadline. Use the words of the plan. Give each item 1, 2 or 3 points.
            Inject: {$this->about($inject)}
            Inject text: $body
            Plan concepts that the team must use: $concepts
            The parts of the IR plan that this inject tests:
            <plan>
            {$this->planText($plan, $inject['expected_plan'] ?? null, self::STEP_PLAN_LIMIT)}
            </plan>
            TEXT, [
            'type' => 'object',
            'properties' => [
                'items' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => ['item' => ['type' => 'string'], 'points' => ['type' => 'integer']],
                    'required' => ['item', 'points'],
                ]],
            ],
            'required' => ['items'],
        ]);

        $scenario['rubric'][$inject['id']] = array_map(
            fn (array $item) => ['item' => $item['item'], 'points' => max(1, min(3, $item['points']))],
            array_slice($answer['items'], 0, 3),
        );

        return $scenario;
    }

    /**
     * The plan concepts that the AI can choose: those of the plan, or the standard list if the plan has none.
     *
     * @return list<string>
     */
    private function concepts(?IrPlan $plan): array
    {
        return $plan?->concepts() ?: array_keys(PlanTagger::CONCEPTS);
    }

    /**
     * @param  list<string>  $concepts
     * @return array<string, mixed>
     */
    private function conceptSchema(array $concepts): array
    {
        return ['type' => 'array', 'items' => ['type' => 'string', 'enum' => $concepts]];
    }

    /**
     * The text of the IR plan for the AI: the sections with the given plan concepts and the roles,
     * or all sections. Long sections are shortened so that the text stays under the limit.
     *
     * @param  list<string>|null  $concepts
     */
    private function planText(?IrPlan $plan, ?array $concepts, int $limit): string
    {
        $sections = $plan?->sections ?? collect();
        if ($sections->isEmpty()) {
            return '(There is no IR plan. Use common incident response practice, for example NIST SP 800-61.)';
        }
        if ($concepts !== null) {
            $tested = $sections->filter(fn ($section) => in_array($section->concept, [...$concepts, 'roles_responsibilities'], true));
            $sections = $tested->isEmpty() ? $sections : $tested;
        }

        $each = max(300, intdiv($limit, $sections->count()));

        return $sections->map(fn ($section) => '## '.trim($section->number.' '.$section->title)
            .($section->concept ? " (plan concept: {$section->concept})" : '')."\n"
            .Str::limit(trim((string) $section->body), $each))->implode("\n\n");
    }

    /**
     * The storyline for the moderators, if the scenario has one.
     *
     * @param  array<string, mixed>  $scenario
     */
    private function story(array $scenario): string
    {
        return isset($scenario['storyline']) ? "Storyline (for the moderators only, do not tell it): {$scenario['storyline']}" : '';
    }

    /**
     * An inject for the AI: its phase, title and moderator notes.
     *
     * @param  array<string, mixed>  $inject
     */
    private function about(array $inject): string
    {
        return (isset($inject['phase']) ? "[{$inject['phase']}] " : '').$inject['title']
            .(isset($inject['notes']) ? "\nWhat happens (moderator notes): {$inject['notes']}" : '');
    }

    /**
     * @param  array<string, mixed>  $scenario
     */
    private function factList(array $scenario): string
    {
        $lines = [];
        foreach ($scenario['facts'] ?? [] as $name => $value) {
            $lines[] = "- {{facts.$name}} = $value";
        }

        return implode("\n", $lines) ?: '(none)';
    }

    /**
     * A small model sometimes writes a fact value instead of its placeholder.
     * Put the placeholder back, so that the facts stay the single source of truth.
     *
     * @param  array<string, mixed>  $scenario
     */
    private function useFacts(array $scenario, string $text): string
    {
        $facts = array_filter(array_map('strval', $scenario['facts'] ?? []), fn (string $value) => mb_strlen($value) >= 3);
        uasort($facts, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));

        foreach ($facts as $name => $value) {
            $text = (string) preg_replace('/(?<![\w.:{])'.preg_quote($value, '/').'(?![\w:}]|\.\d)/', '{{facts.'.$name.'}}', $text);
        }

        return $text;
    }
}
