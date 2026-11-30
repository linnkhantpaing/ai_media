<?php

use App\Services\AiUsage;
use App\Services\Library\LibraryCatalog;
use App\Services\Library\LibrarySettings;
use App\Services\Library\LibraryUnavailable;
use App\Services\ScheduledTasks;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('ai-usage:prune', function () {
    app(AiUsage::class)->prune();
    $this->info('AI usage older than 90 days was rolled into daily totals.');
})->purpose('Roll AI call logs older than 90 days into daily totals (also runs daily at 03:15)');

Artisan::command('library:prewarm', function () {
    $catalog = app(LibraryCatalog::class);
    if (! $catalog->youtubeReady()) {
        $this->info('YouTube key not set; only Free Classics are warmed.');
    }
    $settings = app(LibrarySettings::class)->current();
    $tabs = ['trending' => ['country' => 'world'], 'free' => []];
    foreach ($settings['tabs'] as $key => $tab) {
        if ($tab['enabled']) {
            $tabs[$key] = ['country' => $tab['country'], 'length' => $tab['length']];
        }
    }
    $warmed = 0;
    foreach ($tabs as $tab => $defaults) {
        if ($tab !== 'free' && ! $catalog->youtubeReady()) {
            continue;
        }
        try {
            $catalog->page([...['tab' => $tab, 'q' => '', 'source' => 'all', 'country' => 'world', 'length' => 'any', 'uploaded' => 'any', 'sort' => 'relevance', 'genre' => '', 'free' => false, 'page' => ''], ...$defaults]);
            $warmed++;
        } catch (LibraryUnavailable $failure) {
            $this->warn($tab.': '.$failure->reason);
        }
    }
    $this->info('Media Library warmed '.$warmed.' tab(s).');
})->purpose('Pre-load the Media Library tab lists so customers rarely wait or use quota (also runs nightly)');

// Cron heartbeat and Admin "Run now" requests (Admin → Operations → Scheduled Tasks).
Schedule::call(fn () => app(ScheduledTasks::class)->tick())->everyMinute()->name('scheduler-heartbeat');
Schedule::call(fn () => app(ScheduledTasks::class)->runRequested())->everyMinute()->name('scheduled-task-requests')->withoutOverlapping(120);

// Every background task is recorded with its result; the task list lives in ScheduledTasks::TASKS.
foreach (ScheduledTasks::TASKS as $key => $task) {
    Schedule::call(fn () => app(ScheduledTasks::class)->run($key))->cron($task['cron'])->name('task:'.$key);
}
