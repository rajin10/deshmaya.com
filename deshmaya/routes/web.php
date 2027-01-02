<?php

use App\Http\Controllers\BlogController;
use App\Http\Controllers\BlogSubmissionController;
use App\Http\Controllers\BlogSubmissionCoverController;
use App\Http\Controllers\ContactMessageController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\NotificationStateController;
use App\Http\Controllers\PresenceController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ExportOpsController;
use App\Http\Controllers\ConversationController;
use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\MoneyController;
use App\Http\Controllers\ReportExportController;
use App\Http\Controllers\DailyUpdateController;
use App\Http\Controllers\QualityReviewController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\SalesToolsController;
use App\Http\Controllers\BdMarketController;
use App\Http\Controllers\StaffQuoteController;
use App\Http\Controllers\SyncLoginController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\QuoteRequestController;
use App\Http\Controllers\SeoController;
use App\Http\Middleware\DiscardHoneypotSubmission;
use App\Http\Middleware\EnsureActiveAccount;
use Illuminate\Support\Facades\Route;

// Single Desh Maya login: every staff/admin user signs in here and is
// redirected to their own dashboard by role. Old panel login URLs
// redirect here too (SyncRedirectLogin).
Route::get('/sync', [SyncLoginController::class, 'create'])->name('sync.login');
Route::post('/sync', [SyncLoginController::class, 'store'])
    ->middleware('throttle:10,1')->name('sync.login.store');

Route::get('/robots.txt', [SeoController::class, 'robots'])->name('robots');
Route::get('/sitemap.xml', [SeoController::class, 'sitemap'])->name('sitemap');

Route::get('/', HomeController::class)->name('home');
Route::view('/about-us', 'pages.about')->name('about');
Route::redirect('/about', '/about-us', 301);
Route::get('/products', [ProductController::class, 'index'])->name('products.index');
Route::get('/products/category/{slug}', [ProductController::class, 'category'])->name('products.category');
Route::get('/products/{slug}', [ProductController::class, 'show'])->name('products.show');
Route::view('/certifications', 'pages.certifications')->name('certifications');
Route::view('/privacy', 'pages.privacy')->name('privacy');
Route::view('/terms', 'pages.terms')->name('terms');
// Journal lives at /journal; old /certification URLs 301-redirect
// (it collided with the real /certifications licences page).
Route::get('/journal', [BlogController::class, 'index'])->name('journal');
Route::get('/journal/submit', [BlogSubmissionController::class, 'create'])->name('blog.submit');
Route::post('/journal/submit', [BlogSubmissionController::class, 'store'])
    ->middleware(['throttle:forms', DiscardHoneypotSubmission::class])
    ->name('blog.submit.store');
Route::redirect('/certification', '/journal', 301);
// GET only: an ANY redirect here would shadow the POST below.
Route::get('/certification/submit', fn () => redirect('/journal/submit', 301));
Route::post('/certification/submit', [BlogSubmissionController::class, 'store'])
    ->middleware(['throttle:forms', DiscardHoneypotSubmission::class]);
Route::get('/admin/blog-submission-covers/{submission}', [BlogSubmissionCoverController::class, 'show'])
    ->name('admin.blog-submissions.cover');
Route::post('/journal/{slug}/like', [BlogController::class, 'toggleLike'])
    ->middleware('throttle:30,1')
    ->name('blog.like');
Route::post('/journal/{slug}/share', [BlogController::class, 'recordShare'])
    ->middleware('throttle:30,1')
    ->name('blog.share');
Route::post('/certification/{slug}/like', [BlogController::class, 'toggleLike'])
    ->middleware('throttle:30,1');
Route::post('/certification/{slug}/share', [BlogController::class, 'recordShare'])
    ->middleware('throttle:30,1');
Route::get('/journal/{slug}', [BlogController::class, 'show'])->name('blog.show');
Route::get('/certification/{slug}', fn (string $slug) => redirect('/journal/'.$slug, 301));
Route::view('/how-we-export', 'pages.how-we-export')->name('how-we-export');
Route::view('/export-markets', 'pages.export-markets')->name('export-markets');
Route::view('/quality-packaging', 'pages.quality-packaging')->name('quality-packaging');
Route::view('/sustainability', 'pages.sustainability')->name('sustainability');
Route::get('/contact-us', [ContactMessageController::class, 'create'])->name('contact');
Route::redirect('/contact', '/contact-us', 301);
Route::post('/contact-us', [ContactMessageController::class, 'store'])
    ->middleware(['throttle:forms', DiscardHoneypotSubmission::class])
    ->name('contact.submit');
Route::get('/request-a-quote', [QuoteRequestController::class, 'create'])->name('request-quote');
Route::post('/request-a-quote', [QuoteRequestController::class, 'store'])
    ->middleware(['throttle:forms', DiscardHoneypotSubmission::class])
    ->name('request-quote.submit');

// Dashboard presence heartbeat (Step 3): authenticated staff only.
// Passive active-now signal every 5 minutes; presence != attendance.
// V95: deactivated account purono session diyeo dashboard
// write/export parbe na (3 dashboard ei).
// V134: auth.session — password bodlale purono session
// direct POST/CSV route eo bondho hobe, sudhu panel e na.
Route::middleware(['auth', 'auth.session', EnsureActiveAccount::class])->group(function () {
    // Own personal information + password (any staff role, own record).
    Route::post('/profile/update', [ProfileController::class, 'update'])
        ->middleware('throttle:20,1')->name('profile.update');
    Route::post('/profile/password', [ProfileController::class, 'password'])
        ->middleware('throttle:10,1')->name('profile.password');

    // Export operation system (Quality & Export / OM only, controller guard).
    Route::post('/export/shipments', [ExportOpsController::class, 'storeShipment'])
        ->middleware('throttle:20,1')->name('export.shipments.store');
    Route::post('/export/shipments/{shipment}/update', [ExportOpsController::class, 'updateShipment'])
        ->middleware('throttle:30,1')->name('export.shipments.update')
        // V137: stale tab e shipment delete hole raw 404 asto.
        ->missing(fn () => redirect()->back(302, [], '/quality-export/quality-export-ops')
            ->with('quality_error', 'That shipment was already deleted. Refresh the page.'));
    Route::post('/export/shipments/{shipment}/check', [ExportOpsController::class, 'toggleCheck'])
        ->middleware('throttle:60,1')->name('export.shipments.check')
        ->missing(fn () => redirect()->back(302, [], '/quality-export/quality-export-ops')
            ->with('quality_error', 'That shipment was already deleted. Refresh the page.'));
    Route::post('/export/quality-checks', [ExportOpsController::class, 'storeQualityCheck'])
        ->middleware('throttle:30,1')->name('export.quality-checks.store');

    Route::post('/presence/heartbeat', [PresenceController::class, 'heartbeat'])
        ->middleware('throttle:30,1')
        ->name('presence.heartbeat');
    Route::post('/presence/status', [PresenceController::class, 'status'])
        ->middleware('throttle:10,1')
        ->name('presence.status');

    // Notification read/working state on server (all devices).
    Route::post('/notifications/state', [NotificationStateController::class, 'store'])
        ->middleware('throttle:60,1')->name('notifications.state');

    // Dashboard attendance (Step 4): check-in/out + breaks, instant
    // presence touch in the service layer. Attendance != presence.
    Route::post('/attendance/check-in', [AttendanceController::class, 'checkIn'])
        ->middleware('throttle:20,1')->name('attendance.check-in');
    Route::post('/attendance/check-out', [AttendanceController::class, 'checkOut'])
        ->middleware('throttle:20,1')->name('attendance.check-out');
    Route::post('/attendance/break/start', [AttendanceController::class, 'startBreak'])
        ->middleware('throttle:20,1')->name('attendance.break.start');
    Route::post('/attendance/break/end', [AttendanceController::class, 'endBreak'])
        ->middleware('throttle:20,1')->name('attendance.break.end');
    Route::post('/attendance/correct', [AttendanceController::class, 'correct'])
        ->middleware('throttle:20,1')->name('attendance.correct');

    // Dashboard tasks (Step 5): intake assign with source assets,
    // status transitions with proof/blocked rules in TaskService.
    Route::post('/intake', [TaskController::class, 'storeIntake'])
        ->middleware('throttle:20,1')->name('intake.store');
    Route::post('/intake/{item}/assign', [TaskController::class, 'assignIntake'])
        ->middleware('throttle:20,1')->name('intake.assign');
    Route::post('/tasks', [TaskController::class, 'store'])
        ->middleware('throttle:20,1')->name('tasks.store');
    Route::post('/tasks/{task}/transition', [TaskController::class, 'transition'])
        ->middleware('throttle:30,1')->name('tasks.transition');
    Route::post('/checklist/{item}/toggle', [TaskController::class, 'toggleChecklist'])
        ->middleware('throttle:60,1')->name('checklist.toggle');
    Route::post('/tasks/{task}/reassign', [TaskController::class, 'reassign'])
        ->middleware('throttle:20,1')->name('tasks.reassign');

    // Dashboard conversation (Step 6): task threads, 1:1, team,
    // broadcast. Access rules live in ConversationService.
    Route::post('/conversations/{conversation}/messages', [ConversationController::class, 'storeMessage'])
        ->middleware('throttle:60,1')->name('conversations.messages.store');
    Route::post('/conversations/direct', [ConversationController::class, 'direct'])
        ->middleware('throttle:20,1')->name('conversations.direct');
    Route::post('/conversations/broadcast', [ConversationController::class, 'broadcast'])
        ->middleware('throttle:10,1')->name('conversations.broadcast');
    Route::post('/messages/{message}/pin', [ConversationController::class, 'pin'])
        ->middleware('throttle:30,1')->name('messages.pin');
    // V118: private attachment, access check controller e.
    Route::get('/messages/attachments/{attachment}', [ConversationController::class, 'attachment'])
        ->middleware('throttle:120,1')->name('messages.attachment');
    Route::post('/messages/{message}/convert-to-task', [ConversationController::class, 'convertToTask'])
        ->middleware('throttle:20,1')->name('messages.convert-to-task');

    // Dashboard daily updates + quality + approvals (Step 7).
    // OM-only decisions are enforced in controllers/services.
    Route::post('/daily-updates', [DailyUpdateController::class, 'store'])
        ->middleware('throttle:20,1')->name('daily-updates.store');
    Route::post('/daily-updates/{dailyUpdate}/review', [DailyUpdateController::class, 'review'])
        ->middleware('throttle:30,1')->name('daily-updates.review');
    Route::post('/tasks/{task}/qa-review', [QualityReviewController::class, 'store'])
        ->middleware('throttle:30,1')->name('tasks.qa-review')
        // V137: stale tab e task delete hole raw 404 asto.
        ->missing(fn () => redirect()->back(302, [], '/operations/quality-review')
            ->with('quality_error', 'That task was already deleted. Refresh the page.'));
    Route::post('/approvals', [ApprovalController::class, 'store'])
        ->middleware('throttle:20,1')->name('approvals.store');
    Route::post('/approvals/{approval}/decide', [ApprovalController::class, 'decide'])
        ->middleware('throttle:30,1')->name('approvals.decide');
    Route::post('/leave-requests', [ApprovalController::class, 'storeLeave'])
        ->middleware('throttle:20,1')->name('leave-requests.store');
    Route::post('/leave-requests/{leaveRequest}/decide', [ApprovalController::class, 'decideLeave'])
        ->middleware('throttle:30,1')->name('leave-requests.decide');
    Route::post('/overtime-requests', [ApprovalController::class, 'storeOvertime'])
        ->middleware('throttle:20,1')->name('overtime-requests.store');
    Route::post('/overtime-requests/{overtimeRequest}/decide', [ApprovalController::class, 'decideOvertime'])
        ->middleware('throttle:30,1')->name('overtime-requests.decide');

    // Money (Step 8): salary/payroll + payments, OM 100% control.
    Route::post('/salary/structures', [MoneyController::class, 'saveStructure'])
        ->middleware('throttle:20,1')->name('salary.structures.store');
    Route::post('/payroll/generate', [MoneyController::class, 'generatePayroll'])
        ->middleware('throttle:10,1')->name('payroll.generate');
    Route::post('/payroll/{run}/approve', [MoneyController::class, 'approvePayroll'])
        ->middleware('throttle:10,1')->name('payroll.approve');
    Route::post('/payroll/{run}/release', [MoneyController::class, 'releasePayroll'])
        ->middleware('throttle:10,1')->name('payroll.release');
    Route::post('/payslips/{payslip}/adjust', [MoneyController::class, 'adjustPayslip'])
        ->middleware('throttle:20,1')->name('payslips.adjust');
    Route::post('/payslips/{payslip}/hold', [MoneyController::class, 'holdPayslip'])
        ->middleware('throttle:20,1')->name('payslips.hold');
    Route::post('/salary/advances', [MoneyController::class, 'storeAdvance'])
        ->middleware('throttle:20,1')->name('salary.advances.store');
    Route::post('/salary/advances/{advance}/transition', [MoneyController::class, 'transitionAdvance'])
        ->middleware('throttle:20,1')->name('salary.advances.transition');
    Route::post('/payments', [MoneyController::class, 'storePayment'])
        ->middleware('throttle:20,1')->name('payments.store');
    Route::post('/payments/{payment}/transition', [MoneyController::class, 'transitionPayment'])
        ->middleware('throttle:20,1')->name('payments.transition');

    // Reports + export/import + control pages (Step 9). OM rules in
    // controller/service; exports audit-logged, imports dry-run first.
    Route::get('/exports/{type}', [ReportExportController::class, 'export'])
        ->middleware('throttle:20,1')->name('exports.download');
    Route::get('/imports/{type}/template', [ReportExportController::class, 'template'])
        ->middleware('throttle:20,1')->name('imports.template');
    Route::post('/imports/{type}', [ReportExportController::class, 'import'])
        ->middleware('throttle:10,1')->name('imports.store');
    Route::post('/employees', [ReportExportController::class, 'storeEmployee'])
        ->middleware('throttle:10,1')->name('employees.store');
    Route::post('/employees/{user}/update', [ReportExportController::class, 'updateEmployee'])
        ->middleware('throttle:20,1')->name('employees.update');
    Route::post('/employees/{user}/delete', [ReportExportController::class, 'deleteEmployee'])
        ->middleware('throttle:10,1')->name('employees.delete')
        // V128 pattern: onno tab e delete hole raw 404 asto.
        ->missing(fn () => redirect()->back(302, [], '/operations/employees')
            ->with('control_error', 'That account was already deleted. Refresh the page.'));
    Route::post('/dashboard-options/{user}', [ReportExportController::class, 'updateDashboardOptions'])
        ->middleware('throttle:20,1')->name('dashboard-options.update');
    Route::post('/sop/templates', [ReportExportController::class, 'storeTemplate'])
        ->middleware('throttle:20,1')->name('sop.templates.store');
    // V169: template edit + on/off (age create-i sudhu chilo).
    Route::post('/sop/templates/{template}/update', [ReportExportController::class, 'updateTemplate'])
        ->middleware('throttle:20,1')->name('sop.templates.update');
    Route::post('/sop/templates/{template}/toggle', [ReportExportController::class, 'toggleTemplate'])
        ->middleware('throttle:20,1')->name('sop.templates.toggle');

    // Sales dashboard: buyer quote status (Sales/OM only in controller).
    Route::post('/quotes/{quote}/status', [StaffQuoteController::class, 'updateStatus'])
        ->middleware('throttle:30,1')->name('quotes.status')
        // V128: onno tab e delete hole raw 404 asto.
        ->missing(fn () => redirect()->back(302, [], '/sales/quotes')
            ->with('quote_error', 'That quote was already deleted. Refresh the page.'));
    Route::post('/contacts/{contact}/status', [StaffQuoteController::class, 'updateContactStatus'])
        ->middleware('throttle:30,1')->name('contacts.status')
        // V128: onno tab e delete hole raw 404 asto.
        ->missing(fn () => redirect()->back(302, [], '/sales/quotes')
            ->with('quote_error', 'That message was already deleted. Refresh the page.'));

    // Sales tools: quote owner/note/follow-up, quick task, photo proof,
    // own-message edit/delete, target, shipments, greetings, price
    // notes, stock status. Role rules live in SalesToolsController.
    Route::post('/quotes/{quote}/assign', [SalesToolsController::class, 'assignQuote'])
        ->middleware('throttle:30,1')->name('quotes.assign')
        // V128: onno tab e delete hole raw 404 asto.
        ->missing(fn () => redirect()->back(302, [], '/sales/quotes')
            ->with('quote_error', 'That quote was already deleted. Refresh the page.'));
    Route::post('/quotes/{quote}/details', [SalesToolsController::class, 'quoteDetails'])
        ->middleware('throttle:30,1')->name('quotes.details')
        // V128: onno tab e delete hole raw 404 asto.
        ->missing(fn () => redirect()->back(302, [], '/sales/quotes')
            ->with('quote_error', 'That quote was already deleted. Refresh the page.'));
    Route::post('/tasks/quick', [SalesToolsController::class, 'quickTask'])
        ->middleware('throttle:20,1')->name('tasks.quick');
    Route::post('/tasks/{task}/submit-proof', [SalesToolsController::class, 'submitProof'])
        ->middleware('throttle:20,1')->name('tasks.submit-proof')
        // V128: onno tab e delete hole raw 404 asto.
        ->missing(fn () => redirect()->back(302, [], '/sales/sales-tools')
            ->with('task_error', 'That task was already deleted. Refresh the page.'));
    // V136: private proof photo, access check controller e.
    Route::get('/tasks/{task}/proof-photo', [SalesToolsController::class, 'proofPhoto'])
        ->middleware('throttle:120,1')->name('tasks.proof-photo');
    // V173: task file asset download, access check controller e.
    Route::get('/tasks/{task}/assets/{asset}/download', [SalesToolsController::class, 'taskAssetDownload'])
        ->middleware('throttle:120,1')->name('tasks.asset-download');
    Route::post('/messages/{message}/update', [SalesToolsController::class, 'updateMessage'])
        ->middleware('throttle:30,1')->name('messages.update')
        // V128: onno tab e delete hole raw 404 asto.
        ->missing(fn () => redirect()->back(302, [], '/sales/sales-tools')
            ->with('conversation_error', 'That message was already deleted. Refresh the page.'));
    Route::post('/messages/{message}/delete', [SalesToolsController::class, 'deleteMessage'])
        ->middleware('throttle:30,1')->name('messages.delete');
    Route::post('/sales-target', [SalesToolsController::class, 'saveTarget'])
        ->middleware('throttle:20,1')->name('sales-target.store');
    Route::post('/shipments', [SalesToolsController::class, 'storeShipment'])
        ->middleware('throttle:20,1')->name('shipments.store');
    Route::post('/shipments/{shipment}/update', [SalesToolsController::class, 'updateShipment'])
        ->middleware('throttle:20,1')->name('shipments.update')
        // V128: onno tab e delete hole raw 404 asto.
        ->missing(fn () => redirect()->back(302, [], '/sales/sales-tools')
            ->with('sales_error', 'That shipment was already deleted. Refresh the page.'));
    Route::post('/greeting-reminders', [SalesToolsController::class, 'storeGreeting'])
        ->middleware('throttle:20,1')->name('greeting-reminders.store');
    Route::post('/greeting-reminders/{reminder}/update', [SalesToolsController::class, 'updateGreeting'])
        ->middleware('throttle:20,1')->name('greeting-reminders.update');
    Route::post('/greeting-reminders/{reminder}/delete', [SalesToolsController::class, 'deleteGreeting'])
        ->middleware('throttle:20,1')->name('greeting-reminders.delete');
    Route::post('/price-notes', [SalesToolsController::class, 'storePriceNote'])
        ->middleware('throttle:20,1')->name('price-notes.store');
    Route::post('/price-notes/{note}/delete', [SalesToolsController::class, 'deletePriceNote'])
        ->middleware('throttle:20,1')->name('price-notes.delete');
    Route::post('/products/{product}/stock-status', [SalesToolsController::class, 'updateStock'])
        ->middleware('throttle:30,1')->name('products.stock-status')
        // V128: onno tab e delete hole raw 404 asto.
        ->missing(fn () => redirect()->back(302, [], '/sales/sales-tools')
            ->with('sales_error', 'That product was already removed. Refresh the page.'));
    // Business Development market workspace (BD/OM/admin in controller).
    Route::post('/bd/notes', [BdMarketController::class, 'storeNote'])
        ->middleware('throttle:30,1')->name('bd.notes.store');
    // V125: double-click / onno tab e delete hole raw 404
    // asto — already-deleted flash diye back.
    Route::post('/bd/notes/{note}/status', [BdMarketController::class, 'updateNoteStatus'])
        ->middleware('throttle:30,1')->name('bd.notes.status')
        ->missing(fn () => redirect()->back(302, [], '/business-development/market')
            ->with('bd_error', 'That note was already deleted. Refresh the page.'));
    Route::post('/bd/notes/{note}/update', [BdMarketController::class, 'updateNote'])
        ->middleware('throttle:30,1')->name('bd.notes.update')
        ->missing(fn () => redirect()->back(302, [], '/business-development/market')
            ->with('bd_error', 'That note was already deleted. Refresh the page.'));
    Route::post('/bd/notes/{note}/delete', [BdMarketController::class, 'deleteNote'])
        ->middleware('throttle:30,1')->name('bd.notes.delete')
        ->missing(fn () => redirect()->back(302, [], '/business-development/market')
            ->with('bd_status', 'Already deleted.'));
    Route::post('/bd/partners', [BdMarketController::class, 'storePartner'])
        ->middleware('throttle:30,1')->name('bd.partners.store');
    Route::post('/bd/partners/{partner}/status', [BdMarketController::class, 'updatePartnerStatus'])
        ->middleware('throttle:30,1')->name('bd.partners.status')
        ->missing(fn () => redirect()->back(302, [], '/business-development/market')
            ->with('bd_error', 'That partner was already deleted. Refresh the page.'));
    Route::post('/bd/partners/{partner}/update', [BdMarketController::class, 'updatePartner'])
        ->middleware('throttle:30,1')->name('bd.partners.update')
        ->missing(fn () => redirect()->back(302, [], '/business-development/market')
            ->with('bd_error', 'That partner was already deleted. Refresh the page.'));
    Route::post('/bd/partners/{partner}/delete', [BdMarketController::class, 'deletePartner'])
        ->middleware('throttle:30,1')->name('bd.partners.delete')
        ->missing(fn () => redirect()->back(302, [], '/business-development/market')
            ->with('bd_status', 'Already deleted.'));
    Route::post('/bd/targets', [BdMarketController::class, 'storeTarget'])
        ->middleware('throttle:30,1')->name('bd.targets.store');
    Route::post('/bd/targets/{target}/delete', [BdMarketController::class, 'deleteTarget'])
        ->middleware('throttle:30,1')->name('bd.targets.delete')
        ->missing(fn () => redirect()->back(302, [], '/business-development/market')
            ->with('bd_status', 'Already deleted.'));
    Route::post('/bd/quotes/{quote}/assign', [BdMarketController::class, 'assignQuote'])
        ->middleware('throttle:30,1')->name('bd.quotes.assign')
        // V137: stale tab e enquiry delete hole raw 404 asto.
        ->missing(fn () => redirect()->back(302, [], '/business-development/market')
            ->with('bd_error', 'That enquiry was already deleted. Refresh the page.'));
    Route::post('/bd/tasks', [BdMarketController::class, 'storeTask'])
        ->middleware('throttle:30,1')->name('bd.tasks.store');
});
