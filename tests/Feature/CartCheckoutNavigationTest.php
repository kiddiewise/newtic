<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CartCheckoutNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_cart_back_link_falls_back_to_home_when_no_shopping_page_is_known(): void
    {
        $html = $this->get(route('cart.index'))->assertOk()->getContent();

        $this->assertStringContainsString(
            'href="'.route('home').'" class="cart-mobile-back" data-cart-back',
            $html
        );

        // The old history.back listener created a cart -> checkout -> cart loop.
        $js = file_get_contents(resource_path('js/cart-mobile.js'));
        $this->assertStringNotContainsString('history.back()', $js);
        $this->assertStringNotContainsString('referrer.pathname', $js);
    }

    public function test_cart_continue_retains_last_shopping_page_across_updates_and_checkout(): void
    {
        $category = Category::create(['name'=>'Surf','slug'=>'surf-return','is_active'=>true]);
        $product = Product::create([
            'primary_category_id'=>$category->id,'sku'=>'RETURN-75','slug'=>'return-75',
            'name'=>'Surf 75 gr','price'=>'49.90','stock_quantity'=>5,'is_active'=>true,
        ]);
        $categoryUrl = route('category.show',$category->slug).'?sort=price_asc&page=1';
        $productUrl = route('product.show',$product->slug);
        $searchUrl = route('search').'?q=Surf%2075&sort=price_asc';
        foreach ([route('home'),$categoryUrl,$productUrl,$searchUrl] as $url) {
            $this->get($url)->assertOk();
            $this->get(route('cart.index'))->assertOk()
                ->assertSee('href="'.e($url).'" data-cart-continue',false)
                ->assertSee('href="'.e($url).'" class="cart-mobile-back"',false)
                ->assertSee('class="cart-primary" href="'.e($url).'"',false);
        }
        $this->post(route('cart.add'),['items'=>[$product->id=>1]])->assertRedirect(route('cart.index'));
        $this->patch(route('cart.update',$product),['quantity'=>2])->assertRedirect(route('cart.index'));
        $this->get(route('checkout.index'))->assertOk();
        $this->get(route('cart.index'),['Referer'=>route('checkout.index')])->assertOk()
            ->assertSee('href="'.e($searchUrl).'" data-cart-continue',false);
        $this->post(route('cart.clear'))->assertRedirect(route('cart.index'));
        $this->get(route('cart.index'))->assertOk()
            ->assertSee('class="cart-primary" href="'.e($searchUrl).'"',false);
        // A product tab opened earlier should take priority over a more recent
        // session visit in another tab, when a same-origin referrer is available.
        $this->get(route('cart.index'),['Referer'=>$productUrl])->assertOk()
            ->assertSee('href="'.$productUrl.'" data-cart-continue',false);
        $this->get(route('cart.index'))->assertOk()
            ->assertSee('href="'.$productUrl.'" data-cart-continue',false);
    }

    public function test_cart_return_rejects_external_and_non_shopping_destinations(): void
    {
        $safe = route('search').'?q=Surf';
        $this->get($safe)->assertOk();
        $this->getJson(route('search',['q'=>'other']))->assertOk();
        $this->get(route('home'),['Sec-Purpose'=>'prefetch'])->assertOk();
        foreach ([
            'https://external.example/ara','//external.example/ara',
            route('checkout.index'),route('cart.index'),route('admin.login'),
            route('home').'/%2e%2e/ara',route('home').'/%5cexternal.example',
        ] as $invalid) {
            $this->get(route('cart.index'),['Referer'=>$invalid])->assertOk()
                ->assertSee('href="'.e($safe).'" data-cart-continue',false);
        }
        $this->withSession(['cart_shopping_return'=>'//external.example/ara'])
            ->get(route('cart.index'))->assertOk()
            ->assertSee('href="'.route('home').'" data-cart-continue',false);
    }

    public function test_all_checkout_links_to_cart_share_the_safe_return_handler(): void
    {
        $category = Category::create([
            'name' => 'Surf', 'slug' => 'surf', 'is_active' => true,
        ]);
        $product = Product::create([
            'primary_category_id' => $category->id,
            'sku' => 'BACK-NAV-75', 'slug' => 'back-nav-75',
            'name' => 'Polaris 75 gr', 'price' => '49.90',
            'stock_quantity' => 5, 'is_active' => true,
        ]);
        $this->post(route('cart.add'), ['items' => [$product->id => 1]])
            ->assertRedirect(route('cart.index'));

        $html = $this->get(route('checkout.index'))->assertOk()->getContent();
        $this->assertSame(4, substr_count($html, 'data-checkout-return-cart'));

        $script = file_get_contents(resource_path('js/cart-checkout-navigation.js'));
        $this->assertStringContainsString('window.history.back()', $script);
        $this->assertStringContainsString('window.location.replace(link.href)', $script);
        $this->assertStringContainsString('event.preventDefault()', $script);
        $checkout = file_get_contents(resource_path('js/checkout.js'));
        $this->assertStringContainsString('installCheckoutCartLinks()', $checkout);
    }
}
