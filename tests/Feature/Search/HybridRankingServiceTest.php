<?php

namespace Tests\Feature\Search;

use App\Services\Search\HybridRankingService;
use Tests\TestCase;

class HybridRankingServiceTest extends TestCase
{
    public function test_rrf_combines_ranks_prefers_exact_matches_and_breaks_ties_deterministically(): void
    {
        config([
            'semantic-search.rrf_k' => 60,
            'semantic-search.keyword_weight' => 1.0,
            'semantic-search.semantic_weight' => 1.0,
        ]);
        $service = app(HybridRankingService::class);

        $this->assertSame([1, 2, 4, 3], $service->combine([1, 2, 3], [4, 2, 1]));
        $this->assertSame([4, 3, 1, 2], $service->combine([1, 2, 3], [4, 2, 1], [4], [3]));
        $this->assertSame(1 / 61 + 1 / 63, $service->rrfScore(1, 3));
        $this->assertSame(1 / 61, $service->rrfScore(1, null));
        $this->assertSame(0.0, $service->rrfScore(null, null));
        $this->assertSame([7, 5], $service->combine([], [7, 5]));
        $this->assertSame([5, 7], $service->combine([], [5, 7]));
    }
}
