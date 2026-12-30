<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreQuoteRequest;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Services\SubmissionNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\View\View;

class QuoteRequestController extends Controller
{
    public function create(Request $request): View
    {
        $products = Product::query()
            ->active()
            ->ordered()
            ->get(['id', 'name', 'slug']);

        $productSlug = $request->query('product');
        $selectedProductId = is_string($productSlug) && $productSlug !== ''
            ? $products->firstWhere('slug', $productSlug)?->id
            : null;

        return view('pages.request-quote', [
            'products' => $products,
            'selectedProductId' => $selectedProductId,
        ]);
    }

    public function store(
        StoreQuoteRequest $request,
        SubmissionNotifier $notifier,
    ): RedirectResponse {
        $data = $request->safe()->only([
            'name', 'company', 'email', 'phone', 'country', 'product_id', 'quantity', 'unit', 'message',
        ]);
        // V131: validation er pore product deactivate hole
        // findOrFail 404 dito, lead hariye jeto — product
        // charai lead save hobe.
        $product = filled($data['product_id'] ?? null)
            ? Product::query()->active()->find($data['product_id'])
            : null;
        // V137: product_id int canonical — "1"/1/"+1" alada
        // dedupe lock banato, double submit race korto.
        $data['product_id'] = $product ? (int) $product->id : null;

        // V112: double-click / refresh e ek-i quote duibar
        // save hoye Sales list e duplicate buyer dekhato.
        // 10 minute er modhye hubhu same request ele ager tai
        // ache — success-i bolo, notun row/notify na.
        // V122: key te name/company/phone/country o — phone
        // thik kore abar pathale correction hariye jeto.
        // Email case-insensitive, check+create lock e.
        // V123: lock key canonical — email lowercase, phone
        // sudhu digit, quantity "500.00"/"500" ek-i key.
        // Na hole variant double submit alada lock e race korto.
        $phoneKey = function ($value): ?string {
            if (! filled($value)) {
                return null;
            }
            $digits = preg_replace('/\D+/', '',
                \App\Support\ContactGuard::normalize((string) $value));

            $digits = str_starts_with($digits, '00')
                ? substr($digits, 2) : $digits;
            // V127: 017.. ar +88017.. ek-i number — ek key.
            if (preg_match('/^8801[3-9]\d{8}$/', $digits)) {
                return '0'.substr($digits, 3);
            }

            return $digits;
        };
        $quantityKey = function ($value): string {
            $value = ltrim(trim((string) $value), '+');
            if (! str_contains($value, '.')) {
                return ltrim($value, '0') ?: '0';
            }
            [$whole, $fraction] = explode('.', $value, 2);
            $fraction = rtrim($fraction, '0');

            return (ltrim($whole, '0') ?: '0')
                .($fraction !== '' ? '.'.$fraction : '');
        };
        // Field order fixed — na pathano ar faka optional
        // field ek-i key pabe.
        // V130: name/company/country/message er case ba
        // double-space variant double submit duplicate row
        // banato — normKey diye ek-i key.
        $lockData = [
            'name' => \App\Support\TextGuard::normKey($data['name']),
            'company' => \App\Support\TextGuard::normKey($data['company'] ?? null),
            'email' => mb_strtolower(trim((string) $data['email'])),
            'phone' => $phoneKey($data['phone'] ?? null),
            'country' => \App\Support\TextGuard::normKey($data['country']),
            'product_id' => $data['product_id'] ?? null,
            // V138: inactive product er naam snapshot dedupe e
            // chilo na — alada product er lead duplicate bole
            // hariye jeto.
            'product_name' => \App\Support\TextGuard::normKey(
                $product?->name ?? $request->input('product_name')),
            'quantity' => $quantityKey($data['quantity']),
            'unit' => $data['unit'],
            'message' => \App\Support\TextGuard::normKey($data['message'] ?? null),
        ];
        // V129: lock na pele LockTimeoutException e buyer 500
        // peto, lead hariye jeto — lock fail hole lead save-i asol.
        try {
        $created = Cache::lock(
            'quote-request:'.hash('sha256', json_encode($lockData)), 10
        )->block(5, function () use ($data, $product, $request, $phoneKey) {
            // V130: text field normKey diye PHP te milano
            // (case/space variant o duplicate), phone ager
            // motoi digit key diye.
            $duplicate = QuoteRequest::query()
                ->whereRaw('LOWER(email) = ?', [mb_strtolower($data['email'])])
                ->where('quantity', $data['quantity'])
                ->where('unit', $data['unit'])
                ->when(! filled($data['phone'] ?? null),
                    fn ($q) => $q->whereNull('phone'))
                ->when(filled($data['product_id'] ?? null),
                    fn ($q) => $q->where('product_id', $data['product_id']),
                    fn ($q) => $q->whereNull('product_id'))
                ->where('created_at', '>=', now()->subMinutes(10))
                // V123: future created_at row asol lead ke
                // duplicate bole kheye felto.
                ->where('created_at', '<=', now())
                ->get(['name', 'company', 'country', 'message', 'phone', 'product_name'])
                ->contains(fn ($row) =>
                    \App\Support\TextGuard::normKey($row->name)
                        === \App\Support\TextGuard::normKey($data['name'])
                    && \App\Support\TextGuard::normKey($row->company)
                        === \App\Support\TextGuard::normKey($data['company'] ?? null)
                    && \App\Support\TextGuard::normKey($row->country)
                        === \App\Support\TextGuard::normKey($data['country'])
                    && \App\Support\TextGuard::normKey($row->message)
                        === \App\Support\TextGuard::normKey($data['message'] ?? null)
                    && \App\Support\TextGuard::normKey($row->product_name)
                        === \App\Support\TextGuard::normKey(
                            $product?->name ?? $request->input('product_name'))
                    && (! filled($data['phone'] ?? null)
                        || $phoneKey($row->phone) === $phoneKey($data['phone'])));
            if ($duplicate) {
                return false;
            }

            QuoteRequest::query()->create($data + [
                'product_name' => ($product?->name ?? $request->input('product_name')) /* V134 snapshot */,
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent()
                    ? Str::limit($request->userAgent(), 1000, '')
                    : null,
            ]);

            return true;
        });
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException $e) {
            report($e);
            QuoteRequest::query()->create($data + [
                'product_name' => ($product?->name ?? $request->input('product_name')) /* V134 snapshot */,
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent()
                    ? Str::limit($request->userAgent(), 1000, '')
                    : null,
            ]);
            $created = true;
        }

        if ($created) {
            $data['product_name'] = ($product?->name ?? $request->input('product_name')) /* V134 snapshot */;
            unset($data['product_id']);
            // V128: notification email/queue fail hole buyer
            // 500 peto, lead o hariye jeto. Lead save-i asol,
            // notification best-effort.
            try {
                $notifier->notify($notifier->recipient(),
                    'quote request', $data);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return back()->with('status', 'Thank you. Your quote request has been received.');
    }
}
