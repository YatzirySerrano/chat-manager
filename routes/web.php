<?php

use App\Http\Controllers\DashboardController;
use Illuminate\Support\Facades\Route;

// Guests (and the crawlers that build link previews) go straight to the
// public sign-in page instead of bouncing through the dashboard.
Route::get('/', fn () => redirect(auth()->check() ? '/dashboard' : '/login'))->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');

    // «En sesión»: the open app pings every few minutes, which refreshes the
    // session's last activity (AgentPresence; the automatic distribution
    // only hands requests to agents in session).
    Route::post('presence/ping', fn () => response()->noContent())
        ->middleware('throttle:30,1')
        ->name('presence.ping');
});

require __DIR__.'/admin.php';
// Before connections.php: connections/meta/... must not be read as connections/{connection}.
require __DIR__.'/meta-connections.php';
require __DIR__.'/connections.php';
require __DIR__.'/imports.php';
require __DIR__.'/contacts.php';
require __DIR__.'/exports.php';
require __DIR__.'/conversations.php';
require __DIR__.'/tags.php';
require __DIR__.'/categories.php';
require __DIR__.'/quick-replies.php';
require __DIR__.'/settings.php';
require __DIR__.'/reports.php';
require __DIR__.'/notifications.php';
require __DIR__.'/automation.php';
require __DIR__.'/chatbot.php';
require __DIR__.'/ai.php';
require __DIR__.'/team-chat.php';
require __DIR__.'/link-previews.php';
require __DIR__.'/messaging.php';
require __DIR__.'/operations.php';
require __DIR__.'/integrations.php';
require __DIR__.'/personalization.php';
require __DIR__.'/attention.php';
require __DIR__.'/video-exports.php';
require __DIR__.'/control-desk.php';
require __DIR__.'/volante-credits.php';
require __DIR__.'/policies.php';

// Provider webhooks: public and outside the "web" group (no session, cookies or CSRF).
Route::withoutMiddleware('web')->group(__DIR__.'/webhooks.php');

// WhatsApp Web (QR): internal endpoints of the private Node service, signed and outside the "web" group.
Route::withoutMiddleware('web')->group(__DIR__.'/whatsapp-web.php');

// Embeddable web chat frame: public and outside the "web" group as well.
Route::withoutMiddleware('web')->group(__DIR__.'/web-chat.php');

// Public readiness probe for monitors: outside the "web" group as well.
Route::withoutMiddleware('web')->group(__DIR__.'/health.php');

// Signed download links of files sent to customers: outside the "web" group as well.
Route::withoutMiddleware('web')->group(__DIR__.'/attachments.php');
