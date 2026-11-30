<?php

namespace Tests\Feature\DineIn\Concerns;

use App\Models\DineReservation;
use App\Models\DiningTable;

trait ReservesTables
{
    /**
     * Books each given table with a real reservation (#443): the status, the retire guard (unlessBooked) and the badge
     * all read the same row. Returns them keyed by table id.
     *
     * @return array<int, DineReservation>
     */
    private function reserve(DiningTable ...$tables): array
    {
        $bookings = [];

        foreach ($tables as $table) {
            $bookings[$table->id] = DineReservation::create([
                'outlet_id' => $table->area->outlet_id,
                'dine_table_id' => $table->id,
                'guest_name' => 'Budi',
                'phone' => '0812 0000 0000',
                'party_size' => 2,
                'reserved_at' => now()->addMinutes(10),
                'status' => 'booked',
            ]);
        }

        return $bookings;
    }
}
