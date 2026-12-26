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

    /**
     * @param  array<int, mixed>  $bannerUrls  Catalog input; every URL is validated below.
     * @param  array<string, mixed>|null  $homepageTemplate  Finalized Puck published_data for the NHỊP Daily home page.
     */
    public function build(string $shopSlug, array $bannerUrls, ?array $homepageTemplate = null): void
    {
        if (! in_array($shopSlug, self::SHOP_SLUGS, true)) {
            throw new InvalidArgumentException(
                'Unknown fashion demo shop ['.$shopSlug.']. Expected one of: '.implode(', ', self::SHOP_SLUGS).'.'
            );
        }

        if ($homepageTemplate !== null && $shopSlug !== 'nhip-daily') {
            throw new InvalidArgumentException(
                'Storefront homepage templates are supported only for NHỊP Daily single-shop imports.'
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

        if ($homepageTemplate !== null) {
            $replaced = false;

            foreach ($definitions as $index => $definition) {
                if ($definition['slug'] !== 'home') {
                    continue;
                }

                $templateTitle = $homepageTemplate['root']['props']['title'] ?? null;
                $title = is_string($templateTitle) && trim($templateTitle) !== ''
                    ? trim($templateTitle)
                    : $definition['title'];

                $definitions[$index]['title'] = $title;
                $definitions[$index]['data'] = $homepageTemplate;
                $replaced = true;
            }

            if (! $replaced) {
                throw new InvalidArgumentException('FashionPages builder did not define the home page for the template.');
            }
        }

        $this->publisher->publishDefinitions($definitions);
    }
}
