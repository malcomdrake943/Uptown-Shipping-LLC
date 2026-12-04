<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Uptown Towing & Shipping LLC') – USA to Ghana Shipping</title>
    <meta name="description" content="@yield('meta_description', 'Uptown Towing & Shipping LLC — all year round shipment from USA to Ghana. Pickup and Delivery Service available.')">

    <!-- Google Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&family=Plus+Jakarta+Sans:wght@400;600;700;800&display=swap" rel="stylesheet">

    <!-- Tailwind CSS CDN -->
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: {
                        sans: ['Inter', 'system-ui', 'sans-serif'],
                        display: ['Plus Jakarta Sans', 'Inter', 'sans-serif'],
                    },
                    colors: {
                        brand: {
                            50:  '#fbf8f5',
                            100: '#f4e8de',
                            200: '#ebd6c6',
                            300: '#dcb18c',
                            400: '#c89668',
                            500: '#6e2a18',
                            600: '#591f10',
                            700: '#45170b',
                            800: '#310f06',
                            900: '#1d0803',
                            950: '#0d0301',
                        }
                    },
                    animation: {
                        'fade-in': 'fadeIn 0.4s ease-out',
                        'slide-up': 'slideUp 0.4s ease-out',
                        'pulse-slow': 'pulse 3s infinite',
                    },
                    keyframes: {
                        fadeIn: { '0%': { opacity: 0 }, '100%': { opacity: 1 } },
                        slideUp: { '0%': { opacity: 0, transform: 'translateY(16px)' }, '100%': { opacity: 1, transform: 'translateY(0)' } },
                    }
                }
            }
        }
    </script>

    <!-- Alpine.js -->
    <script defer src="https://unpkg.com/@alpinejs/collapse@3.x.x/dist/cdn.min.js"></script>
    <script defer src="https://unpkg.com/alpinejs@3.x.x/dist/cdn.min.js"></script>

    <!-- Stripe.js -->
    <script src="https://js.stripe.com/v3/"></script>

    <style>
        [x-cloak] { display: none !important; }

        .glass {
            background: rgba(255,255,255,0.07);
            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);
            border: 1px solid rgba(255,255,255,0.12);
        }

        .glass-light {
            background: rgba(255, 253, 250, 0.92);
            backdrop-filter: blur(25px);
            -webkit-backdrop-filter: blur(25px);
            border: 1px solid rgba(110, 42, 24, 0.15);
            box-shadow: 0 10px 30px -10px rgba(29, 8, 3, 0.15), inset 0 1px 0 rgba(255, 255, 255, 0.6);
        }

        .gradient-text {
            background: linear-gradient(135deg, #dcb18c, #c89668, #6e2a18);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
        }

        .btn-primary {
            background: linear-gradient(135deg, #6e2a18, #8c3620);
            transition: all 0.2s ease;
            box-shadow: 0 4px 15px rgba(110, 42, 24, 0.4);
            border: 1px solid rgba(220, 177, 140, 0.3);
        }
        .btn-primary:hover {
            background: linear-gradient(135deg, #dcb18c, #c89668);
            color: #1d0803;
            box-shadow: 0 8px 25px rgba(220, 177, 140, 0.4), 0 0 20px rgba(220, 177, 140, 0.2);
            border-color: #dcb18c;
            transform: translateY(-2px);
        }
        .btn-primary:active { transform: translateY(0); }

        .input-field {
            background: rgba(255,255,255,0.92);
            border: 1.5px solid rgba(110, 42, 24, 0.2);
            transition: all 0.2s ease;
        }
        .input-field:focus {
            border-color: #6e2a18;
            box-shadow: 0 0 0 3px rgba(110, 42, 24, 0.15);
            outline: none;
        }

        .step-dot {
            transition: all 0.3s ease;
        }
        .step-dot.active {
            background: linear-gradient(135deg, #6e2a18, #8c3620);
            border: 1px solid rgba(220, 177, 140, 0.4);
            animation: pulse-border 2s infinite;
        }

        @keyframes pulse-border {
            0% { box-shadow: 0 0 0 0 rgba(110, 42, 24, 0.6); }
            70% { box-shadow: 0 0 0 10px rgba(110, 42, 24, 0); }
            100% { box-shadow: 0 0 0 0 rgba(110, 42, 24, 0); }
        }

        .fee-card {
            background: linear-gradient(135deg, rgba(110,42,24,0.06), rgba(220,177,140,0.08));
            border: 1px solid rgba(110, 42, 24, 0.18);
            transition: all 0.3s ease;
        }

        .platform-badge {
            font-size: 0.65rem;
            font-weight: 600;
            letter-spacing: 0.05em;
            text-transform: uppercase;
        }

        /* Smooth height transition for fee breakdown */
        .fee-breakdown { transition: all 0.3s ease; }

        /* Loading spinner */
        @keyframes spin { to { transform: rotate(360deg); } }
        .spinner { animation: spin 0.8s linear infinite; }

        .status-timeline-dot {
            width: 12px; height: 12px;
            border-radius: 50%;
            border: 2px solid white;
            box-shadow: 0 0 0 3px;
        }
    </style>
</head>
<body class="min-h-screen font-sans" style="background: radial-gradient(circle at 50% 30%, #45170b 0%, #1d0803 60%, #0d0301 100%);"
    x-data="navCart('uptown_cart_v1')" x-init="initCart()" @keydown.escape.window="cartOpen = false">

    <nav class="fixed top-0 left-0 right-0 z-50 py-4 px-6 bg-brand-950/70 backdrop-blur-md border-b border-white/5">
        <div class="max-w-6xl mx-auto flex items-center justify-between">
            <a href="{{ route('order.index') }}" class="flex items-center gap-3 group">
                <img src="/images/logo_icon.png" alt="Uptown Towing & Shipping LLC Logo" class="w-10 h-10 object-contain rounded-xl bg-white p-0.5 border border-white/20 shadow-sm">
                <span class="text-white font-display font-bold text-xl tracking-tight">Uptown<span class="gradient-text"> Shipping</span></span>
            </a>
            <div class="flex items-center gap-4">
                <a href="{{ route('about') }}" class="text-white/70 hover:text-white text-sm font-medium transition-colors">About Us</a>
                <a href="{{ route('contact') }}" class="text-white/70 hover:text-white text-sm font-medium transition-colors">Contact Us</a>
                <a href="{{ route('order.index') }}" class="text-white/70 hover:text-white text-sm font-medium transition-colors">Order</a>
                <a href="#" onclick="document.getElementById('resend-modal').classList.remove('hidden'); return false;" class="text-white/70 hover:text-white text-sm font-medium transition-colors">Track Order</a>
                <button type="button" @click="syncCart(); cartOpen = true"
                    class="relative inline-flex items-center gap-1.5 text-white/90 hover:text-white text-xs sm:text-sm font-semibold bg-white/10 hover:bg-white/15 border border-white/15 px-3.5 py-1.5 rounded-full transition-colors">
                    <svg class="w-4 h-4 text-brand-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z"/>
                    </svg>
                    <span>Cart</span>
                    <span x-show="cartCount() > 0" x-cloak x-text="cartCount()"
                        class="inline-flex items-center justify-center min-w-[18px] h-[18px] px-1 rounded-full bg-brand-400 text-brand-950 text-[10px] font-extrabold leading-none"></span>
                </button>
            </div>
        </div>
    </nav>

    <!-- Slide-Over Cart Drawer -->
    <div x-show="cartOpen" x-cloak class="fixed inset-0 z-50 flex justify-end" style="background: rgba(13, 3, 1, 0.72); backdrop-filter: blur(4px);"
        @click.self="cartOpen = false">
        <div x-show="cartOpen" x-transition:enter="transition ease-out duration-250" x-transition:enter-start="translate-x-full" x-transition:enter-end="translate-x-0"
            class="bg-[#fffdfa] w-full max-w-md h-full shadow-2xl flex flex-col justify-between border-l border-brand-200 text-gray-900">
            <!-- Drawer Header -->
            <div class="p-5 border-b border-gray-200 flex items-center justify-between bg-brand-50/80">
                <div class="flex items-center gap-2.5">
                    <span class="w-9 h-9 rounded-xl bg-brand-500 text-white flex items-center justify-center text-base shadow-sm">🛒</span>
                    <div>
                        <h3 class="font-display font-bold text-gray-900 text-base">Your Cart</h3>
                        <p class="text-[11px] text-gray-500"
                            x-text="cartCount() > 0 ? (cartCount() + (cartCount() === 1 ? ' item' : ' items') + ' across ' + cartStoreCount() + (cartStoreCount() === 1 ? ' store' : ' stores')) : 'No items added yet'"></p>
                    </div>
                </div>
                <button type="button" @click="cartOpen = false" class="p-2 rounded-full text-gray-400 hover:text-gray-700 hover:bg-gray-100 transition-colors" aria-label="Close Cart">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                    </svg>
                </button>
            </div>

            <!-- Drawer Body -->
            <div class="flex-1 overflow-y-auto p-5 space-y-3">
                <template x-if="cartItems.length === 0">
                    <div class="text-center py-16 space-y-4">
                        <div class="w-16 h-16 rounded-2xl bg-brand-50 border border-brand-200 text-3xl flex items-center justify-center mx-auto">🛍️</div>
                        <div>
                            <p class="font-display font-bold text-gray-900 text-base">Your cart is empty</p>
                            <p class="text-xs text-gray-500 mt-1">Select a store and add products from multiple stores into one order.</p>
                        </div>
                        <button type="button" @click="goToAddMore('{{ route('order.index') }}')"
                            class="btn-primary text-white text-xs font-bold px-6 py-3 rounded-xl inline-flex items-center gap-1.5">
                            <span>Start Ordering</span>
                            <span>→</span>
                        </button>
                    </div>
                </template>

                <template x-for="(item, idx) in cartItems" :key="item.uid || idx">
                    <div class="bg-white border border-gray-200/90 rounded-2xl p-3.5 flex items-start gap-3 shadow-xs">
                        <div class="w-11 h-11 rounded-xl bg-gray-50 border border-gray-200/70 flex items-center justify-center flex-shrink-0 overflow-hidden">
                            <img x-show="item.product_image_url || item.platform_logo_url"
                                :src="item.product_image_url || item.platform_logo_url"
                                :alt="item.product_name || item.platform_name"
                                class="w-full h-full object-contain p-1"
                                x-on:error="$el.style.display='none'">
                            <span x-show="!item.product_image_url && !item.platform_logo_url" class="text-base">📦</span>
                        </div>
                        <div class="flex-1 min-w-0">
                            <div class="flex items-center gap-1.5 mb-1 flex-wrap">
                                <span class="bg-brand-50 text-brand-700 border border-brand-200 px-2 py-0.5 rounded-full text-[10px] font-bold" x-text="item.platform_name || 'Store'"></span>
                                <span class="bg-gray-100 text-gray-600 px-2 py-0.5 rounded-full text-[10px] font-semibold capitalize" x-text="item.size_tier"></span>
                            </div>
                            <p class="font-bold text-gray-900 text-xs truncate" x-text="item.product_name || item.product_url"></p>
                            <p class="text-[11px] text-gray-500 mt-0.5">
                                Qty: <span class="font-semibold text-gray-700" x-text="item.quantity"></span>
                                × $<span x-text="parseFloat(item.estimated_product_price || 0).toFixed(2)"></span>
                            </p>
                        </div>
                        <div class="flex flex-col items-end gap-1.5 flex-shrink-0">
                            <button type="button" @click="removeNavCartItem(idx)" title="Remove item"
                                class="text-gray-400 hover:text-red-600 text-xs font-bold p-1 rounded-lg hover:bg-red-50 transition-colors">✕</button>
                            <span class="font-bold text-brand-700 text-xs" x-show="!item.requires_manual_quote"
                                x-text="'$' + (parseFloat(item.line_total || (item.estimated_product_price * item.quantity)) || 0).toFixed(2)"></span>
                            <span class="font-bold text-amber-700 text-[10px]" x-show="item.requires_manual_quote">Quote</span>
                        </div>
                    </div>
                </template>
            </div>

            <!-- Drawer Footer -->
            <div x-show="cartItems.length > 0" class="p-5 border-t border-gray-200 bg-gray-50 space-y-3">
                <div class="flex items-center justify-between text-sm">
                    <span class="font-semibold text-gray-600">Estimated Total</span>
                    <span x-show="!cartHasManualQuote()" class="font-bold text-brand-700 text-base" x-text="'$' + cartTotal().toFixed(2)"></span>
                    <span x-show="cartHasManualQuote()" class="font-bold text-amber-700 text-xs">Oversized Quote Required</span>
                </div>
                <div class="flex gap-2">
                    <button type="button" @click="goToAddMore('{{ route('order.index') }}')"
                        class="flex-1 py-2.5 px-3 rounded-xl border border-brand-300 bg-white text-brand-700 text-xs font-bold hover:bg-brand-50 transition-colors">
                        + Add More
                    </button>
                    <button type="button" @click="goToCheckout('{{ route('order.index') }}')"
                        class="flex-1 btn-primary text-white py-2.5 px-4 rounded-xl text-xs font-bold">
                        Checkout →
                    </button>
                </div>
                <button type="button" @click="clearNavCart()" class="w-full text-center text-[11px] font-semibold text-red-600 hover:underline pt-1">
                    Clear Cart
                </button>
            </div>
        </div>
    </div>

    <!-- Track Order Modal -->
    <div id="resend-modal" class="hidden fixed inset-0 z-50 flex items-center justify-center p-4" style="background: rgba(0,0,0,0.7);">
        <div class="glass-light rounded-2xl p-8 max-w-md w-full shadow-2xl animate-slide-up">
            <h3 class="text-xl font-display font-bold text-gray-900 mb-2">Track Your Order</h3>
            <p class="text-gray-500 text-sm mb-6">Enter your order number to track your package status.</p>
            <form action="{{ route('order.track-public') }}" method="GET" class="space-y-4">
                <input type="text" name="order_number" required placeholder="Order Number (e.g. PP-1042)"
                    class="input-field w-full px-4 py-3 rounded-xl text-gray-800 text-sm">
                <div class="flex gap-3">
                    <button type="button" onclick="document.getElementById('resend-modal').classList.add('hidden')"
                        class="flex-1 py-3 rounded-xl border border-gray-200 text-gray-600 text-sm font-medium hover:bg-gray-50 transition-colors">
                        Cancel
                    </button>
                    <button type="submit" class="flex-1 btn-primary text-white py-3 rounded-xl text-sm font-semibold">
                        Track Order
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Main Content -->
    <main class="pt-24 pb-16 min-h-screen">
        @if ($errors->any())
            <div class="max-w-2xl mx-auto px-4 mb-6">
                <div class="bg-red-500/10 border border-red-500/20 text-red-200 rounded-2xl p-4 text-sm font-medium">
                    <ul class="list-disc list-inside">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            </div>
        @endif
        @yield('content')
    </main>

    <!-- Footer -->
    <footer class="py-12 px-6 border-t border-white/10 mt-12 bg-black/20">
        <div class="max-w-6xl mx-auto grid grid-cols-1 md:grid-cols-3 gap-8 text-white/60 text-sm">
            <!-- Branding Column -->
            <div class="space-y-3">
                <div class="flex items-center gap-3">
                    <img src="/images/logo_icon.png" alt="Uptown Towing & Shipping LLC Logo" class="w-8 h-8 object-contain rounded-lg bg-white p-0.5 border border-white/10">
                    <span class="text-white font-display font-bold text-lg">Uptown Shipping</span>
                </div>
                <p class="text-white/40 text-xs leading-relaxed">
                    Reliable shipment and forwarding from USA to Ghana all year round. Safe delivery directly to your destination.
                </p>
            </div>
            
            <!-- Contact details from Flyer -->
            <div class="space-y-2">
                <h4 class="text-white font-semibold text-xs uppercase tracking-wider">Contact Us</h4>
                <p class="flex items-center gap-2 text-xs">
                    <span>📞</span> <a href="tel:+15551234567" class="hover:text-white transition-colors">555-123-4567</a>
                </p>
                <p class="flex items-center gap-2 text-xs">
                    <span>✉️</span> <a href="mailto:support@uptownservices.net" class="hover:text-white transition-colors">support@uptownservices.net</a>
                </p>
                <p class="flex items-start gap-2 text-xs">
                    <span>📍</span> <span class="leading-tight">6341 Dawnfield Lane,<br>Henrico VA 23231</span>
                </p>
            </div>

            <!-- Secured & Copyright Column -->
            <div class="space-y-4 md:text-right flex flex-col md:items-end justify-between">
                <div>
                    <h4 class="text-white font-semibold text-xs uppercase tracking-wider mb-2">Secure Payments</h4>
                    <p class="text-xs">Payments processed securely by <span class="text-white font-medium">Stripe</span></p>
                </div>
                <p class="text-white/40 text-xs mt-auto">© {{ date('Y') }} Uptown Towing & Shipping LLC. All rights reserved.</p>
            </div>
        </div>
    </footer>

    <script>
        function navCart(storageKey) {
            return {
                storageKey,
                cartOpen: false,
                cartItems: [],
                initCart() {
                    this.syncCart();
                    window.addEventListener('cart:updated', (e) => {
                        if (e.detail?.source === 'nav') return;
                        this.syncCart();
                    });
                    window.addEventListener('storage', (e) => {
                        if (e.key === this.storageKey) this.syncCart();
                    });
                },
                syncCart() {
                    try {
                        const raw = localStorage.getItem(this.storageKey);
                        const parsed = raw ? JSON.parse(raw) : [];
                        this.cartItems = Array.isArray(parsed) ? parsed : [];
                    } catch {
                        this.cartItems = [];
                    }
                },
                cartCount() {
                    return this.cartItems.reduce((sum, i) => sum + (parseInt(i.quantity) || 1), 0);
                },
                cartStoreCount() {
                    return new Set(this.cartItems.map(i => i.platform_id)).size;
                },
                cartHasManualQuote() {
                    return this.cartItems.some(i => i.requires_manual_quote);
                },
                cartTotal() {
                    if (this.cartHasManualQuote()) return 0;
                    return Math.round(this.cartItems.reduce((sum, i) => {
                        const val = parseFloat(i.line_total);
                        if (!Number.isNaN(val)) return sum + val;
                        return sum + (parseFloat(i.estimated_product_price || 0) * (parseInt(i.quantity) || 1));
                    }, 0) * 100) / 100;
                },
                removeNavCartItem(idx) {
                    this.cartItems.splice(idx, 1);
                    try { localStorage.setItem(this.storageKey, JSON.stringify(this.cartItems)); } catch {}
                    window.dispatchEvent(new CustomEvent('cart:updated', { detail: { source: 'nav' } }));
                },
                clearNavCart() {
                    this.cartItems = [];
                    try { localStorage.removeItem(this.storageKey); } catch {}
                    window.dispatchEvent(new CustomEvent('cart:updated', { detail: { source: 'nav' } }));
                },
                goToCheckout(orderUrl) {
                    this.cartOpen = false;
                    if (window.location.pathname.replace(/\/+$/, '') === '/order') {
                        window.dispatchEvent(new CustomEvent('cart:navigate', { detail: { step: 3 } }));
                    } else {
                        window.location.href = orderUrl + '?checkout=1';
                    }
                },
                goToAddMore(orderUrl) {
                    this.cartOpen = false;
                    if (window.location.pathname.replace(/\/+$/, '') === '/order') {
                        window.dispatchEvent(new CustomEvent('cart:navigate', { detail: { step: 1 } }));
                    } else {
                        window.location.href = orderUrl;
                    }
                }
            };
        }
    </script>
</body>
</html>
