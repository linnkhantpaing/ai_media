<?php

namespace App\Services\Brand;

use App\Exceptions\MediaFailure;
use App\Models\MediaProject;
use App\Models\User;
use App\Services\Media\MediaRuntime;
use App\Services\Media\MediaStorage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Renders just the end card — small and fast — so what the customer previews is exactly what
 * the export will show (same scripts and filter graph). Also writes the gallery's sample videos.
 */
class OutroPreviews
{
    public const DIRECTORY = 'outro-previews';

    /** Previews kept per customer (older ones are removed). */
    private const KEEP = 8;

    public function __construct(private MediaRuntime $runtime, private BrandKits $kits) {}

    /** Renders the customer's end card and returns the URL of the MP4. */
    public function render(User $user, array $design, bool $vertical, ?MediaProject $project = null): string
    {
        $design = OutroTemplates::normalize($design);
        $kit = $this->kits->kit($user->id);
        $locale = in_array($user->preferred_locale, ['my', 'en', 'th'], true) ? $user->preferred_locale : 'en';
        $logo = null;
        if ($kit?->logo_path) {
            try {
                $logo = $this->kits->localLogo($user->id);
            } catch (MediaFailure) {
                $logo = null;
            }
        }
        $image = str_starts_with($design['background'], 'image:') ? $this->kits->localBackground($user->id, substr($design['background'], 6)) : null;
        $backdrop = $this->backdrop($project);
        $labels = ['like' => (string) ($kit?->like_label ?? ''), 'follow' => (string) ($kit?->follow_label ?? '')];
        $name = trim((string) ($kit?->handle ?? ''));
        $key = sha1(json_encode([$design, $vertical, $logo ? md5_file($logo) : null, $image ? md5_file($image) : null, $backdrop, $labels, $name, $locale, 3], JSON_THROW_ON_ERROR));
        $relative = self::DIRECTORY.'/'.$user->id.'/'.$key.'.mp4';
        $disk = Storage::disk('local');
        if (! $disk->exists($relative)) {
            Cache::lock('outro-preview:'.$user->id, 120)->block(60, function () use ($disk, $relative, $design, $vertical, $logo, $kit, $name, $locale, $labels, $image, $backdrop): void {
                if ($disk->exists($relative)) {
                    return;
                }
                $disk->makeDirectory(dirname($relative));
                $this->make($design, $vertical ? [360, 640] : [640, 360], $logo, $logo ? [(int) $kit->logo_width, (int) $kit->logo_height] : null, $name, $locale, $labels, $image, $backdrop, $disk->path($relative));
                $this->prune($disk->path(dirname($relative)));
            });
        }

        return route('settings.brand.preview.file', basename($relative), absolute: false);
    }

    /** Gallery sample: the template with a demo logo and channel name over a demo scene. */
    public function sample(string $template, string $target, bool $vertical = false): void
    {
        $logo = resource_path('brand/zatlan-logo.png');
        $size = @getimagesize($logo) ?: [512, 512];
        $this->make(OutroTemplates::defaults($template), $vertical ? [360, 640] : [640, 360], is_file($logo) ? $logo : null, [(int) $size[0], (int) $size[1]],
            '@ZATLAN', 'en', [], null, $this->demoBackdrop(), $target);
    }

    private function make(array $design, array $size, ?string $logo, ?array $logoSize, string $name, string $locale, array $labels, ?string $image, string $backdrop, string $target): void
    {
        [$w, $h] = $size;
        $work = Storage::disk('local')->path('outro-work/'.Str::uuid());
        File::ensureDirectoryExists($work.'/fonts');
        $font = config('media.font_directory').'/Padauk-Regular.ttf';
        if (is_file($font)) {
            copy($font, $work.'/fonts/Padauk-Regular.ttf');
        }
        try {
            $plan = new BrandPlan(logo: $logo, logoSize: $logoSize, text: $name !== '' ? $name : null, outro: true, outroDesign: $design, locale: $locale, labels: $labels,
                font: is_file($font) ? $font : null, outroImage: $image, frame: ['w' => $w, 'h' => $h, 'margin' => 12, 'top' => 0, 'bottom' => 0]);
            if (! $plan->hasOutro()) {
                // A card needs a logo or a channel name; previews still show the template.
                $plan = new BrandPlan(text: 'ZATLAN', outro: true, outroDesign: $design, locale: $locale, labels: $labels, font: is_file($font) ? $font : null,
                    outroImage: $image, frame: ['w' => $w, 'h' => $h, 'margin' => 12, 'top' => 0, 'bottom' => 0]);
            }
            $card = $plan->card();
            file_put_contents($work.'/outro-back.ass', $card->back());
            file_put_contents($work.'/outro.ass', $card->front());
            $args = ['-nostdin', '-v', 'error', '-y', '-i', $backdrop, ...$plan->inputs(1), '-filter_complex', $plan->cardOnly('[0:v]'),
                '-map', '[v]', '-map', '[a]', '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '24', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-b:a', '128k',
                '-movflags', '+faststart', '-t', (string) $card->seconds(), $work.'/card.mp4'];
            $this->runtime->execute('ffmpeg', $args, directory: $work, timeout: 90, duration: $card->seconds());
            File::ensureDirectoryExists(dirname($target));
            File::move($work.'/card.mp4', $target);
        } catch (MediaFailure) {
            throw ValidationException::withMessages(['design' => 'The preview could not be made right now. Please try again.']);
        } finally {
            File::deleteDirectory($work);
        }
    }

    /** A frame of the customer's video (its poster), or the demo scene. */
    private function backdrop(?MediaProject $project): string
    {
        if ($project && ($project->metadata['poster'] ?? false)) {
            try {
                return app(MediaStorage::class)->materialize($project, 'media/'.$project->id.'/poster.jpg');
            } catch (MediaFailure) {
            }
        }

        return $this->demoBackdrop();
    }

    /** A soft, colourful scene used when there is no video frame. */
    private function demoBackdrop(): string
    {
        $path = Storage::disk('local')->path('outro-demo-backdrop.jpg');
        if (! is_file($path)) {
            $this->runtime->execute('ffmpeg', ['-nostdin', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'gradients=s=1280x720:c0=0x1D3557:c1=0x6D2E8C:c2=0xE76F51:nb_colors=3:x0=0:y0=0:x1=1280:y1=720:d=1',
                '-vf', 'gblur=sigma=30', '-frames:v', '1', $path], timeout: 30);
        }

        return $path;
    }

    private function prune(string $directory): void
    {
        $files = collect(File::files($directory))->sortByDesc(fn ($file) => $file->getMTime())->values();
        foreach ($files->slice(self::KEEP) as $file) {
            File::delete($file->getPathname());
        }
    }
}
