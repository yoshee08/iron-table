<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Services\Ai;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\RateLimitException;

/**
 * One request to Claude through the official Anthropic PHP SDK, for the text
 * AI and for pictures. Structured outputs make the answer match the schema.
 * Server-side fallback retries on another model if the requested model declines.
 * The class sets $apiKey, $baseUrl and $model.
 */
trait CallsClaude
{
    /**
     * @param  array<string, mixed>  $schema
     *
     * @throws AiException
     */
    protected function claude(string $instructions, string $request, array $schema): string
    {
        $client = new Client(apiKey: $this->apiKey ?: null, baseUrl: $this->baseUrl ?: null);

        try {
            $message = $client->beta->messages->create(
                model: $this->model,
                maxTokens: 16000,
                system: $instructions,
                messages: [['role' => 'user', 'content' => $request]],
                outputConfig: [
                    'effort' => 'medium',
                    'format' => ['type' => 'json_schema', 'schema' => self::closed($schema)],
                ],
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
            );
        } catch (AuthenticationException) {
            throw new AiException('Anthropic refused the API key. Check AI_API_KEY (pictures: AI_IMAGE_API_KEY).');
        } catch (RateLimitException) {
            throw new AiException('Anthropic is busy or the rate limit is reached. Try again in a minute.');
        } catch (APIStatusException $e) {
            throw new AiException('Anthropic returned an error: '.$e->getMessage());
        } catch (APIConnectionException) {
            throw new AiException('IRon Table cannot reach Anthropic. Check the network connection of the server.');
        }

        if ($message->stopReason === 'refusal') {
            throw new AiException('Claude declined this request. Change the text, or write this part yourself.');
        }
        if ($message->stopReason === 'schema_enforcement_failed') {
            throw new AiException('The AI gave an answer in the wrong format. Try again, or write this part yourself.');
        }
        if ($message->stopReason === 'max_tokens') {
            throw new AiException('The answer of Claude was too long. Try again.');
        }
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                return $block->text;
            }
        }

        throw new AiException('Claude gave no answer. Try again.');
    }

    /**
     * Claude needs "additionalProperties": false on each object of the schema.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public static function closed(array $schema): array
    {
        if (($schema['type'] ?? null) === 'object') {
            $schema['additionalProperties'] = false;
            $schema['properties'] = array_map(self::closed(...), $schema['properties'] ?? []);
        }
        if (isset($schema['items'])) {
            $schema['items'] = self::closed($schema['items']);
        }

        return $schema;
    }
}
