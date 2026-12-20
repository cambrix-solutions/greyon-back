<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Feature;
use App\Models\Hotel;
use App\Models\Location;
use App\Models\Package;
use App\Models\Role;
use Tests\TestCase;

class HotelLocationFilterTest extends TestCase
{
    private const JSON = ['Accept' => 'application/json'];

    private Location $pp;

    private Location $kampot;

    private Hotel $ppHotel;

    private Hotel $kampotHotel;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            '0001_01_01_000003_create_admins_table',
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
            '2026_09_15_000001_create_locations_table',
            '2026_09_30_000100_add_phone_and_email_to_locations_table',
            '2026_09_16_000002_add_created_by_admin_id_to_locations_table',
            '2026_09_15_000002_create_hotels_table',
            '2026_09_24_000100_add_map_embed_url_to_hotels_table',
            '2026_09_30_000200_add_property_type_and_star_rating_to_hotels_table',
            '2026_09_30_000400_add_area_to_hotels_table',
            '2026_09_30_000300_add_nearby_landmarks_to_hotels_table',
            '2026_10_05_000100_create_services_table',
            '2026_10_05_000200_create_hotel_service_table',
            '2026_10_05_000300_create_products_table',
            '2026_10_05_000400_create_hotel_product_table',
        ] as $file) {
            (require database_path("migrations/$file.php"))->up();
        }

        Role::create(['name' => 'admin', 'is_global' => true, 'scope' => 'none']);
        Role::create(['name' => 'manager', 'is_global' => false, 'scope' => 'location']);
        Feature::create(['key' => 'hotels', 'label' => 'Hotels', 'category' => 'admin', 'sort_order' => 0]);

        $this->pp = Location::create(['name' => 'Phnom Penh', 'slug' => 'phnom-penh', 'status' => 'published']);
        $this->kampot = Location::create(['name' => 'Kampot', 'slug' => 'kampot', 'status' => 'published']);
        $this->ppHotel = Hotel::create(['location_id' => $this->pp->id, 'name' => 'Greyon PP', 'slug' => 'greyon-pp', 'status' => 'published']);
        $this->kampotHotel = Hotel::create(['location_id' => $this->kampot->id, 'name' => 'Greyon Kampot', 'slug' => 'greyon-kampot', 'status' => 'published']);
    }

    private function orgAdmin(): Admin
    {
        $package = Package::create(['name' => 'Org admin', 'is_system' => true]);
        $package->roles()->sync([Role::where('name', 'admin')->value('id')]);
        $package->features()->sync(Feature::where('key', 'hotels')->pluck('id'));

        $admin = Admin::factory()->create();
        $admin->packages()->sync([$package->id => ['location_ids' => null, 'hotel_ids' => null]]);

        return $admin;
    }

    public function test_hotels_index_filters_by_location_id_for_invite_form(): void
    {
        $this->actingAs($this->orgAdmin(), 'admin')
            ->getJson('/admin/hotels?locationId='.$this->pp->id, self::JSON)
            ->assertOk()
            ->assertJsonCount(1, 'hotels')
            ->assertJsonPath('hotels.0.id', $this->ppHotel->id);

        $this->actingAs($this->orgAdmin(), 'admin')
            ->getJson('/admin/hotels?locationId='.$this->kampot->id, self::JSON)
            ->assertOk()
            ->assertJsonCount(1, 'hotels')
            ->assertJsonPath('hotels.0.id', $this->kampotHotel->id);

        $this->actingAs($this->orgAdmin(), 'admin')
            ->getJson('/admin/hotels', self::JSON)
            ->assertOk()
            ->assertJsonCount(2, 'hotels');
    }
}
