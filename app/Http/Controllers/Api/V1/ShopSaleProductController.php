<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ProductStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\SaleProductResource;
use App\Models\Shop;
use App\Support\Like;
use App\Support\PerPage;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * What a shop can sell, for recording a sale on the website (Phase 1 step 7, D49): its products on sale, searched by
 * name, SKU or barcode, each with its kinds, units, prices, bulk prices and stock, in the same shape the phone app
 * keeps offline (SaleProductResource), so both record a sale the same way.
 */
#[Group('Orders', 'Shop orders and moving them on.', weight: 10)]
class ShopSaleProductController extends Controller
{
    public function __invoke(Request $request, Shop $shop): AnonymousResourceCollection
    {
        $search = trim((string) $request->query('search', ''));

        $products = $shop->products()
            ->where('products.status', ProductStatus::Active)
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $w) => Like::contains($w, 'products.name', $search)
                ->orWhereHas('variants', fn (Builder $v) => Like::contains($v, 'sku', $search)->orWhere('barcode', $search))))
            ->with(['shop:id,name', 'shop.locations:id,shop_id,name,is_default', 'category:id,name', 'sections:id', 'attributeValues', 'options.values', 'photos', 'variants.unit', 'variants.priceBreaks', 'variants.stockLevels', 'variants.optionValues.option'])
            ->orderBy('products.name')
            ->orderBy('products.id')
            ->paginate(PerPage::from($request, 20))
            ->appends($request->query());

        return SaleProductResource::collection($products);
    }
}
