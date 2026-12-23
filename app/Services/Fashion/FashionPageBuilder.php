<?php

namespace App\Services\Fashion;

use App\Models\Category;
use App\Models\Product;

class FashionPageBuilder
{
    private const SHOP_TITLES = [
        'nep-studio' => 'NẾP Studio',
        'nhip-daily' => 'NHỊP Daily',
    ];

    private const GRID_SLOTS = ['column1', 'column2', 'column3', 'column4'];

    private const GRID_PRESET_COUNTS = [
        'one' => 1,
        'halves' => 2,
        'third-left' => 2,
        'third-right' => 2,
        'thirds' => 3,
        'quarters' => 4,
    ];

    /**
     * @param  array<string, array{mediaId: int, alt: string}>  $bannerMedia
     * @return array<int, array{slug: string, title: string, page_type: string, data: array<string, mixed>}>
     */
    public function definitions(string $shopSlug, array $bannerMedia): array
    {
        $context = $this->context();
        $shopTitle = self::SHOP_TITLES[$shopSlug];

        $definitions = [
            $this->homePage($shopSlug, $shopTitle, $context, $bannerMedia),
            $this->collectionLayoutPage($shopSlug, $context, $bannerMedia),
            $this->productLayoutPage($shopSlug, $context, $bannerMedia, null),
            $this->aboutPage($shopSlug, $shopTitle, $context, $bannerMedia),
            $this->sizeGuidePage($shopSlug, $shopTitle),
        ];

        foreach ($this->policyDefinitions($shopSlug, $shopTitle) as $policy) {
            $definitions[] = $policy;
        }

        foreach ($context['representatives'] as $representative) {
            $definitions[] = $this->productLayoutPage($shopSlug, $context, $bannerMedia, $representative);
        }

        return $definitions;
    }

    /**
     * @return array<string, mixed>
     */
    private function context(): array
    {
        $allCategories = Category::query()->orderBy('id')->get(['id', 'name', 'slug', 'parent_id', 'media_id']);
        $topLevel = $allCategories->filter(fn (Category $category) => $category->parent_id === null)->values();

        if ($topLevel->count() < 5) {
            $used = $topLevel->pluck('id')->map(fn ($id) => (int) $id)->all();
            $extras = $allCategories
                ->reject(fn (Category $category) => in_array((int) $category->id, $used, true))
                ->values();
            $topLevel = $topLevel->concat($extras)->values();
        }

        $topLevel = $topLevel->take(5)->values();
        $products = Product::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'name', 'slug', 'category_id']);
        $childrenByParent = $allCategories->whereNotNull('parent_id')->groupBy('parent_id');
        $representatives = [];

        foreach ($topLevel as $category) {
            $children = $childrenByParent->get($category->id) ?? collect();
            $categoryIds = collect([$category->id])
                ->merge($children->pluck('id'))
                ->map(fn ($id) => (int) $id)
                ->all();
            $product = $products->first(
                fn (Product $item) => in_array((int) $item->category_id, $categoryIds, true)
            );

            if ($product !== null) {
                $representatives[] = ['category' => $category, 'product' => $product];
            }
        }

        return [
            'categories' => $topLevel,
            'representatives' => $representatives,
            'primary_category' => $topLevel->get(0)?->slug,
            'secondary_category' => $topLevel->get(1)?->slug,
            'representative_product' => $representatives[0]['product'] ?? null,
            'product_count' => $products->count(),
            'category_count' => $allCategories->count(),
            'category_slugs' => $allCategories->pluck('slug')->map(fn ($slug) => (string) $slug)->all(),
            'category_names' => $allCategories->mapWithKeys(
                fn (Category $category) => [(int) $category->id => mb_strtolower((string) $category->name)]
            )->all(),
            'products' => $products,
            'product_slugs' => $products->pluck('slug')->map(fn ($slug) => (string) $slug)->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, array{mediaId: int, alt: string}>  $bannerMedia
     * @return array{slug: string, title: string, page_type: string, data: array<string, mixed>}
     */
    private function homePage(string $shopSlug, string $shopTitle, array $context, array $bannerMedia): array
    {
        $content = $shopSlug === 'nep-studio'
            ? $this->nepHomeContent($context, $bannerMedia)
            : $this->nhipHomeContent($context, $bannerMedia);

        $announcement = $shopSlug === 'nep-studio'
            ? [
                'id' => 'nep-announcement',
                'placement' => 'above-header',
                'content' => [
                    'preset' => 'new',
                    'eyebrow' => 'NẾP Studio',
                    'title' => 'Bộ sưu tập Linen đã lên kệ',
                    'description' => 'Chất vải nhẹ, tông màu dịu, đóng gói cẩn thận.',
                    'ctaLabel' => 'Khám phá bộ sưu tập',
                    'ctaHref' => '/collections/all',
                ],
            ]
            : [
                'id' => 'nhip-announcement',
                'placement' => 'above-header',
                'content' => [
                    'preset' => 'seasonal',
                    'eyebrow' => 'NHỊP Daily',
                    'title' => 'Bộ sưu tập mới lên kệ mỗi tuần',
                    'description' => 'Từ phố đến sân tập, chọn nhanh theo nhu cầu.',
                    'ctaLabel' => 'Mua ngay',
                    'ctaHref' => '/collections/all',
                ],
            ];

        return $this->page('home', $shopTitle, 'home', $content, [
            'theme' => $this->palette($shopSlug),
            'storefrontBanners' => [$announcement],
        ]);
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, array{mediaId: int, alt: string}>  $bannerMedia
     * @return array<int, array<string, mixed>>
     */
    private function nepHomeContent(array $context, array $bannerMedia): array
    {
        $linenHref = $this->linenProductHref($context);
        $relatedSlug = $this->productGridCategorySlug($context, ['so-mi-dai-tay', 'ao-thuong-ngay'], 'primary');

        return [
            $this->block('nep-home-hero', 'HeroSection', [
                'eyebrow' => 'Bộ sưu tập Linen 2026',
                'title' => 'Mặc nhẹ những ngày nắng',
                'description' => 'Chất linen thoáng mát, đường cắt tối giản cho những ngày dài ngoài phố.',
                'buttonLabel' => 'Khám phá bộ sưu tập',
                'buttonHref' => '/collections/all',
                'image' => $this->mediaRef($bannerMedia['hero']),
            ]),
            ...$this->categoryShowcaseBlocks('nep-studio', $context),
            $this->productGridBlock('nep-home-linen', 'Sơ mi linen cho ngày nắng', 4, $relatedSlug),
            $this->productGridBlock('nep-home-new', 'Sản phẩm mới về', 8),
            $this->block('nep-home-promo1', 'PromoBanner', [
                'title' => 'Linen trong nắng xiên',
                'description' => 'Chất vải thoáng khí, bề mặt mềm mại và càng mặc càng vào form.',
                'buttonLabel' => 'Xem sơ mi linen',
                'buttonHref' => $linenHref,
                'image' => $this->mediaRef($bannerMedia['promo1']),
                'align' => 'left',
            ]),
            $this->block('nep-home-looks', 'ImageGallery', [
                'title' => 'Ba bộ phối linen',
                'layout' => 'grid',
                'ratio' => 'portrait',
                'images' => [
                    $this->mediaRef($bannerMedia['look1']),
                    $this->mediaRef($bannerMedia['look2']),
                    $this->mediaRef($bannerMedia['look3']),
                ],
            ]),
            $this->block('nep-home-promo2', 'PromoBanner', [
                'title' => 'Chọn size vừa vặn',
                'description' => 'Bảng đo cơ thể và gợi ý phom dáng giúp bạn chọn nhanh.',
                'buttonLabel' => 'Hướng dẫn chọn size',
                'buttonHref' => '/size-guide',
                'image' => $this->mediaRef($bannerMedia['promo2']),
                'align' => 'left',
            ]),
            $this->block('nep-home-benefits', 'BenefitsSection', [
                'title' => 'Vì sao chọn NẾP Studio',
                'items' => [
                    ['icon' => 'leaf', 'iconImage' => null, 'title' => 'Chất liệu dễ chịu', 'description' => 'Ưu tiên vải thoáng, thấm hút tốt'],
                    ['icon' => 'truck', 'iconImage' => null, 'title' => 'Giao hàng cẩn thận', 'description' => 'Đóng gói gọn gàng, toàn quốc'],
                    ['icon' => 'refresh', 'iconImage' => null, 'title' => 'Đổi trả trong 7 ngày', 'description' => 'Theo chính sách đổi trả của NẾP'],
                    ['icon' => 'headphones', 'iconImage' => null, 'title' => 'Tư vấn chọn size', 'description' => 'Hỗ trợ trước khi bạn đặt hàng'],
                ],
            ]),
            $this->gridBlock('nep-home-links', 'thirds', [
                'column1' => [
                    $this->iconCardBlock('nep-home-link-about', 'heart', 'Về NẾP Studio', 'Câu chuyện, chất liệu và cách NẾP chọn từng mẫu.', '/about'),
                ],
                'column2' => [
                    $this->iconCardBlock('nep-home-link-size', 'star', 'Hướng dẫn chọn size', 'Bảng đo và mẹo chọn form phù hợp.', '/size-guide'),
                ],
                'column3' => [
                    $this->iconCardBlock('nep-home-link-return', 'refresh', 'Chính sách đổi trả', 'Điều kiện và quy trình đổi trả rõ ràng.', '/policies/return-policy'),
                ],
            ], ['gap' => 'md', 'maxWidth' => 'wide']),
            $this->block('nep-home-faq', 'FaqSection', [
                'title' => 'Câu hỏi thường gặp',
                'openFirst' => true,
                'items' => [
                    ['question' => 'NẾP giao hàng trong bao lâu?', 'answer' => 'Đơn hàng được xử lý trong 24 giờ và giao toàn quốc theo chính sách giao hàng.'],
                    ['question' => 'Tôi nên chọn size thế nào?', 'answer' => 'Xem hướng dẫn chọn size hoặc liên hệ NẾP để được tư vấn theo số đo cơ thể.'],
                    ['question' => 'Sản phẩm có thể đổi trả không?', 'answer' => 'Có, NẾP hỗ trợ đổi trả trong 7 ngày theo chính sách đổi trả.'],
                ],
            ]),
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, array{mediaId: int, alt: string}>  $bannerMedia
     * @return array<int, array<string, mixed>>
     */
    private function nhipHomeContent(array $context, array $bannerMedia): array
    {
        $jacketHref = $this->categoryTargetHref($context, 'ao-gio', ['áo gió', 'ao-gio', 'parka', 'gió'], '/collections/all');
        $activeHref = $this->categoryTargetHref($context, 'ao-the-thao', ['áo thể thao', 'ao-the-thao', 'thể thao', 'dry-ex', 'airism', 'jogger'], '/collections/all');
        $jacketGrid = $this->productGridCategorySlug($context, ['chong-nang', 'ao-gio', 'ao-phao'], 'primary');
        $activeGrid = $this->productGridCategorySlug($context, ['ao-the-thao', 'quan-the-thao', 'bo-mac-nha'], 'secondary');

        return [
            $this->block('nhip-home-hero', 'HeroSection', [
                'eyebrow' => 'Streetwear & Active',
                'title' => 'Từ phố đến sân tập',
                'description' => 'Đồ mặc hằng ngày và đồ tập gọn nhẹ, đủ nhanh cho nhịp sống thành phố.',
                'buttonLabel' => 'Mua theo nhu cầu',
                'buttonHref' => '/collections/all',
                'image' => $this->mediaRef($bannerMedia['hero']),
            ]),
            $this->block('nhip-home-search', 'ProductSearch', [
                'title' => 'Tìm nhanh trong shop',
                'placeholder' => 'Tìm áo khoác, quần tập, sơ mi...',
                'limit' => 6,
            ]),
            ...$this->categoryShowcaseBlocks('nhip-daily', $context),
            $this->gridBlock('nhip-home-promo-grid', 'halves', [
                'column1' => [
                    $this->block('nhip-home-promo1', 'PromoBanner', [
                        'title' => 'Áo khoác lên phố',
                        'description' => 'Chống nắng, gió và phao nhẹ cho những ngày thời tiết đổi nhanh.',
                        'buttonLabel' => 'Xem áo gió',
                        'buttonHref' => $jacketHref,
                        'image' => $this->mediaRef($bannerMedia['promo1']),
                        'align' => 'left',
                    ]),
                ],
                'column2' => [
                    $this->block('nhip-home-promo2', 'PromoBanner', [
                        'title' => 'Đồ tập bứt tốc',
                        'description' => 'Bộ mặc nhà và đồ thể thao co giãn, thoáng khí khi vận động.',
                        'buttonLabel' => 'Xem đồ tập',
                        'buttonHref' => $activeHref,
                        'image' => $this->mediaRef($bannerMedia['promo2']),
                        'align' => 'left',
                    ]),
                ],
            ], [
                'gap' => 'md',
                'maxWidth' => 'wide',
                'spans' => [
                    'column1' => ['mobile' => 12, 'tablet' => 12, 'desktop' => 8],
                    'column2' => ['mobile' => 12, 'tablet' => 12, 'desktop' => 4],
                ],
            ]),
            $this->productGridBlock('nhip-home-jackets', 'Áo khoác & chống nắng', 4, $jacketGrid),
            $this->productGridBlock('nhip-home-active', 'Đồ tập năng động', 4, $activeGrid),
            $this->block('nhip-home-looks', 'ImageGallery', [
                'title' => 'Ba bộ phối cho nhịp sống hằng ngày',
                'layout' => 'featured',
                'ratio' => 'portrait',
                'images' => [
                    $this->mediaRef($bannerMedia['look1']),
                    $this->mediaRef($bannerMedia['look2']),
                    $this->mediaRef($bannerMedia['look3']),
                ],
            ]),
            $this->block('nhip-home-benefits', 'BenefitsSection', [
                'title' => 'Mua sắm không ma sát',
                'items' => [
                    ['icon' => 'truck', 'iconImage' => null, 'title' => 'Giao nhanh toàn quốc', 'description' => 'Xử lý đơn trong ngày làm việc'],
                    ['icon' => 'shield', 'iconImage' => null, 'title' => 'Thông tin rõ ràng', 'description' => 'Màu, size và tồn kho hiển thị trước khi mua'],
                    ['icon' => 'credit-card', 'iconImage' => null, 'title' => 'Thanh toán linh hoạt', 'description' => 'Chọn phương thức phù hợp khi đặt hàng'],
                    ['icon' => 'refresh', 'iconImage' => null, 'title' => 'Đổi trả trong 7 ngày', 'description' => 'Theo chính sách đổi trả của NHỊP'],
                ],
            ]),
            $this->gridBlock('nhip-home-links', 'thirds', [
                'column1' => [
                    $this->iconCardBlock('nhip-home-link-about', 'sparkles', 'Về NHỊP Daily', 'Tinh thần đường phố và tinh thần tập luyện của NHỊP.', '/about'),
                ],
                'column2' => [
                    $this->iconCardBlock('nhip-home-link-size', 'package', 'Hướng dẫn chọn size', 'Chọn nhanh size áo, quần và đồ tập.', '/size-guide'),
                ],
                'column3' => [
                    $this->iconCardBlock('nhip-home-link-shipping', 'truck', 'Chính sách giao hàng', 'Thời gian, phí giao và cách nhận hàng.', '/policies/shipping-policy'),
                ],
            ], ['gap' => 'md', 'maxWidth' => 'wide']),
            $this->block('nhip-home-faq', 'FaqSection', [
                'title' => 'Hỏi nhanh đáp gọn',
                'openFirst' => true,
                'items' => [
                    ['question' => 'Làm sao chọn đúng màu và size?', 'answer' => 'Chọn màu và size ngay trên trang sản phẩm để xem tồn kho thực tế trước khi thêm vào giỏ.'],
                    ['question' => 'NHỊP giao hàng và đổi trả thế nào?', 'answer' => 'Xem chính sách giao hàng và chính sách đổi trả để biết thời gian và điều kiện áp dụng.'],
                    ['question' => 'Có thể tìm sản phẩm nhanh không?', 'answer' => 'Dùng ô tìm kiếm phía trên hoặc duyệt theo danh mục để tìm sản phẩm phù hợp.'],
                ],
            ]),
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, array{mediaId: int, alt: string}>  $bannerMedia
     * @return array{slug: string, title: string, page_type: string, data: array<string, mixed>}
     */
    private function collectionLayoutPage(string $shopSlug, array $context, array $bannerMedia): array
    {
        $listing = $this->block(
            $shopSlug === 'nep-studio' ? 'nep-collection-listing' : 'nhip-collection-listing',
            'CollectionListing',
            [
                'title' => '',
                'emptyMessage' => 'Bộ sưu tập này đang được cập nhật mẫu mới.',
                'sort' => $shopSlug === 'nep-studio' ? 'latest' : 'price_asc',
                'limit' => 24,
                'columns' => 4,
                'showFilters' => true,
                'showSort' => true,
                'showPagination' => true,
            ]
        );

        $content = $shopSlug === 'nep-studio'
            ? [
                $this->block('nep-collection-promo', 'PromoBanner', [
                    'title' => 'Gợi ý phối cho bộ sưu tập',
                    'description' => 'Chọn áo, quần và phụ kiện theo tông màu dịu của NẾP.',
                    'buttonLabel' => 'Xem sơ mi linen',
                    'buttonHref' => $this->linenProductHref($context),
                    'image' => $this->mediaRef($bannerMedia['promo2']),
                    'align' => 'left',
                ]),
                $listing,
            ]
            : [
                $listing,
                $this->block('nhip-collection-promo', 'PromoBanner', [
                    'title' => 'Mix thêm một lớp',
                    'description' => 'Kết hợp áo khoác mỏng với đồ thường ngày hoặc đồ tập.',
                    'buttonLabel' => 'Xem tất cả sản phẩm',
                    'buttonHref' => '/collections/all',
                    'image' => $this->mediaRef($bannerMedia['promo1']),
                    'align' => 'center',
                ]),
            ];

        return $this->page('collection-layout', 'Bộ sưu tập', 'collection', $content);
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, array{mediaId: int, alt: string}>  $bannerMedia
     * @param  array{category: Category, product: Product}|null  $representative
     * @return array{slug: string, title: string, page_type: string, data: array<string, mixed>}
     */
    private function productLayoutPage(
        string $shopSlug,
        array $context,
        array $bannerMedia,
        ?array $representative,
    ): array {
        $isNep = $shopSlug === 'nep-studio';
        $relatedTitle = $representative !== null
            ? 'Gợi ý cùng '.$representative['category']->name
            : 'Sản phẩm liên quan';
        $gallery = $this->block(
            $shopSlug.'-product-gallery',
            'ProductGallery',
            $isNep
                ? [
                    'title' => '',
                    'layout' => 'stacked',
                    'aspectRatio' => 'portrait',
                    'showThumbnails' => true,
                    'showZoom' => false,
                ]
                : [
                    'title' => '',
                    'layout' => 'carousel',
                    'aspectRatio' => 'portrait',
                    'showThumbnails' => true,
                    'showZoom' => true,
                ]
        );
        $heading = $this->block($shopSlug.'-product-heading', 'ProductHeading', [
            'eyebrow' => $this->shopTitle($shopSlug),
            'alignment' => 'left',
            'headingLevel' => 'h1',
            'showBrand' => true,
            'showRating' => true,
            'showSku' => ! $isNep,
        ]);
        $price = $this->block($shopSlug.'-product-price', 'ProductPrice', [
            'alignment' => 'left',
            'showCompareAt' => true,
            'showDiscountBadge' => true,
            'showTaxNote' => $isNep,
        ]);
        $variants = $this->block($shopSlug.'-product-variants', 'ProductVariants', [
            'title' => $isNep ? 'Chọn màu & size' : 'Màu sắc & Kích cỡ',
            'selectorStyle' => 'buttons',
            'showStock' => true,
            'showLabels' => true,
        ]);
        $purchase = $this->block($shopSlug.'-product-purchase', 'ProductPurchase', [
            'ctaLabel' => 'Thêm vào giỏ',
            'buyNowLabel' => 'Mua ngay',
            'note' => $isNep
                ? 'Giao hàng toàn quốc, đóng gói cẩn thận.'
                : 'Chọn màu và size để xem tồn kho thực tế.',
            'showQuantity' => true,
            'showAddToCart' => true,
            'showBuyNow' => true,
            'stickyMobile' => false,
        ]);

        $content = [
            $this->gridBlock($shopSlug.'-product-grid', 'halves', [
                'column1' => [$gallery],
                'column2' => [$heading, $price, $variants, $purchase],
            ], [
                'gap' => 'md',
                'maxWidth' => 'wide',
                'stickyColumn' => 'column2',
                'spans' => [
                    'column1' => ['mobile' => 12, 'tablet' => 12, 'desktop' => $isNep ? 7 : 6],
                    'column2' => ['mobile' => 12, 'tablet' => 12, 'desktop' => $isNep ? 5 : 6],
                ],
            ]),
            $this->block($shopSlug.'-product-description', 'ProductDescription', [
                'title' => 'Mô tả sản phẩm',
                'maxLines' => 8,
                'collapsible' => false,
                'defaultExpanded' => true,
            ]),
            $this->block($shopSlug.'-product-specs', 'ProductSpecs', [
                'title' => $isNep ? 'Thông số & chất liệu' : 'Thông số kỹ thuật',
                'mode' => $isNep ? 'grouped' : 'tabs',
                'emptyText' => 'Thông số sản phẩm sẽ được cập nhật.',
                'rows' => [
                    ['key' => 'material', 'label' => 'Chất liệu', 'group' => 'Thông số chung', 'hidden' => false],
                ],
            ]),
            $this->block($shopSlug.'-product-related', 'ProductRelated', [
                'title' => $relatedTitle,
                'source' => $isNep ? 'same_category' : 'related',
                'limit' => 8,
                'columns' => 4,
                'showPrice' => true,
            ]),
            $this->block($shopSlug.'-product-reviews', 'ProductReviews', [
                'title' => 'Đánh giá từ khách hàng',
                'limit' => 10,
                'showSummary' => true,
                'showForm' => true,
            ]),
        ];

        if (! $isNep) {
            $content = [
                $content[0],
                $content[2],
                $content[1],
                $content[3],
                $content[4],
            ];
        }

        $slug = $representative !== null
            ? 'product-layout-product-'.$representative['product']->id
            : 'product-layout';
        $title = $representative !== null
            ? $representative['product']->name
            : 'Chi tiết sản phẩm';

        return $this->page($slug, $title, 'product', $content);
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, array{mediaId: int, alt: string}>  $bannerMedia
     * @return array{slug: string, title: string, page_type: string, data: array<string, mixed>}
     */
    private function aboutPage(string $shopSlug, string $shopTitle, array $context, array $bannerMedia): array
    {
        $isNep = $shopSlug === 'nep-studio';

        $story = $this->block($shopSlug.'-about-story', 'StorySection', [
            'eyebrow' => $isNep ? 'Câu chuyện NẾP' : 'Tinh thần NHỊP',
            'title' => $isNep
                ? 'Nhẹ như một hơi thở giữa ngày dài'
                : 'Năng lượng mỗi ngày, không cần cường điệu',
            'description' => $isNep
                ? 'NẾP Studio chọn những chất liệu dễ chịu, tông màu trầm ấm và phom dáng đủ thoáng để bạn mặc lâu, mặc nhiều lần.'
                : 'NHỊP Daily bắt đầu từ nhịp đi bộ trên phố và kết thúc ở buổi tập tối. Mỗi món đồ được chọn để dễ phối, dễ mang theo.',
            'quote' => $isNep
                ? 'Mặc vừa đủ, sống vừa đủ, để lại một chút dư âm.'
                : 'Đi nhanh, mặc gọn, giữ nhịp của riêng bạn.',
            'signature' => $isNep ? 'Đội ngũ NẾP Studio' : 'Đội ngũ NHỊP Daily',
            'image' => $this->mediaRef($bannerMedia[$isNep ? 'look2' : 'look3']),
            'imagePosition' => $isNep ? 'left' : 'right',
            'buttonLabel' => 'Xem bộ sưu tập',
            'buttonHref' => '/collections/all',
            'headingStyle' => $isNep ? 'serif' : 'sans',
        ]);

        $stats = $this->block($shopSlug.'-about-stats', 'StatsSection', [
            'eyebrow' => $isNep ? 'NẾP trong con số' : 'NHỊP trong con số',
            'title' => $isNep ? 'Tĩnh tại và bền bỉ' : 'Đủ nhanh, đủ gọn',
            'description' => $isNep
                ? 'Một danh mục được sắp xếp theo nhịp sống thường ngày, không chạy theo xu hướng ngắn hạn.'
                : 'Danh mục được chia theo nhu cầu để bạn tìm đúng món đồ trong vài lần chạm.',
            'variant' => $isNep ? 'cards' : 'tinted',
            'columns' => '3',
            'headingStyle' => $isNep ? 'serif' : 'sans',
            'items' => [
                ['icon' => 'sparkles', 'value' => (string) $context['product_count'], 'label' => 'Mẫu thời trang', 'note' => 'Đang hoạt động trong shop'],
                ['icon' => 'package', 'value' => (string) $context['category_count'], 'label' => 'Danh mục', 'note' => 'Nhóm cha và nhóm con'],
                ['icon' => 'truck', 'value' => 'Toàn quốc', 'label' => 'Giao hàng', 'note' => 'Theo chính sách của shop'],
            ],
        ]);

        $contact = $this->block($shopSlug.'-about-contact', 'ContactSection', [
            'eyebrow' => 'Ghé thăm',
            'title' => $isNep ? 'Ghé NẾP để được tư vấn' : 'Liên hệ NHỊP Daily',
            'description' => $isNep
                ? 'Đội ngũ NẾP hỗ trợ chọn size, chất liệu và cách phối trước khi bạn đặt hàng.'
                : 'Cần hỏi về màu, size hoặc tồn kho? Đội ngũ NHỊP trả lời trong giờ làm việc.',
            'channels' => [
                ['icon' => 'phone', 'label' => 'Hỗ trợ trực tuyến', 'value' => 'Kênh hỗ trợ demo trực tuyến', 'href' => '', 'note' => 'Bản demo, không có tổng đài thật'],
                ['icon' => 'mail', 'label' => 'Liên hệ', 'value' => 'Hộp thư demo trực tuyến', 'href' => '', 'note' => 'Không gửi thư thật trong bản demo'],
                ['icon' => 'store', 'label' => 'Cửa hàng', 'value' => 'Không gian demo trực tuyến', 'href' => '', 'note' => 'Mua sắm trên storefront'],
                ['icon' => 'clock', 'label' => 'Giờ hỗ trợ', 'value' => 'Theo giờ làm việc demo', 'href' => '', 'note' => 'Không có quầy giao dịch thật'],
            ],
            'hours' => 'Hỗ trợ trực tuyến (demo)',
            'note' => $isNep
                ? 'Bạn có thể xem trước hướng dẫn chọn size để chuẩn bị số đo khi liên hệ.'
                : 'Bạn có thể xem trước chính sách đổi trả trước khi liên hệ.',
            'buttonLabel' => $isNep ? 'Hướng dẫn chọn size' : 'Chính sách đổi trả',
            'buttonHref' => $isNep ? '/size-guide' : '/policies/return-policy',
            'headingStyle' => $isNep ? 'serif' : 'sans',
        ]);

        return $this->page('about', 'Về '.$shopTitle, 'content', [$story, $stats, $contact]);
    }

    /**
     * @return array{slug: string, title: string, page_type: string, data: array<string, mixed>}
     */
    private function sizeGuidePage(string $shopSlug, string $shopTitle): array
    {
        $isNep = $shopSlug === 'nep-studio';

        $section = $this->block($shopSlug.'-size-guide', 'PolicySection', [
            'eyebrow' => $isNep ? 'Size & Form' : 'Fit guide',
            'title' => $isNep ? 'Chọn size vừa vặn, mặc thoải mái' : 'Chọn size nhanh, mặc đúng nhịp',
            'intro' => $isNep
                ? 'Đo cơ thể khi mặc trang phục mỏng, so sánh với bảng size và chọn theo kiểu dáng bạn muốn mặc.'
                : 'Chọn size theo mục đích sử dụng: vừa ôm khi tập hay thoải mái khi đi phố.',
            'updatedLabel' => 'Cập nhật 12/2026',
            'showToc' => true,
            'sections' => $isNep
                ? [
                    ['heading' => 'Cách đo cơ thể', 'body' => 'Vòng ngực: đo ngang phần đầy nhất. Vòng eo: đo nơi nhỏ nhất của thắt lưng. Vòng hông: đo ngang phần đầy nhất. Giữ thước dây song song mặt đất.'],
                    ['heading' => 'Áo thường ngày và sơ mi', 'body' => 'Nếu thích mặc gọn chọn đúng số đo ngực. Nếu thích phối lớp chọn tăng một size. Với sơ mi linen, chọn theo vai vì vải ít co giãn.'],
                    ['heading' => 'Quần, jeans và shorts', 'body' => 'Dựa vào vòng eo và vòng hông. Độ dài ống quần có thể khác nhau giữa các phom; xem thêm mô tả sản phẩm trước khi chọn.'],
                    ['heading' => 'Đồ mặc nhà và vận động', 'body' => 'Chọn đúng size cho cảm giác ôm nhẹ khi tập. Nếu thích rộng rãi hơn khi mặc nhà, tăng một size.'],
                ]
                : [
                    ['heading' => 'Cách chọn size áo khoác', 'body' => 'Đo vòng ngực và vai. Áo khoác chống nắng hoặc gió nên đủ rộng để mặc bên ngoài áo thun; áo phao cần chừa thêm một lớp cho ngày lạnh.'],
                    ['heading' => 'Đồ mặc nhà và thể thao', 'body' => 'Đồ tập nên ôm nhẹ và co giãn tốt. Đồ mặc nhà có thể chọn rộng hơn một size nếu bạn thích thoải mái.'],
                    ['heading' => 'Quần jeans, quần vải và shorts', 'body' => 'Chọn theo vòng eo; kiểm tra chiều dài ống trong mô tả sản phẩm. Với quần thể thao, ưu tiên độ co giãn của cạp.'],
                    ['heading' => 'Cần đổi size?', 'body' => 'Nếu chưa vừa, bạn có thể đổi trả trong 7 ngày theo chính sách đổi trả của NHỊP Daily.'],
                ],
            'contactNote' => $isNep
                ? 'Vẫn phân vân giữa hai size? Liên hệ NẾP Studio để được tư vấn theo số đo của bạn.'
                : 'Cần tư vấn thêm về form đồ tập? Xem chính sách đổi trả hoặc liên hệ NHỊP Daily.',
            'contactLabel' => $isNep ? 'Về '.$shopTitle : 'Chính sách đổi trả',
            'contactHref' => $isNep ? '/about' : '/policies/return-policy',
            'headingStyle' => $isNep ? 'serif' : 'sans',
        ]);

        return $this->page('size-guide', 'Hướng dẫn chọn size', 'content', [$section]);
    }

    /**
     * @return array<int, array{slug: string, title: string, page_type: string, data: array<string, mixed>}>
     */
    private function policyDefinitions(string $shopSlug, string $shopTitle): array
    {
        $isNep = $shopSlug === 'nep-studio';
        $headingStyle = $isNep ? 'serif' : 'sans';

        $pages = $isNep
            ? [
                [
                    'slug' => 'shipping-policy',
                    'title' => 'Chính sách giao hàng',
                    'eyebrow' => 'Giao hàng',
                    'intro' => 'NẾP Studio xử lý đơn cẩn thận và giao toàn quốc theo thời gian niêm yết.',
                    'sections' => [
                        ['heading' => 'Thời gian xử lý', 'body' => 'Đơn hàng được xác nhận và đóng gói trong vòng 24 giờ làm việc kể từ khi đặt thành công.'],
                        ['heading' => 'Thời gian giao dự kiến', 'body' => 'Nội thành 1 - 2 ngày làm việc, các tỉnh thành khác 2 - 4 ngày làm việc tùy đơn vị vận chuyển.'],
                        ['heading' => 'Phí vận chuyển', 'body' => 'Phí giao hàng được hiển thị trước khi xác nhận đơn và áp dụng theo chính sách đang hiển thị tại checkout.'],
                        ['heading' => 'Kiểm hàng khi nhận', 'body' => 'Bạn có thể kiểm tra ngoại quan kiện hàng khi nhận. Nếu kiện hàng lỗi hoặc thiếu, hãy liên hệ NẾP Studio để được hỗ trợ.'],
                    ],
                ],
                [
                    'slug' => 'return-policy',
                    'title' => 'Chính sách đổi trả',
                    'eyebrow' => 'Đổi trả',
                    'intro' => 'NẾP Studio hỗ trợ đổi trả trong 7 ngày cho sản phẩm còn nguyên trạng.',
                    'sections' => [
                        ['heading' => 'Điều kiện đổi trả', 'body' => 'Sản phẩm còn tem mác, chưa qua giặt ủi và không có dấu hiệu đã sử dụng. Có thể đổi size hoặc đổi mẫu phù hợp.'],
                        ['heading' => 'Quy trình thực hiện', 'body' => 'Liên hệ NẾP Studio với mã đơn hàng, ảnh sản phẩm và lý do đổi trả. Đội ngũ sẽ xác nhận và hướng dẫn gửi hàng.'],
                        ['heading' => 'Thời gian xử lý', 'body' => 'Sau khi nhận và kiểm tra hàng, NẾP xử lý đổi mới hoặc hoàn tiền trong 3 - 5 ngày làm việc.'],
                    ],
                ],
                [
                    'slug' => 'privacy-policy',
                    'title' => 'Chính sách bảo mật',
                    'eyebrow' => 'Bảo mật',
                    'intro' => 'NẾP Studio chỉ sử dụng thông tin khách hàng để xử lý đơn hàng và hỗ trợ sau bán.',
                    'sections' => [
                        ['heading' => 'Thông tin thu thập', 'body' => 'Họ tên, số điện thoại, địa chỉ nhận hàng và email (nếu cung cấp) được dùng để xác nhận và giao đơn.'],
                        ['heading' => 'Mục đích sử dụng', 'body' => 'Thông tin chỉ phục vụ xử lý đơn, thông báo trạng thái giao hàng và hỗ trợ đổi trả khi cần.'],
                        ['heading' => 'Bảo mật và lưu trữ', 'body' => 'Dữ liệu được lưu trong hệ thống của cửa hàng, hạn chế truy cập và không bán cho bên thứ ba.'],
                        ['heading' => 'Quyền của khách hàng', 'body' => 'Bạn có thể yêu cầu xem, sửa hoặc xóa thông tin cá nhân bằng cách liên hệ NẾP Studio.'],
                    ],
                ],
            ]
            : [
                [
                    'slug' => 'shipping-policy',
                    'title' => 'Chính sách giao hàng',
                    'eyebrow' => 'Shipping',
                    'intro' => 'NHỊP Daily giao nhanh, đóng gói gọn và thông báo trạng thái đơn cho bạn.',
                    'sections' => [
                        ['heading' => 'Xử lý đơn', 'body' => 'Đơn được xử lý trong ngày làm việc khi đặt trước giờ chốt và thanh toán hợp lệ.'],
                        ['heading' => 'Thời gian giao', 'body' => 'Khu vực nội thành 1 - 2 ngày, tỉnh thành khác 2 - 4 ngày làm việc. Thời gian có thể thay đổi vào dịp lễ.'],
                        ['heading' => 'Phí giao hàng', 'body' => 'Phí giao được tính theo địa chỉ nhận và hiển thị rõ trước khi bạn xác nhận đơn.'],
                        ['heading' => 'Nhận hàng', 'body' => 'Kiểm tra kiện hàng khi nhận; nếu có sai lệch, liên hệ NHỊP Daily kèm mã đơn để được hỗ trợ.'],
                    ],
                ],
                [
                    'slug' => 'return-policy',
                    'title' => 'Chính sách đổi trả',
                    'eyebrow' => 'Returns',
                    'intro' => 'NHỊP Daily hỗ trợ đổi size hoặc đổi mẫu trong 7 ngày nếu sản phẩm còn nguyên trạng.',
                    'sections' => [
                        ['heading' => 'Điều kiện áp dụng', 'body' => 'Sản phẩm chưa qua sử dụng, còn tem mác và không có mùi hoặc vết bẩn do giặt ủi.'],
                        ['heading' => 'Các bước đổi trả', 'body' => 'Gửi yêu cầu kèm mã đơn hàng và ảnh sản phẩm. NHỊP xác nhận, hướng dẫn gửi hàng và kiểm tra khi nhận lại.'],
                        ['heading' => 'Xử lý kết quả', 'body' => 'Đổi mới hoặc hoàn tiền được thực hiện trong 3 - 5 ngày làm việc sau khi hàng đủ điều kiện.'],
                    ],
                ],
                [
                    'slug' => 'privacy-policy',
                    'title' => 'Chính sách bảo mật',
                    'eyebrow' => 'Privacy',
                    'intro' => 'NHỊP Daily tôn trọng dữ liệu của bạn và chỉ dùng thông tin cần thiết để phục vụ đơn hàng.',
                    'sections' => [
                        ['heading' => 'Dữ liệu cần thiết', 'body' => 'Tên, số điện thoại, địa chỉ giao hàng và email (nếu có) được dùng để xác nhận và vận chuyển đơn.'],
                        ['heading' => 'Sử dụng dữ liệu', 'body' => 'Thông tin phục vụ đặt hàng, theo dõi giao nhận, đổi trả và hỗ trợ khách hàng.'],
                        ['heading' => 'Lưu trữ an toàn', 'body' => 'Dữ liệu được lưu trong hệ thống cửa hàng, giới hạn người truy cập và không chia sẻ ngoài mục đích xử lý đơn.'],
                        ['heading' => 'Yêu cầu của bạn', 'body' => 'Liên hệ NHỊP Daily nếu bạn muốn cập nhật hoặc xóa thông tin cá nhân đã cung cấp.'],
                    ],
                ],
            ];

        $definitions = [];

        foreach ($pages as $page) {
            $block = $this->block($shopSlug.'-policy-'.$page['slug'], 'PolicySection', [
                'eyebrow' => $page['eyebrow'],
                'title' => $page['title'],
                'intro' => $page['intro'],
                'updatedLabel' => 'Cập nhật 12/2026',
                'showToc' => true,
                'sections' => $page['sections'],
                'contactNote' => 'Cần hỗ trợ? Liên hệ '.$shopTitle.' hoặc xem thêm thông tin tại trang giới thiệu.',
                'contactLabel' => 'Về '.$shopTitle,
                'contactHref' => '/about',
                'headingStyle' => $headingStyle,
            ]);

            $definitions[] = $this->page($page['slug'], $page['title'], 'policy', [$block]);
        }

        return $definitions;
    }

    /**
     * @param  array<int, array<string, mixed>>  $content
     * @param  array<string, mixed>  $rootProps
     * @return array{slug: string, title: string, page_type: string, data: array<string, mixed>}
     */
    private function page(string $slug, string $title, string $pageType, array $content, array $rootProps = []): array
    {
        return [
            'slug' => $slug,
            'title' => $title,
            'page_type' => $pageType,
            'data' => [
                'content' => $content,
                'root' => [
                    'props' => array_merge(['title' => $title], $rootProps),
                ],
                'zones' => [],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $props
     * @return array{type: string, props: array<string, mixed>}
     */
    private function block(string $id, string $type, array $props): array
    {
        return [
            'type' => $type,
            'props' => array_merge(['id' => $id], $props),
        ];
    }

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $columns
     * @param  array<string, mixed>  $props
     * @return array{type: string, props: array<string, mixed>}
     */
    private function gridBlock(string $id, string $preset, array $columns, array $props = []): array
    {
        $slots = [];

        foreach (self::GRID_SLOTS as $slot) {
            $slots[$slot] = $columns[$slot] ?? [];
        }

        return $this->block($id, 'GridSection', array_merge([
            'preset' => $preset,
            'gap' => 'md',
            'padding' => 'none',
            'align' => 'stretch',
            'maxWidth' => 'full',
            'activeColumns' => $this->activeColumnCount($preset, $slots),
        ], $slots, $props));
    }

    /**
     * @param  array<string, array<int, mixed>>  $slots
     */
    private function activeColumnCount(string $preset, array $slots): int
    {
        $count = self::GRID_PRESET_COUNTS[$preset] ?? 1;

        foreach (self::GRID_SLOTS as $index => $slot) {
            if (is_array($slots[$slot] ?? null) && $slots[$slot] !== []) {
                $count = max($count, $index + 1);
            }
        }

        return min(max($count, 1), 4);
    }

    /**
     * @return array{type: string, props: array<string, mixed>}
     */
    private function productGridBlock(string $id, string $title, int $limit, ?string $categorySlug = null): array
    {
        $category = is_string($categorySlug) ? trim($categorySlug) : '';
        $props = [
            'title' => $title,
            'source' => $category !== '' ? 'category' : 'latest',
            'categorySlug' => $category !== '' ? $category : null,
            'limit' => $limit,
        ];

        return $this->block($id, 'ProductGrid', $props);
    }

    /**
     * @return array{type: string, props: array<string, mixed>}
     */
    private function iconCardBlock(string $id, string $icon, string $title, string $description, string $href): array
    {
        return $this->block($id, 'IconCard', [
            'icon' => $icon,
            'iconImage' => null,
            'title' => $title,
            'description' => $description,
            'href' => $href,
        ]);
    }

    /**
     * @param  array{mediaId: int, alt: string}  $media
     * @return array{mediaId: int, alt: string}
     */
    private function mediaRef(array $media): array
    {
        return [
            'mediaId' => (int) $media['mediaId'],
            'alt' => $media['alt'],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function palette(string $shopSlug): array
    {
        if ($shopSlug === 'nep-studio') {
            return [
                'primary' => '#7A5230',
                'accent' => '#B98B5E',
                'background' => '#F7F1E6',
                'surface' => '#FFFCF6',
                'foreground' => '#2E2118',
            ];
        }

        return [
            'primary' => '#4F7CFF',
            'accent' => '#C9D8FF',
            'background' => '#0B0F17',
            'surface' => '#141A24',
            'foreground' => '#F5F8FF',
        ];
    }

    private function shopTitle(string $shopSlug): string
    {
        return self::SHOP_TITLES[$shopSlug];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<int, array<string, mixed>>
     */
    private function categoryShowcaseBlocks(string $shopSlug, array $context): array
    {
        $categories = $context['categories'] ?? collect();

        if ($categories->isEmpty()) {
            return [];
        }

        $icons = ['sparkles', 'package', 'shield', 'star', 'heart'];
        $cards = [];

        foreach ($categories->values() as $index => $category) {
            $mediaId = $category->media_id ?? null;
            $cards[] = $this->block(
                $shopSlug.'-home-category-'.($index + 1),
                'IconCard',
                [
                    'icon' => $icons[$index % count($icons)],
                    'iconImage' => $mediaId
                        ? ['mediaId' => (int) $mediaId, 'alt' => 'Danh mục '.$category->name]
                        : null,
                    'title' => (string) $category->name,
                    'description' => 'Xem bộ sưu tập '.mb_strtolower((string) $category->name).'.',
                    'href' => '/collections/'.$category->slug,
                ]
            );
        }

        $blocks = [
            $this->block($shopSlug.'-home-category-intro', 'RichTextSection', [
                'title' => 'Mua theo nhóm trang phục',
                'content' => $shopSlug === 'nep-studio'
                    ? 'Năm nhóm chính cho ngày thường: áo thường ngày, sơ mi, áo khoác, quần và đồ mặc nhà.'
                    : 'Chọn nhanh theo nhóm đồ: áo khoác, sơ mi, quần và đồ tập cho cả tuần.',
            ]),
        ];

        $columns = [];

        foreach (array_slice($cards, 0, 3) as $index => $card) {
            $columns['column'.($index + 1)] = [$card];
        }

        $blocks[] = $this->gridBlock($shopSlug.'-home-category-grid-main', 'thirds', $columns, ['maxWidth' => 'wide']);
        $rest = array_slice($cards, 3);

        if ($rest !== []) {
            $columns = [];

            foreach ($rest as $index => $card) {
                $columns['column'.($index + 1)] = [$card];
            }

            $blocks[] = $this->gridBlock($shopSlug.'-home-category-grid-more', 'halves', $columns, ['maxWidth' => 'wide']);
        }

        return $blocks;
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<int, string>  $keywords
     */
    private function categoryTargetHref(array $context, string $preferredSlug, array $keywords, string $fallback): string
    {
        if ($this->categoryExists($context, $preferredSlug)) {
            return '/collections/'.$preferredSlug;
        }

        $product = $this->findProductByKeywords($context, $keywords);

        if ($product !== null && is_string($product->slug) && $product->slug !== '') {
            return '/products/'.$product->slug;
        }

        return $fallback;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function linenProductHref(array $context): string
    {
        if ($this->productExists($context, 'e475647-000')) {
            return '/products/e475647-000';
        }

        $product = $this->findProductByKeywords($context, ['linen']);

        if ($product !== null && is_string($product->slug) && $product->slug !== '') {
            return '/products/'.$product->slug;
        }

        if ($this->categoryExists($context, 'so-mi-dai-tay')) {
            return '/collections/so-mi-dai-tay';
        }

        return $this->collectionHref($context, 'primary');
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<int, string>  $preferredSlugs
     */
    private function productGridCategorySlug(array $context, array $preferredSlugs, string $fallbackSlot): string
    {
        foreach ($preferredSlugs as $slug) {
            if ($this->categoryExists($context, $slug)) {
                return $slug;
            }
        }

        $fallback = $context[$fallbackSlot.'_category'] ?? null;

        if (is_string($fallback) && $fallback !== '' && $this->categoryExists($context, $fallback)) {
            return $fallback;
        }

        $primary = $context['primary_category'] ?? null;

        return is_string($primary) && $primary !== '' ? $primary : '';
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<int, string>  $keywords
     */
    private function findProductByKeywords(array $context, array $keywords): ?Product
    {
        $products = $context['products'] ?? collect();
        $categoryNames = $context['category_names'] ?? [];

        foreach ($products as $product) {
            if (! $product instanceof Product) {
                continue;
            }

            $haystack = mb_strtolower(implode(' ', [
                (string) $product->name,
                (string) $product->slug,
                (string) ($categoryNames[(int) $product->category_id] ?? ''),
            ]));

            foreach ($keywords as $keyword) {
                if ($keyword !== '' && str_contains($haystack, mb_strtolower($keyword))) {
                    return $product;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function categoryExists(array $context, string $slug): bool
    {
        return in_array($slug, $context['category_slugs'] ?? [], true);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function productExists(array $context, string $slug): bool
    {
        return in_array($slug, $context['product_slugs'] ?? [], true);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function collectionHref(array $context, string $slot): string
    {
        $slug = $context[$slot.'_category'] ?? null;

        return is_string($slug) && $slug !== '' ? '/collections/'.$slug : '/collections/all';
    }
}
