<?php

namespace App\Services\Ai;

use App\Exceptions\AiUnavailableException;

class AiIntentClassifier
{
    public const STOREFRONT_TOPICS = [
        'product_search',
        'product_compare',
        'product_similar',
        'off_topic',
        'ambiguous',
    ];

    public const MERCHANT_TOPICS = [
        'products',
        'inventory',
        'orders',
        'revenue',
        'promotions',
        'descriptions',
        'promotion_ideas',
        ...AiMerchantReadService::TOPICS,
        'unsupported_action',
        'off_topic',
        'ambiguous',
    ];

    public const STOREFRONT_SCHEMA = [
        'type' => 'object',
        'properties' => [
            'topic' => ['type' => 'string', 'enum' => self::STOREFRONT_TOPICS],
            'query' => ['type' => 'string', 'maxLength' => 200],
            'min_price' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => AiStorefrontBudget::MAX_AMOUNT],
            'max_price' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => AiStorefrontBudget::MAX_AMOUNT],
            'category_slug' => ['type' => ['string', 'null'], 'maxLength' => 120],
            'product_refs' => [
                'type' => 'array',
                'items' => ['type' => 'string', 'maxLength' => 120],
                'maxItems' => 3,
            ],
        ],
        'required' => ['topic', 'query', 'min_price', 'max_price', 'category_slug', 'product_refs'],
        'additionalProperties' => false,
    ];

    public const MERCHANT_SCHEMA = [
        'type' => 'object',
        'properties' => [
            'topic' => ['type' => 'string', 'enum' => self::MERCHANT_TOPICS],
            'product_ref' => ['type' => 'string', 'maxLength' => 120],
        ],
        'required' => ['topic', 'product_ref'],
        'additionalProperties' => false,
    ];

    public function __construct(
        private readonly GeminiClient $client,
        private readonly AiGuard $guard,
    ) {}

    /**
     * @return array{topic:string,query:string,min_price:?int,max_price:?int,category_slug:?string,product_refs:array<int,string>}
     *
     * @throws AiUnavailableException
     */
    public function classifyStorefront(string $message, array $categories = []): array
    {
        $payload = ['message' => $message];
        if ($categories !== []) {
            $payload['available_categories'] = $categories;
        }
        $data = $this->client->generateJson(
            StorefrontSystemPrompt::CLASSIFIER,
            $payload,
            self::STOREFRONT_SCHEMA,
            256,
        );

        return $this->validateStorefront($data);
    }

    /**
     * @return array{topic: string, product_ref: string}
     *
     * @throws AiUnavailableException
     */
    public function classifyMerchant(string $message): array
    {
        $data = $this->client->generateJson(
            MerchantSystemPrompt::CLASSIFIER,
            ['message' => $message],
            self::MERCHANT_SCHEMA,
            256,
        );

        return $this->validateMerchant($data);
    }

    /**
     * @param  array<string, mixed>|null  $data
     * @return array{topic:string,query:string,min_price:?int,max_price:?int,category_slug:?string,product_refs:array<int,string>}
     *
     * @throws AiUnavailableException
     */
    private function validateStorefront(?array $data): array
    {
        if ($data === null || ! $this->hasExactKeys($data, ['topic', 'query', 'min_price', 'max_price', 'category_slug', 'product_refs'])) {
            throw new AiUnavailableException;
        }

        $topic = $data['topic'];
        $query = $data['query'];
        $minPrice = $data['min_price'];
        $maxPrice = $data['max_price'];
        $category = $data['category_slug'];
        $refs = $data['product_refs'];

        if (! is_string($topic) || ! in_array($topic, self::STOREFRONT_TOPICS, true)) {
            throw new AiUnavailableException;
        }

        if (! is_string($query) || mb_strlen($query) > 200
            || ! AiStorefrontBudget::validFilter(AiStorefrontBudget::filter(is_int($minPrice) ? $minPrice : null, is_int($maxPrice) ? $maxPrice : null))
            || ($minPrice !== null && ! is_int($minPrice)) || ($maxPrice !== null && ! is_int($maxPrice))
            || ($category !== null && (! is_string($category) || $category === '' || mb_strlen($category) > 120 || ! $this->guard->fieldIsSafe($category)))) {
            throw new AiUnavailableException;
        }

        if (! is_array($refs) || ! array_is_list($refs) || count($refs) > 3) {
            throw new AiUnavailableException;
        }

        $cleanRefs = [];

        foreach ($refs as $ref) {
            if (! is_string($ref) || trim($ref) === '' || mb_strlen($ref) > 120 || ! $this->guard->fieldIsSafe($ref)) {
                throw new AiUnavailableException;
            }

            $cleanRefs[] = trim($ref);
        }

        if ($query !== '' && ! $this->guard->fieldIsSafe($query)) {
            throw new AiUnavailableException;
        }

        return [
            'topic' => $topic,
            'query' => trim($query),
            'min_price' => $minPrice,
            'max_price' => $maxPrice,
            'category_slug' => $category,
            'product_refs' => $cleanRefs,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $data
     * @return array{topic: string, product_ref: string}
     *
     * @throws AiUnavailableException
     */
    private function validateMerchant(?array $data): array
    {
        if ($data === null || ! $this->hasExactKeys($data, ['topic', 'product_ref'])) {
            throw new AiUnavailableException;
        }

        $topic = $data['topic'];
        $ref = $data['product_ref'];

        if (! is_string($topic) || ! in_array($topic, self::MERCHANT_TOPICS, true)) {
            throw new AiUnavailableException;
        }

        if (! is_string($ref) || mb_strlen($ref) > 120) {
            throw new AiUnavailableException;
        }

        $ref = trim($ref);

        if ($ref !== '' && ! $this->guard->fieldIsSafe($ref)) {
            throw new AiUnavailableException;
        }

        if ($topic !== 'descriptions' && $ref !== '') {
            throw new AiUnavailableException;
        }

        return ['topic' => $topic, 'product_ref' => $ref];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $expected
     */
    private function hasExactKeys(array $data, array $expected): bool
    {
        $actual = array_keys($data);
        sort($actual);
        sort($expected);

        return $actual === $expected;
    }
}
