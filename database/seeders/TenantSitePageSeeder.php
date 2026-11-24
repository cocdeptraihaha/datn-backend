<?php

namespace Database\Seeders;

use App\Models\SitePage;
use Illuminate\Database\Seeder;

class TenantSitePageSeeder extends Seeder
{
    public function run(): void
    {
        $pages = [
            [
                'slug' => 'home',
                'title' => 'Trang chủ',
                'page_type' => 'home',
                'data' => [
                    'content' => [
                        [
                            'type' => 'HeroSection',
                            'props' => [
                                'id' => 'hero-home-1',
                                'eyebrow' => 'Bộ sưu tập mới',
                                'title' => 'Phong cách của riêng bạn',
                                'description' => 'Khám phá các sản phẩm mới nhất tại cửa hàng.',
                                'buttonLabel' => 'Xem sản phẩm',
                                'buttonHref' => '/collections/all',
                                'image' => null,
                            ],
                        ],
                        [
                            'type' => 'CategoryGrid',
                            'props' => [
                                'id' => 'categories-home-1',
                                'title' => 'Danh mục sản phẩm',
                                'limit' => 6,
                            ],
                        ],
                        [
                            'type' => 'ProductGrid',
                            'props' => [
                                'id' => 'products-home-1',
                                'title' => 'Sản phẩm nổi bật',
                                'source' => 'latest',
                                'limit' => 8,
                            ],
                        ],
                        [
                            'type' => 'BenefitsSection',
                            'props' => [
                                'id' => 'benefits-home-1',
                                'items' => [
                                    ['icon' => 'truck', 'title' => 'Giao hàng nhanh', 'description' => 'Toàn quốc 2-3 ngày'],
                                    ['icon' => 'shield', 'title' => 'Chính hãng 100%', 'description' => 'Bảo hành đầy đủ'],
                                    ['icon' => 'refresh', 'title' => 'Đổi trả 7 ngày', 'description' => 'Nếu lỗi nhà sản xuất'],
                                    ['icon' => 'headphones', 'title' => 'Hỗ trợ 24/7', 'description' => 'Tư vấn tận tình'],
                                ],
                            ],
                        ],
                    ],
                    'root' => ['props' => ['title' => 'Trang chủ']],
                ],
            ],
            [
                'slug' => 'about',
                'title' => 'Giới thiệu',
                'page_type' => 'content',
                'data' => [
                    'content' => [
                        [
                            'type' => 'RichTextSection',
                            'props' => [
                                'id' => 'about-intro-1',
                                'title' => 'Về cửa hàng',
                                'content' => 'Chúng tôi mang đến những sản phẩm chất lượng với dịch vụ tận tâm.',
                            ],
                        ],
                        [
                            'type' => 'ImageSection',
                            'props' => [
                                'id' => 'about-image-1',
                                'image' => null,
                                'caption' => 'Không gian cửa hàng',
                            ],
                        ],
                    ],
                    'root' => ['props' => ['title' => 'Giới thiệu']],
                ],
            ],
            [
                'slug' => 'contact',
                'title' => 'Liên hệ',
                'page_type' => 'content',
                'data' => [
                    'content' => [
                        [
                            'type' => 'RichTextSection',
                            'props' => [
                                'id' => 'contact-info-1',
                                'title' => 'Liên hệ với chúng tôi',
                                'content' => "Hotline: 1900 0000\nEmail: lienhe@example.com\nĐịa chỉ: Việt Nam",
                            ],
                        ],
                    ],
                    'root' => ['props' => ['title' => 'Liên hệ']],
                ],
            ],
            [
                'slug' => 'shipping-policy',
                'title' => 'Chính sách giao hàng',
                'page_type' => 'policy',
                'data' => [
                    'content' => [
                        [
                            'type' => 'RichTextSection',
                            'props' => [
                                'id' => 'shipping-policy-1',
                                'title' => 'Chính sách giao hàng',
                                'content' => 'Đơn hàng được xử lý trong vòng 24 giờ và giao toàn quốc.',
                            ],
                        ],
                    ],
                    'root' => ['props' => ['title' => 'Chính sách giao hàng']],
                ],
            ],
            [
                'slug' => 'return-policy',
                'title' => 'Chính sách đổi trả',
                'page_type' => 'policy',
                'data' => [
                    'content' => [
                        [
                            'type' => 'RichTextSection',
                            'props' => [
                                'id' => 'return-policy-1',
                                'title' => 'Chính sách đổi trả',
                                'content' => 'Hỗ trợ đổi trả trong 7 ngày nếu sản phẩm có lỗi từ nhà sản xuất.',
                            ],
                        ],
                    ],
                    'root' => ['props' => ['title' => 'Chính sách đổi trả']],
                ],
            ],
            [
                'slug' => 'privacy-policy',
                'title' => 'Chính sách bảo mật',
                'page_type' => 'policy',
                'data' => [
                    'content' => [
                        [
                            'type' => 'RichTextSection',
                            'props' => [
                                'id' => 'privacy-policy-1',
                                'title' => 'Chính sách bảo mật',
                                'content' => 'Thông tin khách hàng được bảo mật và chỉ dùng để xử lý đơn hàng.',
                            ],
                        ],
                    ],
                    'root' => ['props' => ['title' => 'Chính sách bảo mật']],
                ],
            ],
        ];

        foreach ($pages as $page) {
            SitePage::query()->firstOrCreate(
                ['slug' => $page['slug']],
                [
                    'title' => $page['title'],
                    'published_title' => $page['title'],
                    'page_type' => $page['page_type'],
                    'draft_data' => $page['data'],
                    'published_data' => $page['data'],
                    'draft_version' => 1,
                    'published_version' => 1,
                    'published_at' => now(),
                ],
            );
        }
    }
}
