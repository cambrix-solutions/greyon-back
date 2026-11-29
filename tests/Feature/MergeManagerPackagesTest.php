<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Package;
use Tests\TestCase;

class MergeManagerPackagesTest extends TestCase
{
    // Same trimmed table set as CustomRoleTest: the full migrations are MySQL only.
    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            '0001_01_01_000003_create_admins_table',
            '2026_09_23_000001_add_created_by_admin_id_to_admins_table',
            '2026_09_14_000003_create_roles_table',
            '2026_09_14_000004_create_features_table',
            '2026_09_14_000005_create_packages_table',
            '2026_09_14_000006_create_package_role_table',
            '2026_09_14_000007_create_package_feature_table',
            '2026_11_20_000400_add_actions_to_package_feature_table',
            '2026_09_14_000008_create_admin_package_table',
            '2026_09_16_000001_create_package_limits_table',
            '2026_09_16_000003_create_permissions_table',
            '2026_09_16_000004_create_package_permission_table',
            '2026_11_15_000100_add_created_by_admin_id_to_packages_table',
        ] as $file) {
            (require database_path("migrations/$file.php"))->up();
        }
    }

    private function city(string $name): Package
    {
        return Package::create(['name' => "Manager · $name", 'is_system' => true]);
    }

    public function test_city_manager_packages_merge_into_one_and_keep_destinations(): void
    {
        $pp = $this->city('Phnom Penh');
        $kp = $this->city('Kampot');
        $sv = $this->city('Sihanoukville');
        $other = Package::create(['name' => 'Front desk', 'is_system' => false]);

        $a = Admin::factory()->create();
        $b = Admin::factory()->create();
        $c = Admin::factory()->create();

        $a->packages()->attach($pp->id, ['location_ids' => [1], 'hotel_ids' => null]);
        $b->packages()->attach($kp->id, ['location_ids' => [2], 'hotel_ids' => null]);
        // One person holding two city seats ends with one seat and both destinations.
        $c->packages()->attach($pp->id, ['location_ids' => [1], 'hotel_ids' => null]);
        $c->packages()->attach($sv->id, ['location_ids' => [3], 'hotel_ids' => null]);
        $c->packages()->attach($other->id, ['location_ids' => null, 'hotel_ids' => [9]]);

        (require database_path('migrations/2026_11_29_000100_merge_city_manager_packages.php'))->up();

        $manager = Package::where('name', 'Manager')->sole();
        $this->assertSame(1, Package::where('name', 'like', 'Manager%')->count());

        $this->assertSame([1], $a->packages()->where('packages.id', $manager->id)->first()->pivot->location_ids);
        $this->assertSame([2], $b->packages()->where('packages.id', $manager->id)->first()->pivot->location_ids);

        $seat = $c->packages()->where('packages.id', $manager->id)->get();
        $this->assertCount(1, $seat);
        $this->assertEqualsCanonicalizing([1, 3], $seat->first()->pivot->location_ids);

        // Other roles are untouched.
        $this->assertSame([9], $c->packages()->where('packages.id', $other->id)->first()->pivot->hotel_ids);
    }

    public function test_running_it_with_nothing_to_merge_changes_nothing(): void
    {
        $manager = Package::create(['name' => 'Manager', 'is_system' => true]);

        (require database_path('migrations/2026_11_29_000100_merge_city_manager_packages.php'))->up();

        $this->assertSame([$manager->id], Package::pluck('id')->all());
    }
}
