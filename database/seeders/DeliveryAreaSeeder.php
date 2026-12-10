<?php

namespace Database\Seeders;

use App\Models\DeliveryArea;
use Illuminate\Database\Seeder;

/**
 * The first list of delivery areas (D40): Kampala's suburbs, the busy parts of Wakiso and Mukono, and the big towns
 * buses reach. The Admin keeps it after this (Delivery areas screen). Adds what is missing, never removes or renames,
 * so it may run on a live system. php artisan db:seed --class=DeliveryAreaSeeder
 */
class DeliveryAreaSeeder extends Seeder
{
    /** Region => areas, in the order buyers see them. */
    public const AREAS = [
        'Kampala' => [
            'City centre', 'Kikuubo', 'Nakasero', 'Kololo', 'Bugolobi', 'Mbuya', 'Naguru', 'Ntinda', 'Kiwatule', 'Kisaasi',
            'Kyanja', 'Bukoto', 'Kamwokya', 'Kitintale', 'Luzira', 'Mutungo', 'Muyenga', 'Kabalagala', 'Kansanga', 'Ggaba',
            'Munyonyo', 'Nsambya', 'Kibuli', 'Makindye', 'Mengo', 'Rubaga', 'Nateete', 'Kasubi', 'Wandegeya', 'Makerere',
            'Mulago', 'Kawempe', 'Bwaise', 'Kalerwe',
        ],
        'Wakiso' => [
            'Kira', 'Najjera', 'Namugongo', 'Kyaliwajjala', 'Bweyogerere', 'Kireka', 'Gayaza', 'Kasangati', 'Matugga',
            'Nansana', 'Wakiso town', 'Kajjansi', 'Kitende', 'Abayita Ababiri', 'Entebbe',
        ],
        'Mukono' => ['Seeta', 'Mukono town', 'Namanve', 'Goma'],
        'Other towns' => ['Jinja', 'Masaka', 'Mbarara', 'Mbale', 'Gulu', 'Lira', 'Fort Portal', 'Hoima', 'Arua', 'Kasese'],
    ];

    public function run(): void
    {
        foreach (self::AREAS as $regionName => $areas) {
            $region = DeliveryArea::query()->firstOrCreate(['parent_id' => null, 'name' => $regionName], ['is_active' => true]);
            foreach ($areas as $name) {
                DeliveryArea::query()->firstOrCreate(['parent_id' => $region->id, 'name' => $name], ['is_active' => true]);
            }
        }

        $this->command?->info('Delivery areas: '.DeliveryArea::query()->whereNotNull('parent_id')->count().' areas in '.count(self::AREAS).' regions.');
    }
}
