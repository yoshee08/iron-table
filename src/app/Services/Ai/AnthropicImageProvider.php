<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Services\Ai;

use Illuminate\Support\Facades\Process;

/**
 * Claude does not make photos. It draws the picture as SVG (an illustration
 * with shapes and text), and rsvg-convert turns the SVG into a PNG. Only the
 * PNG is kept, so no SVG code reaches a browser.
 */
class AnthropicImageProvider extends ImageProvider
{
    use CallsClaude;

    private const INSTRUCTIONS = <<<'TEXT'
        You draw one picture for an incident response tabletop exercise.
        Write one complete SVG document with width="1024" height="768" and viewBox="0 0 1024 768".
        Draw a clear, realistic-looking illustration: the scene, the place, the light and the view in the prompt.
        A screen, an email or a message can contain short readable text with fictional names and addresses.
        Use only shapes, paths, gradients and text. Do not use <image>, <script>, <foreignObject>, links, CSS imports or outside files.
        Do not draw logos, real brands or recognizable people.
        TEXT;

    /** An SVG larger than this is not a sensible drawing. */
    private const MAX_SVG_BYTES = 1_000_000;

    public function notice(): string
    {
        return "Claude (Anthropic, model {$this->model}) draws the picture as an illustration, not a photo. The picture prompt goes to Anthropic.";
    }

    public function generate(string $prompt): string
    {
        return $this->render($this->svg($prompt));
    }

    /**
     * @throws AiException
     */
    protected function svg(string $prompt): string
    {
        $answer = json_decode($this->claude(self::INSTRUCTIONS, 'Picture prompt: '.$prompt, [
            'type' => 'object',
            'properties' => ['svg' => ['type' => 'string']],
            'required' => ['svg'],
        ]), true);

        return is_string($answer['svg'] ?? null) ? $answer['svg'] : '';
    }

    /**
     * @throws AiException
     */
    public function render(string $svg): string
    {
        if (! str_contains($svg, '<svg') || strlen($svg) > self::MAX_SVG_BYTES) {
            throw new AiException('Claude gave no usable drawing. Try again.');
        }
        // rsvg-convert reads stdin without a base address, so it cannot load
        // outside files. Refuse such references anyway (defense in depth).
        if (preg_match('/href\s*=\s*["\']\s*(?!#)|<\s*(script|foreignObject|image)\b|@import|url\(\s*["\']?\s*(?!#)/i', $svg)) {
            throw new AiException('The drawing of Claude refers to an outside file or a script. Try again.');
        }

        $result = Process::timeout(60)->input($svg)->run(['rsvg-convert', '--format=png', '--width=1024', '--keep-aspect-ratio']);
        $png = $result->output();
        if (! $result->successful() || ! str_starts_with($png, "\x89PNG\r\n\x1a\n")) {
            report(new AiException('rsvg-convert: '.$result->errorOutput()));
            throw new AiException('IRon Table cannot turn the drawing of Claude into a picture. Try again.');
        }

        return $png;
    }
}
