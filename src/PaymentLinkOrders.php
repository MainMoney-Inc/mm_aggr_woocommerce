<?php

declare(strict_types=1);

namespace MainMoney\WooCommercePlugin;

/**
 * Payment link integration type: one single-use MainMoney payment link per order.
 *
 * Pure (no WordPress calls) so it can be unit tested. `$paymentLinks` is the PHP SDK `paymentLinks` resource
 * (`create`, `get`, `list`).
 */
final class PaymentLinkOrders
{
    /** The `merchant_reference` of the order's n-th link: unique among the merchant's links and deposits. */
    public static function reference(int $orderId, int $attempt = 1): string
    {
        return $attempt <= 1 ? 'WC-'.$orderId : 'WC-'.$orderId.'-'.$attempt;
    }

    /**
     * The link customers pay this order at: the stored one while it is still ACTIVE, else a new one.
     *
     * @param object $paymentLinks SDK resource
     * @param array{order_id: int, total: string, currency: string, title: string, redirect_url: string, customer_name?: string, customer_email?: string, customer_phone?: string} $order
     * @param array{id: string, attempt: int}|null $stored link remembered on the order
     *
     * @return array{id: string, url: string, merchant_reference: string, attempt: int}
     */
    public function linkForOrder(object $paymentLinks, array $order, ?array $stored = null): array
    {
        $attempt = $stored['attempt'] ?? 0;
        if ($stored !== null && $stored['id'] !== '') {
            try {
                $existing = $paymentLinks->get($stored['id']); // @phpstan-ignore method.notFound (SDK >= 0.2.0 resource)
            } catch (\Throwable) {
                $existing = null;
            }
            if (is_array($existing) && ($existing['status'] ?? '') === 'ACTIVE' && is_string($existing['url'] ?? null)) {
                return [
                    'id' => (string) $existing['id'],
                    'url' => $existing['url'],
                    'merchant_reference' => (string) ($existing['merchant_reference'] ?? self::reference($order['order_id'], $attempt)),
                    'attempt' => $attempt,
                ];
            }
        }
        ++$attempt;
        $created = $paymentLinks->create( // @phpstan-ignore method.notFound (SDK >= 0.2.0 resource)
            [
                'merchant_reference' => self::reference($order['order_id'], $attempt),
                'amount' => $order['total'],
                'currency' => $order['currency'],
                'title' => $order['title'],
                'single_use' => true,
                'redirect_url' => $order['redirect_url'],
                'customer_name' => $order['customer_name'] ?? '',
                'customer_email' => $order['customer_email'] ?? '',
                'customer_phone' => $order['customer_phone'] ?? '',
                'metadata' => ['wc_order_id' => $order['order_id']],
            ],
            idempotencyKey: self::reference($order['order_id'], $attempt),
        );

        return [
            'id' => (string) $created['id'],
            'url' => (string) $created['url'],
            'merchant_reference' => (string) ($created['merchant_reference'] ?? self::reference($order['order_id'], $attempt)),
            'attempt' => $attempt,
        ];
    }

    /**
     * What a webhook says about a link-paid order: the link's `merchant_reference`, or null for another payment.
     *
     * @param array<string, mixed> $payload verified webhook payload
     */
    public static function linkReference(array $payload): ?string
    {
        $link = $payload['payment_link'] ?? null;
        $reference = is_array($link) ? ($link['merchant_reference'] ?? null) : null;

        return is_string($reference) && $reference !== '' ? $reference : null;
    }

    /**
     * Status payload equivalent for a link (as `PaymentVerifier` reads it).
     *
     * A failed attempt leaves the link ACTIVE (the payer may retry), so only PAID, EXPIRED and CANCELLED are final.
     *
     * @param array<string, mixed> $link SDK link
     *
     * @return array<string, mixed>
     */
    public static function statusPayload(array $link): array
    {
        $status = (string) ($link['status'] ?? '');
        $payload = ['status' => 'PENDING', 'amount' => $link['amount'] ?? null, 'currency' => $link['currency'] ?? null];
        if ($status === 'PAID') {
            $payload['status'] = 'SUCCESS';
        } elseif ($status === 'EXPIRED' || $status === 'CANCELLED') {
            $payload['status'] = $status;
        }

        return $payload;
    }

    /**
     * Whether a webhook may change the order: a payment that succeeded. A declined attempt leaves the link open for
     * a retry, so it must not fail the order.
     *
     * @param array<string, mixed> $payload
     */
    public static function webhookSettlesOrder(array $payload): bool
    {
        return OrderStatusMapper::isPaid(isset($payload['status']) && is_string($payload['status']) ? $payload['status'] : '');
    }
}
