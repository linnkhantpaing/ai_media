<?php

namespace App\Console\Commands;

use App\Services\Media\EarlySeparation;
use Illuminate\Console\Command;

/**
 * Started by the app itself when a script is ready for review (not by hand, not by a worker):
 * separates the project's background music early so Generate finds it ready.
 */
class SeparateEarly extends Command
{
    protected $signature = 'media:separate-early {project : Media project ID}';

    protected $description = 'Separate a project\'s background music while its script is reviewed';

    public function handle(EarlySeparation $early): int
    {
        $this->line($early->run((string) $this->argument('project')));

        return self::SUCCESS;
    }
}
