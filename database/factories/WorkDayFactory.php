<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Employee;
use App\Models\WorkDay;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WorkDay>
 */
class WorkDayFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'employee_id' => fn (array $attributes) => Employee::factory()->create(['company_id' => $attributes['company_id']])->id,
            'work_date' => fake()->dateTimeBetween('-2 weeks', 'now')->format('Y-m-d'),
            'starts_at' => '07:00',
            'ends_at' => '17:30',
            'break_hours' => '0.5',
        ];
    }
}
