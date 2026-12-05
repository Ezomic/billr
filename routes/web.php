<?php

use App\Http\Controllers\Auth\InvitationController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\ClientPortalController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\Portal\DashboardController as PortalDashboardController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\RecurringInvoiceController;
use App\Http\Controllers\Settings\ApiTokenController;
use App\Http\Controllers\Settings\MemberController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\WorkspaceController as SettingsWorkspaceController;
use App\Http\Controllers\StripeWebhookController;
use App\Http\Controllers\TimeEntryController;
use App\Http\Controllers\WorkspaceController;
use App\Http\Middleware\EnsureWorkspace;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route('login'));

// Stripe webhook — exempt from CSRF
Route::post('/stripe/webhook', [StripeWebhookController::class, 'handle'])
    ->name('stripe.webhook')
    ->middleware('throttle:120,1')
    ->withoutMiddleware([VerifyCsrfToken::class]);

// Dev-only shortcut
if (app()->isLocal()) {
    Route::get('/dev-login', function () {
        $user = User::where('email', 'dev@billr.test')->firstOrFail();
        auth()->login($user);

        return redirect()->route('dashboard');
    })->name('dev-login');
}

// Guest routes
Route::middleware('guest')->group(function () {
    Route::get('/register', [RegisterController::class, 'show'])->name('register');
    Route::get('/login', [LoginController::class, 'show'])->name('login');

    // Everything that accepts a credential or guesses a token. Login has its own
    // finer-grained limiter keyed on email plus IP; this is the outer bound.
    Route::middleware('throttle:10,1')->group(function () {
        Route::post('/register', [RegisterController::class, 'store']);
        Route::post('/login', [LoginController::class, 'store']);
    });
});

// Not guest-only: an invitation for an existing account is accepted once its owner signs in.
Route::get('/invitations/{token}', [InvitationController::class, 'show'])->name('invitations.show');
Route::post('/invitations/{token}', [InvitationController::class, 'store'])
    ->middleware('throttle:10,1')
    ->name('invitations.accept');

// Client timesheet approval portal — token-based, no login required, so the
// throttle is the only thing standing between the token and a brute-force sweep.
Route::middleware('throttle:20,1')->group(function () {
    Route::get('/client-portal/{token}', [ClientPortalController::class, 'show'])->name('client-portal.show');
    Route::post('/client-portal/{token}/approve', [ClientPortalController::class, 'approve'])->name('client-portal.approve');
});

// Authenticated routes
Route::middleware('auth')->group(function () {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    // Workspace management. Deliberately outside EnsureWorkspace: these are the
    // only routes that can resolve a missing workspace, so gating them on having
    // one would strand the user.
    Route::middleware('can:access-workspace')->group(function () {
        Route::get('/workspaces/create', [WorkspaceController::class, 'create'])->name('workspaces.create');
        Route::post('/workspaces', [WorkspaceController::class, 'store'])->name('workspaces.store');
        Route::post('/workspaces/{workspace}/switch', [WorkspaceController::class, 'switch'])->name('workspaces.switch');
    });

    // Freelancer app
    Route::middleware(['can:access-workspace', EnsureWorkspace::class])->group(function () {
        Route::get('/dashboard', DashboardController::class)->name('dashboard');

        // Clients
        Route::get('/clients', [ClientController::class, 'index'])->name('clients.index');
        Route::post('/clients', [ClientController::class, 'store'])->name('clients.store');
        Route::get('/clients/{client}', [ClientController::class, 'show'])->name('clients.show');
        Route::put('/clients/{client}', [ClientController::class, 'update'])->name('clients.update');
        Route::delete('/clients/{client}', [ClientController::class, 'destroy'])->name('clients.destroy');
        Route::post('/clients/{client}/portal-access', [ClientPortalController::class, 'sendAccess'])->name('clients.portal-access');

        // Projects
        Route::get('/projects', [ProjectController::class, 'index'])->name('projects.index');
        Route::post('/projects', [ProjectController::class, 'store'])->name('projects.store');
        Route::put('/projects/{project}', [ProjectController::class, 'update'])->name('projects.update');
        Route::post('/projects/{project}/archive', [ProjectController::class, 'archive'])->name('projects.archive');
        Route::post('/projects/{project}/unarchive', [ProjectController::class, 'unarchive'])->name('projects.unarchive');
        Route::delete('/projects/{project}', [ProjectController::class, 'destroy'])->name('projects.destroy');

        // Time entries
        Route::get('/time', [TimeEntryController::class, 'index'])->name('time.index');
        Route::get('/time/export', [TimeEntryController::class, 'export'])->name('time.export');
        Route::post('/time', [TimeEntryController::class, 'store'])->name('time.store');
        Route::post('/time/start/{project}', [TimeEntryController::class, 'start'])->name('time.start');
        Route::post('/time/{entry}/stop', [TimeEntryController::class, 'stop'])->name('time.stop');
        Route::put('/time/{entry}', [TimeEntryController::class, 'update'])->name('time.update');
        Route::delete('/time/{entry}', [TimeEntryController::class, 'destroy'])->name('time.destroy');

        // Invoices
        Route::get('/invoices', [InvoiceController::class, 'index'])->name('invoices.index');
        Route::get('/invoices/create', [InvoiceController::class, 'create'])->name('invoices.create');
        Route::post('/invoices', [InvoiceController::class, 'store'])->name('invoices.store');
        // Must stay above /invoices/{invoice}, or the literal segment is swallowed by the wildcard.
        Route::get('/invoices/export', [InvoiceController::class, 'export'])->name('invoices.export');
        Route::get('/invoices/unbilled-entries', [InvoiceController::class, 'unbilledEntries'])->name('invoices.unbilled-entries');
        Route::get('/invoices/unbilled-projects', [InvoiceController::class, 'unbilledProjects'])->name('invoices.unbilled-projects');
        Route::get('/invoices/{invoice}', [InvoiceController::class, 'show'])->name('invoices.show');
        Route::get('/invoices/{invoice}/pdf', [InvoiceController::class, 'downloadPdf'])->name('invoices.pdf');
        Route::post('/invoices/{invoice}/send', [InvoiceController::class, 'send'])->name('invoices.send');
        Route::post('/invoices/{invoice}/payment-link', [InvoiceController::class, 'generatePaymentLink'])->name('invoices.payment-link');
        Route::post('/invoices/{invoice}/sent', [InvoiceController::class, 'markSent'])->name('invoices.sent');
        Route::post('/invoices/{invoice}/paid', [InvoiceController::class, 'markPaid'])->name('invoices.paid');
        Route::post('/invoices/{invoice}/copy', [InvoiceController::class, 'copy'])->name('invoices.copy');
        Route::post('/invoices/{invoice}/void', [InvoiceController::class, 'markVoid'])->name('invoices.void');
        Route::put('/invoices/{invoice}', [InvoiceController::class, 'update'])->name('invoices.update');
        Route::post('/invoices/{invoice}/payments', [InvoiceController::class, 'storePayment'])->name('invoices.payments.store');
        Route::delete('/invoices/{invoice}/payments/{payment}', [InvoiceController::class, 'destroyPayment'])->name('invoices.payments.destroy');
        Route::post('/invoices/{invoice}/lines', [InvoiceController::class, 'storeLine'])->name('invoices.lines.store');
        Route::delete('/invoices/{invoice}/lines/{line}', [InvoiceController::class, 'destroyLine'])->name('invoices.lines.destroy');
        Route::delete('/invoices/{invoice}', [InvoiceController::class, 'destroy'])->name('invoices.destroy');

        // Recurring invoices
        Route::get('/recurring', [RecurringInvoiceController::class, 'index'])->name('recurring.index');
        Route::post('/recurring', [RecurringInvoiceController::class, 'store'])->name('recurring.store');
        Route::put('/recurring/{recurringInvoice}', [RecurringInvoiceController::class, 'update'])->name('recurring.update');
        Route::post('/recurring/{recurringInvoice}/pause', [RecurringInvoiceController::class, 'pause'])->name('recurring.pause');
        Route::post('/recurring/{recurringInvoice}/resume', [RecurringInvoiceController::class, 'resume'])->name('recurring.resume');
        Route::delete('/recurring/{recurringInvoice}', [RecurringInvoiceController::class, 'destroy'])->name('recurring.destroy');

        // Settings
        Route::prefix('settings')->name('settings.')->group(function () {
            Route::get('/profile', [ProfileController::class, 'show'])->name('profile');
            Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
            Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->name('profile.password');

            Route::get('/workspace', [SettingsWorkspaceController::class, 'show'])->name('workspace');
            Route::put('/workspace', [SettingsWorkspaceController::class, 'update'])->name('workspace.update');

            Route::get('/api-tokens', [ApiTokenController::class, 'show'])->name('api-tokens');
            Route::post('/api-tokens', [ApiTokenController::class, 'store'])->name('api-tokens.store');
            Route::delete('/api-tokens/{token}', [ApiTokenController::class, 'destroy'])->name('api-tokens.destroy');

            Route::get('/members', [MemberController::class, 'show'])->name('members');
            Route::post('/members/invite', [MemberController::class, 'invite'])->name('members.invite');
            Route::post('/members/invitations/{invitation}/resend', [MemberController::class, 'resendInvitation'])->name('members.invitations.resend');
            Route::delete('/members/invitations/{invitation}', [MemberController::class, 'cancelInvitation'])->name('members.invitations.cancel');
            Route::delete('/members/{user}', [MemberController::class, 'remove'])->name('members.remove');
        });
    });

    // Client portal
    Route::prefix('portal')->name('portal.')->middleware('can:access-portal')->group(function () {
        Route::get('/dashboard', PortalDashboardController::class)->name('dashboard');
        Route::get('/invoices/{invoice}', [App\Http\Controllers\Portal\InvoiceController::class, 'show'])->name('invoices.show');
        Route::get('/invoices/{invoice}/pdf', [App\Http\Controllers\Portal\InvoiceController::class, 'downloadPdf'])->name('invoices.pdf');
    });
});
