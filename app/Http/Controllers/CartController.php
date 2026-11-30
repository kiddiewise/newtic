<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Support\ShoppingCart;
use App\Support\CartShoppingReturn;
use App\Support\PendingPaytrCart;
use App\Support\CartCustomerPhotos;
use App\Support\QuickCartSheet;
use App\Support\CategoryHierarchy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CartController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        // Show the actual cart even while a separate PAYTR order is pending.
        $pendingPaytrOrder = PendingPaytrCart::prepare($request);
        $pendingPaytrOrder?->loadMissing('items');

        $cart = ShoppingCart::snapshot($request);

        $wishlistIds = WishlistController::ids($request);

        $shoppingReturnUrl = CartShoppingReturn::destination($request);

        return view('store.cart', compact('cart', 'wishlistIds', 'pendingPaytrOrder', 'shoppingReturnUrl'));
    }

    // Read-only recovery of the current session's cart. A lost mutation
    // response is never a reason to repeat an add-to-cart POST.
    public function status(Request $request): JsonResponse
    {
        $cart = ShoppingCart::snapshot($request);
        $quantities = collect($cart['lines'])->groupBy(fn ($line) => $line['product']->id)
            ->map(fn ($lines) => $lines->sum('quantity'))->all();
        $operation = $request->query('operation');
        return response()->json([
            'ok' => true,
            'count' => $cart['count'],
            'product_quantities' => (object) $quantities,
            'subtotal_label' => QuickCartSheet::money($cart['subtotal_cents']),
            'operation_confirmed' => $this->validOperation($operation)
                && $request->session()->get('cart_last_operation') === $operation,
        ])->header('Cache-Control','private, no-store, max-age=0');
    }

    private function validOperation(mixed $operation): bool
    {
        return is_string($operation) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', $operation) === 1;
    }

    private function recordOperation(Request $request): void
    {
        $operation = $request->input('cart_operation');
        if ($this->validOperation($operation)) {
            $request->session()->put('cart_last_operation', $operation);
        } else {
            $request->session()->forget('cart_last_operation');
        }
    }

    public function add(Request $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*' => ['required', 'integer', 'min:0', 'max:999'],
            'options' => ['sometimes', 'array', 'max:100'],
            'options.*' => ['nullable', 'integer', 'min:1'],
            'customer_photos' => ['sometimes', 'array', 'max:100'],
            'customer_photos.*' => ['sometimes', 'array', 'max:8'],
            'customer_photos.*.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp,avif', 'max:5120', 'dimensions:max_width=6000,max_height=6000'],
        ]);

        $requested = [];
        foreach ($validated['items'] as $key => $quantity) {
            if (! ctype_digit((string) $key) || (int) $key <= 0) {
                throw ValidationException::withMessages(['items' => 'Geçersiz ürün seçimi.']);
            }
            if ((int) $quantity > 0) {
                $requested[(int) $key] = (int) $quantity;
            }
        }

        if ($requested === []) {
            throw ValidationException::withMessages(['items' => 'Sepete eklemek için en az bir adet seçin.']);
        }

        // A pending order has already reserved its items; never mix them with
        // additions for a second checkout.
        PendingPaytrCart::prepare($request);
        // Normalize stale items first; all changes are written only after full validation.
        ShoppingCart::snapshot($request);
        $existing = ShoppingCart::raw($request);
        $products = Product::query()->with('options')->whereIn('id', array_keys($requested))
            ->where('is_active', true)
            ->whereHas('category', fn ($query) => $query->where('is_active', true))
            ->get()->keyBy('id');

        $keys = [];
        $incomingPhotos = [];
        $allPhotos = $request->file('customer_photos', []) ?? [];
        // Reject tampered uploads for other products or unselected quantities.
        foreach ($allPhotos as $photoProductId => $files) {
            if (!ctype_digit((string) $photoProductId) || !isset($requested[(int) $photoProductId])
                || !is_array($files)) {
                throw ValidationException::withMessages([
                    'customer_photos' => 'Fotoğraf yalnızca seçilen ürün için yüklenebilir.',
                ]);
            }
        }

        foreach ($requested as $id => $qty) {
            $product = $products->get($id);
            if (! $product || ! CategoryHierarchy::visible($product->category)) {
                throw ValidationException::withMessages(['items' => 'Seçilen ürünlerden biri satışta değil.']);
            }

            $optionId = (int) ($validated['options'][$id] ?? 0);
            $option = $optionId ? $product->options->firstWhere('id', $optionId) : null;
            if (($product->options->isNotEmpty() && ! $option)
                || ($product->options->isEmpty() && $optionId)) {
                throw ValidationException::withMessages([
                    'options.'.$id => $product->name.' için geçerli '.($product->option_label ?: 'ürün').' seçeneğini belirleyin.',
                ]);
            }

            $key = ShoppingCart::key($id, $option?->id);
            $keys[$id] = $key;
            $files = $allPhotos[$id] ?? [];
            if ($files && !$product->requires_customer_photos) {
                throw ValidationException::withMessages([
                    'customer_photos.'.$id => 'Bu ürün için müşteri fotoğrafı istenmiyor.',
                ]);
            }
            if ($product->requires_customer_photos) {
                $currentCount = count(CartCustomerPhotos::forKey($request, $key));
                if (!$files && $currentCount === 0) {
                    throw ValidationException::withMessages([
                        'customer_photos.'.$id => $product->name.' için en az bir fotoğraf yükleyin.',
                    ]);
                }
                if ($currentCount + count($files) > CartCustomerPhotos::MAX_PHOTOS) {
                    throw ValidationException::withMessages([
                        'customer_photos.'.$id => 'Bu ürün için en fazla 8 fotoğraf eklenebilir.',
                    ]);
                }
                if ($files) $incomingPhotos[$key] = $files;
            }
            $inCart = 0;
            foreach ($existing as $storedKey => $storedQty) {
                $parts = ShoppingCart::parseKey($storedKey);
                if ($parts && $parts[0] === $id) {
                    $inCart += (int) $storedQty;
                }
            }
            if ($qty + $inCart > $product->cart_quantity_limit) {
                throw ValidationException::withMessages([
                    'items' => $product->name.' için toplam stok miktarı yeterli değil.',
                ]);
            }
        }

        foreach ($requested as $id => $qty) {
            $key = $keys[$id];
            $existing[$key] = (int) ($existing[$key] ?? 0) + $qty;
        }
        if (count($existing) > 100) {
            throw ValidationException::withMessages(['items' => 'Sepette en fazla 100 farklı ürün bulunabilir.']);
        }

        CartCustomerPhotos::addMany($request, $incomingPhotos);
        ShoppingCart::put($request, $existing);
        $this->recordOperation($request);

        if ($request->expectsJson()) {
            $first = $products->get(array_key_first($requested));
            return $this->quickResponse($request, $first);
        }

        // Preserve the shopping page for normal browser form submissions.
        // Requests without a same-origin Referrer (e.g. APIs/tests) fall back to cart.
        $referrer = $request->headers->get('referer');
        $origin = $request->getSchemeAndHttpHost();

        if (is_string($referrer) && (
            $referrer === $origin || str_starts_with($referrer, $origin.'/')
        )) {
            return redirect()->to($referrer)->with('success', 'Sepete eklendi.');
        }

        return redirect()->route('cart.index')->with('success', 'Sepete eklendi.');
    }

    public function update(Request $request, Product $product): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:0', 'max:999'],
            'option_id' => ['nullable', 'integer', 'min:1'],
        ]);
        PendingPaytrCart::prepare($request);
        ShoppingCart::snapshot($request);
        $items = ShoppingCart::raw($request);
        $key = ShoppingCart::key($product->id, isset($data['option_id']) ? (int) $data['option_id'] : null);

        if (! array_key_exists($key, $items)) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Ürün sepetinizde bulunamadı. Sepeti yenileyin.'], 409);
            }
            return redirect()->route('cart.index')->with('error', 'Ürün sepetinizde bulunamadı.');
        }

        $qty = (int) $data['quantity'];
        if ($qty === 0) {
            unset($items[$key]);
            CartCustomerPhotos::forget($request, $key);
        } else {
            $otherQty = 0;
            foreach ($items as $storedKey => $storedQty) {
                $parts = ShoppingCart::parseKey($storedKey);
                if ((string) $storedKey !== (string) $key && $parts && $parts[0] === $product->id) {
                    $otherQty += (int) $storedQty;
                }
            }
            if (! $product->is_active || ! $product->category?->is_active
                || ($qty + $otherQty) > $product->cart_quantity_limit) {
                throw ValidationException::withMessages(['quantity' => 'Seçilen adet stokta bulunmuyor.']);
            }
            $items[$key] = $qty;
        }

        ShoppingCart::put($request, $items);
        $this->recordOperation($request);

        if ($request->expectsJson()) {
            return $this->quickResponse($request, $product);
        }

        return redirect()->route('cart.index')->with('success', 'Sepet güncellendi.');
    }

    public function remove(Request $request, Product $product): RedirectResponse
    {
        PendingPaytrCart::prepare($request);
        $data = $request->validate(['option_id' => ['nullable', 'integer', 'min:1']]);
        $items = ShoppingCart::raw($request);
        $key = ShoppingCart::key($product->id, isset($data['option_id']) ? (int) $data['option_id'] : null);
        unset($items[$key]);
        CartCustomerPhotos::forget($request, $key);
        ShoppingCart::put($request, $items);
        $request->session()->forget('cart_last_operation');

        return redirect()->route('cart.index')->with('success', 'Ürün sepetten çıkarıldı.');
    }

    public function clear(Request $request): RedirectResponse
    {
        PendingPaytrCart::prepare($request);
        ShoppingCart::clear($request);
        $request->session()->forget('cart_last_operation');

        return redirect()->route('cart.index')->with('success', 'Sepet boşaltıldı.');
    }
    /**
     * The quick sheet is an opt-in JSON enhancement of the existing cart routes.
     * A submitted price, stock or total is never accepted as authoritative.
     */
    private function quickResponse(Request $request, Product $fallback): JsonResponse
    {
        $requestedAnchor = $request->input('quick_anchor_id');
        $anchor = $fallback;

        if ($requestedAnchor !== null && ctype_digit((string) $requestedAnchor)) {
            $candidate = Product::query()->with('category')->whereKey((int) $requestedAnchor)
                ->where('is_active', true)->first();
            if ($candidate && $candidate->category?->is_active
                && CategoryHierarchy::visible($candidate->category)) {
                $anchor = $candidate;
            }
        }

        return response()->json(QuickCartSheet::response($request, $anchor));
    }
}
