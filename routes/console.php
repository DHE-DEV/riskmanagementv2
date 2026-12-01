<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// GDACS Events Synchronization (nur wenn aktiviert)
if (config('app.gdacs_enabled')) {
    Schedule::command('gdacs:update-events')
        ->hourly()
        ->withoutOverlapping(10) // 10 Minuten Timeout für Überlappungen
        ->runInBackground()
        ->emailOutputOnFailure(config('mail.admin_email', 'admin@passolution.eu'))
        ->appendOutputTo(storage_path('logs/gdacs-schedule.log'));
}

// Scheduled Branch Deletion - runs daily at 00:00
Schedule::command('branches:delete-scheduled')
    ->daily()
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/branch-deletion-schedule.log'));

// Erinnerung an vereinbarte Preiserhoehungen in Kundenvertraegen – taeglich, je Vertragsjahr einmal
Schedule::command('contracts:price-increase-reminders')
    ->dailyAt('07:00')
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/contract-price-increase-schedule.log'));

// Cleanup Expired Exports - runs every hour
Schedule::command('exports:cleanup')
    ->hourly()
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/exports-cleanup-schedule.log'));

// Generate Sitemap - runs daily at 02:00 for SEO
Schedule::command('sitemap:generate')
    ->dailyAt('02:00')
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/sitemap-generation-schedule.log'));

// Info Sources Synchronization (RSS Feeds, APIs) - runs hourly
Schedule::command('feeds:fetch')
    ->hourly()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->emailOutputOnFailure(config('mail.admin_email', 'admin@passolution.eu'))
    ->appendOutputTo(storage_path('logs/feeds-fetch-schedule.log'));

// Infosystem Entries Synchronization (Passolution API) - runs hourly
if (config('services.passolution.sync_enabled')) {
    Schedule::command('infosystem:sync --limit=100')
        ->hourly()
        ->withoutOverlapping(10)
        ->runInBackground()
        ->emailOutputOnFailure(config('mail.admin_email', 'admin@passolution.eu'))
        ->appendOutputTo(storage_path('logs/infosystem-sync-schedule.log'));
}

// Travel Detail Module - Scheduled Cleanup (nur wenn aktiviert)
if (config('travel_detail.enabled') && config('travel_detail.retention.scheduled_cleanup_enabled')) {
    $cleanupTime = config('travel_detail.retention.cleanup_time', '03:00');

    // Archive completed trips (mark as archived after X days)
    Schedule::command('td:archive-trips --force')
        ->dailyAt($cleanupTime)
        ->withoutOverlapping()
        ->runInBackground()
        ->appendOutputTo(storage_path('logs/travel-detail-archive.log'));

    // Prune old import logs (delete after X days)
    Schedule::command('td:prune-logs')
        ->dailyAt($cleanupTime)
        ->withoutOverlapping()
        ->runInBackground()
        ->appendOutputTo(storage_path('logs/travel-detail-prune-logs.log'));

    // Purge archived trips (permanently delete after X years)
    Schedule::command('td:purge-archived --force')
        ->weekly()
        ->sundays()
        ->at($cleanupTime)
        ->withoutOverlapping()
        ->runInBackground()
        ->appendOutputTo(storage_path('logs/travel-detail-purge.log'));
}

// Travel Alert: pds-Reisen der genutzten Konten lokal spiegeln (Delta jede Minute,
// nachts vollständiger Abgleich, der auch gelöschte Links entfernt)
Schedule::command('travel-alert:sync-trips')
    ->everyMinute()
    ->withoutOverlapping(30)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/travel-alert-sync-trips.log'));

Schedule::command('travel-alert:sync-trips --full')
    ->dailyAt('03:40')
    ->withoutOverlapping(120)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/travel-alert-sync-trips.log'));

// Unteraccounts aller Hauptaccounts aus pds-admin pruefen, importieren und
// zuordnen – wie der Import in Admin v2 › Kunde › Unteraccounts
Schedule::command('pds:import-children')
    ->dailyAt('02:20')
    ->withoutOverlapping(120)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/pds-import-children.log'));

// Travel Links Sync (pro Kunde ein Job auf eigener Queue)
Schedule::command('travel-links:sync')
    ->cron('*/'.config('notifications.travel_links_sync_interval', 30).' * * * *')
    ->withoutOverlapping(10)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/travel-links-sync.log'));

// Push-Benachrichtigungen bei wichtigen Aenderungen an Reise-Links (TripData), siehe config/push.php
if (config('push.travel_changes.enabled')) {
    Schedule::command('push:scan-travel-changes')
        ->everyTwoMinutes()
        ->withoutOverlapping(15)
        ->runInBackground()
        ->appendOutputTo(storage_path('logs/push-travel-changes.log'));
}

Schedule::command('push:prune-devices')
    ->dailyAt('04:20')
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/push-prune-devices.log'));

// Geraeteuebertragungen der TripData-App aufraeumen (abgelaufen, aufbewahrtes Secret, aelter als 30 Tage)
Schedule::command('app-devices:prune-transfers')
    ->dailyAt('04:30')
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/app-devices-prune-transfers.log'));

// Auftraege der KI-Feldpruefung aufraeumen (aelter als 30 Tage) – KI-Fragen und
// Feldrecherchen (AiQuestion) bleiben als Protokoll dauerhaft.
Schedule::command('model:prune', ['--model' => [\App\Models\AiFieldReview::class]])
    ->dailyAt('04:40')
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/ai-field-reviews-prune.log'));

// GTM Notification Queue
Schedule::command('notifications:process-gtm')
    ->cron('*/'.config('notifications.gtm_interval', 5).' * * * *')
    ->withoutOverlapping(10)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/gtm-notifications.log'));

// Hinterlegte KI-Suchen nach Ereignissen zu ihrem Zeitpunkt ausführen (System > KI)
Schedule::command('ai:run-event-searches')
    ->everyFiveMinutes()
    ->withoutOverlapping(30)
    ->runInBackground();

// Sammelläufe von KI-Prüfungen weiterführen, die Aufgaben anlegen (System > KI)
Schedule::command('ai:run-check-batches')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->runInBackground();

// Wiederkehrende Aufgaben anlegen, sobald ihr Termin erreicht ist (Admin-Bereich)
Schedule::command('tasks:create-recurring')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->runInBackground();

// Erinnerungen und Fälligkeits-Mails der Aufgabenverwaltung (Admin-Bereich)
Schedule::command('tasks:send-reminders')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->runInBackground();

// Travel Alert Notification Queue
Schedule::command('notifications:process-travel-alert')
    ->cron('*/'.config('notifications.travel_alert_interval', 5).' * * * *')
    ->withoutOverlapping(10)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/travel-alert-notifications.log'));
