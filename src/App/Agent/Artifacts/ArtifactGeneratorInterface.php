<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent\Artifacts;

use DomainException;

/**
 * One closed capability's deterministic implementation: given a structured, model-authored
 * spec, produce the real bytes of a deliverable. A generator never trusts its own spec --
 * validateSpec() is always called, and must throw, before generate() ever runs on it -- and
 * generate() never interprets model-authored text as code or a template language; it writes a
 * fixed library's data structures from already-validated, already-typed input.
 */
interface ArtifactGeneratorInterface
{
    /**
     * @param array<string, mixed> $spec
     * @throws DomainException if $spec does not meet this generator's own structural and
     *     functional requirements -- never partially accepted, never generated from an
     *     unvalidated spec
     */
    public function validateSpec(array $spec): void;

    /**
     * Called only after validateSpec() has already passed. Must itself confirm, before
     * returning, that what it actually produced matches the spec it was given -- not merely
     * that nothing threw.
     *
     * @param array<string, mixed> $spec
     * @throws DomainException if the real output cannot be confirmed to match the spec
     */
    public function generate(array $spec): GeneratedArtifact;

    /**
     * Model-facing instructions for this exact format: the required shape of 'spec', its
     * supported features and real constraints, and one concrete, valid example spec. Built
     * from this same class's own real limits and grammar -- never duplicated by hand in a
     * prompt elsewhere -- so what the reasoning contract tells the model and what
     * validateSpec()/generate() actually enforce can never drift apart.
     */
    public function promptInstructions(): string;
}
