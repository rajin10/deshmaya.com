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
    /** V139: legacy invalid role string e enum cast 500 dito. */
    protected function rawRole($user): ?string
    {
        // V188: legacy casing/space known role-i (User e ek jayga).
        return \App\Models\User::normalizeRoleValue(
            $user?->getAttributes()['role'] ?? null);
    }

    protected function hasRole($user, StaffRole ...$roles): bool
    {
        return in_array($this->rawRole($user),
            array_map(fn (StaffRole $r) => $r->value, $roles), true);
    }

    protected function isSalesOrManager($user): bool
    {
        return (bool) $user && ($user->is_admin
            || $this->hasRole($user, StaffRole::SalesManager,
                StaffRole::OperationManager));
    }

    protected function isManager($user): bool
    {
        return (bool) $user && ($user->is_admin
            || $this->hasRole($user, StaffRole::OperationManager));
    }
    public function updateStatus(Request $request, QuoteRequest $quote): RedirectResponse
    {
        $user = $request->user();
        if (! $this->isSalesOrManager($user)) {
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

            // V140: owner trashed/inactive/role-bodle gele
            // (contact handler V138 er motoi) claim atke
            // thakto — tokhon unclaimed dhoro, notun Sales
            // claim nite parbe, credit o tar kache jabe.
            $owner = $quote->assigned_to
                ? \App\Models\User::withTrashed()
                    ->find($quote->assigned_to) : null;
            $ownerAlive = $owner && ! $owner->trashed()
                && $owner->is_active !== false
                && $this->isSalesOrManager($owner);
            $deadOwner = $quote->assigned_to !== null && ! $ownerAlive;

            // V124: owner/closed check same-status shortcut er
            // age — onner/closed quote e direct POST e same
            // status pathale false success asto (oracle).
            // Owner nijer closed quote e double submit success.
            if ($quote->assigned_to !== null
                && (int) $quote->assigned_to !== (int) $user->id
                && ! $this->isManager($user)
                && $ownerAlive) {
                return back()->with('quote_error',
                    'This quote has another owner. Ask OM to reassign.');
            }
            $isOwner = $quote->assigned_to !== null
                && (int) $quote->assigned_to === (int) $user->id;
            if ($quote->isClosed()
                && ! $this->isManager($user)
                && ! ($isOwner
                    && $validated['status'] === \App\Support\TextGuard::statusKey((string) $quote->status))) {
                return back()->with('quote_error', 'Closed quote is locked; ask OM.');
            }

            // V118: double submit — status already hubohu tai
            // ache, stale/lock error na diye success (audit
            // row o na; kichu bodlabe na).
            // V140: dead-owner quote e same-status touch ei
            // Sales claim nibe (contact V137 er moto), na
            // hole sob Sales er kache khola theke jeto.
            if ($validated['status'] === \App\Support\TextGuard::statusKey((string) $quote->status)) {
                // V142: owner chara reviewing/quoted quote eo
                // prothom Sales claim nibe — dujon ek buyer ke
                // reply/amount overwrite korte parto.
                // V146: OM/admin first touch eo claim —
                // na hole Sales same-status e claim niye
                // ek-i buyer ke duplicate reply dito.
                // V147: closed quote same-status touch e owner
                // bodlabe na (V146 assign lock er twin) — credit
                // je close koreche tar-i thakbe, reopen age.
                // V148: dead-owner quote "new" e thakle/moved
                // hole pool e ferot jabe (owner null), actor
                // claim nibe na — new mane keu dayitto ney ni.
                // Reviewing/quoted claim ager motoi actor er.
                if (! $quote->isClosed() && $deadOwner
                    && $validated['status'] === 'new') {
                    $beforeOwner = $quote->assigned_to;
                    $quote->update(['assigned_to' => null]);
                    Audit::log('quote.status_updated', $quote,
                        before: ['status' => $quote->status,
                            'assigned_to' => $beforeOwner],
                        after: ['status' => $quote->status,
                            'assigned_to' => null],
                        actor: $user);
                } elseif (! $quote->isClosed()
                    && ($deadOwner || ($quote->assigned_to === null
                        && $validated['status'] !== 'new'))) {
                    $beforeOwner = $quote->assigned_to;
                    $quote->update(['assigned_to' => $user->id]);
                    Audit::log('quote.status_updated', $quote,
                        before: ['status' => $quote->status,
                            'assigned_to' => $beforeOwner],
                        after: ['status' => $quote->status,
                            'assigned_to' => $quote->assigned_to],
                        actor: $user);
                }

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
            // V140: dead-owner quote eo prothom Sales touch ei
            // owner bodle actor hobe — credit tar-i.
            // V146: OM/admin close/review korleo owner
            // actor-i (credit + dayitto), ownerless na.
            // V148: dead-owner quote "new" e moved hole pool
            // e ferot (owner null), actor claim na. Alive
            // owner er quote new hole owner jemon ache.
            if ($deadOwner && $validated['status'] === 'new') {
                $changes['assigned_to'] = null;
            } elseif ($deadOwner
                || ($quote->assigned_to === null
                    && $validated['status'] !== 'new')) {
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
        if (! $this->isSalesOrManager($user)) {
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

            // V137: replied-lock + claim check same-status
            // shortcut er age — onner claim kora message e
            // same status pathale false success asto, ar
            // unclaimed read/replied e claim-i hoto na.
            // V101: replied message ek tap e new hoye jeto, read_at
            // o muche jeto — duplicate reply ba keu reply na korar
            // risk. Reopen sudhu OM/admin (closed quote lock er moto).
            if ($contact->isReplied()
                && $validated['status'] !== ContactMessage::STATUS_REPLIED
                && ! $this->isManager($user)) {
                return back()->with('quote_error',
                    'Already replied; ask OM to reopen.');
            }

            // V136: claim — onno Sales handle korle status
            // bodlano jabe na (duplicate reply lock-out).
            $isManager = $this->isManager($user);
            $hasHandler = \Illuminate\Support\Facades\Schema::hasColumn(
                'contact_messages', 'handled_by');
            // V138: handler trashed/inactive/role-bodle gele
            // claim atke thakto — tokhon unclaimed dhoro,
            // notun Sales claim nite parbe.
            $handler = ($hasHandler && $contact->handled_by)
                ? \App\Models\User::withTrashed()
                    ->find($contact->handled_by) : null;
            $handlerAlive = $handler && ! $handler->trashed()
                && $handler->is_active !== false
                && $this->isSalesOrManager($handler);
            if ($hasHandler && ! $isManager
                && $contact->handled_by && $handlerAlive
                && (int) $contact->handled_by !== $user->id) {
                return back()->with('quote_error',
                    // V145: handler naam-i contact hole error e beroto.
                    'Owner: '.(\App\Support\ContactGuard::mask($handler->name) ?: 'another Sales')
                    .' is handling this message. Ask OM if needed.');
            }

            // V118: double submit — status already hubohu tai
            // ache, stale error na diye success (audit na).
            // V137: unclaimed read/replied hole shortcut ei
            // Sales claim nibe (audit shoho), na hole onno
            // Sales o duplicate reply dite parto.
            if ($validated['status'] === \App\Support\TextGuard::statusKey((string) $contact->status)) {
                // V146: OM/admin same-status touch eo claim.
                // V147: replied same-status touch e handler
                // bodlabe na — ke reply diyeche seta mittha
                // hoye jeto. Sudhu read claim.
                // V149: status already new kintu handler ache
                // (legacy/dead) — reopen POST success bolleo
                // claim theke jeto, onno Sales locked thakto.
                if ($hasHandler && $contact->handled_by
                    && $validated['status'] === ContactMessage::STATUS_NEW) {
                    $beforeHandler = $contact->handled_by;
                    $contact->update([
                        'handled_by' => null, 'read_at' => null,
                    ]);
                    Audit::log('contact.status_updated', $contact,
                        before: ['status' => $contact->status,
                            'handled_by' => $beforeHandler],
                        after: ['status' => $contact->status,
                            'handled_by' => null],
                        actor: $user);
                } elseif ($hasHandler
                    && (! $contact->handled_by || ! $handlerAlive)
                    && $validated['status'] === ContactMessage::STATUS_READ) {
                    $beforeHandler = $contact->handled_by;
                    $contact->update([
                        'handled_by' => $user->id,
                        'read_at' => $contact->read_at ?? now(),
                    ]);
                    Audit::log('contact.status_updated', $contact,
                        before: ['status' => $contact->status,
                            'handled_by' => $beforeHandler],
                        after: ['status' => $contact->status,
                            'handled_by' => $contact->handled_by],
                        actor: $user);
                }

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

            $before = $contact->status;
            $beforeHandler = $hasHandler ? $contact->handled_by : null;
            $changes = [
                'status' => $validated['status'],
                'read_at' => $validated['status'] === ContactMessage::STATUS_NEW
                    ? null : ($contact->read_at ?? now()),
            ];
            if ($hasHandler) {
                // Prothom Read/Replied e Sales claim; OM reopen
                // (new) korle claim muche jabe.
                $changes['handled_by'] = $validated['status'] === ContactMessage::STATUS_NEW
                    ? null
                    : (($contact->handled_by && $handlerAlive)
                        ? $contact->handled_by
                        // V146: manager first touch eo handler
                        // actor-i, null na.
                        : $user->id);
            }
            $contact->update($changes);
            // V137: claim kar, audit thekeo bojha jabe.
            Audit::log('contact.status_updated', $contact,
                before: ['status' => $before, 'handled_by' => $beforeHandler],
                after: ['status' => $contact->status,
                    'handled_by' => $hasHandler ? $contact->handled_by : null],
                actor: $user);

            return back()->with('quote_status', 'Message updated: '.ucfirst($contact->status).'.');
        });
    }
}
