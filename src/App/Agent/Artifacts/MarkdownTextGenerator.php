<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent\Artifacts;

use DomainException;

/**
 * The original, and still default, deliverable: a plain text/markdown string, written verbatim.
 * This formalizes behavior that already existed before the generator registry did -- the bounds
 * below are unchanged from AgentActionExecutor's own previous MIN/MAX_DELIVERABLE_CHARS.
 */
final class MarkdownTextGenerator implements ArtifactGeneratorInterface
{
    /** A generated deliverable must be real content, not a placeholder, but bounded -- this is a stored file served to a paying buyer, not an arbitrarily large upload. */
    public const MIN_CHARS = 200;

    public const MAX_CHARS = 20000;

    public function validateSpec(array $spec): void
    {
        $content = $spec['content'] ?? null;
        if (!is_string($content)) {
            throw new DomainException('A markdown.text artifact needs spec.content as a string.');
        }

        $length = strlen($content);
        if ($length < self::MIN_CHARS || $length > self::MAX_CHARS) {
            throw new DomainException(sprintf(
                'A text deliverable must be between %d and %d characters (got %d).',
                self::MIN_CHARS,
                self::MAX_CHARS,
                $length,
            ));
        }
        if (str_contains($content, "\0")) {
            throw new DomainException('A text deliverable cannot contain binary data.');
        }
    }

    public function generate(array $spec): GeneratedArtifact
    {
        return new GeneratedArtifact((string) $spec['content']);
    }

    public function promptInstructions(): string
    {
        return sprintf(
            'spec = {"content": string}. "content" is the deliverable\'s actual text, written '
            . 'out in full, not a placeholder or an outline -- between %d and %d characters. '
            . 'Example: {"content": "<the complete %d-%d character deliverable, written in '
            . 'full>"}.',
            self::MIN_CHARS,
            self::MAX_CHARS,
            self::MIN_CHARS,
            self::MAX_CHARS,
        );
    }
}
