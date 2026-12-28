<?php

namespace App\Http\Controllers;

use App\Enums\StaffRole;
use App\Models\ContactMessage;
use App\Models\QuoteRequest;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Sales updates a buyer quote status from the Sales dashboard. */
class StaffQuoteController extends Controller
{
    public function updateStatus(Request $request, QuoteRequest $quote): RedirectResponse
    {
        $user = $request->user();
        if (! $user->is_admin
            && $user->role !== StaffRole::SalesManager
            && $user->role !== StaffRole::OperationManager) {
            return back()->with('quote_error', 'Only Sales can update quotes.');
        }

        $validated = $request->validate([
            'status' => ['required', 'in:new,reviewing,quoted,closed'],
        ]);

        $before = $quote->status;
        $quote->update(['status' => $validated['status']]);
        Audit::log('quote.status_updated', $quote,
            before: ['status' => $before],
            after: ['status' => $quote->status], actor: $user);

        return back()->with('quote_status', 'Quote updated: '.ucfirst($quote->status).'.');
    }

    public function updateContactStatus(Request $request, ContactMessage $contact): RedirectResponse
    {
        $user = $request->user();
        if (! $user->is_admin
            && $user->role !== StaffRole::SalesManager
            && $user->role !== StaffRole::OperationManager) {
            return back()->with('quote_error', 'Only Sales can update messages.');
        }

        $validated = $request->validate([
            'status' => ['required', 'in:new,read,replied'],
        ]);

        $before = $contact->status;
        $contact->update([
            'status' => $validated['status'],
            'read_at' => $validated['status'] === ContactMessage::STATUS_NEW
                ? null : ($contact->read_at ?? now()),
        ]);
        Audit::log('contact.status_updated', $contact,
            before: ['status' => $before],
            after: ['status' => $contact->status], actor: $user);

        return back()->with('quote_status', 'Message updated: '.ucfirst($contact->status).'.');
    }
}
