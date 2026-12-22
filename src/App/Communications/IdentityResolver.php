<?php

declare(strict_types=1);

namespace LjHoliday\App\Communications;

/** Decides which of sales@/support@/info@ an inbound message was actually addressed to. */
final class IdentityResolver
{
    /** @param array<string, string> $identities identity key => email address */
    public function __construct(private readonly array $identities)
    {
    }

    /** @param array<string, string> $headers as returned by MessageParser::parse()['headers'] */
    public function resolve(array $headers, string $toAddress): string
    {
        $candidates = array_filter([
            $headers['delivered-to'] ?? null,
            $headers['x-original-to'] ?? null,
            $toAddress,
        ]);

        foreach ($candidates as $candidate) {
            foreach ($this->identities as $identity => $address) {
                if (str_contains(strtolower($candidate), strtolower($address))) {
                    return $identity;
                }
            }
        }

        return 'info';
    }
}
