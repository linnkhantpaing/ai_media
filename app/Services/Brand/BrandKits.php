<?php

namespace App\Services\Brand;

use App\Exceptions\MediaFailure;
use App\Models\BrandKit;
use App\Models\User;
use App\Services\Media\SharedAssets;
use App\Support\MediaSettings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * A customer's Brand Kit: their logo (stored once, used on every export), channel name,
 * outro card text and the default way the mark is placed on new projects.
 */
class BrandKits
{
    public const LOGO_MAX_SIDE = 1024;

    public const DEFAULTS = ['mark' => 'corner', 'corner' => 'tr', 'size' => 'm', 'opacity' => 0.8, 'outro' => false, 'outro_style' => 'pop', 'outro_color' => '#FFD400'];

    public function __construct(private SharedAssets $assets) {}

    public function kit(int $userId): ?BrandKit
    {
        return BrandKit::where('user_id', $userId)->first();
    }

    public function present(User $user): array
    {
        $kit = $this->kit($user->id);

        return [
            'logo' => $kit?->logo_path ? ['url' => route('settings.brand.logo', ['v' => substr(md5($kit->logo_path), 0, 10)], absolute: false), 'width' => $kit->logo_width, 'height' => $kit->logo_height] : null,
            'handle' => $kit?->handle ?? '', 'outro_text' => $kit?->outro_text ?? '', 'like_label' => $kit?->like_label ?? '', 'follow_label' => $kit?->follow_label ?? '',
            'placeholders' => ['outro_text' => BrandComposer::OUTRO_LINES[$locale = (string) ($user->preferred_locale ?? 'en')] ?? BrandComposer::OUTRO_LINES['en'],
                'like_label' => BrandComposer::LIKE[$locale] ?? BrandComposer::LIKE['en'], 'follow_label' => BrandComposer::FOLLOW[$locale] ?? BrandComposer::FOLLOW['en']],
            'defaults' => self::defaults($kit?->defaults),
        ];
    }

    public static function defaults(?array $stored): array
    {
        $stored = is_array($stored) ? $stored : [];

        return [
            'mark' => in_array($stored['mark'] ?? null, MediaSettings::BRAND_MARKS, true) ? $stored['mark'] : self::DEFAULTS['mark'],
            'corner' => in_array($stored['corner'] ?? null, MediaSettings::BRAND_CORNERS, true) ? $stored['corner'] : self::DEFAULTS['corner'],
            'size' => in_array($stored['size'] ?? null, MediaSettings::BRAND_SIZES, true) ? $stored['size'] : self::DEFAULTS['size'],
            'opacity' => isset($stored['opacity']) && is_numeric($stored['opacity']) ? max(0.1, min(1, (float) $stored['opacity'])) : self::DEFAULTS['opacity'],
            'outro' => (bool) ($stored['outro'] ?? self::DEFAULTS['outro']),
            'outro_style' => in_array($stored['outro_style'] ?? null, OutroCard::STYLES, true) ? $stored['outro_style'] : self::DEFAULTS['outro_style'],
            'outro_color' => preg_match('/^#[0-9A-Fa-f]{6}$/', (string) ($stored['outro_color'] ?? '')) ? strtoupper($stored['outro_color']) : self::DEFAULTS['outro_color'],
        ];
    }

    /** Settings a new project starts with: the kit's choices once a logo or channel name exists. */
    public function projectDefaults(User $user): array
    {
        $kit = $this->kit($user->id);
        if (! $kit || (! $kit->logo_path && trim((string) $kit->handle) === '')) {
            return [];
        }
        $defaults = self::defaults($kit->defaults);

        return ['brand_mark' => $defaults['mark'], 'brand_corner' => $defaults['corner'], 'brand_size' => $defaults['size'], 'brand_opacity' => $defaults['opacity'], 'brand_outro' => $defaults['outro'],
            'brand_outro_style' => $defaults['outro_style'], 'brand_outro_color' => $defaults['outro_color']];
    }

    public function save(User $user, array $data): void
    {
        $kit = BrandKit::firstOrNew(['user_id' => $user->id]);
        $kit->forceFill([
            'handle' => trim((string) ($data['handle'] ?? '')) ?: null,
            'outro_text' => trim((string) ($data['outro_text'] ?? '')) ?: null,
            'like_label' => trim((string) ($data['like_label'] ?? '')) ?: null,
            'follow_label' => trim((string) ($data['follow_label'] ?? '')) ?: null,
            'defaults' => self::defaults($data['defaults'] ?? []),
        ])->save();
    }

    public function saveLogo(User $user, UploadedFile $file): void
    {
        $info = @getimagesize($file->getRealPath());
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $info[0] < 32 || $info[1] < 32 || $info[0] > 6000 || $info[1] > 6000) {
            throw ValidationException::withMessages(['logo' => 'Choose a PNG, JPG or WEBP image between 32 and 6000 pixels. A PNG with a transparent background looks best.']);
        }
        [$contents, $width, $height] = $this->normalize($file->getRealPath(), $info[2]);
        $temporary = Storage::disk('local')->path('brand-upload-'.Str::uuid().'.png');
        file_put_contents($temporary, $contents);
        try {
            $path = 'brand/'.$user->id.'/logo-'.Str::lower(Str::random(12)).'.png';
            try {
                $profile = $this->assets->put($path, $temporary, 'image/png');
            } catch (MediaFailure) {
                throw ValidationException::withMessages(['logo' => 'The logo could not be saved right now. Please try again.']);
            }
        } finally {
            @unlink($temporary);
        }
        $kit = BrandKit::firstOrNew(['user_id' => $user->id]);
        $old = [$kit->logo_path, $kit->logo_profile_id];
        $kit->forceFill(['logo_path' => $path, 'logo_profile_id' => $profile, 'logo_width' => $width, 'logo_height' => $height, 'logo_bytes' => strlen($contents),
            'defaults' => self::defaults($kit->defaults)])->save();
        $this->assets->delete($old[0], $old[1]);
    }

    public function removeLogo(User $user): void
    {
        $kit = $this->kit($user->id);
        if (! $kit?->logo_path) {
            return;
        }
        $old = [$kit->logo_path, $kit->logo_profile_id];
        $kit->forceFill(['logo_path' => null, 'logo_profile_id' => null, 'logo_width' => null, 'logo_height' => null, 'logo_bytes' => null])->save();
        $this->assets->delete($old[0], $old[1]);
    }

    /** Removes the kit and its logo file (customer hard delete). */
    public function purge(int $userId): void
    {
        $kit = $this->kit($userId);
        if ($kit) {
            $this->assets->delete($kit->logo_path, $kit->logo_profile_id);
            $kit->delete();
        }
    }

    /** Local copy of the customer's logo for rendering, or null when there is none. */
    public function localLogo(int $userId): ?string
    {
        $kit = $this->kit($userId);
        if (! $kit?->logo_path) {
            return null;
        }

        return $this->assets->local($kit->logo_path, $kit->logo_profile_id);
    }

    public function logoResponse(User $user): BinaryFileResponse
    {
        try {
            $file = $this->localLogo($user->id);
        } catch (MediaFailure) {
            $file = null;
        }
        abort_unless($file && is_file($file), 404);

        return response()->file($file, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, max-age=604800, immutable', 'X-Content-Type-Options' => 'nosniff']);
    }

    /**
     * Re-encodes the logo as PNG (keeping transparency), trims fully transparent margins so the
     * logo sits exactly in the corner, and limits the longest side.
     *
     * @return array{0: string, 1: int, 2: int}
     */
    private function normalize(string $path, int $type): array
    {
        $source = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path), IMAGETYPE_PNG => @imagecreatefrompng($path), default => @imagecreatefromwebp($path),
        };
        if (! $source) {
            throw ValidationException::withMessages(['logo' => 'This image could not be read.']);
        }
        $width = imagesx($source);
        $height = imagesy($source);
        $factor = min(1, self::LOGO_MAX_SIDE / max($width, $height));
        $w = max(1, (int) round($width * $factor));
        $h = max(1, (int) round($height * $factor));
        $canvas = imagecreatetruecolor($w, $h);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 0, 0, 0, 127));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $w, $h, $width, $height);
        imagedestroy($source);
        [$left, $top, $right, $bottom] = $this->bounds($canvas, $w, $h);
        if ($right - $left + 1 < 8 || $bottom - $top + 1 < 8) {
            imagedestroy($canvas);
            throw ValidationException::withMessages(['logo' => 'This image looks empty. Choose a logo with visible content.']);
        }
        if ($left > 0 || $top > 0 || $right < $w - 1 || $bottom < $h - 1) {
            $cropped = imagecrop($canvas, ['x' => $left, 'y' => $top, 'width' => $right - $left + 1, 'height' => $bottom - $top + 1]);
            imagedestroy($canvas);
            $canvas = $cropped;
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            [$w, $h] = [imagesx($canvas), imagesy($canvas)];
        }
        ob_start();
        imagepng($canvas, null, 6);
        $contents = (string) ob_get_clean();
        imagedestroy($canvas);

        return [$contents, $w, $h];
    }

    /** @return array{0: int, 1: int, 2: int, 3: int} visible area (left, top, right, bottom) */
    private function bounds(\GdImage $image, int $w, int $h): array
    {
        $left = $w;
        $top = $h;
        $right = -1;
        $bottom = -1;
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                if (((imagecolorat($image, $x, $y) >> 24) & 0x7F) < 120) {
                    $left = min($left, $x);
                    $right = max($right, $x);
                    $top = min($top, $y);
                    $bottom = max($bottom, $y);
                }
            }
        }

        return $right < 0 ? [0, 0, -1, -1] : [$left, $top, $right, $bottom];
    }
}
