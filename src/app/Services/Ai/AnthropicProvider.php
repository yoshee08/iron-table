<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Services\Ai;

/**
 * Claude, through the official Anthropic PHP SDK (the default provider).
 */
class AnthropicProvider extends Provider
{
    use CallsClaude;

    public function notice(): string
    {
        return "Claude (Anthropic, model {$this->model}). The scenario text goes to Anthropic. The IR plan and the organization profile values do not.";
    }

    protected function send(string $instructions, string $request, array $schema): string
    {
        return $this->claude($instructions, $request, $schema);
    }
}
