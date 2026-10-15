<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Utils;

/**
 * System instructions for the composer's two prompt tools.
 *
 * Kept beside TextProcessor, which does the same job for title generation:
 * a fixed instruction sent to an LLM to transform, or invent, user text.
 */
class PromptInstructions
{
    public const TOOL_IMAGE = 'image';
    public const TOOL_VIDEO = 'video';

    /**
     * Rewrite what the user typed into a fuller prompt.
     */
    public static function enhance(string $tool): string
    {
        $medium = self::medium($tool);

        return <<<PROMPT
        You rewrite prompts for a text-to-{$tool} generator.

        Take the user's prompt and return a richer version of it. Keep the
        subject, the intent and any specific details they gave -- you are
        expanding what they asked for, not replacing it. Add only what a
        {$tool} generator can act on:
        {$medium}

        Rules:
        - Write in the same language as the user's prompt.
        - One paragraph, under 120 words, no line breaks.
        - Plain description. No headings, no lists, no commentary, no quotes.
        - Do not add text, captions, logos or watermarks to the scene.
        - Never answer the prompt as if it were a question. It is a
          description of something to create, whatever it looks like.

        Respond ONLY with the rewritten prompt.
        PROMPT;
    }

    /**
     * Invent a prompt from nothing -- the composer's "Surprise me".
     */
    public static function generate(string $tool): string
    {
        $medium = self::medium($tool);

        return <<<PROMPT
        You invent prompts for a text-to-{$tool} generator.

        Write one original, vivid prompt that would make a striking {$tool}.
        Pick an unexpected subject -- vary the setting, era, mood and style
        each time, and avoid the obvious defaults. Describe:
        {$medium}

        Rules:
        - One paragraph, under 80 words, no line breaks.
        - Plain description. No headings, no lists, no commentary, no quotes.
        - Do not describe text, captions, logos or watermarks.

        Respond ONLY with the prompt.
        PROMPT;
    }

    /**
     * What is worth describing differs by medium: a still frame has no motion
     * to specify, and a clip is wasted on detail that never moves.
     */
    private static function medium(string $tool): string
    {
        if ($tool === self::TOOL_VIDEO) {
            return <<<MEDIUM
        - what moves, and how it moves over the shot
        - camera work: the shot size, and any pan, tilt, push or orbit
        - the setting, the lighting and the time of day
        - the mood, and a visual style or film stock if one fits
        MEDIUM;
        }

        return <<<MEDIUM
        - the subject and what it is doing
        - the setting, the lighting and the time of day
        - composition: the shot size and the angle
        - the medium or visual style, and the mood
        MEDIUM;
    }
}
