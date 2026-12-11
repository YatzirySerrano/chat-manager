<?php

use App\Http\Controllers\InternalChat\InternalChatController;
use App\Http\Controllers\TeamChat\TeamAttachmentController;
use App\Http\Controllers\TeamChat\TeamChatController;
use App\Http\Controllers\TeamChat\TeamChatPeopleController;
use App\Http\Controllers\TeamChat\TeamChatSearchController;
use App\Http\Controllers\TeamChat\TeamDeskController;
use App\Http\Controllers\TeamChat\TeamDeskDetailsController;
use App\Http\Controllers\TeamChat\TeamMessageController;
use App\Http\Controllers\TeamChat\TeamParticipantController;
use App\Http\Controllers\TeamChat\TeamThreadController;
use App\Http\Controllers\TeamChat\TeamThreadPreviewController;
use Illuminate\Support\Facades\Route;

/*
| Internal chat between employees, independent from customer conversations.
| Every route authorizes the viewer as a current participant of the thread
| (404 otherwise, also for administrators); hiding UI elements is never
| relied upon.
*/

Route::middleware(['auth', 'verified'])->prefix('team-chat')->name('team-chat.')->group(function () {
    Route::get('/', [TeamChatController::class, 'index'])->name('index');
    Route::get('people', TeamChatPeopleController::class)->name('people');
    Route::get('search', TeamChatSearchController::class)->middleware('throttle:60,1')->name('search');
    Route::post('direct', [TeamThreadController::class, 'storeDirect'])->name('direct.store');
    Route::post('groups', [TeamThreadController::class, 'storeGroup'])->name('groups.store');
    // «Mesa de control»: anyone of the team (admins and auditors too) writes to the desk.
    Route::post('desk', [TeamDeskController::class, 'open'])->middleware('throttle:60,1')->name('desk.open');

    Route::prefix('threads/{thread}')->name('threads.')->scopeBindings()->group(function () {
        Route::get('/', [TeamChatController::class, 'show'])->name('show');
        Route::put('/', [TeamThreadController::class, 'update'])->name('update');
        Route::post('archive', [TeamThreadController::class, 'archive'])->name('archive');
        Route::post('unarchive', [TeamThreadController::class, 'unarchive'])->name('unarchive');
        Route::post('leave', [TeamThreadController::class, 'leave'])->name('leave');
        Route::put('mute', [TeamThreadController::class, 'mute'])->name('mute');
        // Read-only preview from the list: never moves the read position.
        Route::get('preview', [TeamThreadPreviewController::class, 'show'])->middleware('throttle:120,1')->name('preview');
        Route::post('read', [TeamThreadController::class, 'read'])->name('read');
        Route::post('typing', [TeamThreadController::class, 'typing'])->middleware('throttle:30,1')->name('typing');

        // «Mesa de control»: an auditor accepts a pending request or completes hers.
        Route::post('desk/accept', [TeamDeskController::class, 'accept'])->middleware('throttle:60,1')->name('desk.accept');
        Route::post('desk/complete', [TeamDeskController::class, 'complete'])->middleware('throttle:60,1')->name('desk.complete');
        Route::post('desk/release', [TeamDeskController::class, 'release'])->middleware('throttle:60,1')->name('desk.release');
        // Follow-up of a request: internal notes and tags (never seen by the requester).
        Route::post('desk/notes', [TeamDeskDetailsController::class, 'storeNote'])->middleware('throttle:60,1')->name('desk.notes.store');
        Route::put('desk/notes/{note}', [TeamDeskDetailsController::class, 'updateNote'])->withoutScopedBindings()->middleware('throttle:60,1')->name('desk.notes.update');
        Route::delete('desk/notes/{note}', [TeamDeskDetailsController::class, 'destroyNote'])->withoutScopedBindings()->middleware('throttle:60,1')->name('desk.notes.destroy');
        Route::put('desk/tags', [TeamDeskDetailsController::class, 'syncTags'])->middleware('throttle:60,1')->name('desk.tags.update');

        Route::post('participants', [TeamParticipantController::class, 'store'])->name('participants.store');
        Route::put('participants/{user}', [TeamParticipantController::class, 'update'])->withoutScopedBindings()->name('participants.update');
        Route::delete('participants/{user}', [TeamParticipantController::class, 'destroy'])->withoutScopedBindings()->name('participants.destroy');

        Route::get('messages', [TeamMessageController::class, 'index'])->name('messages.index');
        Route::post('messages', [TeamMessageController::class, 'store'])->middleware('throttle:120,1')->name('messages.store');
        Route::put('messages/{message}', [TeamMessageController::class, 'update'])->name('messages.update');
        Route::delete('messages/{message}', [TeamMessageController::class, 'destroy'])->name('messages.destroy');
        Route::put('messages/{message}/reactions', [TeamMessageController::class, 'react'])->middleware('throttle:120,1')->name('messages.reactions.store');
        Route::delete('messages/{message}/reactions', [TeamMessageController::class, 'unreact'])->middleware('throttle:120,1')->name('messages.reactions.destroy');
    });

    Route::get('threads/{thread}/messages/{message}/attachments/{attachment}', [TeamAttachmentController::class, 'show'])
        ->scopeBindings()
        ->name('attachments.show');

    // «Escribir a analistas»: the Chat interno channel of Conversaciones
    // (fallback of WhatsApp). The writer only reaches their own conversation.
    Route::prefix('internal')->name('internal.')->group(function () {
        Route::get('/', [InternalChatController::class, 'index'])->name('index');
        Route::get('attachments/{attachment}', [InternalChatController::class, 'attachment'])->middleware('throttle:120,1')->name('attachments.show');
        Route::get('{connection}/messages', [InternalChatController::class, 'messages'])->middleware('throttle:120,1')->name('messages.index');
        Route::post('{connection}/messages', [InternalChatController::class, 'store'])->middleware('throttle:60,1')->name('messages.store');
        Route::post('{connection}/files', [InternalChatController::class, 'storeFile'])->middleware('throttle:30,1')->name('files.store');
        Route::post('{connection}/read', [InternalChatController::class, 'read'])->middleware('throttle:120,1')->name('read');
    });
});
