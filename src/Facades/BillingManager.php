<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\Facades;

use Cbox\Billing\Client\BillingManagement;
use Cbox\Billing\Client\ValueObjects\ChangePreview;
use Cbox\Billing\Client\ValueObjects\CheckoutSession;
use Cbox\Billing\Client\ValueObjects\PaymentIntent;
use Cbox\Billing\Client\ValueObjects\PortalSession;
use Cbox\Billing\Client\ValueObjects\PurchasedSeats;
use Cbox\Billing\Client\ValueObjects\SetupIntent;
use Cbox\Billing\Client\ValueObjects\Subscription;
use Cbox\Billing\Client\ValueObjects\SubscriptionPage;
use Cbox\Billing\Client\ValueObjects\SubscriptionResult;
use Cbox\Billing\Client\ValueObjects\UsageSummary;
use Illuminate\Support\Facades\Facade;

/**
 * Facade over the {@see BillingManagement} self-service client.
 *
 * @method static list<\Cbox\Billing\Client\ValueObjects\Plan> plans(?string $currency = null)
 * @method static \Cbox\Billing\Client\ValueObjects\OrganizationProfile upsertOrganization(string $org, array<string, mixed> $attributes)
 * @method static \Cbox\Billing\Client\ValueObjects\OrganizationProfile organizationProfile(string $org)
 * @method static void ensureOrganization(string $org, array{name: string, billing_email?: string|null, billing_country?: string|null, billing_currency?: string|null, purchaser_type?: string|null, ean_number?: string|null, order_reference?: string|null} $attributes)
 * @method static ?Subscription subscription(string $org)
 * @method static SubscriptionResult subscribe(string $org, string $plan, ?string $idempotencyKey = null, ?string $reference = null, ?\DateTimeInterface $billingAnchorDate = null)
 * @method static ChangePreview previewChange(string $org, string $plan)
 * @method static ChangePreview changePlan(string $org, string $plan)
 * @method static PurchasedSeats setSeats(string $org, int $seats, string $idempotencyKey)
 * @method static Subscription cancel(string $org, bool $atPeriodEnd = true)
 * @method static Subscription reactivate(string $org)
 * @method static SubscriptionPage subscriptions(?\DateTimeInterface $updatedSince = null, ?string $cursor = null, ?int $limit = null)
 * @method static \Generator<int, \Cbox\Billing\Client\ValueObjects\SubscriptionChange, mixed, void> allSubscriptions(?\DateTimeInterface $updatedSince = null, ?int $pageSize = null)
 * @method static \Cbox\Billing\Client\ValueObjects\UsageEventReceipt ingestUsageEvents(string $org, list<\Cbox\Billing\Client\ValueObjects\UsageEvent> $events)
 * @method static UsageSummary usage(string $org)
 * @method static list<\Cbox\Billing\Client\ValueObjects\Invoice> invoices(string $org)
 * @method static \Cbox\Billing\Client\ValueObjects\IssuedInvoice createInvoice(string $org, \Cbox\Billing\Client\ValueObjects\NewInvoice $invoice, string $idempotencyKey)
 * @method static \Cbox\Billing\Client\ValueObjects\IssuedInvoice invoice(string $org, string $number)
 * @method static \Cbox\Billing\Client\ValueObjects\OneOffCheckoutSession createOneOffCheckoutSession(string $org, list<\Cbox\Billing\Client\ValueObjects\OneOffCheckoutItem> $items, string $returnUrl, string $reference, string $idempotencyKey, ?string $currency = null)
 * @method static \Cbox\Billing\Client\ValueObjects\OneOffQuote createOneOffQuote(string $org, string $reference, string $product, string $idempotencyKey, ?string $currency = null, int $quantity = 1)
 * @method static \Cbox\Billing\Client\ValueObjects\OneOffQuote oneOffQuote(string $org, string $id)
 * @method static \Cbox\Billing\Client\ValueObjects\OneOffQuote oneOffQuoteByReference(string $org, string $reference)
 * @method static \Cbox\Billing\Client\ValueObjects\OneOffQuote acceptOneOffQuote(string $org, string $id, string $idempotencyKey)
 * @method static PaymentIntent createOneOffQuotePaymentIntent(string $org, string $id)
 * @method static \Cbox\Billing\Client\ValueObjects\OneOffQuote reconcileOneOffQuote(string $org, string $id)
 * @method static \Cbox\Billing\Client\ValueObjects\OneOffQuote cancelOneOffQuote(string $org, string $id, string $idempotencyKey)
 * @method static \Cbox\Billing\Client\ValueObjects\InvoiceRefundResult refundInvoice(string $org, string $number, string $idempotencyKey, string $reason = 'requested', ?int $amountMinor = null)
 * @method static CheckoutSession createCheckoutSession(string $org, string $plan, string $returnUrl, ?string $currency = null, ?string $idempotencyKey = null, ?string $coupon = null, ?int $seats = null, ?string $cancelUrl = null)
 * @method static PortalSession openPlanChange(string $org, string $plan, string $returnUrl, ?int $seats = null, ?string $coupon = null, ?string $idempotencyKey = null)
 * @method static PortalSession createPortalSession(string $org, string $returnUrl, ?string $idempotencyKey = null, \Cbox\Billing\Client\Enums\PortalSection|string|null $section = null, ?string $invoice = null, ?string $subscription = null, bool $allProducts = false)
 * @method static SetupIntent createSetupIntent(string $org)
 * @method static PaymentIntent createPaymentIntent(string $org, ?string $reference = null, ?int $amountMinor = null, ?string $currency = null)
 * @method static list<\Cbox\Billing\Client\ValueObjects\PaymentMethod> paymentMethods(string $org)
 * @method static void setDefaultPaymentMethod(string $org, string $id)
 * @method static void removePaymentMethod(string $org, string $id)
 *
 * @see BillingManagement
 */
class BillingManager extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return BillingManagement::class;
    }
}
