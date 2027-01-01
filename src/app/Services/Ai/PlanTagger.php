<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Services\Ai;

use App\Models\IrPlan;
use App\Models\PlanSection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The AI reads the sections of the IR plan and gives each section a plan
 * concept (spec section 9.2). Scenarios use the concepts to name the parts of
 * the plan that an inject tests. The moderator can correct each tag.
 */
class PlanTagger
{
    /** The plan concepts that the AI can choose, with what each one means. */
    public const CONCEPTS = [
        'roles_responsibilities' => 'the IR team, its roles and what each role does',
        'reporting_procedure' => 'how staff report a suspected incident inside the organization',
        'severity_table' => 'how to rate the severity or priority of an incident',
        'detection_analysis' => 'how to detect, triage and analyze an incident',
        'evidence_handling' => 'how to collect and keep evidence (chain of custody)',
        'containment' => 'how to contain an incident',
        'eradication' => 'how to remove the cause of an incident',
        'recovery' => 'how to restore systems and normal work',
        'communication' => 'internal communication, stakeholders and contact lists',
        'external_reporting' => 'reports to customers, government, regulators or law enforcement, and their deadlines',
        'lessons_learned' => 'the review after an incident and the updates to the plan',
    ];

    private const INSTRUCTIONS = <<<'TEXT'
        You help prepare incident response tabletop exercises for IRon Table.
        Do only the task in the request. Answer only with JSON.
        TEXT;

    /** Sections in one request, so that a small local model can do it. */
    private const BATCH = 20;

    public function __construct(private Provider $ai) {}

    /**
     * Returns the plan concept for each section that has one: section id => concept.
     * It saves nothing.
     *
     * @param  Collection<int, PlanSection>  $sections
     * @return array<int, string>
     *
     * @throws AiException
     */
    public function tag(Collection $sections): array
    {
        $concepts = implode("\n", array_map(fn ($name, $meaning) => "- $name: $meaning", array_keys(self::CONCEPTS), self::CONCEPTS));
        $tags = [];

        foreach ($sections->values()->chunk(self::BATCH) as $chunk) {
            $chunk = $chunk->values();
            $list = '';
            foreach ($chunk as $i => $section) {
                $body = Str::limit(trim((string) preg_replace('/\s+/', ' ', (string) $section->body)), 600);
                $list .= ($i + 1).'. '.trim($section->number.' '.$section->title)."\n$body\n\n";
            }

            $answer = $this->ai->json(self::INSTRUCTIONS, <<<TEXT
                Task: read these sections of an incident response plan. For each section, choose the one plan concept
                that the section is mainly about, or none.
                Plan concepts:
                $concepts
                Sections:
                $list
                Give one answer for each section, with the number of the section.
                TEXT, [
                'type' => 'object',
                'properties' => [
                    'sections' => ['type' => 'array', 'items' => [
                        'type' => 'object',
                        'properties' => [
                            'n' => ['type' => 'integer'],
                            'concept' => ['type' => 'string', 'enum' => [...array_keys(self::CONCEPTS), 'none']],
                        ],
                        'required' => ['n', 'concept'],
                    ]],
                ],
                'required' => ['sections'],
            ]);

            foreach ($answer['sections'] as $item) {
                $section = $chunk[$item['n'] - 1] ?? null;
                if ($section !== null && $item['concept'] !== 'none') {
                    $tags[$section->id] = $item['concept'];
                }
            }
        }

        return $tags;
    }

    /**
     * Tag the sections of the plan that have no plan concept. A concept that a
     * moderator set stays. Returns the number of sections that got a concept.
     *
     * @throws AiException
     */
    public function tagUntagged(IrPlan $plan): int
    {
        $untagged = $plan->sections->filter(fn (PlanSection $section) => ($section->concept ?? '') === '');
        if ($untagged->isEmpty()) {
            return 0;
        }

        $tags = $this->tag($untagged);
        foreach ($untagged as $section) {
            if (isset($tags[$section->id])) {
                $section->update(['concept' => $tags[$section->id]]);
            }
        }

        return count($tags);
    }
}
