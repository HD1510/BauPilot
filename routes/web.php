<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeadlineController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\Inbox\InboxController;
use App\Http\Controllers\Inbox\MailboxController;
use App\Http\Controllers\Inbox\MailRuleController;
use App\Http\Controllers\NotificationSettingController;
use App\Http\Controllers\StartController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');

// Betriebsüberwachung (Abschnitt 10): /up bleibt der einfache Ping des
// Frameworks, /up/details meldet Platte, Queue-Rückstau und Scheduler.
Route::get('up/details', HealthController::class)->name('health.details');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::get('deadlines', DeadlineController::class)->name('deadlines.index');
    Route::patch('settings/notifications', [NotificationSettingController::class, 'update'])->name('notifications.update');

    // Startseite (Büro/Admin) mit dem sortierten Posteingang
    Route::get('start', StartController::class)->name('start');
    Route::post('inbox/sync', [InboxController::class, 'sync'])->middleware('throttle:10,1')->name('inbox.sync');
    Route::post('inbox/done', [InboxController::class, 'doneAll'])->name('inbox.done-all');
    Route::patch('inbox/{message}', [InboxController::class, 'update'])->name('inbox.update');

    // Eigene Sortier-Regeln (Absender/Stichwort → Kategorie)
    Route::get('inbox/rules', [MailRuleController::class, 'index'])->name('inbox.rules.index');
    Route::post('inbox/rules', [MailRuleController::class, 'store'])->name('inbox.rules.store');
    Route::delete('inbox/rules/{rule}', [MailRuleController::class, 'destroy'])->name('inbox.rules.destroy');

    // Firmenpostfach (Microsoft 365) verbinden – nur admin
    Route::get('mailbox', [MailboxController::class, 'show'])->name('mailbox.show');
    Route::post('mailbox/connect', [MailboxController::class, 'connect'])->name('mailbox.connect');
    Route::get('mailbox/callback', [MailboxController::class, 'callback'])->name('mailbox.callback');
    Route::patch('mailbox', [MailboxController::class, 'update'])->name('mailbox.update');
    Route::delete('mailbox', [MailboxController::class, 'destroy'])->name('mailbox.destroy');
});

require __DIR__.'/settings.php';
require __DIR__.'/companies.php';
require __DIR__.'/master-data.php';
require __DIR__.'/business.php';
require __DIR__.'/imports.php';
require __DIR__.'/offline-api.php';
