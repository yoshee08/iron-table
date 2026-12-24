<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * IRon Table settings. Values come from .env (see .env.example).
 */

return [

    /*
     * The first administrator account (spec section 11.3, item 5).
     * The app container creates it on the first start, only when the
     * users table is empty. scripts/setup.sh writes these values.
     */
    'initial_admin' => [
        'name' => env('INITIAL_ADMIN_NAME', 'Administrator'),
        'email' => env('INITIAL_ADMIN_EMAIL'),
        'password' => env('INITIAL_ADMIN_PASSWORD'),
    ],

    /*
     * Retention (spec SEC-07): the application deletes an exercise and all its
     * records this many days after the session ended (or after the last change,
     * if the session never ended). 0 = keep all exercises. The audit log is kept.
     */
    'retention_days' => (int) env('RETENTION_DAYS', 0),

    /*
     * AI assistance (spec section 9). Off by default. The provider is
     * anthropic (Claude, the default), ollama (local) or openai_compatible
     * (for example DeepSeek). An empty model uses the default model of the provider.
     */
    'ai' => [
        'enabled' => (bool) env('AI_ENABLED', false),
        'provider' => env('AI_PROVIDER', 'anthropic'),
        'base_url' => (string) env('AI_BASE_URL', ''),
        'api_key' => (string) env('AI_API_KEY', ''),
        'model' => (string) env('AI_MODEL', ''),
        'timeout' => (int) env('AI_TIMEOUT', 180),
    ],

    /*
     * AI pictures for picture artifacts. Off when AI_IMAGE_PROVIDER is empty.
     * anthropic (the default): Claude draws an illustration (SVG to PNG).
     * local: the "images" container (FLUX.2 klein on the CPU, compose profile
     * "images"). openference: openference.com. openai_compatible: a service
     * with the OpenAI images endpoint. Cloud providers need a key: with Claude
     * for text and pictures and AI_ENABLED=true, an empty AI_IMAGE_API_KEY
     * uses AI_API_KEY.
     */
    'images' => [
        'provider' => (string) env('AI_IMAGE_PROVIDER', 'anthropic'),
        'base_url' => (string) env('AI_IMAGE_BASE_URL', ''),
        'api_key' => (string) (env('AI_IMAGE_API_KEY') ?: (env('AI_ENABLED', false) && env('AI_IMAGE_PROVIDER', 'anthropic') === 'anthropic' && env('AI_PROVIDER', 'anthropic') === 'anthropic' ? env('AI_API_KEY', '') : '')),
        'model' => (string) env('AI_IMAGE_MODEL', ''),
        'timeout' => (int) env('AI_IMAGE_TIMEOUT', 1800),
    ],

];
