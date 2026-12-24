<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Feature;

use App\Services\Ai\AiException;
use App\Services\Ai\AnthropicImageProvider;
use App\Services\Ai\ImageProvider;
use App\Services\Ai\LocalImageProvider;
use App\Services\Ai\OpenAiCompatibleImageProvider;
use App\Services\Ai\OpenferenceImageProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\FakeImages;
use Tests\TestCase;

class ImageProviderTest extends TestCase
{
    public function test_the_setting_selects_the_image_provider(): void
    {
        config(['iron-table.images.provider' => 'local']);
        $this->assertInstanceOf(LocalImageProvider::class, app(ImageProvider::class));
        config(['iron-table.images.provider' => 'openference']);
        $this->assertInstanceOf(OpenferenceImageProvider::class, app(ImageProvider::class));
        config(['iron-table.images.provider' => 'openai_compatible']);
        $this->assertInstanceOf(OpenAiCompatibleImageProvider::class, app(ImageProvider::class));
        config(['iron-table.images.provider' => 'anthropic']);
        $this->assertInstanceOf(AnthropicImageProvider::class, app(ImageProvider::class));
    }

    public function test_a_cloud_image_provider_is_off_without_a_key(): void
    {
        $this->assertSame('anthropic', config('iron-table.images.provider'), 'Claude is the default image provider.');
        foreach ([['anthropic', '', false], ['anthropic', 'key', true], ['openference', '', false], ['local', '', true], ['', 'key', false]] as [$provider, $key, $on]) {
            config(['iron-table.images.provider' => $provider, 'iron-table.images.api_key' => $key]);
            $this->assertSame($on, ImageProvider::enabled(), "$provider with key '$key'");
        }
    }

    public function test_claude_draws_an_svg_that_becomes_a_png(): void
    {
        $images = new class('', 'key', 'claude-opus-5-6', 30) extends AnthropicImageProvider
        {
            public string $drawing = '';

            protected function svg(string $prompt): string
            {
                return $this->drawing;
            }
        };

        $images->drawing = '<svg xmlns="http://www.w3.org/2000/svg" width="1024" height="768" viewBox="0 0 1024 768">'
            .'<defs><linearGradient id="g"><stop offset="0" stop-color="#123"/><stop offset="1" stop-color="#456"/></linearGradient></defs>'
            .'<rect width="1024" height="768" fill="url(#g)"/><text x="40" y="80" font-family="DejaVu Sans" font-size="40" fill="#fff">From: it-support@example.com</text></svg>';
        $png = $images->generate('A phishing email on a laptop screen');
        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $png);
        $this->assertSame([1024, 768], array_slice((array) getimagesizefromstring($png), 0, 2));

        foreach ([
            '<svg xmlns="http://www.w3.org/2000/svg"><image href="file:///etc/passwd"/></svg>',
            '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><use xlink:href="other.svg#a"/></svg>',
            '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
            '<svg xmlns="http://www.w3.org/2000/svg"><rect fill="url(http://example.com/x)"/></svg>',
        ] as $svg) {
            $images->drawing = $svg;
            $this->assertImageError(fn () => $images->generate('x'), 'outside file or a script');
        }
        $images->drawing = 'I cannot draw this.';
        $this->assertImageError(fn () => $images->generate('x'), 'Claude gave no usable drawing.');
        $this->assertStringContainsString('not a photo', $images->notice());
    }

    public function test_an_openai_compatible_image_service_returns_the_b64_picture(): void
    {
        Http::fake(['api.openai.com/v1/images/generations' => Http::sequence()
            ->push(['data' => [['b64_json' => FakeImages::PNG]]])
            ->push(['data' => [['url' => 'https://example.com/x.png']]])
            ->push(['error' => ['message' => 'Invalid key']], 401),
        ]);
        $images = new OpenAiCompatibleImageProvider('https://api.openai.com/v1', 'customer-key', 'image-model', 30);

        $this->assertSame(FakeImages::png(), $images->generate('A badge reader with a red light'));
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer customer-key')
            && $request['model'] === 'image-model' && $request['prompt'] === 'A badge reader with a red light' && $request['n'] === 1);
        $this->assertImageError(fn () => $images->generate('x'), 'gave no picture (b64_json)');
        $this->assertImageError(fn () => $images->generate('x'), 'The image service refused the API key.');
        $this->assertImageError(fn () => (new OpenAiCompatibleImageProvider('https://api.openai.com/v1', 'k', '', 30))->generate('x'), 'Set AI_IMAGE_MODEL');
        $this->assertStringContainsString('api.openai.com', $images->notice());
    }

    public function test_the_local_server_gets_the_flux_settings_and_returns_a_png(): void
    {
        Http::fake(['images:1234/v1/images/generations' => Http::response(['created' => 1, 'data' => [['b64_json' => FakeImages::PNG]]])]);
        $images = new LocalImageProvider('http://images:1234', '', 'flux-2-klein-4b', 30);

        $this->assertSame(FakeImages::png(), $images->generate('An open door at night'));
        Http::assertSent(function (Request $request) {
            preg_match('#^An open door at night <sd_cpp_extra_args>(.+)</sd_cpp_extra_args>$#', $request['prompt'], $m);

            return $request['size'] === '512x512' && $request['output_format'] === 'png'
                && json_decode($m[1] ?? 'null', true) == ['sample_params' => ['sample_steps' => 4, 'guidance' => ['txt_cfg' => 1]]];
        });
    }

    public function test_the_local_server_errors_are_clear(): void
    {
        $images = new LocalImageProvider('http://images:1234', '', 'flux-2-klein-4b', 30);

        Http::fake(['*' => Http::failedConnection()]);
        $this->assertImageError(fn () => $images->generate('x'), 'docker compose --profile images up -d');
    }

    public function test_openference_returns_the_picture_from_the_chat_answer(): void
    {
        $dataUrl = 'data:image/png;base64,'.FakeImages::PNG;
        Http::fake(['api.openference.com/v1/chat/completions' => Http::sequence()
            ->push(['choices' => [['message' => ['content' => 'Here it is.', 'images' => [['type' => 'image_url', 'image_url' => ['url' => $dataUrl]]]]]]])
            ->push(['choices' => [['message' => ['content' => [['type' => 'text', 'text' => 'Here.'], ['type' => 'image_url', 'image_url' => ['url' => $dataUrl]]]]]]])
            ->push(['choices' => [['message' => ['content' => 'I cannot make pictures.']]]])
            ->push(['error' => ['message' => 'Invalid key']], 401),
        ]);
        $images = new OpenferenceImageProvider('https://api.openference.com/v1', 'customer-key', 'gemini-image', 30);

        $this->assertSame(FakeImages::png(), $images->generate('A USB stick in a car park'));
        $this->assertSame(FakeImages::png(), $images->generate('A USB stick in a car park'));
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer customer-key') && $request['model'] === 'gemini-image');
        $this->assertImageError(fn () => $images->generate('x'), 'openference.com gave no picture.');
        $this->assertImageError(fn () => $images->generate('x'), 'openference.com refused the API key.');
        $this->assertStringContainsString('does not say who runs the service', $images->notice());
    }

    private function assertImageError(callable $call, string $message): void
    {
        try {
            $call();
            $this->fail('No AiException');
        } catch (AiException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }
}
