<?php

namespace Database\Seeders;

use App\Enums\Skill;
use App\Models\Test;
use App\Services\Tests\TestWorkbook;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Imports every filled workbook in `Test make/filled-ielts*-test1/` as a Test.
 *
 * The workbooks are the same files the admin uploads through "New test from spreadsheet"; this
 * seeder only supplies the media map and the admin-only fields (source, sort, publication).
 * It is idempotent: a second run updates the matching tests instead of duplicating them.
 */
class IeltsWorkbookSeeder extends Seeder
{
    private const MEDIA_EXTENSIONS = ['png', 'jpg', 'jpeg', 'webp', 'mp3', 'm4a', 'wav', 'ogg'];

    private const SKILL_ORDER = [Skill::Listening->value => 0, Skill::Reading->value => 1, Skill::Writing->value => 2, Skill::Speaking->value => 3];

    public function run(): void
    {
        $root = base_path('Test make');
        $folders = array_values(array_filter(glob($root.'/filled-ielts*-test1') ?: [], 'is_dir'));
        sort($folders, SORT_NATURAL);

        if (! $folders) {
            $this->command?->warn('No filled IELTS workbook folders found in '.$root.'. Skipping IELTS import.');

            return;
        }

        $workbook = app(TestWorkbook::class);
        $imported = 0;
        $failures = [];

        foreach ($folders as $folder) {
            $media = $this->publishMedia($folder);

            foreach ($this->workbooks($folder) as $path) {
                $name = basename($path);

                try {
                    $result = $workbook->parse($workbook->read($path), $media);
                } catch (\Throwable $e) {
                    $failures[] = "{$folder}/{$name}: {$e->getMessage()}";

                    continue;
                }

                if ($result['errors']) {
                    $lines = array_map(fn (array $e) => "  {$e['sheet']} row {$e['row']}: {$e['message']}", $result['errors']);
                    $failures[] = "{$folder}/{$name}:\n".implode("\n", $lines);

                    continue;
                }

                $values = $result['data'];
                $skill = Skill::from($values['skill']);
                [$book, $testNumber, $skillName] = $this->parts($name);
                $values['source'] = $this->source($values['title'], $folder);
                $values['sort'] = 100 * $book + 10 * ($testNumber - 1) + (self::SKILL_ORDER[$skillName] ?? 9);

                // Listening has no recordings in these workbooks, so Test::problemsFor() will
                // always keep it as a draft. The other three skills are ready to publish.
                $values['is_published'] = $skill !== Skill::Listening
                    && ! Test::problemsFor($skill, $values['form']);

                Test::updateOrCreate(
                    ['source' => $values['source'], 'skill' => $skill, 'title' => $values['title']],
                    $values,
                );
                $imported++;
            }
        }

        if ($failures) {
            throw new RuntimeException("IELTS workbook import failed:\n".implode("\n\n", $failures));
        }

        $this->command?->info("Imported {$imported} IELTS tests from ".count($folders).' workbook folders.');
    }

    /** @return list<string> */
    private function workbooks(string $folder): array
    {
        $files = array_values(array_filter(
            glob($folder.'/*.xlsx') ?: [],
            fn (string $path) => (bool) preg_match('/^ielts\d+-test\d+-(listening|reading|writing|speaking)-filled\.xlsx$/i', basename($path)),
        ));

        usort($files, function (string $a, string $b) {
            [$bookA, $testA, $skillA] = $this->parts(basename($a));
            [$bookB, $testB, $skillB] = $this->parts(basename($b));

            return [$bookA, $testA, self::SKILL_ORDER[$skillA] ?? 9]
                <=> [$bookB, $testB, self::SKILL_ORDER[$skillB] ?? 9];
        });

        return $files;
    }

    /** @return array{0: int, 1: int, 2: string} */
    private function parts(string $name): array
    {
        preg_match('/^ielts(\d+)-test(\d+)-(listening|reading|writing|speaking)/i', $name, $m);

        return [(int) ($m[1] ?? 0), (int) ($m[2] ?? 0), strtolower($m[3] ?? '')];
    }

    private function source(string $title, string $folder): string
    {
        $label = Str::before($title, ' - ');

        return $label !== '' ? trim($label) : basename($folder);
    }

    /**
     * Copy sibling images/audio onto the public disk and map the names used in the workbooks to
     * their stored paths. Files already there are left untouched so re-seeding is cheap.
     *
     * @return array<string, string> lower-case file name → path on the public disk
     */
    private function publishMedia(string $folder): array
    {
        $media = [];
        // Two books can use the same picture name (e.g. test4-listening-map.png); keep them apart.
        preg_match('/filled-(ielts\d+)/', basename($folder), $matches);
        $slug = $matches[1] ?? Str::slug(basename($folder));

        foreach (glob($folder.'/*') ?: [] as $file) {
            if (! is_file($file)) {
                continue;
            }
            $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            if (! in_array($extension, self::MEDIA_EXTENSIONS, true)) {
                continue;
            }

            $directory = in_array($extension, ['mp3', 'm4a', 'wav', 'ogg'], true) ? 'tests/audio' : 'tests/images';
            $path = $directory.'/'.$slug.'/'.basename($file);
            if (! Storage::disk('public')->exists($path)) {
                $contents = file_get_contents($file);
                if ($contents === false) {
                    throw new RuntimeException("Could not read media file {$file}.");
                }
                Storage::disk('public')->put($path, $contents, 'public');
            }

            $media[strtolower(basename($file))] = $path;
        }

        return $media;
    }
}
