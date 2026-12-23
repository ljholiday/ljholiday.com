<?php

declare(strict_types=1);

namespace LjHoliday\App\Commerce;

use DomainException;
use LjHoliday\App\Business\BusinessRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\ReferralRepository;

/**
 * Reconciles Provenance Disclosure's Stripe transactions into LJHoliday's ledger, through
 * Stripe itself -- never by reading provenancedisclosure.local's own database or files, which
 * it does not even have (its pending/issued records are flat JSON files, not a database).
 * Provenance Disclosure's own Checkout Session creation tags every transaction with
 * metadata.store_product = 'provenance_disclosure_v1'; that alone is enough to identify its
 * transactions in Stripe and record their revenue, fee and refund/dispute history here,
 * attributed to no LJHoliday product, without creating a competing order or fulfillment
 * record. Provenance Disclosure remains solely responsible for delivering what it sold.
 *
 * Unlike Shelfpress, Provenance Disclosure may be on a wholly separate Stripe account
 * (ProvenanceDisclosureStripeGateway is configured independently); if so, every search here
 * simply returns nothing -- a safe no-op, not an error.
 */
final class ProvenanceDisclosureReconciliationService
{
    public const PRODUCT_METADATA = 'provenance_disclosure_v1';

    public function __construct(
        private readonly ProvenanceDisclosureStripeGateway $stripe,
        private readonly LedgerRepository $ledger,
        private readonly ReferralRepository $referrals,
        private readonly BusinessRepository $businesses,
    ) {
    }

    /** Reconciles one specific payment intent by id. Returns false if it is not Provenance Disclosure's transaction. */
    public function reconcileOne(string $paymentIntentId): bool
    {
        if (!preg_match('/^pi_[a-zA-Z0-9_]{1,220}$/D', $paymentIntentId)) {
            throw new DomainException('Invalid payment intent identifier.');
        }

        $intent = $this->stripe->client()->paymentIntents->retrieve(
            $paymentIntentId,
            ['expand' => ['latest_charge.balance_transaction']],
        );

        return $this->recordFromIntent($intent);
    }

    /**
     * Searches Stripe for Provenance Disclosure transactions created since the last run and
     * reconciles each. Returns how many were found.
     */
    public function reconcileRecent(int $sinceUnixTimestamp, int $limit = 20): int
    {
        $query = sprintf(
            "metadata['store_product']:'%s' AND status:'succeeded' AND created>%d",
            self::PRODUCT_METADATA,
            $sinceUnixTimestamp,
        );

        $results = $this->stripe->client()->paymentIntents->search([
            'query' => $query,
            'limit' => $limit,
            'expand' => ['data.latest_charge.balance_transaction'],
        ]);

        $found = 0;
        foreach ($results->data as $intent) {
            $this->recordFromIntent($intent);
            $found++;
        }

        return $found;
    }

    /**
     * Re-examines transactions already reconciled within the lookback window for a refund or
     * dispute that happened after they were first discovered. Returns how many intents were
     * re-examined.
     */
    public function recheckRefunds(int $lookbackDays = 90, int $limit = 50): int
    {
        $references = $this->ledger->recentRevenueReferences('provenance_disclosure', $lookbackDays, $limit);

        $checked = 0;
        foreach ($references as $reference) {
            $intentId = substr($reference, strlen('provenance_disclosure:'));
            if ($intentId === '') {
                continue;
            }

            $intent = $this->stripe->client()->paymentIntents->retrieve(
                $intentId,
                ['expand' => ['latest_charge.balance_transaction']],
            );
            $this->recordFromIntent($intent);
            $checked++;
        }

        return $checked;
    }

    private function recordFromIntent(object $intent): bool
    {
        if (($intent->metadata->store_product ?? '') !== self::PRODUCT_METADATA) {
            return false;
        }

        $charge = $intent->latest_charge ?? null;
        if (!is_object($charge)) {
            return false;
        }

        $currency = (string) $intent->currency;

        $ledgerEntryId = $this->ledger->record(
            entryType: 'revenue',
            amountCents: (int) $charge->amount,
            description: 'Provenance Disclosure order',
            currency: $currency,
            source: 'provenance_disclosure',
            externalReference: 'provenance_disclosure:' . $intent->id,
        );

        $this->attributeIfPossible($intent, $ledgerEntryId);

        $balanceTransaction = $charge->balance_transaction ?? null;
        if (is_object($balanceTransaction) && (int) $balanceTransaction->fee > 0) {
            $this->ledger->record(
                entryType: 'expense',
                amountCents: (int) $balanceTransaction->fee,
                description: 'Stripe fee for Provenance Disclosure order',
                currency: $currency,
                source: 'provenance_disclosure',
                externalReference: 'provenance_disclosure:' . $intent->id . ':fee',
            );
        }

        $totalRefundedCents = (int) ($charge->amount_refunded ?? 0);
        $alreadyRecordedCents = $this->ledger->sumByReferencePrefix('provenance_disclosure:' . $intent->id . ':refund:');
        $deltaCents = $totalRefundedCents - $alreadyRecordedCents;
        if ($deltaCents > 0) {
            $this->ledger->record(
                entryType: 'expense',
                amountCents: $deltaCents,
                description: ($charge->disputed ?? false)
                    ? 'Dispute for Provenance Disclosure order'
                    : 'Refund for Provenance Disclosure order',
                currency: $currency,
                source: 'provenance_disclosure',
                externalReference: 'provenance_disclosure:' . $intent->id . ':refund:' . $totalRefundedCents,
            );
        }

        return true;
    }

    /** A token that does not belong to Provenance Disclosure's own business row is never attributed here, however it arrived. */
    private function attributeIfPossible(object $intent, ?int $ledgerEntryId): void
    {
        $ljref = (string) ($intent->metadata->ljh_ref ?? '');
        if ($ljref === '' || $ledgerEntryId === null) {
            return;
        }

        $referral = $this->referrals->findByToken($ljref);
        $business = $this->businesses->findBySlug('provenance_disclosure');
        if ($referral === null || $business === null || (int) $referral['business_id'] !== (int) $business['id']) {
            return;
        }

        $this->referrals->recordConversion((int) $referral['id'], $ledgerEntryId);
    }
}
