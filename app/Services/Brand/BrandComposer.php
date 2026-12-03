<?php

namespace App\Services\Brand;

use App\Models\MediaRun;
use App\Models\User;
use App\Services\Media\MediaRenderer;

/**
 * Decides what an MP4 export adds (mark, outro card, background music) from the project's
 * choices, the customer's Brand Kit and the plan the export was reserved under, and writes
 * the subtitle scripts and fonts the graph needs into the run directory.
 */
class BrandComposer
{
    public const OUTRO_LINES = ['my' => 'နောက်ထပ် ဗီဒီယိုများအတွက် Follow လုပ်ထားပါ', 'th' => 'กดติดตามเพื่อดูคลิปใหม่', 'en' => 'Follow for more'];

    /** Default button labels on the end card (the Brand Kit can change them). */
    public const LIKE = ['my' => 'Like ပေးပါ', 'th' => 'กดไลก์', 'en' => 'Like'];

    public const FOLLOW = ['my' => 'Follow လုပ်ပါ', 'th' => 'กดติดตาม', 'en' => 'Follow'];

    public function __construct(private BrandKits $kits, private MusicLibrary $music) {}

    /**
     * @param  array{top?: int, bottom?: int, avoid?: ?string}  $layout  space kept free at the top/bottom
     *                                                                   (platform UI, subtitles) and the
     *                                                                   corner the ZATLAN watermark uses
     */
    public function plan(MediaRun $run, array $settings, string $directory, int $w, int $h, float $duration, array $layout = []): BrandPlan
    {
        $userId = (int) $run->project->user_id;
        $brand = MediaRenderer::planAllows($run, 'brand_logo');
        $kit = $brand ? $this->kits->kit($userId) : null;
        $logo = null;
        $logoSize = null;
        if ($kit?->logo_path && ($settings['brand_mark'] !== 'off' || $settings['brand_outro'])) {
            $source = $this->kits->localLogo($userId);
            if ($source && is_file($source)) {
                $logo = $directory.'/brand-logo.png';
                copy($source, $logo);
                $logoSize = [(int) $kit->logo_width, (int) $kit->logo_height];
            }
        }
        $text = $kit ? trim((string) $kit->handle) : '';
        $music = null;
        if (MediaRenderer::planAllows($run, 'music') && $settings['music_track'] !== '' && $settings['music_volume'] > 0) {
            $music = $this->music->local($settings['music_track']);
        }
        $corner = $settings['brand_corner'];
        if (($layout['avoid'] ?? null) === $corner && $settings['brand_mark'] === 'corner') {
            $corner = str_ends_with($corner, 'r') ? substr($corner, 0, 1).'l' : substr($corner, 0, 1).'r';
        }
        $locale = (string) (User::whereKey($userId)->value('preferred_locale') ?? 'en');
        $design = OutroTemplates::normalize($settings['brand_outro_design'] ?? []);
        $image = null;
        if ($brand && $settings['brand_outro'] && str_starts_with($design['background'], 'image:')) {
            $source = $this->kits->localBackground($userId, substr($design['background'], 6));
            if ($source && is_file($source)) {
                $image = $directory.'/outro-background.'.pathinfo($source, PATHINFO_EXTENSION);
                copy($source, $image);
            } else {
                $design['background'] = 'blur';
            }
        }
        $plan = new BrandPlan(
            mark: $brand ? $settings['brand_mark'] : 'off', corner: $corner, size: $settings['brand_size'], opacity: (float) $settings['brand_opacity'],
            logo: $logo, logoSize: $logoSize, text: $text !== '' ? $text : null,
            outro: $brand && (bool) $settings['brand_outro'], outroDesign: $design, locale: $locale, labels: ['like' => (string) ($kit?->like_label ?? ''), 'follow' => (string) ($kit?->follow_label ?? '')],
            font: is_file(config('media.font_directory').'/Padauk-Regular.ttf') ? config('media.font_directory').'/Padauk-Regular.ttf' : null,
            outroImage: $image,
            music: $music, musicVolume: (float) $settings['music_volume'], duck: (bool) $settings['music_duck'],
            frame: ['w' => $w, 'h' => $h, 'margin' => max(12, (int) round(min($w, $h) * 0.035)), 'top' => (int) ($layout['top'] ?? 0), 'bottom' => (int) ($layout['bottom'] ?? 0)],
        );
        if ($plan->textMark()) {
            file_put_contents($directory.'/brand.ass', $plan->markScript($duration));
        }
        if ($plan->hasOutro()) {
            $card = $plan->card();
            file_put_contents($directory.'/outro-back.ass', $card->back());
            file_put_contents($directory.'/outro.ass', $card->front());
        }
        if ($plan->textMark() || $plan->hasOutro()) {
            $this->fonts($directory);
        }

        return $plan;
    }

    private function fonts(string $directory): void
    {
        if (! is_dir($directory.'/fonts')) {
            mkdir($directory.'/fonts', 0755, true);
        }
        $font = config('media.font_directory').'/Padauk-Regular.ttf';
        if (is_file($font) && ! is_file($directory.'/fonts/'.basename($font))) {
            copy($font, $directory.'/fonts/'.basename($font));
        }
    }
}
