<?php

declare(strict_types=1);

namespace MainMoney\WooCommercePlugin\Tests;

use MainMoney\Aggregator\Http\HttpResponse;
use MainMoney\WooCommercePlugin\ClientFactory;
use MainMoney\WooCommercePlugin\PaymentLinkOrders;
use MainMoney\WooCommercePlugin\Settings;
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

    /** The same flow against the real PHP SDK resource (0.3.0), with its HTTP layer mocked. */
    public function testWorksAgainstTheRealSdkResource(): void
    {
        $mock = new MockHttpClient();
        $token = new HttpResponse(200, json_encode([
            'access_token' => 'tok_1',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
            'expires_at' => (new \DateTimeImmutable('+1 hour'))->format(\DateTimeInterface::ATOM),
        ], JSON_THROW_ON_ERROR));
        $created = new HttpResponse(201, json_encode([
            'id' => 'link-9',
            'reference' => 'PL1234abcdef0123',
            'merchant_reference' => 'WC-42',
            'status' => 'ACTIVE',
            'url' => 'https://pay.example/l/xyz',
        ], JSON_THROW_ON_ERROR));
        $mock->enqueue($token, $created);
        $client = ClientFactory::fromSettings(new Settings('cid', 'secret', true, 'https://example.test/api/v1/', 'whsec'), $mock);

        $link = (new PaymentLinkOrders())->linkForOrder($client->paymentLinks, self::ORDER);

        self::assertSame('https://pay.example/l/xyz', $link['url']);
        self::assertSame('WC-42', $link['merchant_reference']);
        $request = $mock->history[1];
        self::assertStringEndsWith('/payment-links/', $request['uri']);
        self::assertSame('WC-42', $request['options']['json']['merchant_reference']);
        self::assertSame('WC-42', $request['options']['headers']['Idempotency-Key']);
        self::assertTrue($request['options']['json']['single_use']);
    }
}
