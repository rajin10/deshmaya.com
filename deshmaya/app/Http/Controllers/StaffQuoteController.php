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

        // V94: closed quote Sales abar khulte parbe na, OM/admin parbe.
        if ($quote->status === QuoteRequest::STATUS_CLOSED
            && ! $user->is_admin
            && $user->role !== StaffRole::OperationManager) {
            return back()->with('quote_error', 'Closed quote is locked; ask OM.');
        }

        // V100: onner owned quote status bodlano jabe na
        // (target gaming); owner na thakle claim/status khola.
        if ($quote->assigned_to !== null
            && (int) $quote->assigned_to !== (int) $user->id
            && ! $user->is_admin
            && $user->role !== StaffRole::OperationManager) {
            return back()->with('quote_error',
                'This quote has another owner. Ask OM to reassign.');
        }

        $validated = $request->validate([
            'status' => ['required', 'in:new,reviewing,quoted,closed'],
            'expected_updated_at' => ['nullable', 'string', 'max:30'],
        ]);

        // V102: stale page theke status save korle onner
        // notun change chupchap muche jeto. Field na pathale
        // purono form/test ager motoi cholbe.
        if (! empty($validated['expected_updated_at'])
            && $validated['expected_updated_at']
                !== $quote->updated_at?->toDateTimeString()) {
            $message = 'This quote changed. Refresh the page, then save again.';

            return back()->withInput()
                ->with('quote_error', $message)
                ->with('sales_error', $message);
        }

        $before = $quote->status;
        // V100: closed_at real close time; reopen hole clear.
        $changes = ['status' => $validated['status']];
        if (\Illuminate\Support\Facades\Schema::hasColumn('quote_requests', 'closed_at')) {
            $changes['closed_at'] = $validated['status'] === QuoteRequest::STATUS_CLOSED
                ? ($quote->status === QuoteRequest::STATUS_CLOSED
                    ? $quote->closed_at : now())
                : null;
        }
        $quote->update($changes);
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

        // V101: replied message ek tap e new hoye jeto, read_at
        // o muche jeto — duplicate reply ba keu reply na korar
        // risk. Reopen sudhu OM/admin (closed quote lock er moto).
        if ($contact->status === ContactMessage::STATUS_REPLIED
            && $validated['status'] !== ContactMessage::STATUS_REPLIED
            && ! $user->is_admin
            && $user->role !== StaffRole::OperationManager) {
            return back()->with('quote_error',
                'Already replied; ask OM to reopen.');
        }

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
