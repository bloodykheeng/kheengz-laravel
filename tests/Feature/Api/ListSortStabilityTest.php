<?php

/**
 * Every list ends its sort chain on a unique column, pointing the way the list runs (docs/list-sorting-3-state.md,
 * section 5; taken from SDS, where the rule drifted until it became a test).
 *
 * Here it drifted too: the rule came over in the doc but this test did not, and seven lists shipped without the
 * trailing `orderBy('id', 'desc')`. SQLite happened to return tied rows in the order they were written, so every
 * test passed; MySQL returned the stock movements of one second the other way round (docs/lessons.md in the
 * workspace). A tied row can also show on two pages while another never shows.
 */

use Illuminate\Support\Facades\File;

/** @return array<string, string> controller file => source */
function apiControllerSources(): array
{
    $sources = [];
    foreach (File::allFiles(app_path('Http/Controllers/Api/V1')) as $file) {
        if ($file->getExtension() === 'php') {
            $sources[$file->getFilename()] = $file->getContents();
        }
    }

    return $sources;
}

it('finds the controllers to check, so an empty pass cannot look like a green one', function () {
    $sorted = array_filter(apiControllerSources(), fn (string $s) => str_contains($s, 'defaultSort('));

    expect(count($sorted))->toBeGreaterThanOrEqual(8);
});

it('ends every sort chain on the id, after the default sort and descending', function () {
    $offenders = [];
    foreach (apiControllerSources() as $name => $source) {
        $defaults = preg_match_all('/defaultSort\(/', $source, $d, PREG_OFFSET_CAPTURE);
        if ($defaults === 0) {
            continue;
        }
        preg_match_all("/->orderBy\('(?:[a-z_]+\.)?id', 'desc'\)/", $source, $ties, PREG_OFFSET_CAPTURE);

        // Each default sort is followed by its own tie-break (an orderBy chained before defaultSort would become the
        // primary sort while the code still reads as if the default were in charge).
        foreach ($d[0] as [, $at]) {
            $after = array_filter($ties[0], fn (array $tie) => $tie[1] > $at);
            if ($after === []) {
                $offenders[] = $name;
                break;
            }
        }

        if (preg_match("/->orderBy\('(?:[a-z_]+\.)?id'(?:, 'asc')?\)/", $source) === 1) {
            $offenders[] = "{$name} (ascending)";
        }
    }

    expect($offenders)->toBe([], implode(', ', $offenders).
        " must end each list on ->orderBy('id', 'desc') after defaultSort(). See docs/list-sorting-3-state.md section 5.");
});
