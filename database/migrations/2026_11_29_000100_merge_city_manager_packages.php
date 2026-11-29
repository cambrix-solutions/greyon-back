<?php

use App\Models\Package;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The three `Manager · <City>` packages were the same package three
     * times: the destination already lives on each person's seat. Merge them
     * into one system `Manager` package. Everyone keeps their destination;
     * a person who held two city packages ends up with one seat that lists
     * both destinations.
     */
    public function up(): void
    {
        $old = Package::where('is_system', true)
            ->where('name', 'like', 'Manager · %')
            ->orderBy('id')
            ->get();

        if ($old->isEmpty()) {
            return;
        }

        $keep = Package::where('is_system', true)->where('name', 'Manager')->first()
            ?? $old->first();

        DB::transaction(function () use ($old, $keep) {
            foreach ($old as $package) {
                if ($package->id === $keep->id) {
                    continue;
                }

                $seats = DB::table('admin_package')->where('package_id', $package->id)->get();

                foreach ($seats as $seat) {
                    $existing = DB::table('admin_package')
                        ->where('admin_id', $seat->admin_id)
                        ->where('package_id', $keep->id)
                        ->first();

                    if ($existing) {
                        DB::table('admin_package')->where('id', $existing->id)->update([
                            'location_ids' => $this->union($existing->location_ids, $seat->location_ids),
                            'hotel_ids' => $this->union($existing->hotel_ids, $seat->hotel_ids),
                        ]);
                        DB::table('admin_package')->where('id', $seat->id)->delete();
                    } else {
                        DB::table('admin_package')->where('id', $seat->id)->update(['package_id' => $keep->id]);
                    }
                }

                $package->roles()->detach();
                $package->features()->detach();
                $package->permissions()->detach();
                $package->limits()->delete();
                $package->delete();
            }

            $keep->update([
                'name' => 'Manager',
                'description' => 'Destination-scoped content, rooms, rates, reservations and news — can add hotels in their destination without a quantity cap, cannot create new destinations. The destination is chosen when the person is added.',
            ]);
        });
    }

    public function down(): void
    {
        // Intentionally empty: the merged seats stay merged.
    }

    private function union(?string $a, ?string $b): ?string
    {
        $ids = array_values(array_unique(array_merge(
            json_decode($a ?? '[]', true) ?: [],
            json_decode($b ?? '[]', true) ?: [],
        )));

        return $ids === [] ? null : json_encode($ids);
    }
};
