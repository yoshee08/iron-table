<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Services\Ai;

/**
 * One image provider (spec section 14, image artifacts): Claude (drawings),
 * the local stable-diffusion.cpp server, openference.com or a service with
 * the OpenAI images endpoint.
 */
abstract class ImageProvider
{
    /**
     * Pictures are on when AI_IMAGE_PROVIDER is set. A cloud provider also
     * needs a key, so the default (Claude) stays off until the key is set.
     */
    public static function enabled(): bool
    {
        $provider = config('iron-table.images.provider');

        return $provider === 'local' || ($provider !== '' && config('iron-table.images.api_key') !== '');
    }

    public function __construct(
        protected string $baseUrl,
        protected string $apiKey,
        protected string $model,
        protected int $timeout,
    ) {}

    /**
     * What the moderator sees about the provider: where the picture prompt goes.
     */
    abstract public function notice(): string;

    /**
     * Make one picture. Returns the image file contents (PNG, JPEG or WebP).
     *
     * @throws AiException
     */
    abstract public function generate(string $prompt): string;
}
