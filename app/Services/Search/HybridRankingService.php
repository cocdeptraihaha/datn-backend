<?php

namespace App\Services\Search;

class HybridRankingService
{
    public function combine(
        array $keywordIds,
        array $semanticIds,
        array $exactSkuIds = [],
        array $exactNameIds = [],
    ): array {
        $keywordIds = array_values(array_map('intval', $keywordIds));
        $semanticIds = array_values(array_map('intval', $semanticIds));
        $exactSku = array_fill_keys(array_map('intval', $exactSkuIds), true);
        $exactName = array_fill_keys(array_map('intval', $exactNameIds), true);

        $keywordRanks = [];
        foreach ($keywordIds as $index => $id) {
            if (! isset($keywordRanks[$id])) {
                $keywordRanks[$id] = $index + 1;
            }
        }

        $semanticRanks = [];
        foreach ($semanticIds as $index => $id) {
            if (! isset($semanticRanks[$id])) {
                $semanticRanks[$id] = $index + 1;
            }
        }

        $union = array_values(array_unique(array_merge($keywordIds, $semanticIds)));
        $rows = [];

        foreach ($union as $id) {
            $keywordRank = $keywordRanks[$id] ?? null;
            $semanticRank = $semanticRanks[$id] ?? null;
            $tier = isset($exactSku[$id]) ? 0 : (isset($exactName[$id]) ? 1 : 2);

            $rows[] = [
                'id' => $id,
                'tier' => $tier,
                'score' => $this->rrfScore($keywordRank, $semanticRank),
                'keyword_rank' => $keywordRank,
                'semantic_rank' => $semanticRank,
            ];
        }

        usort($rows, static function (array $left, array $right): int {
            $tier = $left['tier'] <=> $right['tier'];

            if ($tier !== 0) {
                return $tier;
            }

            $score = $right['score'] <=> $left['score'];

            if ($score !== 0) {
                return $score;
            }

            $keywordRank = ($left['keyword_rank'] ?? PHP_INT_MAX) <=> ($right['keyword_rank'] ?? PHP_INT_MAX);

            if ($keywordRank !== 0) {
                return $keywordRank;
            }

            $semanticRank = ($left['semantic_rank'] ?? PHP_INT_MAX) <=> ($right['semantic_rank'] ?? PHP_INT_MAX);

            if ($semanticRank !== 0) {
                return $semanticRank;
            }

            return $left['id'] <=> $right['id'];
        });

        return array_column($rows, 'id');
    }

    public function rrfScore(?int $keywordRank, ?int $semanticRank): float
    {
        $k = max(1, (int) config('semantic-search.rrf_k', 60));
        $keywordWeight = (float) config('semantic-search.keyword_weight', 1.0);
        $semanticWeight = (float) config('semantic-search.semantic_weight', 1.0);
        $score = 0.0;

        if ($keywordRank !== null) {
            $score += $keywordWeight / ($k + $keywordRank);
        }

        if ($semanticRank !== null) {
            $score += $semanticWeight / ($k + $semanticRank);
        }

        return $score;
    }
}
