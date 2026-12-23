<?php

namespace App\Services\Fashion;

use InvalidArgumentException;

class FashionPages
{
    public const SHOP_SLUGS = ['nep-studio', 'nhip-daily'];

    public const BANNER_KEYS = ['hero', 'promo1', 'promo2', 'look1', 'look2', 'look3'];

    public function __construct(
        private readonly FashionPageBuilder $builder,
        private readonly FashionPagePublisher $publisher,
    ) {}

    public function build(string $shopSlug, array $bannerUrls): void
    {
        if (! in_array($shopSlug, self::SHOP_SLUGS, true)) {
            throw new InvalidArgumentException(
                'Unknown fashion demo shop ['.$shopSlug.']. Expected one of: '.implode(', ', self::SHOP_SLUGS).'.'
            );
        }

        $urls = array_values($bannerUrls);

        if (count($urls) !== count(self::BANNER_KEYS)) {
            throw new InvalidArgumentException(
                'Expected '.count(self::BANNER_KEYS).' banner URLs in order: '.implode(', ', self::BANNER_KEYS).'.'
            );
        }

        foreach ($urls as $index => $url) {
            if (! is_string($url) || trim($url) === '') {
                throw new InvalidArgumentException(
                    'Banner URL for ['.self::BANNER_KEYS[$index].'] must be a non-empty string.'
                );
            }
        }

        $bannerMedia = $this->publisher->ensureBannerMedia($shopSlug, $urls);
        $definitions = $this->builder->definitions($shopSlug, $bannerMedia);

        $this->publisher->publishDefinitions($definitions);
    }
}
