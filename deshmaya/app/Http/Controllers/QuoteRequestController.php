<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreQuoteRequest;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Services\ServerTrackingService;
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

        // V162: inactive product shoho onno field e validation
        // error hole prepareForValidation product_id null kore
        // dey — form e product hariye jeto, thik kore pathale
        // snapshot charai lead banto. Old dedupe id theke
        // server-side product ene selected option hishebe
        // dekhano; resubmit e snapshot path-i cholbe.
        $oldProductId = old('dedupe_product_id');
        $inactiveProduct = null;
        if (is_int($oldProductId)
            || (is_string($oldProductId)
                && preg_match('/^\d+$/', $oldProductId) === 1)) {
            $candidate = Product::withTrashed()
                ->find((int) $oldProductId);
            if ($candidate
                && ($candidate->trashed() || ! $candidate->is_active)) {
                $inactiveProduct = $candidate;
            }
        }
        // V166: bookmark/share kora ?product=<slug> link er
        // product ekhon inactive hole form faka dekhato,
        // buyer submit korle lead e product-i thakto na.
        // Slug diye inactive/trashed product selected option
        // hishebe dekhano; submit e snapshot path cholbe.
        if (! $inactiveProduct && ! $selectedProductId
            && is_string($productSlug) && $productSlug !== '') {
            $candidate = Product::withTrashed()
                ->where('slug', $productSlug)->first();
            if ($candidate
                && ($candidate->trashed() || ! $candidate->is_active)) {
                $inactiveProduct = $candidate;
            }
        }

        return view('pages.request-quote', [
            'products' => $products,
            'selectedProductId' => $selectedProductId,
            'inactiveProduct' => $inactiveProduct,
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
        // V166: shared PhoneKey — quote/contact/button
        // ek-i canonical hisab (Gulf bare local shoho).
        $phoneKey = fn ($value, $country = null): ?string =>
            \App\Support\PhoneKey::canonical($value, $country);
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
            'email' => \App\Support\TextGuard::emailKey((string) $data['email']),
            'phone' => $phoneKey($data['phone'] ?? null, $data['country'] ?? null),
            'country' => \App\Support\TextGuard::countryKey($data['country']), // V166 alias
            // V153: lock key te asol product id — deactivate
            // er poreo ek-i key.
            'product_id' => $request->input('dedupe_product_id')
                ?? $data['product_id'] ?? null,
            // V138: inactive product er naam snapshot dedupe e
            // chilo na — alada product er lead duplicate bole
            // hariye jeto.
            // V156: id thakle naam key te na — product rename
            // hole resubmit alada lock e duplicate lead banto.
            'product_name' => filled($request->input('dedupe_product_id'))
                ? ''
                : \App\Support\TextGuard::normKey(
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
                // V207: legacy email seshe ';' thakleo ek-i
                // buyer (sqlEmailKey), duplicate lead na.
                // V159: legacy padded email/unit exact
                // match e porto na, whitespace phone o
                // whereNull e na — duplicate lead +
                // duplicate notification hoto.
                ->whereRaw(\App\Support\TextGuard::sqlEmailKey('email').' = ?',
                    [\App\Support\TextGuard::emailKey((string) $data['email'])])
                ->where('quantity', $data['quantity'])
                // V208: legacy unit 'kg;' sqlNormKey diye
                // milto na — statusKey punctuation fold kore.
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('unit').' = ?',
                    [\App\Support\TextGuard::statusKey((string) $data['unit'])])
                ->when(! filled($data['phone'] ?? null),
                    fn ($q) => $q->where(fn ($w) => $w
                        ->whereNull('phone')
                        ->orWhereRaw("TRIM(phone) = ''")))
                // V153: ager row te product_id thakte pare,
                // notun submit e snapshot — duitai milbe, kintu
                // alada same-name product merge hobe na (id alada).
                // V154: product ekhon active hole null-id
                // snapshot row onno same-name product er hote
                // pare — sudhu hubohu id millei duplicate,
                // na hole asol lead hariye jeto. Inactive/
                // snapshot submit e V153 motoi null o milbe.
                ->when(filled($request->input('dedupe_product_id')),
                    fn ($q) => $q->where(fn ($w) => $w
                        ->where('product_id',
                            $request->input('dedupe_product_id'))
                        ->when(! $product,
                            fn ($w) => $w->orWhereNull('product_id'))),
                    fn ($q) => $q->whereNull('product_id'))
                ->where('created_at', '>=', now()->subMinutes(10))
                // V123: future created_at row asol lead ke
                // duplicate bole kheye felto.
                ->where('created_at', '<=', now())
                ->get(['name', 'company', 'country', 'message', 'phone', 'product_name', 'product_id', 'status'])
                // V157: closed lead duplicate hishebe notun
                // resubmit kheye felto — lead hariye jeto.
                ->contains(fn ($row) =>
                    \App\Support\TextGuard::statusKey((string) $row->status) !== 'closed' &&
                    \App\Support\TextGuard::normKey($row->name)
                        === \App\Support\TextGuard::normKey($data['name'])
                    && \App\Support\TextGuard::normKey($row->company)
                        === \App\Support\TextGuard::normKey($data['company'] ?? null)
                    && \App\Support\TextGuard::countryKey($row->country)
                        === \App\Support\TextGuard::countryKey($data['country'])
                    && \App\Support\TextGuard::normKey($row->message)
                        === \App\Support\TextGuard::normKey($data['message'] ?? null)
                    // V156: id mile gele naam snapshot purono
                    // (rename) holeo ek-i product — naam
                    // compare sudhu null-id snapshot row te.
                    && (($row->product_id !== null
                            && (int) $row->product_id
                                === (int) $request->input('dedupe_product_id'))
                        || \App\Support\TextGuard::normKey($row->product_name)
                            === \App\Support\TextGuard::normKey(
                                $product?->name ?? $request->input('product_name')))
                    // V159: symmetric — faka notun phone
                    // purono phone-wala row kheye felbe na,
                    // whitespace phone faka hishebei milbe.
                    && $phoneKey($row->phone, $row->country)
                        === $phoneKey($data['phone'] ?? null, $data['country'] ?? null));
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
            // V201 server-side lead event (default off, fail-open).
            app(ServerTrackingService::class)->quoteSubmitted($request, $data);
            try {
                $notifier->notify($notifier->recipient(),
                    'quote request', $data);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        // V157: product deactivate hoye gele back() 404 page e
        // nito, thank-you dekha jeto na — quote page e pathao.
        if (! $product && filled($request->input('dedupe_product_id'))) {
            return to_route('request-quote')
                ->with('status', 'Thank you. Your quote request has been received.');
        }

        return back()->with('status', 'Thank you. Your quote request has been received.');
    }
}
