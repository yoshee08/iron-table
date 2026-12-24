<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Services\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * A service with the OpenAI images endpoint (/images/generations), for
 * example OpenAI. The answer must contain the picture as b64_json.
 */
class OpenAiCompatibleImageProvider extends ImageProvider
{
    public function notice(): string
    {
        return 'Image service '.parse_url($this->baseUrl, PHP_URL_HOST)." (model {$this->model}). The picture prompt goes to that service.";
    }

    public function generate(string $prompt): string
    {
        if ($this->model === '') {
            throw new AiException('Set AI_IMAGE_MODEL to an image model of the image service.');
        }

        try {
            $response = Http::withToken($this->apiKey)->timeout($this->timeout)->post(rtrim($this->baseUrl, '/').'/images/generations', [
                'model' => $this->model,
                'prompt' => $prompt,
                'n' => 1,
                'size' => '1024x1024',
            ]);
        } catch (ConnectionException) {
            throw new AiException('IRon Table cannot reach the image service. Check AI_IMAGE_BASE_URL.');
        }

        if ($response->unauthorized()) {
            throw new AiException('The image service refused the API key. Check AI_IMAGE_API_KEY.');
        }
        if ($response->failed()) {
            throw new AiException('The image service returned an error: '.($response->json('error.message') ?? $response->status()));
        }
        $image = base64_decode((string) $response->json('data.0.b64_json'), true);
        if ($image === false || $image === '') {
            throw new AiException('The image service gave no picture (b64_json). Check AI_IMAGE_MODEL, or try again.');
        }

        return $image;
    }
}
