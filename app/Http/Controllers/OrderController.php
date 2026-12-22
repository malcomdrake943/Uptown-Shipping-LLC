<?php

namespace App\Http\Controllers;

use App\Jobs\FetchProductJob;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Platform;
use App\Models\Setting;
use App\Notifications\OrderConfirmedNotification;
use App\Notifications\OrderNeedsManualQuoteNotification;
use App\Services\FeeCalculatorService;
use App\Services\ProductFetchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Stripe\Checkout\Session;
use Stripe\Stripe;
use Stripe\Webhook;

class OrderController extends Controller
{
    public function __construct(
        private readonly FeeCalculatorService $feeCalculator
    ) {
        Stripe::setApiKey(config('cashier.secret'));
    }

    // ── Custom Payment Charge (Stripe PaymentIntent) ──────────────────────────

    public function processPayment(Request $request): JsonResponse
    {
        $data  = $this->validateOrderRequest($request, includeCardRules: true);
        $items = $this->normalizeOrderItems($data);
        $data['items'] = $items;

        try {
            $feeBreakdown = $this->feeCalculator->calculateCart($items);
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        if ($feeBreakdown['requires_manual_quote']) {
            $order = $this->createOrder($data, $feeBreakdown, 'under_review');
            $order->notify(new OrderNeedsManualQuoteNotification($order));

            return response()->json([
                'manual_quote' => true,
                'order_number' => $order->order_number,
                'redirect'     => route('order.manual-quote-confirmation'),
            ]);
        }

        $stripeSecret = config('cashier.secret');
        $pmId = $data['payment_method_id'] ?? '';
        $isMock = empty($stripeSecret) || str_contains($stripeSecret, 'your_secret_key_here') || str_starts_with($pmId, 'pm_mock_');

        if ($isMock) {
            $mockIntentId = 'pi_mock_' . \Illuminate\Support\Str::random(16);

            $order = $this->createOrder($data, $feeBreakdown, 'pending', null, $mockIntentId);

            Payment::create([
                'order_id'                 => $order->id,
                'stripe_payment_intent_id' => $mockIntentId,
                'type'                     => 'initial',
                'amount'                   => $feeBreakdown['total_charged'],
                'currency'                 => 'usd',
                'status'                   => 'succeeded',
            ]);

            try {
                $order->notify(new OrderConfirmedNotification($order));
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Notification failed during mock order: " . $e->getMessage());
            }

            return response()->json([
                'success'  => true,
                'redirect' => route('order.success') . '?session_id=' . $mockIntentId,
            ]);
        }

        $totalCents = (int) round($feeBreakdown['total_charged'] * 100);

        try {
            $paymentMethodId = $data['payment_method_id'];

            $intent = \Stripe\PaymentIntent::create([
                'amount'                    => $totalCents,
                'currency'                  => 'usd',
                'payment_method'            => $paymentMethodId,
                'confirm'                   => true,
                'automatic_payment_methods' => [
                    'enabled' => true,
                    'allow_redirects' => 'never',
                ],
                'description'               => "UpTown Services order purchase",
                'receipt_email'             => $data['customer_email'],
                'metadata'                  => [
                    'customer_name'  => $data['customer_name'],
                    'customer_email' => $data['customer_email'],
                ]
            ]);

            if ($intent->status === 'succeeded') {
                $order = $this->createOrder($data, $feeBreakdown, 'pending', null, $intent->id);

                Payment::create([
                    'order_id'                 => $order->id,
                    'stripe_payment_intent_id' => $intent->id,
                    'type'                     => 'initial',
                    'amount'                   => $feeBreakdown['total_charged'],
                    'currency'                 => 'usd',
                    'status'                   => 'succeeded',
                ]);

                $order->notify(new OrderConfirmedNotification($order));

                return response()->json([
                    'success'  => true,
                    'redirect' => route('order.success') . '?session_id=' . $intent->id,
                ]);
            }

            return response()->json([
                'success' => false,
                'error'   => 'Payment requires extra authentication or verification.'
            ], 402);

        } catch (\Stripe\Exception\CardException $e) {
            return response()->json(['success' => false, 'error' => $e->getError()->message], 402);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'error' => 'Payment processing failed: ' . $e->getMessage()], 500);
        }
    }

    // ── Public Order Form ───────────────────────────────────────────────────────

    public function index(): \Illuminate\View\View
    {
        $sizeFeeRules = FeeCalculatorService::sizeFeeRulesForJs();
        $feeRules     = FeeCalculatorService::feeRulesForJs();
        $platforms    = Platform::where('is_active', true)->orderBy('id')->get();
        $supportPhone = Setting::get('mobile_money_phone')
            ?? Setting::get('support_phone')
            ?? config('app.support_phone', '+1 (555) 123-4567');
        $deliveryOptions = \Illuminate\Support\Facades\Schema::hasTable('delivery_options') ? \App\Models\DeliveryOption::where('is_active', true)->get() : collect();

        return view('order.index', compact('sizeFeeRules', 'feeRules', 'platforms', 'supportPhone', 'deliveryOptions'));
    }

    // ── Mobile Money Payment Processing ───────────────────────────────────────

    public function processMobileMoney(Request $request): JsonResponse
    {
        $data  = $this->validateOrderRequest($request);
        $items = $this->normalizeOrderItems($data);
        $data['items'] = $items;

        try {
            $feeBreakdown = $this->feeCalculator->calculateCart($items);
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        if ($feeBreakdown['requires_manual_quote']) {
            $order = $this->createOrder($data, $feeBreakdown, 'under_review');
            $order->notify(new OrderNeedsManualQuoteNotification($order));

            return response()->json([
                'manual_quote' => true,
                'order_number' => $order->order_number,
                'redirect'     => route('order.manual-quote-confirmation'),
            ]);
        }

        $momoReference = 'momo_' . Str::random(16);

        $order = $this->createOrder($data, $feeBreakdown, 'pending', null, $momoReference);

        Payment::create([
            'order_id'                 => $order->id,
            'stripe_payment_intent_id' => $momoReference,
            'type'                     => 'initial',
            'amount'                   => $feeBreakdown['total_charged'],
            'currency'                 => 'usd',
            'status'                   => 'pending',
            'stripe_metadata'          => [
                'payment_method' => 'mobile_money',
                'note'           => 'Mobile Money payment pending customer support contact.',
            ],
        ]);

        try {
            $order->notify(new OrderConfirmedNotification($order));
        } catch (\Throwable $e) {
            Log::warning("Notification failed during Mobile Money order: " . $e->getMessage());
        }

        return response()->json([
            'success'  => true,
            'redirect' => route('order.success') . '?session_id=' . $momoReference,
        ]);
    }

    // ── Step 1: Fetch product info (runs synchronously; no queue worker needed) ─

    public function fetchProduct(Request $request, ProductFetchService $productFetchService): JsonResponse
    {
        $rawUrl = trim((string) $request->input('url', ''));
        if ($rawUrl !== '' && ! str_starts_with($rawUrl, 'http://') && ! str_starts_with($rawUrl, 'https://')) {
            $request->merge(['url' => 'https://' . $rawUrl]);
        }

        $data = $request->validate(['url' => 'required|url|max:2048']);

        $jobKey = Str::uuid()->toString();
        $url    = $data['url'];

        try {
            $result = $productFetchService->fetch($url);
        } catch (\Throwable $e) {
            Log::warning('Product fetch failed', ['url' => $url, 'error' => $e->getMessage()]);
            $result = null;
        }

        $payload = [
            'status' => $result ? 'done' : 'failed',
            'data'   => $result,
        ];

        Cache::put("fetch_job_{$jobKey}", $payload, now()->addMinutes(10));

        return response()->json([
            'job_key' => $jobKey,
            'status'  => $payload['status'],
            'data'    => $payload['data'],
        ]);
    }

    public function fetchProductResult(string $jobKey): JsonResponse
    {
        $result = Cache::get("fetch_job_{$jobKey}");

        if (! $result) {
            return response()->json(['status' => 'pending']);
        }

        return response()->json($result);
    }

    // ── Step 1: Calculate fees (server-side verification) ───────────────────────

    public function calculateFees(Request $request): JsonResponse
    {
        if ($request->has('items')) {
            $data = $request->validate([
                'items'                           => 'required|array|min:1|max:50',
                'items.*.estimated_product_price' => 'required|numeric|min:0.01|max:99999',
                'items.*.size_tier'               => 'required|in:small,medium,large,oversized',
                'items.*.quantity'                => 'required|integer|min:1|max:100',
            ]);

            try {
                return response()->json($this->feeCalculator->calculateCart($data['items']));
            } catch (\RuntimeException $e) {
                return response()->json(['error' => $e->getMessage()], 422);
            }
        }

        $data = $request->validate([
            'estimated_price' => 'required|numeric|min:0.01|max:99999',
            'size_tier'       => 'required|in:small,medium,large,oversized',
            'quantity'        => 'required|integer|min:1|max:100',
        ]);

        try {
            $breakdown = $this->feeCalculator->calculate(
                (float) $data['estimated_price'],
                $data['size_tier'],
                (int) $data['quantity']
            );
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($breakdown);
    }

    // ── Step 3: Create Stripe Checkout Session ──────────────────────────────────

    public function createSession(Request $request): JsonResponse
    {
        $data  = $this->validateOrderRequest($request);
        $items = $this->normalizeOrderItems($data);
        $data['items'] = $items;

        // Re-verify fees server-side
        try {
            $feeBreakdown = $this->feeCalculator->calculateCart($items);
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        // ── Oversized / manual-quote path ────────────────────────────────────────
        if ($feeBreakdown['requires_manual_quote']) {
            $order = $this->createOrder($data, $feeBreakdown, 'under_review');
            $order->notify(new OrderNeedsManualQuoteNotification($order));

            return response()->json([
                'manual_quote' => true,
                'order_number' => $order->order_number,
                'redirect'     => route('order.manual-quote-confirmation'),
            ]);
        }

        // ── Normal path: create Stripe Checkout Session (or mock when unconfigured) ──
        $stripeSecret = config('cashier.secret');
        $isMock = empty($stripeSecret) || str_contains($stripeSecret, 'your_secret_key_here');

        if ($isMock) {
            $mockIntentId = 'pi_mock_' . Str::random(16);

            $order = $this->createOrder($data, $feeBreakdown, 'pending', null, $mockIntentId);

            Payment::create([
                'order_id'                 => $order->id,
                'stripe_payment_intent_id' => $mockIntentId,
                'type'                     => 'initial',
                'amount'                   => $feeBreakdown['total_charged'],
                'currency'                 => 'usd',
                'status'                   => 'succeeded',
            ]);

            try {
                $order->notify(new OrderConfirmedNotification($order));
            } catch (\Throwable $e) {
                Log::warning('Notification failed during mock Stripe checkout: ' . $e->getMessage());
            }

            return response()->json([
                'checkout_url' => route('order.success') . '?session_id=' . $mockIntentId,
            ]);
        }

        $totalCents = (int) round($feeBreakdown['total_charged'] * 100);
        $firstItem  = $items[0];
        $lineItemName = count($items) === 1
            ? (($firstItem['product_name'] ?? 'Product Purchase') . " (×{$firstItem['quantity']})")
            : ('Cart Order (' . count($items) . ' items)');

        $images = array_values(array_filter(
            [$firstItem['product_image_url'] ?? null],
            fn ($u) => is_string($u) && str_starts_with($u, 'https://')
        ));

        try {
            $checkoutSession = Session::create([
                'payment_method_types' => ['card'],
                'line_items'           => [[
                    'price_data' => [
                        'currency'     => 'usd',
                        'unit_amount'  => $totalCents,
                        'product_data' => [
                            'name'        => $lineItemName,
                            'description' => "UpTown Services forwarding service – Order includes product price + service fees",
                            'images'      => $images,
                        ],
                    ],
                    'quantity' => 1, // total already includes quantity
                ]],
                'mode'           => 'payment',
                'success_url'    => route('order.success') . '?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url'     => route('order.cancel'),
                'customer_email' => $data['customer_email'],
                'metadata'       => [
                    'customer_email' => $data['customer_email'],
                    'items_count'    => (string) count($items),
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('Stripe Checkout session creation failed', ['error' => $e->getMessage()]);

            return response()->json([
                'error' => 'Unable to start Stripe checkout: ' . $e->getMessage(),
            ], 500);
        }

        // Store order data in cache for webhook / return-redirect fulfillment
        Cache::put("checkout_{$checkoutSession->id}", [
            'order_data'    => $data,
            'fee_breakdown' => $feeBreakdown,
        ], now()->addHours(2));

        return response()->json(['checkout_url' => $checkoutSession->url]);
    }

    // ── Stripe Webhook ───────────────────────────────────────────────────────────

    public function webhook(Request $request): \Illuminate\Http\Response
    {
        $payload   = $request->getContent();
        $sigHeader = $request->header('Stripe-Signature');
        $secret    = config('cashier.webhook.secret');

        try {
            $event = Webhook::constructEvent($payload, $sigHeader, $secret);
        } catch (\Exception $e) {
            Log::warning('Stripe webhook signature verification failed', ['error' => $e->getMessage()]);
            return response('Invalid signature', 400);
        }

        match ($event->type) {
            'checkout.session.completed'   => $this->handleCheckoutCompleted($event->data->object),
            'payment_intent.succeeded'     => $this->handlePaymentIntentSucceeded($event->data->object),
            'charge.refunded'              => $this->handleChargeRefunded($event->data->object),
            default                        => null,
        };

        return response('OK', 200);
    }

    private function handleCheckoutCompleted(object $session): void
    {
        $paymentIntentId = is_string($session->payment_intent)
            ? $session->payment_intent
            : ($session->payment_intent->id ?? null);

        $this->finalizeCheckoutSession($session->id, $paymentIntentId);
    }

    private function finalizeCheckoutSession(string $sessionId, ?string $paymentIntentId = null): ?Order
    {
        $existing = Order::with('items.platform')
            ->where('stripe_session_id', $sessionId)
            ->first();

        if ($existing) {
            return $existing;
        }

        $cached = Cache::get("checkout_{$sessionId}");

        if (! $cached) {
            Log::warning("No cached order data for checkout session: {$sessionId}");
            return null;
        }

        $order = $this->createOrder(
            $cached['order_data'],
            $cached['fee_breakdown'],
            'pending',
            $sessionId,
            $paymentIntentId
        );

        Payment::create([
            'order_id'                 => $order->id,
            'stripe_payment_intent_id' => $paymentIntentId,
            'type'                     => 'initial',
            'amount'                   => $cached['fee_breakdown']['total_charged'],
            'currency'                 => 'usd',
            'status'                   => 'succeeded',
        ]);

        try {
            $order->notify(new OrderConfirmedNotification($order));
        } catch (\Throwable $e) {
            Log::warning('Notification failed during Stripe checkout finalization: ' . $e->getMessage());
        }

        Cache::forget("checkout_{$sessionId}");

        return $order;
    }

    private function handlePaymentIntentSucceeded(object $intent): void
    {
        // Handle additional charges (reconciliation)
        if (($intent->metadata['type'] ?? '') === 'additional_charge') {
            $order = Order::find($intent->metadata['order_id'] ?? null);
            if ($order) {
                Payment::where('stripe_payment_intent_id', $intent->id)
                    ->update(['status' => 'succeeded']);
                $order->update(['price_reconciliation_status' => 'resolved']);
            }
        }
    }

    private function handleChargeRefunded(object $charge): void
    {
        // Mark corresponding payment record
        Payment::where('stripe_payment_intent_id', $charge->id)
            ->update(['status' => 'refunded']);
    }

    // ── Success / Cancel ─────────────────────────────────────────────────────────

    public function success(Request $request): \Illuminate\View\View
    {
        $sessionId = $request->query('session_id');
        $order = null;

        if (is_string($sessionId) && $sessionId !== '') {
            $order = Order::with('items.platform')
                ->where('stripe_session_id', $sessionId)
                ->orWhere('stripe_payment_intent_id', $sessionId)
                ->first();

            $stripeSecret = config('cashier.secret');
            $hasRealStripe = ! empty($stripeSecret) && ! str_contains($stripeSecret, 'your_secret_key_here');

            if (! $order && $hasRealStripe && str_starts_with($sessionId, 'cs_')) {
                try {
                    $stripeSession = Session::retrieve($sessionId);
                    if (($stripeSession->payment_status ?? null) === 'paid') {
                        $paymentIntentId = is_string($stripeSession->payment_intent)
                            ? $stripeSession->payment_intent
                            : ($stripeSession->payment_intent->id ?? null);
                        $order = $this->finalizeCheckoutSession($stripeSession->id, $paymentIntentId);
                    }
                } catch (\Throwable $e) {
                    Log::warning('Unable to verify Stripe Checkout session on return', [
                        'session_id' => $sessionId,
                        'error'      => $e->getMessage(),
                    ]);
                }
            }
        }

        return view('order.success', compact('order'));
    }

    public function cancel(): \Illuminate\View\View
    {
        return view('order.cancel');
    }

    public function manualQuoteConfirmation(): \Illuminate\View\View
    {
        return view('order.manual-quote-confirmation');
    }

    public function downloadReceipt(Order $order)
    {
        $order->load('items.platform');
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('order.receipt-pdf', compact('order'));
        return $pdf->download('receipt-' . $order->order_number . '.pdf');
    }

    // ── Helpers: request validation & order creation ────────────────────────────

    private function validateOrderRequest(Request $request, bool $includeCardRules = false): array
    {
        $rules = [
            'items'                           => 'nullable|array|min:1|max:50',
            'items.*.platform_id'             => 'required|exists:platforms,id',
            'items.*.product_url'             => 'required|url|max:2048',
            'items.*.product_name'            => 'nullable|string|max:500',
            'items.*.product_image_url'       => 'nullable|url|max:2048',
            'items.*.estimated_product_price' => 'required|numeric|min:0.01|max:99999',
            'items.*.size_tier'               => 'required|in:small,medium,large,oversized',
            'items.*.quantity'                => 'required|integer|min:1|max:100',
            'items.*.item_notes'              => 'nullable|string|max:500',

            // Legacy single-item fallback rules
            'platform_id'                     => 'required_without:items|nullable|exists:platforms,id',
            'product_url'                     => 'required_without:items|nullable|url|max:2048',
            'product_name'                    => 'nullable|string|max:500',
            'product_image_url'               => 'nullable|url|max:2048',
            'estimated_product_price'         => 'required_without:items|nullable|numeric|min:0.01|max:99999',
            'size_tier'                       => 'required_without:items|nullable|in:small,medium,large,oversized',
            'quantity'                        => 'required_without:items|nullable|integer|min:1|max:100',

            'shipping_method'                 => 'nullable|string',
            'product_weight'                  => 'nullable|numeric|min:0.01|max:9999',
            'customer_name'                   => 'required|string|max:200',
            'customer_email'                  => 'required|email|max:200',
            'customer_phone'                  => 'required|string|max:50',
            'shipping_address'                => 'required|array',
            'shipping_address.line1'          => 'required|string|max:255',
            'shipping_address.line2'          => 'nullable|string|max:255',
            'shipping_address.city'           => 'required|string|max:100',
            'shipping_address.state'          => 'nullable|string|max:100',
            'shipping_address.postal_code'    => 'required|string|max:20',
            'shipping_address.country'        => 'required|string|max:100',
            'customer_notes'                  => 'nullable|string|max:1000',
        ];

        if ($includeCardRules) {
            $rules['payment_method_id'] = 'required|string';
        }

        return $request->validate($rules);
    }

    private function normalizeOrderItems(array $data): array
    {
        if (! empty($data['items']) && is_array($data['items'])) {
            return array_values($data['items']);
        }

        return [[
            'platform_id'             => $data['platform_id'] ?? null,
            'product_url'             => $data['product_url'],
            'product_name'            => $data['product_name'] ?? null,
            'product_image_url'       => $data['product_image_url'] ?? null,
            'estimated_product_price' => $data['estimated_product_price'],
            'size_tier'               => $data['size_tier'],
            'quantity'                => $data['quantity'],
            'item_notes'              => null,
        ]];
    }

    private function createOrder(
        array  $data,
        array  $feeBreakdown,
        string $status,
        ?string $stripeSessionId    = null,
        ?string $stripePaymentIntent = null,
    ): Order {
        return DB::transaction(function () use ($data, $feeBreakdown, $status, $stripeSessionId, $stripePaymentIntent): Order {
            $items = $this->normalizeOrderItems($data);
            $first = $items[0];
            $itemCount = count($items);
            $totalQuantity = (int) collect($items)->sum('quantity');

            $sizeRank = ['small' => 1, 'medium' => 2, 'large' => 3, 'oversized' => 4];
            $dominantSizeTier = collect($items)
                ->sortByDesc(fn (array $item) => $sizeRank[$item['size_tier']] ?? 0)
                ->first()['size_tier'] ?? $first['size_tier'];

            $platformIds = collect($items)->pluck('platform_id')->filter()->unique()->all();
            $platformNames = Platform::whereIn('id', $platformIds)->pluck('name', 'id');

            $productSubtotal = $feeBreakdown['product_subtotal']
                ?? round((float) $first['estimated_product_price'] * (int) $first['quantity'], 2);

            $summaryProductName = $itemCount === 1
                ? ($first['product_name'] ?? null)
                : (($first['product_name'] ?: 'Item 1') . ' (+' . ($itemCount - 1) . ' more)');

            $order = Order::create([
                'platform_id'              => $first['platform_id'] ?? null,
                'order_number'             => Order::generateOrderNumber(),
                'product_url'              => $first['product_url'],
                'product_name'             => $summaryProductName,
                'product_image_url'        => $first['product_image_url'] ?? null,
                'source_platform'          => Order::detectPlatform($first['product_url']),
                'quantity'                 => $totalQuantity,
                'size_tier'                => $dominantSizeTier,
                'shipping_method'          => $data['shipping_method'] ?? 'standard_air',
                'product_weight'           => isset($data['product_weight']) && $data['product_weight'] !== '' ? $data['product_weight'] : null,
                'estimated_product_price'  => $itemCount === 1 ? $first['estimated_product_price'] : $productSubtotal,
                'service_fee'              => $feeBreakdown['tier_fee'],
                'size_handling_fee'        => $feeBreakdown['size_fee'],
                'total_charged'            => $feeBreakdown['total_charged'],
                'customer_name'            => $data['customer_name'],
                'customer_email'           => $data['customer_email'],
                'customer_phone'           => $data['customer_phone'],
                'shipping_address'         => $data['shipping_address'],
                'customer_notes'           => $data['customer_notes'] ?? null,
                'status'                   => $status,
                'stripe_session_id'        => $stripeSessionId,
                'stripe_payment_intent_id' => $stripePaymentIntent,
            ]);

            $calculatedItems = $feeBreakdown['items'] ?? [];
            foreach ($items as $index => $item) {
                $calcItem = $calculatedItems[$index] ?? null;
                $lineTierFee = $calcItem['tier_fee'] ?? 0;
                $lineSizeFee = $calcItem['size_fee'] ?? 0;
                $lineTotal   = $calcItem['line_total']
                    ?? round(((float) $item['estimated_product_price'] * (int) $item['quantity']) + $lineTierFee + $lineSizeFee, 2);

                OrderItem::create([
                    'order_id'                => $order->id,
                    'platform_id'             => $item['platform_id'] ?? null,
                    'platform_name'           => isset($item['platform_id']) ? ($platformNames[$item['platform_id']] ?? null) : null,
                    'product_url'             => $item['product_url'],
                    'product_name'            => $item['product_name'] ?? null,
                    'product_image_url'       => $item['product_image_url'] ?? null,
                    'source_platform'         => Order::detectPlatform($item['product_url']),
                    'quantity'                => (int) $item['quantity'],
                    'size_tier'               => $item['size_tier'],
                    'estimated_product_price' => $item['estimated_product_price'],
                    'service_fee'             => $lineTierFee,
                    'size_handling_fee'       => $lineSizeFee,
                    'line_total'              => $lineTotal,
                    'item_notes'              => $item['item_notes'] ?? null,
                ]);
            }

            $order->statusHistory()->create([
                'status'     => $status,
                'note'       => $itemCount > 1 ? "Order created ({$itemCount} items)" : 'Order created',
                'changed_by' => null,
            ]);

            return $order->load('items.platform');
        });
    }
}
