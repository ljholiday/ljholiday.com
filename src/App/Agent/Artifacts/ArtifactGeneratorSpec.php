<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent\Artifacts;

/**
 * One registered capability's declaration: what it is, what it is bounded to, and the
 * generator that actually implements it. This is the single source of truth shared by three
 * things that must never drift apart -- what the reasoning prompt tells the model is available
 * (ArtifactGeneratorRegistry::all(), read by ProductDevelopmentReasoningHandler), what create_product will
 * accept (AgentActionExecutor, via ArtifactGeneratorRegistry::find()), and what actually exists
 * in code (the $generator this spec carries).
 */
final class ArtifactGeneratorSpec
{
    /** @param array<string, mixed> $limitations plain, model-readable bounds -- e.g. max_chars, max_sheets -- never implied, always stated */
    public function __construct(
        public readonly string $key,
        public readonly string $format,
        public readonly string $extension,
        public readonly string $contentType,
        public readonly string $description,
        public readonly array $limitations,
        public readonly ArtifactGeneratorInterface $generator,
    ) {
    }
}
