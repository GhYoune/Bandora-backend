<?php

namespace App\Services\Audio;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Cuts one full Listening recording into its parts with ffmpeg (stream copy: fast, no quality loss),
 * and measures recordings with ffprobe so the teacher never types a length.
 */
class RecordingSplitter
{
    private const DISK = 'public';

    private static ?bool $available = null;

    private const MISSING_TOOLS = 'The server cannot process audio: ffmpeg/ffprobe is not installed or cannot be run by PHP. '
        .'Install ffmpeg on the server (then reload PHP), or upload one file per part instead of a full recording.';

    /**
     * @param  list<float>  $starts  start of each part in seconds; the first is usually 0
     * @return list<array{path: string, duration: float}>
     */
    public function split(string $path, array $starts): array
    {
        $source = $this->localPath($path);
        if ($source === null) {
            Log::warning('Recording not found on the public disk.', [
                'path' => $path,
                'public_root' => Storage::disk(self::DISK)->path(''),
            ]);
            throw ValidationException::withMessages([
                'form.recording.file' => 'The uploaded recording could not be found on the server. Upload it again.',
            ]);
        }
        if (@filesize($source) === 0) {
            throw ValidationException::withMessages([
                'form.recording.file' => 'The uploaded recording is empty. Upload it again.',
            ]);
        }
        $this->ensureTools();

        $total = $this->duration($path);
        if ($total === null) {
            Log::warning('Recording could not be read by ffprobe/ffmpeg.', ['path' => $path, 'source' => $source]);
            throw ValidationException::withMessages([
                'form.recording.file' => 'This recording could not be read. Try another file (MP3 or M4A).',
            ]);
        }

        foreach ($starts as $i => $start) {
            if ($start >= $total || ($i > 0 && $start <= $starts[$i - 1])) {
                throw ValidationException::withMessages(['form.recording.part'.max(2, $i + 1) => sprintf(
                    'The start times must go up and stay inside the recording (%s long).', self::clock($total),
                )]);
            }
        }

        // Keep the original extension when the stored path has one; some temporary paths do not.
        $ext = strtolower(pathinfo((string) (parse_url($path, PHP_URL_PATH) ?: $path), PATHINFO_EXTENSION));
        $ext = $ext ?: (strtolower(pathinfo($source, PATHINFO_EXTENSION)) ?: 'mp3');
        $base = 'tests/audio/'.Str::uuid();
        $parts = [];
        foreach ($starts as $i => $start) {
            $end = $starts[$i + 1] ?? $total;
            $out = "{$base}-part".($i + 1).".{$ext}";
            Storage::disk(self::DISK)->makeDirectory(dirname($out));
            $this->ffmpeg(['-ss', (string) $start, '-to', (string) $end, '-i', $source, '-map', '0:a', '-c', 'copy', Storage::disk(self::DISK)->path($out)]);
            $parts[] = ['path' => $out, 'duration' => round($this->duration($out) ?? ($end - $start), 1)];
        }

        return $parts;
    }

    /** Length in seconds, or null when the file cannot be read. */
    public function duration(string $path): ?float
    {
        $file = $this->localPath($path);
        if ($file === null) {
            return null;
        }

        // Most formats expose the length at container level.
        $duration = $this->positiveNumber($this->probe(['-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $file]));
        if ($duration !== null) {
            return $duration;
        }

        // Some MP3s only report the length per stream; take the longest.
        $streams = $this->probe(['-show_entries', 'stream=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $file]);
        if ($streams !== null) {
            $durations = array_values(array_filter(array_map(fn ($v) => $this->positiveNumber($v), preg_split('/\r?\n/', $streams) ?: [])));
            if ($durations) {
                return max($durations);
            }
        }

        // Fallback: parse ffmpeg's own banner output (works even when ffprobe reports N/A).
        try {
            $result = Process::timeout(60)->run([$this->ffmpegBin(), '-hide_banner', '-i', $file, '-f', 'null', '-']);
            $text = $result->output()."\n".$result->errorOutput();
            if (preg_match('/Duration:\s*(\d+):(\d+):(\d+(?:\.\d+)?)/', $text, $m)) {
                $seconds = ((int) $m[1] * 3600) + ((int) $m[2] * 60) + (float) $m[3];
                if ($seconds > 0) {
                    return $seconds;
                }
            }
        } catch (Throwable $e) {
            Log::warning('ffmpeg could not measure the recording: '.$e->getMessage());
        }

        return null;
    }

    private function positiveNumber(mixed $value): ?float
    {
        $value = trim((string) $value);
        if ($value === '' || strtolower($value) === 'n/a' || ! is_numeric($value)) {
            return null;
        }
        $number = (float) $value;

        return $number > 0 ? $number : null;
    }

    public static function available(): bool
    {
        return self::$available ??= self::detectAvailable();
    }

    private static function detectAvailable(): bool
    {
        try {
            $ffmpeg = (string) config('bandora.ffmpeg_path', 'ffmpeg');
            $ffprobe = (string) config('bandora.ffprobe_path', 'ffprobe');

            return Process::timeout(10)->run([$ffmpeg, '-version'])->successful()
                && Process::timeout(10)->run([$ffprobe, '-version'])->successful();
        } catch (Throwable) {
            return false;
        }
    }

    /** "7:42", "1:02:05" or "462" → seconds. */
    public static function seconds(mixed $value): ?float
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return (float) $value;
        }
        if (! preg_match('/^(\d+):([0-5]?\d(?:\.\d+)?)$|^(\d+):([0-5]?\d):([0-5]?\d(?:\.\d+)?)$/', $value, $m)) {
            return null;
        }

        return isset($m[3]) && $m[3] !== '' ? $m[3] * 3600 + $m[4] * 60 + (float) $m[5] : $m[1] * 60 + (float) $m[2];
    }

    public static function clock(float $seconds): string
    {
        $s = (int) round($seconds);

        return $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
    }

    /** Turn the form value into an absolute file path, whether it is disk-relative, absolute or a URL. */
    private function localPath(string $path): ?string
    {
        $path = trim($path);
        if ($path === '') {
            return null;
        }

        if (is_file($path)) {
            return $path;
        }

        $relative = $path;
        if (preg_match('~^https?://~i', $relative)) {
            $relative = (string) (parse_url($relative, PHP_URL_PATH) ?: '');
        }
        $relative = ltrim(str_replace('\\', '/', $relative), '/');
        foreach (['storage/', 'public/'] as $prefix) {
            if (str_starts_with($relative, $prefix)) {
                $relative = substr($relative, strlen($prefix));
            }
        }

        $candidates = [
            Storage::disk(self::DISK)->path($relative),
            storage_path('app/public/'.$relative),
            public_path($relative),
            public_path('storage/'.$relative),
        ];

        foreach (array_unique($candidates) as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function ensureTools(): void
    {
        if (! self::available()) {
            throw ValidationException::withMessages(['form.recording.file' => self::MISSING_TOOLS]);
        }
    }

    /** Runs ffprobe and returns its trimmed output, or null when it fails. */
    private function probe(array $args): ?string
    {
        try {
            $result = Process::timeout(60)->run([$this->ffprobeBin(), '-v', 'error', ...$args]);
        } catch (Throwable $e) {
            Log::warning('ffprobe could not be started: '.$e->getMessage());

            return null;
        }

        if ($result->failed()) {
            Log::warning('ffprobe could not read the recording.', ['error' => Str::limit(trim($result->errorOutput()), 500)]);

            return null;
        }

        return trim($result->output());
    }

    private function ffmpeg(array $args): void
    {
        try {
            $result = Process::timeout(300)->run([$this->ffmpegBin(), '-hide_banner', '-loglevel', 'error', '-y', ...$args]);
        } catch (Throwable $e) {
            Log::warning('ffmpeg could not be started: '.$e->getMessage());
            throw ValidationException::withMessages(['form.recording.file' => self::MISSING_TOOLS]);
        }

        if (! $result->failed()) {
            return;
        }
        throw ValidationException::withMessages([
            'form.recording.file' => 'The recording could not be cut into parts: '.Str::limit(trim($result->errorOutput()), 200),
        ]);
    }

    private function ffmpegBin(): string
    {
        return (string) config('bandora.ffmpeg_path', 'ffmpeg');
    }

    private function ffprobeBin(): string
    {
        return (string) config('bandora.ffprobe_path', 'ffprobe');
    }
}
