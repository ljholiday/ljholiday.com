<?php

declare(strict_types=1);

namespace LjHoliday\App\Controller;

use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Commerce\FulfillmentService;
use LjHoliday\App\Commerce\StripeGateway;
use LjHoliday\Framework\Http\Request;
use LjHoliday\Framework\Http\Response;
use Stripe\Exception\SignatureVerificationException;
use Throwable;
use UnexpectedValueException;

/** Receives and verifies Stripe webhook events, then hands them to FulfillmentService. */
final class StripeWebhookController
{
    public function __construct(
        private readonly StripeGateway $stripe,
        private readonly FulfillmentService $fulfillment,
        private readonly ActivityLog $activity,
    ) {
    }

    public function handle(Request $request): Response
    {
        try {
            $event = $this->stripe->verifyWebhook($request->rawBody(), $request->header('stripe-signature', ''));
        } catch (SignatureVerificationException|UnexpectedValueException) {
            return Response::html('', 400);
        }

        try {
            switch ($event->type) {
                case 'checkout.session.completed':
                case 'checkout.session.async_payment_succeeded':
                    $this->fulfillment->fulfillFromSession((string) $event->data->object->id);

                    break;
                case 'charge.refunded':
                    $this->fulfillment->reverse((string) ($event->data->object->payment_intent ?? ''), 'refunded');

                    break;
                case 'charge.dispute.created':
                    $this->fulfillment->reverse((string) ($event->data->object->payment_intent ?? ''), 'disputed');

                    break;
            }
        } catch (Throwable $error) {
            $this->activity->record(
                category: 'commerce',
                summary: "Webhook {$event->type} ({$event->id}) failed to process.",
                level: 'error',
                detail: ['error' => $error->getMessage()],
                requiresOwnerAttention: true,
            );

            return Response::html('', 500);
        }

        return Response::html('', 204);
    }
}
