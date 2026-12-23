<?php

declare(strict_types=1);

namespace LjHoliday\App\Commerce;

use DomainException;
use LjHoliday\App\Business\BusinessRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\ReferralRepository;

/**
 * Reconciles Shelfpress's Stripe transactions into LJHoliday's ledger, through Stripe itself --
 * never by reading Shelfpress's database or requiring any change to Shelfpress. Shelfpress
 * already tags every Checkout Session and PaymentIntent it creates with
 * metadata.store_product = 'shelfpress_offline_v1' (src/Store.php in that repository); that
 * alone is enough to identify its transactions in Stripe and record their revenue, fee and
 * refund/dispute history here, attributed to no LJHoliday product, without creating a
 * competing order or fulfillment record. Shelfpress remains solely responsible for delivering
 * what it sold.
 *
 * reconcileRecent() searches Stripe directly for that metadata. If LJHoliday and Shelfpress are
 * ever on different Stripe accounts, the search simply returns nothing -- a safe no-op, not an
 * error -- so running it unconditionally carries no risk either way.
 */
final class ShelfpressReconciliationService
{
    public const SHELFPRESS_PRODUCT_METADATA = 'shelfpress_offline_v1';

    public function __construct(
        private readonly StripeGateway $stripe,
        private readonly LedgerRepository $ledger,
        private readonly ReferralRepository $referrals,
        private readonly BusinessRepository $businesses,
    ) {
    }

    /** Reconciles one specific payment intent by id. Returns false if it is not a Shelfpress transaction. */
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
     * Searches Stripe for Shelfpress transactions created since the last run and reconciles
     * each. Returns how many were found (whether or not their ledger entries were already
     * recorded from a previous run -- that part is idempotent regardless).
     */
    public function reconcileRecent(int $sinceUnixTimestamp, int $limit = 20): int
    {
        $query = sprintf(
            "metadata['store_product']:'%s' AND status:'succeeded' AND created>%d",
            self::SHELFPRESS_PRODUCT_METADATA,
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
     * dispute that happened after they were first discovered -- reconcileRecent()'s own
     * created>N watermark only ever looks forward by creation time, so it can never by itself
     * catch a refund issued against a transaction created long before the watermark advanced
     * past it. Returns how many intents were re-examined.
     */
    public function recheckRefunds(int $lookbackDays = 90, int $limit = 50): int
    {
        $references = $this->ledger->recentRevenueReferences('shelfpress', $lookbackDays, $limit);

        $checked = 0;
        foreach ($references as $reference) {
            $intentId = substr($reference, strlen('shelfpress:'));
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
        if (($intent->metadata->store_product ?? '') !== self::SHELFPRESS_PRODUCT_METADATA) {
            return false;
        }

        $charge = $intent->latest_charge ?? null;
        if (!is_object($charge)) {
            return false;
        }

        $orderId = (string) ($intent->metadata->order_id ?? 'unknown');
        $currency = (string) $intent->currency;

        $ledgerEntryId = $this->ledger->record(
            entryType: 'revenue',
            amountCents: (int) $charge->amount,
            description: "Shelfpress order #{$orderId}",
            currency: $currency,
            source: 'shelfpress',
            externalReference: 'shelfpress:' . $intent->id,
        );

        $this->attributeIfPossible($intent, $ledgerEntryId);

        $balanceTransaction = $charge->balance_transaction ?? null;
        if (is_object($balanceTransaction) && (int) $balanceTransaction->fee > 0) {
            $this->ledger->record(
                entryType: 'expense',
                amountCents: (int) $balanceTransaction->fee,
                description: "Stripe fee for Shelfpress order #{$orderId}",
                currency: $currency,
                source: 'shelfpress',
                externalReference: 'shelfpress:' . $intent->id . ':fee',
            );
        }

        // A refund or dispute can grow (a partial refund, then later a full one; a dispute
        // opened well after the sale) at any point after this transaction was first
        // discovered, not only during its original discovery window. Recording the amount
        // Stripe reports now would double-count whatever a prior sweep already recorded for
        // this same intent, so only the delta past that prior total is ever recorded -- keyed
        // by the new cumulative total itself, so re-examining an unchanged transaction is
        // always a safe no-op.
        $totalRefundedCents = (int) ($charge->amount_refunded ?? 0);
        $alreadyRecordedCents = $this->ledger->sumByReferencePrefix('shelfpress:' . $intent->id . ':refund:');
        $deltaCents = $totalRefundedCents - $alreadyRecordedCents;
        if ($deltaCents > 0) {
            $this->ledger->record(
                entryType: 'expense',
                amountCents: $deltaCents,
                description: ($charge->disputed ?? false)
                    ? "Dispute for Shelfpress order #{$orderId}"
                    : "Refund for Shelfpress order #{$orderId}",
                currency: $currency,
                source: 'shelfpress',
                externalReference: 'shelfpress:' . $intent->id . ':refund:' . $totalRefundedCents,
            );
        }

        return true;
    }

    /** A token that does not belong to Shelfpress's own business row is never attributed here, however it arrived. */
    private function attributeIfPossible(object $intent, ?int $ledgerEntryId): void
    {
        $ljref = (string) ($intent->metadata->ljh_ref ?? '');
        if ($ljref === '' || $ledgerEntryId === null) {
            return;
        }

        $referral = $this->referrals->findByToken($ljref);
        $shelfpress = $this->businesses->findBySlug('shelfpress');
        if ($referral === null || $shelfpress === null || (int) $referral['business_id'] !== (int) $shelfpress['id']) {
            return;
        }

        $this->referrals->recordConversion((int) $referral['id'], $ledgerEntryId);
    }
}
