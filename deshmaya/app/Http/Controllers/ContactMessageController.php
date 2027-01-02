<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreContactMessageRequest;
use App\Models\ContactMessage;
use App\Services\ServerTrackingService;
use App\Services\SubmissionNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ContactMessageController extends Controller
{
    public function create(): View
    {
        return view('pages.contact');
    }

    public function store(
        StoreContactMessageRequest $request,
        SubmissionNotifier $notifier,
    ): RedirectResponse {
        $data = $request->safe()->only(['name', 'company', 'country', 'email', 'phone', 'products', 'message']);
        // V139: Str::limit display width diye kate — combining
        // char (width 0) onek thakle subject 180 char column
        // cross korto, MySQL strict e lead hariye 500 hoto.
        $data['subject'] = filled($data['products'] ?? null)
            ? mb_substr(Str::limit('Products: '.$data['products'], 180, ''), 0, 180)
            : 'Contact inquiry';
        $data['message'] ??= '';

        // V126: dedupe key te sob field — phone/name thik kore
        // abar pathale correction hariye jeto. Lock + future
        // row guard quote form er motoi.
        // V127: phone format/email case variant e duplicate
        // hoto — canonical key quote form er moto.
        // V166: shared PhoneKey — quote/contact/button
        // ek-i canonical hisab (Gulf bare local shoho).
        $phoneKey = fn ($value, $country = null): ?string =>
            \App\Support\PhoneKey::canonical($value, $country);
        // V130: quote form er motoi case/space variant o
        // ek-i lock key (subject products thekei ashe).
        $lockData = [
            'name' => \App\Support\TextGuard::normKey($data['name']),
            'company' => \App\Support\TextGuard::normKey($data['company']),
            'country' => \App\Support\TextGuard::countryKey($data['country']), // V166 alias
            'email' => \App\Support\TextGuard::emailKey((string) $data['email']),
            'phone' => $phoneKey($data['phone'] ?? null, $data['country'] ?? null),
            'products' => \App\Support\TextGuard::normKey($data['products'] ?? null),
            'message' => \App\Support\TextGuard::normKey($data['message']),
        ];
        // V129: quote form er motoi lock fail-open.
        try {
        $created = Cache::lock(
            'contact-message:'.hash('sha256', json_encode($lockData)), 10
        )->block(5, function () use ($data, $request, $phoneKey) {
            // V130: text field normKey diye PHP te milano.
            $duplicate = ContactMessage::query()
                // V159: quote form er motoi padded
                // legacy email/phone duplicate miss.
                ->whereRaw(\App\Support\TextGuard::sqlEmailKey('email').' = ?',
                    [\App\Support\TextGuard::emailKey((string) $data['email'])])
                ->when(! filled($data['phone'] ?? null),
                    fn ($q) => $q->where(fn ($w) => $w
                        ->whereNull('phone')
                        ->orWhereRaw("TRIM(phone) = ''")))
                ->where('created_at', '>=', now()->subMinutes(10))
                ->where('created_at', '<=', now())
                ->get(['name', 'company', 'country', 'products', 'message', 'phone', 'status'])
                // V157: replied message notun resubmit kheye felto.
                ->contains(fn ($row) =>
                    \App\Support\TextGuard::statusKey((string) $row->status) !== 'replied' &&
                    \App\Support\TextGuard::normKey($row->name)
                        === \App\Support\TextGuard::normKey($data['name'])
                    && \App\Support\TextGuard::normKey($row->company)
                        === \App\Support\TextGuard::normKey($data['company'])
                    && \App\Support\TextGuard::countryKey($row->country)
                        === \App\Support\TextGuard::countryKey($data['country'])
                    && \App\Support\TextGuard::normKey($row->products)
                        === \App\Support\TextGuard::normKey($data['products'] ?? null)
                    && \App\Support\TextGuard::normKey($row->message)
                        === \App\Support\TextGuard::normKey($data['message'])
                    && $phoneKey($row->phone, $row->country)
                        === $phoneKey($data['phone'] ?? null, $data['country'] ?? null));
            if ($duplicate) {
                return false;
            }
            ContactMessage::query()->create($data + [
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent()
                    ? Str::limit($request->userAgent(), 1000, '')
                    : null,
            ]);

            return true;
        });
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException $e) {
            report($e);
            ContactMessage::query()->create($data + [
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent()
                    ? Str::limit($request->userAgent(), 1000, '')
                    : null,
            ]);
            $created = true;
        }
        if (! $created) {
            return to_route('contact')->with('status', 'Thank you. Your message has been received.');
        }

        // V128: quote form er motoi — notification fail holeo
        // message save thakbe, buyer thank-you pabe.
        // V201 server-side lead event (default off, fail-open).
        app(ServerTrackingService::class)->contactSubmitted($request, $data);
        try {
            $notifier->notify($notifier->recipient(),
                'contact message', $data);
        } catch (\Throwable $e) {
            report($e);
        }

        return to_route('contact')->with('status', 'Thank you. Your message has been received.');
    }
}
