<?php

namespace App\Http\Controllers;

use App\Enums\StaffRole;
use App\Models\ContactMessage;
use App\Models\QuoteRequest;
use App\Support\Audit;
use App\Support\StaleStamp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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

        // V116: re-check owner/closed/stale on the locked row —
        // two Sales claiming/editing at once raced past checks
        // made on the unlocked copy.
        return DB::transaction(function () use ($request, $quote, $user) {
            $quote = QuoteRequest::query()->whereKey($quote->id)
                ->lockForUpdate()->firstOrFail();

            $validated = $request->validate([
                'status' => ['required', 'in:new,reviewing,quoted,closed'],
                'expected_updated_at' => ['nullable', 'string', 'max:60'],
            ]);

            // V124: future created_at quote list e nai, kintu
            // direct POST e claim/close kora jeto — age badha.
            if ($quote->created_at && $quote->created_at->gt(now())) {
                return back()->with('quote_error',
                    'This quote is not available yet.');
            }

            // V124: owner/closed check same-status shortcut er
            // age — onner/closed quote e direct POST e same
            // status pathale false success asto (oracle).
            // Owner nijer closed quote e double submit success.
            if ($quote->assigned_to !== null
                && (int) $quote->assigned_to !== (int) $user->id
                && ! $user->is_admin
                && $user->role !== StaffRole::OperationManager) {
                return back()->with('quote_error',
                    'This quote has another owner. Ask OM to reassign.');
            }
            $isOwner = $quote->assigned_to !== null
                && (int) $quote->assigned_to === (int) $user->id;
            if ($quote->isClosed()
                && ! $user->is_admin
                && $user->role !== StaffRole::OperationManager
                && ! ($isOwner
                    && $validated['status'] === strtolower(trim((string) $quote->status)))) {
                return back()->with('quote_error', 'Closed quote is locked; ask OM.');
            }

            // V118: double submit — status already hubohu tai
            // ache, stale/lock error na diye success (audit
            // row o na; kichu bodlabe na).
            if ($validated['status'] === strtolower(trim((string) $quote->status))) {
                return back()->with('quote_status',
                    'Quote updated: '.ucfirst($validated['status']).'.');
            }

            // V102: stale page theke status save korle onner
            // notun change chupchap muche jeto. Field na pathale
            // purono form/test ager motoi cholbe.
            // V120: stamp e field hash o — same-second change o stale.
            if (StaleStamp::isStale($validated['expected_updated_at'] ?? null,
                $quote, StaleStamp::QUOTE)) {
                $message = 'This quote changed. Refresh the page, then save again.';

                return back()->withInput()
                    ->with('quote_error', $message)
                    ->with('sales_error', $message);
            }

            $before = $quote->status;
            $beforeOwner = $quote->assigned_to;
            // V100: closed_at real close time; reopen hole clear.
            $changes = ['status' => $validated['status']];
            // V106: owner chara quote Sales close korle keu ar khulte
            // parto na (closed lock) ar closer target credit o peto
            // na. Close kora Sales-i owner hobe — credit + dayitto.
            if ($validated['status'] === QuoteRequest::STATUS_CLOSED
                && $quote->assigned_to === null
                && $user->role === StaffRole::SalesManager) {
                $changes['assigned_to'] = $user->id;
            }
            if (\Illuminate\Support\Facades\Schema::hasColumn('quote_requests', 'closed_at')) {
                $changes['closed_at'] = $validated['status'] === QuoteRequest::STATUS_CLOSED
                    ? ($quote->isClosed() ? $quote->closed_at : now())
                    : null;
            }
            $quote->update($changes);
            // V122: close e auto-owner audit e chilo na —
            // credit kar, audit theke bojha jeto na.
            Audit::log('quote.status_updated', $quote,
                before: ['status' => $before, 'assigned_to' => $beforeOwner],
                after: ['status' => $quote->status, 'assigned_to' => $quote->assigned_to],
                actor: $user);

            return back()->with('quote_status', 'Quote updated: '.ucfirst($quote->status).'.');
        });
    }

    public function updateContactStatus(Request $request, ContactMessage $contact): RedirectResponse
    {
        $user = $request->user();
        if (! $user->is_admin
            && $user->role !== StaffRole::SalesManager
            && $user->role !== StaffRole::OperationManager) {
            return back()->with('quote_error', 'Only Sales can update messages.');
        }

        // V116: same locked-row re-check as quote status.
        return DB::transaction(function () use ($request, $contact, $user) {
            $contact = ContactMessage::query()->whereKey($contact->id)
                ->lockForUpdate()->firstOrFail();

            $validated = $request->validate([
                'status' => ['required', 'in:new,read,replied'],
                'expected_updated_at' => ['nullable', 'string', 'max:60'],
            ]);

            // V124: future created_at message list e nai,
            // direct POST eo replied kora jabe na.
            if ($contact->created_at && $contact->created_at->gt(now())) {
                return back()->with('quote_error',
                    'This message is not available yet.');
            }

            // V118: double submit — status already hubohu tai
            // ache, stale error na diye success (audit na).
            if ($validated['status'] === strtolower(trim((string) $contact->status))) {
                return back()->with('quote_status',
                    'Message updated: '.ucfirst($validated['status']).'.');
            }

            // V110: quote er moto stale guard — purono tab theke
            // replied message read/new hoye jeto, read_at muche jeto.
            if (StaleStamp::isStale($validated['expected_updated_at'] ?? null,
                $contact, StaleStamp::CONTACT)) {
                return back()->with('quote_error',
                    'This message changed. Refresh the page, then save again.');
            }

            // V101: replied message ek tap e new hoye jeto, read_at
            // o muche jeto — duplicate reply ba keu reply na korar
            // risk. Reopen sudhu OM/admin (closed quote lock er moto).
            if ($contact->isReplied()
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
        });
    }
}
