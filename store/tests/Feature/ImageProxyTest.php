<?php

namespace Tests\Feature;

use App\Support\PublicImageHostResolver;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class ImageProxyTest extends TestCase
{
    public function test_supplier_debug_endpoint_is_not_publicly_available(): void
    {
        Http::fake();

        $this->get('/api/debug/test-service')->assertNotFound();

        Http::assertNothingSent();
    }

    private function resolveEveryHostTo(?string $address): void
    {
        $this->app->instance(PublicImageHostResolver::class, new class($address) extends PublicImageHostResolver {
            public function __construct(private ?string $address) {}

            protected function lookup(string $host): array
            {
                return $this->address ? [$this->address] : [];
            }
        });
    }

    public function test_unavailable_remote_image_returns_404_so_the_card_can_hide(): void
    {
        $this->resolveEveryHostTo('93.184.216.34');
        Http::fake([
            'https://images.invalid/*' => Http::response('', 404),
        ]);

        $encodedUrl = base64_encode('https://images.invalid/missing-product.jpg');

        // A 200 placeholder graphic used to keep "image not available" cards
        // on the storefront; a real 404 lets the <img> error handler hide it.
        $this->get('/api/v1/img-proxy?url=' . urlencode($encodedUrl))->assertNotFound();
    }

    public function test_internal_addresses_are_never_fetched(): void
    {
        Http::fake();

        foreach ([
            'http://127.0.0.1/admin',
            'http://169.254.169.254/latest/meta-data/',
            'http://10.0.0.5/image.png',
            'http://localhost/image.png',
            'https://example.com:22/image.png',
        ] as $url) {
            $this->get('/api/v1/img-proxy?url=' . urlencode(base64_encode($url)))->assertNotFound();
        }

        $this->resolveEveryHostTo('192.168.1.10');
        $this->get('/api/v1/img-proxy?url=' . urlencode(base64_encode('https://rebind.example/i.png')))->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_redirect_to_an_internal_address_is_refused(): void
    {
        $this->resolveEveryHostTo('93.184.216.34');
        Http::fake([
            'https://cdn.example/*' => Http::response('', 302, ['Location' => 'http://127.0.0.1/secret.png']),
        ]);

        $this->get('/api/v1/img-proxy?url=' . urlencode(base64_encode('https://cdn.example/p.png')))->assertNotFound();
        Http::assertSentCount(1);
    }

    public function test_response_sink_rejects_more_than_ten_megabytes(): void
    {
        $this->resolveEveryHostTo('93.184.216.34');
        Log::spy();
        $bytesAccepted = 0;
        Http::fake(function ($request, array $options) use (&$bytesAccepted) {
            $chunk = str_repeat('a', 65536);
            for ($i = 0; $i < 160; $i++) {
                $bytesAccepted += $options['sink']->write($chunk);
            }
            $options['sink']->write('x');

            return Http::response('', 200, ['Content-Type' => 'image/png']);
        });

        $this->get('/api/v1/img-proxy?url=' . urlencode(base64_encode('https://cdn.example/large.png?token=synthetic-secret')))
            ->assertNotFound();
        $this->assertSame(10 * 1024 * 1024, $bytesAccepted);
        Log::shouldHaveReceived('debug')->with('Remote product image fetch failed', [
            'host' => 'cdn.example',
            'error_type' => RuntimeException::class,
        ])->once();
    }

    public function test_response_sink_accepts_an_image_under_the_limit(): void
    {
        $this->resolveEveryHostTo('93.184.216.34');
        $body = str_repeat('a', 500);
        Http::fake(function ($request, array $options) use ($body) {
            $this->assertSame('', $options['proxy']);
            $options['sink']->write($body);

            return Http::response($body, 200, ['Content-Type' => 'image/png']);
        });

        $this->get('/api/v1/img-proxy?url=' . urlencode(base64_encode('https://cdn.example/image.png')))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertContent($body);
    }
}
