<?php

namespace App\Console\Commands;

use App\Services\Brand\OutroPreviews;
use App\Services\Brand\OutroTemplates;
use App\Services\Media\MediaRuntime;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/** Writes the end card gallery's sample videos and posters (public/images/outro-templates). */
class MakeOutroSamples extends Command
{
    protected $signature = 'brand:outro-samples {--template= : Only this template}';

    protected $description = 'Render the sample video and poster of every end card template for the gallery';

    public function handle(OutroPreviews $previews, MediaRuntime $runtime): int
    {
        $directory = public_path('images/outro-templates');
        File::ensureDirectoryExists($directory);
        foreach (array_keys(OutroTemplates::TEMPLATES) as $id) {
            if ($this->option('template') && $this->option('template') !== $id) {
                continue;
            }
            $video = $directory.'/'.$id.'.mp4';
            $previews->sample($id, $video);
            $runtime->execute('ffmpeg', ['-nostdin', '-v', 'error', '-y', '-ss', '2.6', '-i', $video, '-frames:v', '1', '-q:v', '4', $directory.'/'.$id.'.jpg'], timeout: 30);
            $this->line($id.' · '.round(filesize($video) / 1024).' KB');
        }

        return self::SUCCESS;
    }
}
