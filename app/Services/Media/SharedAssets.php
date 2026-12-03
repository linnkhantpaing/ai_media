<?php

namespace App\Services\Media;

use App\Exceptions\MediaFailure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Small files every server needs (brand logos, background music). They live in the configured
 * media storage (R2 in production) so any worker server can render with them; each server keeps
 * a local copy in asset-cache/ and checks it against the stored size before use.
 */
class SharedAssets
{
    public const CACHE = 'asset-cache';

    public function __construct(private StorageSettings $storage) {}

    /** Stores a local file under $relative and returns the storage profile it was written to. */
    public function put(string $relative, string $file, string $mime): int
    {
        $this->guard($relative);
        $profile = $this->storage->capture();
        $stream = fopen($file, 'rb');
        try {
            if (! $this->storage->filesystem($profile)->writeStream($relative, $stream, ['visibility' => 'private', 'ContentType' => $mime])) {
                throw new MediaFailure('storage_unavailable', true);
            }
        } catch (MediaFailure $failure) {
            throw $failure;
        } catch (Throwable) {
            throw new MediaFailure('storage_unavailable', true);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $profile;
    }

    /** Local path of a stored asset, fetched from storage on first use by this server. */
    public function local(string $relative, ?int $profile): string
    {
        $this->guard($relative);
        $local = Storage::disk('local');
        $disk = $this->storage->filesystem($profile, 'local');
        if ($disk === $local) {
            if (! $local->exists($relative)) {
                throw new MediaFailure('source_missing');
            }

            return $local->path($relative);
        }
        $cached = self::CACHE.'/'.$relative;

        return Cache::lock('asset-cache:'.hash('sha256', $relative), 120)->block(30, function () use ($local, $disk, $relative, $cached): string {
            try {
                $size = $disk->size($relative);
                if ($local->exists($cached) && $local->size($cached) === $size) {
                    return $local->path($cached);
                }
                $stream = $disk->readStream($relative);
                if (! is_resource($stream) || ! $local->put($cached.'.partial', $stream)) {
                    throw new MediaFailure('storage_unavailable', true);
                }
                if (is_resource($stream)) {
                    fclose($stream);
                }
                if ($local->size($cached.'.partial') !== $size) {
                    $local->delete($cached.'.partial');
                    throw new MediaFailure('storage_verification_failed', true);
                }
                $local->delete($cached);
                $local->move($cached.'.partial', $cached);

                return $local->path($cached);
            } catch (MediaFailure $failure) {
                throw $failure;
            } catch (Throwable) {
                throw new MediaFailure('storage_unavailable', true);
            }
        });
    }

    public function delete(?string $relative, ?int $profile): void
    {
        if (! $relative) {
            return;
        }
        try {
            $this->guard($relative);
            $this->storage->filesystem($profile, 'local')->delete($relative);
            Storage::disk('local')->delete(self::CACHE.'/'.$relative);
        } catch (Throwable $error) {
            report($error);
        }
    }

    private function guard(string $relative): void
    {
        if (! preg_match('#^(brand|music)/[A-Za-z0-9/_.-]+$#', $relative) || str_contains($relative, '..')) {
            throw new MediaFailure('source_missing');
        }
    }
}
