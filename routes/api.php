<?php

use App\Http\Controllers\Api\V1\ActivityLogsController;
use App\Http\Controllers\Api\V1\AuthCheckController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BuyerOrderController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\CategoryRequestController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DeliveryAreaController;
use App\Http\Controllers\Api\V1\DeliveryAreaRequestController;
use App\Http\Controllers\Api\V1\EmailTestController;
use App\Http\Controllers\Api\V1\EmailVerificationController;
use App\Http\Controllers\Api\V1\JobController;
use App\Http\Controllers\Api\V1\LocationController;
use App\Http\Controllers\Api\V1\MoneyController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OtpPasswordResetController;
use App\Http\Controllers\Api\V1\PaymentWebhookController;
use App\Http\Controllers\Api\V1\PayoutDestinationController;
use App\Http\Controllers\Api\V1\PhoneCatalogueController;
use App\Http\Controllers\Api\V1\PlatformSettingsController;
use App\Http\Controllers\Api\V1\ProductAttributeController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ProductPhotoController;
use App\Http\Controllers\Api\V1\RecordedOrderController;
use App\Http\Controllers\Api\V1\RiderController;
use App\Http\Controllers\Api\V1\RolesAndPermissionsController;
use App\Http\Controllers\Api\V1\ShopController;
use App\Http\Controllers\Api\V1\ShopDeliveryController;
use App\Http\Controllers\Api\V1\ShopHomeSectionController;
use App\Http\Controllers\Api\V1\ShopLookController;
use App\Http\Controllers\Api\V1\ShopMoneyController;
use App\Http\Controllers\Api\V1\ShopOrderController;
use App\Http\Controllers\Api\V1\ShopReviewController;
use App\Http\Controllers\Api\V1\ShopSaleProductController;
use App\Http\Controllers\Api\V1\ShopSectionController;
use App\Http\Controllers\Api\V1\StockController;
use App\Http\Controllers\Api\V1\StorefrontController;
use App\Http\Controllers\Api\V1\SyncController;
use App\Http\Controllers\Api\V1\UnitController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\VendorApplicationController;
use App\Http\Controllers\Api\V1\VendorController;
use App\Http\Controllers\Api\V1\VendorDocumentController;
use App\Http\Controllers\Api\V1\VendorMemberController;
use App\Http\Controllers\Api\V1\VendorReviewController;
use Illuminate\Support\Facades\Route;

// The foundation copied from GiftNest (workspace WORK-PLAN Phase 0). Each Phase 1 module (shops,
// products, storefront, orders, payments, payouts) adds its own group, with a `can:` per route.

Route::prefix('v1')->name('api.')->group(function () {

    // Every inline limit names its own counter (the third argument). Without it Laravel keys them all on the user, or on
    // the IP when signed out, so a vendor's browsing used up the debt prompt's 10 a minute and a buyer's storefront
    // reads the sign-in's 20 (docs/rate-limits.md).
    // ── Sign in, confirm an email, reset a password ─────────────────────────
    // Vendor sign-up (`auth/register`) arrives with the vendors module.
    Route::middleware('throttle:20,1,auth')->group(function () {
        Route::post('auth/login', [AuthController::class, 'login'])->name('auth.login');
        Route::post('auth/email/verify', [EmailVerificationController::class, 'verify'])->name('auth.email.verify');
        Route::post('auth/otp/request', [OtpPasswordResetController::class, 'requestOtp'])->name('auth.otp.request');
        Route::post('auth/otp/validate', [OtpPasswordResetController::class, 'validateOtp'])->name('auth.otp.validate');
        Route::post('auth/otp/reset-password', [OtpPasswordResetController::class, 'resetPassword'])->name('auth.otp.reset-password');

        // "Sell on Kheengz": a new account and a Pending vendor (docs/vendors-and-shops.md).
        Route::post('vendor-applications', [VendorApplicationController::class, 'store'])->name('vendor-applications.store');
    });
    // A new code at most every 20 seconds or so per address, so the inbox is not flooded.
    Route::post('auth/email/resend', [EmailVerificationController::class, 'resend'])->middleware('throttle:3,1,email-resend')->name('auth.email.resend');

    // ── The storefront, for buyers with no account (D38; docs/storefront.md) ─
    // Read only, and only what is on sale. The Next server caches these pages, so most reads never get here.
    // Results from the payment gateways (docs/payments.md): MarzPay signs its own; OlyCash's URL carries a token.
    Route::middleware('throttle:120,1,webhooks')->group(function () {
        Route::post('webhooks/marzpay', [PaymentWebhookController::class, 'marzpay'])->name('webhooks.marzpay');
        Route::post('webhooks/olycash/{paymentId}/{token}', [PaymentWebhookController::class, 'olycash'])->name('webhooks.olycash');
    });

    Route::prefix('public')->name('public.')->middleware('throttle:180,1,storefront')->group(function () {
        Route::get('home', [StorefrontController::class, 'home'])->name('home');
        Route::get('categories', [StorefrontController::class, 'categories'])->name('categories');
        Route::get('categories/{slug}/products', [StorefrontController::class, 'category'])->name('categories.products');
        Route::get('search', [StorefrontController::class, 'search'])->name('search');
        Route::get('shops/{slug}', [StorefrontController::class, 'shop'])->name('shops.show');
        Route::get('shops/{slug}/products', [StorefrontController::class, 'shopProducts'])->name('shops.products');
        Route::get('shops/{slug}/products/{productSlug}', [StorefrontController::class, 'shopProduct'])->name('shops.product');
    });

    // ── Buying, for buyers with no account (D33, D40; docs/orders.md) ──────────
    // Limited per person (the phone typed, the buyer token), with a high ceiling per IP (docs/rate-limits.md).
    Route::prefix('public')->name('public.')->group(function () {
        Route::get('delivery-areas', [BuyerOrderController::class, 'deliveryAreas'])->middleware('throttle:shop-reads')->name('delivery-areas');
        Route::post('checkout/quote', [BuyerOrderController::class, 'quote'])->middleware('throttle:shop-reads')->name('checkout.quote');
        Route::post('phone-codes', [BuyerOrderController::class, 'startCode'])->middleware('throttle:otp-codes')->name('phone-codes.start');
        Route::post('phone-codes/{token}/resend', [BuyerOrderController::class, 'resendCode'])->middleware('throttle:otp-codes')->name('phone-codes.resend');
        Route::post('phone-codes/{token}/confirm', [BuyerOrderController::class, 'confirmCode'])->middleware('throttle:buyer-writes')->name('phone-codes.confirm');
        Route::get('buyer', [BuyerOrderController::class, 'me'])->middleware('throttle:order-follow')->name('buyer');
        Route::post('orders', [BuyerOrderController::class, 'place'])->middleware('throttle:buyer-writes')->name('orders.place');
        Route::get('orders', [BuyerOrderController::class, 'mine'])->middleware('throttle:order-follow')->name('orders.mine');
        // Per phone typed: guessing numbers for one phone runs into the limit at once.
        Route::post('orders/track', [BuyerOrderController::class, 'track'])->middleware('throttle:buyer-writes')->name('orders.track');
        Route::get('orders/{number}', [BuyerOrderController::class, 'show'])->middleware('throttle:order-follow')->name('orders.show');
        Route::post('orders/{number}/pay', [BuyerOrderController::class, 'pay'])->middleware('throttle:buyer-writes')->name('orders.pay');
        Route::post('orders/{number}/payments/{payment}/sandbox', [BuyerOrderController::class, 'sandbox'])->middleware('throttle:buyer-writes')->name('orders.sandbox');
        Route::post('orders/{number}/parts/{sequence}/cancel', [BuyerOrderController::class, 'cancel'])->whereNumber('sequence')->middleware('throttle:buyer-writes')->name('orders.cancel');
    });

    // ── Signed in ───────────────────────────────────────────────────────────
    Route::middleware(['auth:sanctum', 'throttle:240,1,signed-in'])->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
        Route::get('auth/profile', [AuthCheckController::class, 'profile'])->name('auth.profile');
        Route::post('auth/profile', [AuthCheckController::class, 'updateProfile'])->name('auth.profile.update');
        Route::get('auth/check-app-status', [AuthCheckController::class, 'appStatus'])->name('auth.check-app-status');

        // The bell: always the caller's own notices, so no permission to hold.
        Route::prefix('notifications')->name('notifications.')->group(function () {
            Route::get('/', [NotificationController::class, 'index'])->name('index');
            Route::get('unread-count', [NotificationController::class, 'unreadCount'])->name('unread-count');
            Route::post('read-all', [NotificationController::class, 'markAllRead'])->name('read-all');
            Route::post('{id}/read', [NotificationController::class, 'markRead'])->name('read');
            Route::delete('{id}', [NotificationController::class, 'destroy'])->name('destroy');
        });

        // Email testing
        Route::post('email-test/send', [EmailTestController::class, 'testEmail'])->middleware('can:manage settings')->name('email-test.send');

        // Roles & Permissions
        Route::prefix('roles-permissions')->name('roles-permissions.')->group(function () {
            Route::get('assignable', [RolesAndPermissionsController::class, 'assignable'])->name('assignable');
            Route::get('names', [RolesAndPermissionsController::class, 'names'])->name('names');

            Route::middleware('can:manage roles')->group(function () {
                Route::get('/', [RolesAndPermissionsController::class, 'index'])->name('index');
                Route::get('with-permissions', [RolesAndPermissionsController::class, 'withPermissions'])->name('with-permissions');
                Route::post('sync-permissions', [RolesAndPermissionsController::class, 'syncPermissions'])->name('sync-permissions');
            });
        });

        // Users
        Route::apiResource('users', UserController::class)->only(['index', 'show'])->middleware('can:view users');
        Route::middleware('can:manage users')->group(function () {
            Route::post('users', [UserController::class, 'store'])->name('users.store');
            // POST with files (multipart cannot PUT in PHP); PUT for plain JSON.
            Route::match(['put', 'post'], 'users/{user}/update', [UserController::class, 'update'])->name('users.update-multipart');
            Route::put('users/{user}', [UserController::class, 'update'])->name('users.update');
            Route::delete('users/bulk/delete', [UserController::class, 'bulkDestroy'])->name('users.bulk-destroy');
            Route::delete('users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
            Route::post('users/{user}/verification-code', [UserController::class, 'resendVerification'])->name('users.verification-code');
        });

        // Queue Jobs
        Route::prefix('jobs')->name('jobs.')->group(function () {
            Route::middleware('can:view queue')->group(function () {
                Route::get('/', [JobController::class, 'getQueuedJobs'])->name('queued');
                Route::get('stats', [JobController::class, 'getJobStats'])->name('stats');
                Route::get('failed', [JobController::class, 'getFailedJobs'])->name('failed');
            });

            Route::middleware('can:manage queue')->group(function () {
                Route::delete('bulk/delete', [JobController::class, 'bulkDestroyJobs'])->name('bulk-destroy');
                Route::delete('failed/bulk/delete', [JobController::class, 'bulkDestroyFailedJobs'])->name('failed.bulk-destroy');
            });
        });

        // ── Vendors and shops (D31, D35; docs/vendors-and-shops.md) ─────────────
        // Reviewers (`view vendors`, `manage vendors`) reach every vendor and shop; a vendor's
        // people (`run shops`) only their own. The `can:` names the policy; the policy decides whose.
        Route::get('vendors', [VendorController::class, 'index'])->middleware('can:viewAny,App\Models\Vendor')->name('vendors.index');
        Route::get('vendors/{vendor}', [VendorController::class, 'show'])->middleware('can:view,vendor')->name('vendors.show');
        Route::put('vendors/{vendor}', [VendorController::class, 'update'])->middleware('can:own,vendor')->name('vendors.update');
        Route::post('vendors/{vendor}/resubmit', [VendorController::class, 'resubmit'])->middleware('can:own,vendor')->name('vendors.resubmit');

        Route::middleware('can:review,vendor')->group(function () {
            Route::post('vendors/{vendor}/approve', [VendorReviewController::class, 'approve'])->name('vendors.approve');
            Route::post('vendors/{vendor}/reject', [VendorReviewController::class, 'reject'])->name('vendors.reject');
            Route::post('vendors/{vendor}/suspend', [VendorReviewController::class, 'suspend'])->name('vendors.suspend');
            Route::post('vendors/{vendor}/reinstate', [VendorReviewController::class, 'reinstate'])->name('vendors.reinstate');
        });

        Route::post('vendors/{vendor}/documents', [VendorDocumentController::class, 'store'])->middleware('can:own,vendor')->name('vendor-documents.store');
        // Who may delete or read a paper depends on its vendor: decided in the controller.
        Route::delete('vendor-documents/{document}', [VendorDocumentController::class, 'destroy'])->middleware('can:run shops')->name('vendor-documents.destroy');
        Route::get('vendor-documents/{document}/file', [VendorDocumentController::class, 'file'])->name('vendor-documents.file');
        Route::post('vendor-documents/{document}/check', [VendorDocumentController::class, 'check'])->middleware('can:manage vendors')->name('vendor-documents.check');

        // Where a vendor's money goes (D12): Owners add and remove, reviewers decide on the ones waiting.
        Route::get('payout-banks', [PayoutDestinationController::class, 'banks'])->middleware('can:run shops')->name('payout-banks.index');
        Route::get('vendors/{vendor}/payout-destinations', [PayoutDestinationController::class, 'index'])->middleware('can:view,vendor')->name('payout-destinations.index');
        Route::post('vendors/{vendor}/payout-destinations', [PayoutDestinationController::class, 'store'])->middleware('can:own,vendor')->name('payout-destinations.store');
        Route::delete('payout-destinations/{destination}', [PayoutDestinationController::class, 'destroy'])->middleware('can:run shops')->name('payout-destinations.destroy');
        Route::middleware('can:manage vendors')->group(function () {
            Route::post('payout-destinations/{destination}/approve', [PayoutDestinationController::class, 'approve'])->name('payout-destinations.approve');
            Route::post('payout-destinations/{destination}/reject', [PayoutDestinationController::class, 'reject'])->name('payout-destinations.reject');
        });

        Route::get('vendors/{vendor}/members', [VendorMemberController::class, 'index'])->middleware('can:view,vendor')->name('vendor-members.index');
        Route::middleware('can:own,vendor')->group(function () {
            Route::post('vendors/{vendor}/members', [VendorMemberController::class, 'store'])->name('vendor-members.store');
            Route::put('vendors/{vendor}/members/{user}', [VendorMemberController::class, 'update'])->name('vendor-members.update');
            Route::delete('vendors/{vendor}/members/{user}', [VendorMemberController::class, 'destroy'])->name('vendor-members.destroy');
        });

        Route::get('shops', [ShopController::class, 'index'])->middleware('can:viewAny,App\Models\Shop')->name('shops.index');
        Route::get('shops/slug-availability', [ShopController::class, 'slugAvailability'])->middleware('can:run shops')->name('shops.slug-availability');
        Route::post('vendors/{vendor}/shops', [ShopController::class, 'store'])->middleware('can:own,vendor')->name('shops.store');
        Route::get('shops/{shop}', [ShopController::class, 'show'])->middleware('can:view,shop')->name('shops.show');
        Route::put('shops/{shop}', [ShopController::class, 'update'])->middleware('can:update,shop')->name('shops.update');
        Route::post('shops/{shop}/submit', [ShopController::class, 'submit'])->middleware('can:own,shop')->name('shops.submit');
        Route::post('shops/{shop}/close', [ShopController::class, 'close'])->middleware('can:own,shop')->name('shops.close');

        Route::middleware('can:review,shop')->group(function () {
            Route::post('shops/{shop}/approve', [ShopReviewController::class, 'approve'])->name('shops.approve');
            Route::post('shops/{shop}/request-changes', [ShopReviewController::class, 'requestChanges'])->name('shops.request-changes');
            Route::post('shops/{shop}/reject', [ShopReviewController::class, 'reject'])->name('shops.reject');
            Route::post('shops/{shop}/suspend', [ShopReviewController::class, 'suspend'])->name('shops.suspend');
            Route::post('shops/{shop}/reinstate', [ShopReviewController::class, 'reinstate'])->name('shops.reinstate');
        });

        Route::get('shops/{shop}/locations', [LocationController::class, 'index'])->middleware('can:view,shop')->name('locations.index');
        Route::middleware('can:update,shop')->group(function () {
            Route::post('shops/{shop}/locations', [LocationController::class, 'store'])->name('locations.store');
            Route::put('shops/{shop}/locations/{location}', [LocationController::class, 'update'])->name('locations.update');
            Route::delete('shops/{shop}/locations/{location}', [LocationController::class, 'destroy'])->name('locations.destroy');
        });

        // ── Catalogue (D32; docs/catalogue.md) ──────────────────────────────────
        // Categories, attributes and units are read by everyone who places products and kept by
        // `manage catalogue`. The tree and the units come whole (not paged): they are short and pickers
        // need all of them.
        Route::middleware('can:viewAny,App\Models\Category')->group(function () {
            Route::get('categories', [CategoryController::class, 'index'])->name('categories.index');
            Route::get('categories/{category}', [CategoryController::class, 'show'])->name('categories.show');
            Route::get('product-attributes', [ProductAttributeController::class, 'index'])->name('product-attributes.index');
            Route::get('units', [UnitController::class, 'index'])->name('units.index');
            // The Admin sees every request; a vendor's people their shops' (decided in the controller).
            Route::get('category-requests', [CategoryRequestController::class, 'index'])->name('category-requests.index');
        });
        Route::middleware('can:manage catalogue')->group(function () {
            Route::post('categories', [CategoryController::class, 'store'])->name('categories.store');
            Route::put('categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
            Route::delete('categories/{category}', [CategoryController::class, 'destroy'])->name('categories.destroy');
            Route::put('categories/{category}/attributes', [CategoryController::class, 'syncAttributes'])->name('categories.attributes');
            Route::post('categories/{category}/move', [CategoryController::class, 'move'])->name('categories.move');
            Route::post('product-attributes', [ProductAttributeController::class, 'store'])->name('product-attributes.store');
            Route::put('product-attributes/{attribute}', [ProductAttributeController::class, 'update'])->name('product-attributes.update');
            Route::delete('product-attributes/{attribute}', [ProductAttributeController::class, 'destroy'])->name('product-attributes.destroy');
            Route::delete('product-attributes', [ProductAttributeController::class, 'bulkDestroy'])->name('product-attributes.bulk-destroy');
            Route::post('units', [UnitController::class, 'store'])->name('units.store');
            Route::put('units/{unit}', [UnitController::class, 'update'])->name('units.update');
            Route::post('units/{unit}/move', [UnitController::class, 'move'])->name('units.move');
            Route::delete('units/{unit}', [UnitController::class, 'destroy'])->name('units.destroy');
            Route::delete('units', [UnitController::class, 'bulkDestroy'])->name('units.bulk-destroy');
            Route::post('category-requests/{categoryRequest}/add', [CategoryRequestController::class, 'add'])->name('category-requests.add');
            Route::post('category-requests/{categoryRequest}/decline', [CategoryRequestController::class, 'decline'])->name('category-requests.decline');
        });
        Route::post('shops/{shop}/category-requests', [CategoryRequestController::class, 'store'])->middleware('can:manageCatalogue,shop')->name('category-requests.store');

        // ── A shop's sections and products ──────────────────────────────────────
        // Seen by whoever may see the shop (reviewers too); changed by whoever runs it while its
        // status allows (ShopPolicy::manageCatalogue, ProductPolicy).
        Route::get('shops/{shop}/sections', [ShopSectionController::class, 'index'])->middleware('can:view,shop')->name('shop-sections.index');
        Route::middleware('can:manageCatalogue,shop')->scopeBindings()->group(function () {
            Route::post('shops/{shop}/sections', [ShopSectionController::class, 'store'])->name('shop-sections.store');
            Route::put('shops/{shop}/sections/{section}', [ShopSectionController::class, 'update'])->name('shop-sections.update');
            Route::delete('shops/{shop}/sections/{section}', [ShopSectionController::class, 'destroy'])->name('shop-sections.destroy');
            Route::post('shops/{shop}/sections/{section}/move', [ShopSectionController::class, 'move'])->name('shop-sections.move');
            Route::post('shops/{shop}/products', [ProductController::class, 'store'])->name('products.store');
        });
        // ── A shop's look and homepage (D19, D38; docs/storefront.md) ───────────
        Route::get('shops/{shop}/look', [ShopLookController::class, 'show'])->middleware('can:view,shop')->name('shop-look.show');
        Route::get('shops/{shop}/storefront', [StorefrontController::class, 'preview'])->middleware('can:view,shop')->name('shop-look.preview');
        Route::get('shops/{shop}/home-sections', [ShopHomeSectionController::class, 'index'])->middleware('can:view,shop')->name('home-sections.index');
        Route::middleware('can:manageCatalogue,shop')->scopeBindings()->group(function () {
            Route::put('shops/{shop}/look', [ShopLookController::class, 'update'])->name('shop-look.update');
            Route::post('shops/{shop}/home-sections', [ShopHomeSectionController::class, 'store'])->name('home-sections.store');
            Route::put('shops/{shop}/home-sections/{homeSection}', [ShopHomeSectionController::class, 'update'])->name('home-sections.update');
            Route::delete('shops/{shop}/home-sections/{homeSection}', [ShopHomeSectionController::class, 'destroy'])->name('home-sections.destroy');
            Route::post('shops/{shop}/home-sections/{homeSection}/move', [ShopHomeSectionController::class, 'move'])->name('home-sections.move');
        });

        Route::get('shops/{shop}/products', [ProductController::class, 'index'])->middleware('can:view,shop')->name('products.index');
        Route::get('products/{product}', [ProductController::class, 'show'])->middleware('can:view,product')->name('products.show');
        Route::middleware('can:update,product')->scopeBindings()->group(function () {
            Route::put('products/{product}', [ProductController::class, 'update'])->name('products.update');
            Route::delete('products/{product}', [ProductController::class, 'destroy'])->name('products.destroy');
            Route::post('products/{product}/publish', [ProductController::class, 'publish'])->name('products.publish');
            Route::post('products/{product}/hide', [ProductController::class, 'hide'])->name('products.hide');
            Route::post('products/{product}/photos', [ProductPhotoController::class, 'store'])->name('product-photos.store');
            Route::put('products/{product}/photos/order', [ProductPhotoController::class, 'reorder'])->name('product-photos.reorder');
            Route::put('products/{product}/photos/{photo}', [ProductPhotoController::class, 'update'])->name('product-photos.update');
            Route::delete('products/{product}/photos/{photo}', [ProductPhotoController::class, 'destroy'])->name('product-photos.destroy');
        });
        // ── Stock (D5, D33; docs/stock.md) ──────────────────────────────────────
        Route::get('products/{product}/stock', [StockController::class, 'show'])->middleware('can:view,product')->name('stock.show');
        Route::get('products/{product}/stock/movements', [StockController::class, 'movements'])->middleware('can:view,product')->name('stock.movements');
        Route::post('products/{product}/stock', [StockController::class, 'store'])->middleware('can:update,product')->name('stock.store');
        Route::get('shops/{shop}/stock', [StockController::class, 'shop'])->middleware('can:view,shop')->name('stock.shop');

        // Kheengz takes a product down, or allows it again (D35).
        Route::middleware('can:moderate,product')->group(function () {
            Route::post('products/{product}/block', [ProductController::class, 'block'])->name('products.block');
            Route::post('products/{product}/unblock', [ProductController::class, 'unblock'])->name('products.unblock');
        });

        // ── Orders and delivery (D7, D40; docs/orders.md) ───────────────────────
        // A shop's people move their own shops' orders on; Kheengz sees all (`view orders`) and may cancel
        // one (`manage orders`): the controller decides which the caller is.
        Route::get('shop-orders', [ShopOrderController::class, 'index'])->middleware('can:viewAny,App\Models\ShopOrder')->name('shop-orders.index');
        // The dashboard's home figures (docs/dashboard.md): Kheengz every shop, a vendor's people theirs
        // (App\Support\ReportScope decides, and refuses anyone else).
        Route::get('dashboard/overview', [DashboardController::class, 'overview'])->name('dashboard.overview');
        Route::get('shop-orders/{shopOrder}', [ShopOrderController::class, 'show'])->middleware('can:view,shopOrder')->name('shop-orders.show');
        Route::post('shop-orders/{shopOrder}/status', [ShopOrderController::class, 'status'])->middleware('can:view,shopOrder')->name('shop-orders.status');
        // A sale the shop records itself on the phone app: a walk-in, a phone call, WhatsApp (D49).
        Route::post('shops/{shop}/recorded-orders', [RecordedOrderController::class, 'store'])->middleware('can:fulfil,shop')->name('recorded-orders.store');
        // What the shop can sell, to record a sale on the website the way the phone does (Phase 1 step 7).
        Route::get('shops/{shop}/sale-products', ShopSaleProductController::class)->middleware('can:fulfil,shop')->name('sale-products.index');

        // ── The phone app's download for offline work (D45; docs/phone-app.md) ───────
        // Each kind is the person's own reach, checked by SyncController through App\Support\SyncKinds.
        Route::prefix('sync')->name('sync.')->group(function () {
            Route::get('changes', [SyncController::class, 'changes'])->name('changes');
            Route::get('{kind}/ids', [SyncController::class, 'ids'])->name('ids');
            Route::get('{kind}', [SyncController::class, 'pull'])->name('pull');
        });
        // The product form's lists, kept on the phone (plan-mobile-app.md step 3).
        Route::get('app/catalogue', [PhoneCatalogueController::class, 'show'])->name('app.catalogue');

        Route::get('vendors/{vendor}/riders', [RiderController::class, 'index'])->middleware('can:view,vendor')->name('riders.index');
        Route::post('vendors/{vendor}/riders', [RiderController::class, 'store'])->middleware('can:manageRiders,vendor')->name('riders.store');
        Route::middleware('can:run shops')->group(function () {
            Route::put('riders/{rider}', [RiderController::class, 'update'])->name('riders.update');
            Route::delete('riders/{rider}', [RiderController::class, 'destroy'])->name('riders.destroy');
        });

        // A shop's delivery (D42): collection, and its terms on places, a paged list edited a row at a time.
        Route::middleware('can:view,shop')->group(function () {
            Route::get('shops/{shop}/delivery', [ShopDeliveryController::class, 'show'])->name('shop-delivery.show');
            Route::get('shops/{shop}/delivery-areas', [ShopDeliveryController::class, 'terms'])->name('shop-delivery-areas.index');
        });
        Route::middleware('can:manageCatalogue,shop')->group(function () {
            Route::put('shops/{shop}/delivery', [ShopDeliveryController::class, 'update'])->name('shop-delivery.update');
            Route::post('shops/{shop}/delivery-areas', [ShopDeliveryController::class, 'addTerms'])->name('shop-delivery-areas.store');
            Route::put('shops/{shop}/delivery-areas/{terms}', [ShopDeliveryController::class, 'editTerms'])->name('shop-delivery-areas.update');
            Route::delete('shops/{shop}/delivery-areas', [ShopDeliveryController::class, 'removeTerms'])->name('shop-delivery-areas.destroy');
            Route::post('shops/{shop}/delivery-area-requests', [DeliveryAreaRequestController::class, 'store'])->name('delivery-area-requests.store');
        });

        // The one list of places (D42): read by everyone who sets delivery up, kept by the Admin. A shop asks for a
        // missing one; the Admin answers. The controller narrows requests to the caller's shops.
        Route::get('delivery-areas', [DeliveryAreaController::class, 'index'])->name('delivery-areas.index');
        Route::get('delivery-areas/{deliveryArea}', [DeliveryAreaController::class, 'show'])->name('delivery-areas.show');
        Route::get('delivery-area-requests', [DeliveryAreaRequestController::class, 'index'])->name('delivery-area-requests.index');
        Route::middleware('can:manage delivery areas')->group(function () {
            Route::post('delivery-areas', [DeliveryAreaController::class, 'store'])->name('delivery-areas.store');
            Route::put('delivery-areas/{deliveryArea}', [DeliveryAreaController::class, 'update'])->name('delivery-areas.update');
            Route::delete('delivery-areas/{deliveryArea}', [DeliveryAreaController::class, 'destroy'])->name('delivery-areas.destroy');
            Route::post('delivery-area-requests/{deliveryAreaRequest}/add', [DeliveryAreaRequestController::class, 'add'])->name('delivery-area-requests.add');
            Route::post('delivery-area-requests/{deliveryAreaRequest}/decline', [DeliveryAreaRequestController::class, 'decline'])->name('delivery-area-requests.decline');
        });

        // Money (D41; docs/payments.md): a shop's balance, ledger and payouts; Kheengz's payments, payouts and refunds.
        Route::middleware('can:viewMoney,shop')->group(function () {
            Route::get('shops/{shop}/money', [ShopMoneyController::class, 'show'])->name('shop-money.show');
            Route::get('shops/{shop}/ledger', [ShopMoneyController::class, 'ledger'])->name('shop-money.ledger');
            Route::get('shops/{shop}/payouts', [ShopMoneyController::class, 'payouts'])->name('shop-money.payouts');
        });
        Route::middleware('can:own,shop')->group(function () {
            Route::put('shops/{shop}/payment-methods', [ShopMoneyController::class, 'paymentMethods'])->name('shop-money.payment-methods');
            Route::post('shops/{shop}/pay-debt', [ShopMoneyController::class, 'payDebt'])->middleware('throttle:10,1,debt-prompts')->name('shop-money.pay-debt');
            Route::post('shops/{shop}/payments/{payment}/sandbox', [ShopMoneyController::class, 'sandbox'])->name('shop-money.sandbox');
        });
        Route::middleware('can:view payments')->group(function () {
            Route::get('money/overview', [MoneyController::class, 'overview'])->name('money.overview');
            Route::get('money/shops', [MoneyController::class, 'shops'])->name('money.shops');
            Route::get('payments', [MoneyController::class, 'payments'])->name('payments.index');
            Route::get('payouts', [MoneyController::class, 'payouts'])->name('payouts.index');
            Route::get('refunds', [MoneyController::class, 'refunds'])->name('refunds.index');
        });
        Route::middleware('can:manage payments')->group(function () {
            Route::post('payments/{payment}/refund', [MoneyController::class, 'refundPayment'])->name('payments.refund');
            Route::post('payouts/{payout}/retry', [MoneyController::class, 'retryPayout'])->name('payouts.retry');
            Route::post('shop-orders/{shopOrder}/refund', [MoneyController::class, 'recordRefund'])->name('shop-orders.refund');
            Route::post('shops/{shop}/ledger/adjustments', [ShopMoneyController::class, 'adjust'])->name('shop-money.adjust');
            Route::post('shops/{shop}/payouts', [ShopMoneyController::class, 'payOut'])->name('shop-money.pay-out');
        });

        // Platform settings (D23, D28, D34)
        Route::get('platform-settings', [PlatformSettingsController::class, 'show'])->middleware('can:manage settings')->name('platform-settings.show');
        Route::put('platform-settings', [PlatformSettingsController::class, 'update'])->middleware('can:manage settings')->name('platform-settings.update');

        // Activity Logs
        Route::get('activity-logs', [ActivityLogsController::class, 'index'])->middleware('can:view activity logs')->name('activity-logs.index');
        Route::delete('activity-logs/bulk/delete', [ActivityLogsController::class, 'bulkDestroy'])->middleware('can:manage settings')->name('activity-logs.bulk-destroy');
    });
});
