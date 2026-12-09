<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

// Shared-hosting friendly: everything runs from one cron line (docs/architecture/21.3 step 6)
// The overlap lock expires after 5 minutes, not Laravel's default 24 hours: a worker killed by the host (Hostinger's cron
// wrapper sends SIGKILL) left the lock behind on 8 December 2026 and the new-lead alert waited almost 12 hours.
Schedule::command('queue:work --stop-when-empty --tries=3 --max-time=50')->everyMinute()->withoutOverlapping(5);
Schedule::command('smukn:reminders')->dailyAt('08:10')->timezone('Africa/Lagos');
Schedule::command('smukn:flag-review-due')->dailyAt('02:30');
Schedule::command('smukn:sources-check')->dailyAt('03:40')->withoutOverlapping(); // un-verify facts whose official page changed
Schedule::command('smukn:expire-payments')->hourly();
Schedule::command('queue:prune-failed --hours=720')->weekly();
Schedule::command('smukn:gsc-sync')->dailyAt('05:20')->withoutOverlapping(); // Search Console data, read only; does nothing until connected
Schedule::command('smukn:retention')->weeklyOn(0, '04:10'); // privacy notice: documents 12 months after closure, content anonymised after 24
// heartbeat: proves the hPanel cron job runs even when the queue is empty (admin dashboard, live verification)
Schedule::call(fn () => Cache::forever('scheduler.heartbeat', now()->timestamp))->everyMinute()->name('scheduler-heartbeat');
