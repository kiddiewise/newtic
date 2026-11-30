<?php

namespace App\Support;

use App\Models\Category;
use App\Models\Product;
use App\Models\SeoSetting;
use App\Models\MerchantLegalPage;
use App\Models\BlogPost;
use App\Models\BlogCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use App\Support\StoreIdentity;

final class SeoMetadata
{
    public static function staging(Request $request): bool
    {
        return self::stagingHost($request->getHost());
    }

    public static function stagingHost(string $hostname): bool
    {
        $host = strtolower($hostname);
        return $host === 'localhost'
            || $host === '127.0.0.1'
            || $host === '::1'
            || str_ends_with($host, '.hostingersite.com')
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.local');
    }

    public static function indexableHost(Request $request): bool
    {
        return !self::staging($request) && !SeoSetting::current()->noindex;
    }

    public static function merchantSyncAllowed(): bool
    {
        // Unit tests use HTTP fakes. Production/staging never sends staging
        // links to Google, including when invoked from the Laravel scheduler.
        if (app()->environment('testing')) return true;

        if (SeoSetting::current()->noindex) return false;
        $host = app()->runningInConsole()
            ? (string) parse_url((string) config('app.url'), PHP_URL_HOST)
            : request()->getHost();

        return $host !== '' && !self::stagingHost($host);
    }

    public static function url(Request $request, string $path = '/'): string
    {
        // The active request host is authoritative, not an old staging APP_URL.
        // This also keeps the canonical and sitemap domain portable after migration.
        return $request->getSchemeAndHttpHost().'/'.ltrim($path, '/');
    }

    public static function image(Request $request, ?string $path): ?string
    {
        if (!$path || !preg_match('~^(?:storage|assets)/[A-Za-z0-9_\-./]+\.(?:png|jpe?g|webp|avif|svg)$~iD', $path)
            || in_array('..', explode('/', $path), true)) {
            return null;
        }

        return self::url($request, $path);
    }

    /** @return array{title:string,description:string,robots:string,canonical:?string,image:?string,og_type:string,verification:?string,structured:array} */
    public static function forRequest(Request $request): array
    {
        $setting = SeoSetting::current();
        $route = (string) ($request->route()?->getName() ?? '');
        $title = StoreIdentity::name($setting);
        $suffix = trim((string) ($setting->title_suffix ?: $title));
        $description = StoreIdentity::description($setting);
        $image = self::image($request, $setting->social_image_path);
        $canonical = null;
        $structured = [];
        $individualNoindex = false;
        $ogType = 'website';

        if ($route === 'home') {
            $title = trim((string) ($setting->home_title ?: $title.' | Online Mağaza'));
            $description = trim((string) ($setting->home_description ?: $description));
            $canonical = self::url($request);
            $org = [
                '@type' => 'Organization',
                '@id' => $canonical.'#organization',
                'name' => StoreIdentity::name($setting),
                'url' => $canonical,
            ];
            if ($image) $org['logo'] = $image;
            $structured = [
                '@context' => 'https://schema.org',
                '@graph' => [
                    $org,
                    [
                        '@type' => 'WebSite',
                        '@id' => $canonical.'#website',
                        'name' => StoreIdentity::name($setting),
                        'url' => $canonical,
                        'inLanguage' => 'tr-TR',
                    ],
                ],
            ];
        } elseif ($route === 'legal.show') {
            $legalPage = MerchantLegalPage::published((string) $request->route('slug'));
            if ($legalPage) {
                $title = $legalPage->title.' | '.$suffix;
                $description = Str::limit(trim((string) $legalPage->body), 160, '');
                $canonical = self::url($request, 'kurumsal/'.$legalPage->slug);
            }
        } elseif ($route === 'content.show') {
            $content=\App\Models\MerchantContentPage::query()->where('slug',(string)$request->route('slug'))->where('is_published',true)->first();
            if($content){
                $title=$content->title.' | '.$suffix;
                $description=Str::limit(trim($content->body),160,'');
                $canonical=self::url($request,'sayfa/'.$content->slug);
            }
        } elseif ($route === 'blog.index') {
            $title = 'Blog & Rehber | '.$suffix;
            $description = 'Rehberler, ürün ipuçları ve faydalı bilgiler. '.$description;
            $canonical = self::url($request, 'blog');
            $page = filter_var($request->query('page', 1), FILTER_VALIDATE_INT);
            if ($page && $page > 1) $canonical .= '?page='.$page;
        } elseif ($route === 'blog.category') {
            $category = BlogCategory::query()->where('slug', (string) $request->route('slug'))
                ->where('is_active', true)->first();
            if ($category) {
                $title = $category->name.' | Blog | '.$suffix;
                $description = trim((string) ($category->description ?: $category->name.' hakkındaki güncel yazılar ve rehberler.'));
                $canonical = self::url($request, 'blog/kategori/'.$category->slug);
                $page = filter_var($request->query('page', 1), FILTER_VALIDATE_INT);
                if ($page && $page > 1) $canonical .= '?page='.$page;
            } else {
                $individualNoindex = true;
            }
        } elseif ($route === 'blog.show') {
            $post = BlogPost::published()->where('slug', (string) $request->route('slug'))->first();
            if ($post) {
                $title = trim((string) ($post->seo_title ?: $post->title.' | '.$suffix));
                $description = trim((string) ($post->seo_description ?: $post->excerpt ?: $post->title));
                $canonical = self::url($request, 'blog/'.$post->slug);
                $image = self::image($request, $post->featured_image_path) ?: $image;
                $individualNoindex = (bool) $post->seo_noindex;
                $ogType = 'article';
                $structured = [
                    '@context' => 'https://schema.org',
                    '@type' => 'BlogPosting',
                    'mainEntityOfPage' => $canonical,
                    'url' => $canonical,
                    'headline' => $post->title,
                    'description' => $description,
                    'inLanguage' => 'tr-TR',
                    'datePublished' => $post->published_at?->toAtomString(),
                    'dateModified' => $post->updated_at?->toAtomString(),
                    'author' => ['@type' => 'Organization', 'name' => $post->author_name ?: StoreIdentity::name($setting)],
                    'publisher' => ['@type' => 'Organization', 'name' => StoreIdentity::name($setting)],
                ];
                if ($image) $structured['image'] = [$image];
            } else {
                $individualNoindex = true;
            }
        } elseif ($route === 'category.show') {
            $category = Category::query()->where('slug', (string) $request->route('slug'))->first();
            if ($category && CategoryHierarchy::visible($category)) {
                $title = trim((string) ($category->seo_title ?: $category->name.' | '.$suffix));
                $description = trim((string) ($category->seo_description ?: $category->description ?: $category->name.' ürün çeşitleri, modelleri ve güncel fiyatları.'));
                $image = self::image($request, $category->image_path) ?: $image;
                $canonical = self::url($request, 'kategori/'.$category->slug);
                $page = filter_var($request->query('page', 1), FILTER_VALIDATE_INT);
                if ($page && $page > 1) $canonical .= '?page='.$page;
                $individualNoindex = (bool) $category->seo_noindex;
                $chain = CategoryHierarchy::ancestors($category);
                $structured = self::breadcrumb($request, $chain);
            }
        } elseif ($route === 'product.show') {
            $product = ProductReviewVisibility::withRatingSummary(
                Product::query()->with(['category', 'images'])
            )->where('slug', (string) $request->route('slug'))->first();
            if ($product && $product->is_active && $product->category && CategoryHierarchy::visible($product->category)) {
                $title = trim((string) ($product->seo_title ?: $product->name.' | '.$suffix));
                $description = trim((string) ($product->seo_description ?: $product->short_description ?: $product->description ?: $product->name));
                $image = self::image($request, $product->image_path) ?: $image;
                $canonical = self::url($request, 'urun/'.$product->slug);
                $individualNoindex = (bool) $product->seo_noindex || (bool) $product->category->seo_noindex;
                foreach (CategoryHierarchy::ancestors($product->category) as $ancestor) {
                    if ($ancestor->seo_noindex) $individualNoindex = true;
                }
                $ogType = 'product';
                $breadcrumbs = self::breadcrumb($request, CategoryHierarchy::ancestors($product->category));
                $structured = $breadcrumbs;
                if ($product->image_path) {
                    $photos = array_values(array_unique(array_filter(array_merge(
                        [$image],
                        $product->images->pluck('path')->map(fn ($path) => self::image($request, $path))->all()
                    ))));
                    $productNode = [
                        '@context' => 'https://schema.org',
                        '@type' => 'Product',
                        '@id' => $canonical.'#product',
                        'url' => $canonical,
                        'name' => $product->name,
                        'description' => Str::limit(trim(strip_tags($description)), 5000, ''),
                        'sku' => $product->sku,
                        'brand' => [
                            '@type' => 'Brand',
                            'name' => StoreIdentity::productBrand($product),
                        ],
                        'image' => array_slice($photos, 0, 10),
                        'offers' => [
                            '@type' => 'Offer',
                            'url' => $canonical,
                            'priceCurrency' => 'TRY',
                            'price' => number_format((float) $product->price, 2, '.', ''),
                            'priceValidUntil' => null,
                            'availability' => $product->tracks_stock && $product->stock_quantity <= 0
                                ? 'https://schema.org/OutOfStock'
                                : 'https://schema.org/InStock',
                            'itemCondition' => 'https://schema.org/NewCondition',
                            'seller' => [
                                '@type' => 'Organization',
                                'name' => StoreIdentity::name($setting),
                            ],
                        ],
                    ];
                    unset($productNode['offers']['priceValidUntil']);
                    if ($product->gtin) $productNode['gtin'] = $product->gtin;
                    if ($product->mpn) $productNode['mpn'] = $product->mpn;
                    // Only approved, non-test purchase reviews, identical to public review list.
                    if ((int) ($product->review_count ?? 0) > 0 && (float) $product->review_average > 0) {
                        $productNode['aggregateRating'] = [
                            '@type' => 'AggregateRating',
                            'ratingValue' => round((float) $product->review_average, 2),
                            'ratingCount' => (int) $product->review_count,
                            'bestRating' => 5,
                            'worstRating' => 1,
                        ];
                    }
                    $structured = [
                        '@context' => 'https://schema.org',
                        '@graph' => [$productNode, $breadcrumbs],
                    ];
                }
            }
        } else {
            // Checkout, account, search, cart and other utility pages must
            // never enter Google even when the public catalogue is indexable.
            $individualNoindex = true;
            $pageKey = array_search($route, SeoSetting::PAGE_ROUTES, true);
            $pageMeta = (array) (($setting->page_metadata ?? [])[$pageKey ?: ''] ?? []);
            $title = trim((string) ($pageMeta['title'] ?? '')) ?: $title;
            $description = trim((string) ($pageMeta['description'] ?? '')) ?: $description;
        }

        $description = Str::limit(preg_replace('/\s+/u', ' ', strip_tags($description)) ?? '', 500, '');
        $forced = self::staging($request) || (bool) $setting->noindex || $individualNoindex;
        $robots = $forced ? 'noindex,nofollow,noarchive' : ($setting->nofollow ? 'index,nofollow' : 'index,follow');

        return compact('title', 'description', 'robots', 'canonical', 'image', 'structured')
            + ['og_type' => $ogType, 'verification' => $setting->google_verification];
    }

    private static function breadcrumb(Request $request, array $categories): array
    {
        $items = [
            [
                '@type' => 'ListItem',
                'position' => 1,
                'name' => 'Ana sayfa',
                'item' => self::url($request),
            ],
        ];
        foreach ($categories as $category) {
            $items[] = [
                '@type' => 'ListItem',
                'position' => count($items) + 1,
                'name' => $category->name,
                'item' => self::url($request, 'kategori/'.$category->slug),
            ];
        }

        return [
            '@type' => 'BreadcrumbList',
            'itemListElement' => $items,
        ];
    }
}