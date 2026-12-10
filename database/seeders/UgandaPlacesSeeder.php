<?php

namespace Database\Seeders;

use App\Models\DeliveryArea;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Uganda's places from the official register SDS and NICE use (D42): Uganda › region › district › county ›
 * sub-county › parish › village, 71,217 villages, about 84,500 places. Read from `database/data/uganda-places.csv.gz`
 * (made once from SDS's `sub_locations.xlsx`: spaces collapsed, regions in title case, one spelling per place under
 * its parent), so no spreadsheet package is needed.
 *
 * Each level is inserted in batches of 500, matched by name under its parent without case (as MySQL compares), so a
 * re-run adds what is missing and renames or removes nothing: it may run on a live system, after the Admin has added
 * or switched off places. Inserts skip model events: nothing to refresh on an empty storefront.
 * php artisan db:seed --class=UgandaPlacesSeeder
 */
class UgandaPlacesSeeder extends Seeder
{
    public const FILE = 'database/data/uganda-places.csv.gz';

    /** The register's levels below the country, as its columns come. */
    public const LEVELS = ['Region', 'District', 'County', 'Sub-county', 'Parish', 'Village'];

    private const BATCH = 500;

    /** Another register file, for tests. */
    public ?string $file = null;

    public function run(): void
    {
        $rows = $this->rows(base_path($this->file ?? self::FILE));
        $country = DeliveryArea::query()->firstOrCreate(['parent_id' => null, 'name' => 'Uganda'], ['level' => 'Country', 'is_active' => true]);

        // Top down: each row carries the id of its place at the level above.
        $parents = array_fill(0, count($rows), $country->id);
        $added = 0;
        foreach (self::LEVELS as $column => $level) {
            $added += $this->level($rows, $parents, $column, $level);
        }

        $this->command?->info('Uganda: '.count($rows)." villages in the register, {$added} places added.");
    }

    /**
     * @return list<list<string>> region, district, county, sub-county, parish, village
     */
    private function rows(string $path): array
    {
        $handle = @gzopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("The register is missing: {$path}.");
        }

        $rows = [];
        $header = true;
        while (($line = gzgets($handle)) !== false) {
            if ($header) {
                $header = false;

                continue;
            }
            $cells = str_getcsv(rtrim($line, "\r\n"), ',', '"', '');
            if (count($cells) === count(self::LEVELS) && trim($cells[5]) !== '') {
                $rows[] = array_map(fn (?string $cell) => trim((string) $cell), $cells);
            }
        }
        gzclose($handle);

        return $rows;
    }

    /**
     * Insert the places of one level that are not there yet, and move each row's parent id down to its place here.
     *
     * @param  list<list<string>>  $rows
     * @param  list<string>  $parents  in: each row's place a level up; out: its place at this level
     *
     * @param-out list<string> $parents
     */
    private function level(array $rows, array &$parents, int $column, string $level): int
    {
        $key = fn (string $parentId, string $name) => $parentId.'|'.mb_strtolower($name);

        // What is already there under these parents.
        $known = [];
        foreach (array_chunk(array_values(array_unique($parents)), 1000) as $chunk) {
            foreach (DB::table('delivery_areas')->whereIn('parent_id', $chunk)->get(['id', 'parent_id', 'name']) as $place) {
                $known[$key((string) $place->parent_id, (string) $place->name)] = (string) $place->id;
            }
        }

        $now = now();
        $pending = [];
        $here = [];
        foreach ($rows as $i => $row) {
            $k = $key($parents[$i], $row[$column]);
            if (! isset($known[$k])) {
                $known[$k] = strtolower((string) Str::ulid());
                $pending[] = ['id' => $known[$k], 'parent_id' => $parents[$i], 'name' => $row[$column], 'level' => $level, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now];
            }
            $here[] = $known[$k];
        }
        $parents = $here;

        foreach (array_chunk($pending, self::BATCH) as $batch) {
            DB::table('delivery_areas')->insert($batch);
        }

        return count($pending);
    }
}
