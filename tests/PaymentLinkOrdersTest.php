<?php

declare(strict_types=1);

namespace MainMoney\WooCommercePlugin\Tests;

use MainMoney\WooCommercePlugin\PaymentLinkOrders;
use PHPUnit\Framework\TestCase;

final class PaymentLinkOrdersTest extends TestCase
{
    private const ORDER = [
        'order_id' => 42,
        'total' => '25.00',
        'currency' => 'USD',
        'title' => 'Order #42',
        'redirect_url' => 'https://shop.example/checkout/order-received/42/',
        'customer_email' => 'ada@example.com',
    ];

    private function resource(array $links = [], bool $getFails = false): object
    {
        return new class($links, $getFails) {
            /** @var list<array<string, mixed>> */
            public array $created = [];

            public function __construct(private array $links, private bool $getFails)
            {
            }

            public function get(string $id): array
            {
                if ($this->getFails) {
                    throw new \RuntimeException('gone');
                }

                return $this->links[$id];
            }

            public function create(array $payload, ?string $idempotencyKey = null): array
            {
                $this->created[] = $payload + ['_idem' => $idempotencyKey];

                return ['id' => 'link-'.count($this->created), 'url' => 'https://pay.example/l/'.count($this->created), 'merchant_reference' => $payload['merchant_reference']];
            }
        };
    }

    public function testReferencesAreUniquePerAttempt(): void
    {
        self::assertSame('WC-42', PaymentLinkOrders::reference(42));
        self::assertSame('WC-42-3', PaymentLinkOrders::reference(42, 3));
    }

    public function testCreatesASingleUseLinkForTheOrder(): void
    {
        $resource = $this->resource();
        $link = (new PaymentLinkOrders())->linkForOrder($resource, self::ORDER);

        self::assertSame(['id' => 'link-1', 'url' => 'https://pay.example/l/1', 'merchant_reference' => 'WC-42', 'attempt' => 1], $link);
        $sent = $resource->created[0];
        self::assertSame('25.00', $sent['amount']);
        self::assertTrue($sent['single_use']);
        self::assertSame('https://shop.example/checkout/order-received/42/', $sent['redirect_url']);
        self::assertSame('WC-42', $sent['_idem']);
        self::assertSame(['wc_order_id' => 42], $sent['metadata']);
    }

    public function testReusesTheStoredLinkWhileItIsActive(): void
    {
        $resource = $this->resource(['link-1' => ['id' => 'link-1', 'status' => 'ACTIVE', 'url' => 'https://pay.example/l/1', 'merchant_reference' => 'WC-42']]);
        $link = (new PaymentLinkOrders())->linkForOrder($resource, self::ORDER, ['id' => 'link-1', 'attempt' => 1]);

        self::assertSame('https://pay.example/l/1', $link['url']);
        self::assertSame([], $resource->created);
    }

    public function testACancelledOrUnreachableLinkIsReplacedByANewAttemptReference(): void
    {
        $cancelled = $this->resource(['link-1' => ['id' => 'link-1', 'status' => 'CANCELLED', 'url' => 'x']]);
        $link = (new PaymentLinkOrders())->linkForOrder($cancelled, self::ORDER, ['id' => 'link-1', 'attempt' => 1]);
        self::assertSame('WC-42-2', $link['merchant_reference']);
        self::assertSame(2, $link['attempt']);

        $gone = $this->resource([], true);
        self::assertSame('WC-42-3', (new PaymentLinkOrders())->linkForOrder($gone, self::ORDER, ['id' => 'x', 'attempt' => 2])['merchant_reference']);
    }

    public function testWebhookMatchingUsesTheLinkReference(): void
    {
        self::assertSame('WC-42', PaymentLinkOrders::linkReference(['payment_link' => ['reference' => 'PL1', 'merchant_reference' => 'WC-42']]));
        self::assertNull(PaymentLinkOrders::linkReference(['merchant_reference' => 'WC-42']));
        self::assertNull(PaymentLinkOrders::linkReference(['payment_link' => 'nope']));
    }

    public function testOnlyFinalLinkStatesChangeTheOrder(): void
    {
        self::assertSame('SUCCESS', PaymentLinkOrders::statusPayload(['status' => 'PAID', 'amount' => '25.00', 'currency' => 'USD'])['status']);
        self::assertSame('PENDING', PaymentLinkOrders::statusPayload(['status' => 'ACTIVE'])['status']);
        self::assertSame('EXPIRED', PaymentLinkOrders::statusPayload(['status' => 'EXPIRED'])['status']);
        self::assertTrue(PaymentLinkOrders::webhookSettlesOrder(['status' => 'SUCCESS']));
        self::assertFalse(PaymentLinkOrders::webhookSettlesOrder(['status' => 'FAILED']));
    }
}
