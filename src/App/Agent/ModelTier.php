<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

/**
 * Which model class a reasoning call runs on. Each tier independently configures its own
 * provider, model, availability and pricing (ModelRouter); provider credentials themselves
 * are shared across tiers. Architectural reference: mind.elonn.com's ModelTier/ModelRouter
 * (no runtime dependency on it -- this is an independent implementation of the same pattern).
 */
enum ModelTier: string
{
    case Frontier = 'frontier';
    case Cheap = 'cheap';
    case InHouse = 'in_house';

    public function key(): string
    {
        return $this->value;
    }
}
