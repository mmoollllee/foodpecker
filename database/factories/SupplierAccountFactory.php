<?php

namespace Database\Factories;

use App\Models\Group;
use App\Models\Supplier;
use App\Models\SupplierAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SupplierAccount>
 */
class SupplierAccountFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'group_id' => Group::factory(),
            'supplier_id' => Supplier::factory(),
            'customer_number' => fake()->numerify('#####'),
            'self_pickup' => false,
        ];
    }

    /**
     * The group picks the goods up at the supplier.
     */
    public function selfPickup(): static
    {
        return $this->state(['self_pickup' => true]);
    }
}
