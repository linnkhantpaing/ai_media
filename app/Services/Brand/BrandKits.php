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

    public const DEFAULTS = ['mark' => 'corner', 'corner' => 'tr', 'size' => 'm', 'opacity' => 0.8, 'outro' => false];

    /** End card background images a customer can keep. */
    public const MAX_BACKGROUNDS = 6;

    public function __construct(private SharedAssets $assets) {}

    public function kit(int $userId): ?BrandKit
    {
        return BrandKit::where('user_id', $userId)->first();
    }

    public function present(User $user): array
    {
        $kit = $this->kit($user->id);
        $locale = in_array($user->preferred_locale, ['my', 'en', 'th'], true) ? $user->preferred_locale : 'en';

        return [
            'logo' => $kit?->logo_path ? ['url' => route('settings.brand.logo', ['v' => substr(md5($kit->logo_path), 0, 10)], absolute: false), 'width' => $kit->logo_width, 'height' => $kit->logo_height] : null,
            'handle' => $kit?->handle ?? '', 'like_label' => $kit?->like_label ?? '', 'follow_label' => $kit?->follow_label ?? '',
            'placeholders' => array_map(fn (array $label): string => $label[$locale] ?? $label['en'], OutroTemplates::LABELS + []),
            'backgrounds' => array_map(fn (array $row): array => ['id' => $row['id'], 'url' => route('settings.brand.background', $row['id'], absolute: false), 'width' => $row['width'], 'height' => $row['height']], $this->backgrounds($kit)),
            'locale' => $locale,
            'templates' => OutroTemplates::catalog($locale),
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
            'outro_design' => OutroTemplates::normalize($stored['outro_design'] ?? null),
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
            'brand_outro_design' => $defaults['outro_design']];
    }

    public function save(User $user, array $data): void
    {
        $kit = BrandKit::firstOrNew(['user_id' => $user->id]);
        $kit->forceFill([
            'handle' => trim((string) ($data['handle'] ?? '')) ?: null,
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

    /** @return list<array{id: string, path: string, profile: ?int, width: int, height: int}> */
    public function backgrounds(?BrandKit $kit): array
    {
        return array_values(array_filter(is_array($kit?->outro_backgrounds) ? $kit->outro_backgrounds : [], fn ($row): bool => is_array($row) && isset($row['id'], $row['path'])));
    }

    /** Stores an end card background (JPEG, up to 1920 px on the long side). */
    public function saveBackground(User $user, UploadedFile $file): void
    {
        $kit = BrandKit::firstOrNew(['user_id' => $user->id]);
        $rows = $this->backgrounds($kit);
        if (count($rows) >= self::MAX_BACKGROUNDS) {
            throw ValidationException::withMessages(['background' => 'You can keep up to '.self::MAX_BACKGROUNDS.' background images. Remove one first.']);
        }
        $info = @getimagesize($file->getRealPath());
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $info[0] < 320 || $info[1] < 320 || $info[0] > 8000 || $info[1] > 8000) {
            throw ValidationException::withMessages(['background' => 'Choose a JPG, PNG or WEBP image at least 320 pixels wide and tall.']);
        }
        $source = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($file->getRealPath()), IMAGETYPE_PNG => @imagecreatefrompng($file->getRealPath()), default => @imagecreatefromwebp($file->getRealPath())
        };
        if (! $source) {
            throw ValidationException::withMessages(['background' => 'This image could not be read.']);
        }
        $factor = min(1, 1920 / max($info[0], $info[1]));
        [$w, $h] = [max(1, (int) round($info[0] * $factor)), max(1, (int) round($info[1] * $factor))];
        $canvas = imagecreatetruecolor($w, $h);
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);
        $temporary = Storage::disk('local')->path('brand-upload-'.Str::uuid().'.jpg');
        imagejpeg($canvas, $temporary, 88);
        imagedestroy($canvas);
        imagedestroy($source);
        $id = Str::lower(Str::random(12));
        $path = 'brand/'.$user->id.'/background-'.$id.'.jpg';
        try {
            $profile = $this->assets->put($path, $temporary, 'image/jpeg');
        } catch (MediaFailure) {
            throw ValidationException::withMessages(['background' => 'The image could not be saved right now. Please try again.']);
        } finally {
            @unlink($temporary);
        }
        $rows[] = ['id' => $id, 'path' => $path, 'profile' => $profile, 'width' => $w, 'height' => $h];
        $kit->forceFill(['outro_backgrounds' => $rows, 'defaults' => self::defaults($kit->defaults)])->save();
    }

    public function removeBackground(User $user, string $id): void
    {
        $kit = $this->kit($user->id);
        $rows = $this->backgrounds($kit);
        $keep = array_values(array_filter($rows, fn (array $row): bool => $row['id'] !== $id));
        if (! $kit || count($keep) === count($rows)) {
            return;
        }
        $kit->forceFill(['outro_backgrounds' => $keep])->save();
        foreach ($rows as $row) {
            if ($row['id'] === $id) {
                $this->assets->delete($row['path'], $row['profile'] ?? null);
            }
        }
    }

    public function localBackground(int $userId, string $id): ?string
    {
        foreach ($this->backgrounds($this->kit($userId)) as $row) {
            if ($row['id'] === $id) {
                try {
                    return $this->assets->local($row['path'], $row['profile'] ?? null);
                } catch (MediaFailure) {
                    return null;
                }
            }
        }

        return null;
    }

    public function backgroundResponse(User $user, string $id): BinaryFileResponse
    {
        $file = $this->localBackground($user->id, $id);
        abort_unless($file && is_file($file), 404);

        return response()->file($file, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=604800, immutable', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Removes the kit, its logo and backgrounds (customer hard delete). */
    public function purge(int $userId): void
    {
        $kit = $this->kit($userId);
        if ($kit) {
            foreach ($this->backgrounds($kit) as $row) {
                $this->assets->delete($row['path'], $row['profile'] ?? null);
            }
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
