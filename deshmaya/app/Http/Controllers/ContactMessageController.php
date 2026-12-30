<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreContactMessageRequest;
use App\Models\ContactMessage;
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
        $phoneKey = function ($value): ?string {
            if (! filled($value)) {
                return null;
            }
            $digits = preg_replace('/\D+/', '',
                \App\Support\ContactGuard::normalize((string) $value));
            $digits = str_starts_with($digits, '00')
                ? substr($digits, 2) : $digits;
            if (preg_match('/^8801[3-9]\d{8}$/', $digits)) {
                return '0'.substr($digits, 3);
            }

            return $digits;
        };
        // V130: quote form er motoi case/space variant o
        // ek-i lock key (subject products thekei ashe).
        $lockData = [
            'name' => \App\Support\TextGuard::normKey($data['name']),
            'company' => \App\Support\TextGuard::normKey($data['company']),
            'country' => \App\Support\TextGuard::normKey($data['country']),
            'email' => mb_strtolower(trim((string) $data['email'])),
            'phone' => $phoneKey($data['phone'] ?? null),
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
                ->whereRaw('LOWER(email) = ?', [mb_strtolower($data['email'])])
                ->when(! filled($data['phone'] ?? null),
                    fn ($q) => $q->whereNull('phone'))
                ->where('created_at', '>=', now()->subMinutes(10))
                ->where('created_at', '<=', now())
                ->get(['name', 'company', 'country', 'products', 'message', 'phone'])
                ->contains(fn ($row) =>
                    \App\Support\TextGuard::normKey($row->name)
                        === \App\Support\TextGuard::normKey($data['name'])
                    && \App\Support\TextGuard::normKey($row->company)
                        === \App\Support\TextGuard::normKey($data['company'])
                    && \App\Support\TextGuard::normKey($row->country)
                        === \App\Support\TextGuard::normKey($data['country'])
                    && \App\Support\TextGuard::normKey($row->products)
                        === \App\Support\TextGuard::normKey($data['products'] ?? null)
                    && \App\Support\TextGuard::normKey($row->message)
                        === \App\Support\TextGuard::normKey($data['message'])
                    && (! filled($data['phone'] ?? null)
                        || $phoneKey($row->phone) === $phoneKey($data['phone'])));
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
        try {
            $notifier->notify($notifier->recipient(),
                'contact message', $data);
        } catch (\Throwable $e) {
            report($e);
        }

        return to_route('contact')->with('status', 'Thank you. Your message has been received.');
    }
}
