<?php

namespace Tests\Feature\Search;

use App\Models\Tenant;
use App\Services\Search\EmbeddingService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EmbeddingServiceTest extends TestCase
{
    private EmbeddingService $service;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'tenancy.bootstrappers' => [],
            'semantic-search' => [
                'enabled' => true,
                'indexing_enabled' => true,
                'url' => 'http://127.0.0.1:8100',
                'model' => 'embeddinggemma-300m-q4',
                'dimensions' => 4,
                'connect_timeout' => 0.1,
                'query_timeout' => 0.5,
                'product_timeout' => 1.0,
                'query_cache_ttl' => 3600,
                'cache_ttl' => 300,
                'candidates' => 50,
                'min_length' => 3,
            ],
        ]);

        Cache::store('array')->flush();
        $this->service = new EmbeddingService;
    }

    protected function tearDown(): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        parent::tearDown();
    }

    public function test_embed_query_validates_and_caches_vectors_per_tenant(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'http://127.0.0.1:8100/embed/query' => Http::response([
                'embedding' => [0.1, 0.2, 0.3, 0.4],
                'dimensions' => 4,
                'model' => 'embeddinggemma-300m-q4',
            ]),
        ]);

        $this->useTenant('tenant-a');

        $first = $this->service->embedQuery('  Dụng   cụ rán trứng ');

        $this->assertSame([0.1, 0.2, 0.3, 0.4], $first);
        $this->assertSame($first, $this->service->embedQuery('dụng cụ rán trứng'));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request['text'] === 'Dụng cụ rán trứng');

        $this->useTenant('tenant-b');

        $this->assertSame($first, $this->service->embedQuery('dụng cụ rán trứng'));
        Http::assertSentCount(2);
    }

    public function test_invalid_embedding_responses_are_rejected_and_not_cached(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'http://127.0.0.1:8100/embed/query' => Http::sequence()
                ->push([
                    'embedding' => [0.1, 0.2, 0.3],
                    'dimensions' => 4,
                    'model' => 'embeddinggemma-300m-q4',
                ])
                ->push([
                    'embedding' => [0.1, 0.2, 0.3, 0.4],
                    'dimensions' => 4,
                    'model' => 'other-model',
                ])
                ->push([
                    'embedding' => [0.5, 0.6, 0.7, 0.8],
                    'dimensions' => 4,
                    'model' => 'embeddinggemma-300m-q4',
                ])
                ->push([
                    'embedding' => [0.1, 0.2, 0.3, 'NaN'],
                    'dimensions' => 4,
                    'model' => 'embeddinggemma-300m-q4',
                ]),
        ]);

        $this->useTenant('tenant-a');

        $this->assertNull($this->service->embedQuery('chảo chống dính'));
        $this->assertNull($this->service->embedQuery('nồi cơm điện'));
        $this->assertSame([0.5, 0.6, 0.7, 0.8], $this->service->embedQuery('máy xay sinh tố'));
        $this->assertNull($this->service->embedQuery('bình giữ nhiệt'));
        Http::assertSentCount(4);
    }

    public function test_repeated_failures_open_a_tenant_scoped_breaker(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'http://127.0.0.1:8100/embed/query' => Http::response(['error' => 'busy'], 503),
        ]);

        $this->useTenant('tenant-a');

        $this->assertNull($this->service->embedQuery('chảo chống dính'));
        $this->assertNull($this->service->embedQuery('nồi cơm điện'));
        $this->assertNull($this->service->embedQuery('bình giữ nhiệt'));
        $this->assertNull($this->service->embedQuery('máy xay sinh tố'));
        Http::assertSentCount(3);

        $this->useTenant('tenant-b');

        $this->assertNull($this->service->embedQuery('chảo chống dính'));
        Http::assertSentCount(4);
    }

    public function test_short_queries_never_reach_the_embedding_api(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        $this->useTenant('tenant-a');

        $this->assertNull($this->service->embedQuery(''));
        $this->assertNull($this->service->embedQuery('  ab '));
        Http::assertNothingSent();
    }

    public function test_embed_product_uses_product_endpoint_and_validates_response(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'http://127.0.0.1:8100/embed/product' => Http::sequence()
                ->push([
                    'embedding' => [0.1, 0.2, 0.3, 0.4],
                    'dimensions' => 4,
                    'model' => 'embeddinggemma-300m-q4',
                ])
                ->push([
                    'embedding' => [0.1, 0.2],
                    'dimensions' => 4,
                    'model' => 'embeddinggemma-300m-q4',
                ]),
        ]);

        $this->useTenant('tenant-a');

        $this->assertSame(
            [0.1, 0.2, 0.3, 0.4],
            $this->service->embedProduct('Chảo chống dính', 'Chiên trứng, rán cá'),
        );
        $this->assertNull($this->service->embedProduct('Chảo chống dính', 'Chiên trứng, rán cá'));
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request['title'] === 'Chảo chống dính'
            && $request['text'] === 'Chiên trứng, rán cá');
    }

    public function test_health_reports_ok_and_unavailable_responses(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'http://127.0.0.1:8100/health' => Http::sequence()
                ->push([
                    'status' => 'ok',
                    'model' => 'embeddinggemma-300m-q4',
                    'dimensions' => 4,
                ])
                ->push(['status' => 'error'], 503),
        ]);

        $healthy = $this->service->health();
        $this->assertTrue($healthy['available']);
        $this->assertSame('ok', $healthy['status']);
        $this->assertSame(4, $healthy['dimensions']);

        $unavailable = $this->service->health();
        $this->assertFalse($unavailable['available']);
        $this->assertNotSame('ok', $unavailable['status']);
        Http::assertSentCount(2);
    }

    public function test_is_available_caches_health_probe(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'http://127.0.0.1:8100/health' => Http::response([
                'status' => 'ok',
                'model' => 'embeddinggemma-300m-q4',
                'dimensions' => 4,
            ]),
        ]);

        $this->assertTrue($this->service->isAvailable());
        $this->assertTrue($this->service->isAvailable());
        Http::assertSentCount(1);
    }

    private function useTenant(string $id): void
    {
        $tenant = new Tenant;
        $tenant->setAttribute('id', $id);
        tenancy()->initialize($tenant);
    }
}
