<?php

namespace Database\Factories\Tenant;

use App\Models\Tenant\Employee;
use Illuminate\Database\Eloquent\Factories\Factory;

class EmployeeFactory extends Factory
{
    protected $model = Employee::class;

    public function definition(): array
    {
        $firstName = $this->faker->firstName();

        return [
            'name' => $firstName . ' ' . $this->faker->lastName(),
            'nickname' => $firstName,
            'whatsapp' => '119' . $this->faker->numerify('########'),
            'cpf' => $this->faker->unique()->numerify('###########'),
            'function' => $this->faker->randomElement(array_keys(Employee::FUNCTIONS)),
            'status' => Employee::STATUS_ACTIVE,
            'hired_at' => now()->subMonths(random_int(1, 24))->format('Y-m-d'),
            'color' => $this->faker->randomElement([
                '#3B82F6',
                '#10B981',
                '#F59E0B',
                '#EF4444',
                '#8B5CF6',
                '#EC4899',
            ]),
            'user_id' => null,
        ];
    }

    public function mechanic(): static
    {
        return $this->state(fn () => [
            'function' => Employee::FUNCTION_MECHANIC,
        ]);
    }

    public function electrician(): static
    {
        return $this->state(fn () => [
            'function' => Employee::FUNCTION_ELECTRICIAN,
        ]);
    }

    public function bodyworker(): static
    {
        return $this->state(fn () => [
            'function' => Employee::FUNCTION_BODYWORKER,
        ]);
    }

    public function attendant(): static
    {
        return $this->state(fn () => [
            'function' => Employee::FUNCTION_ATTENDANT,
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn () => [
            'status' => Employee::STATUS_INACTIVE,
        ]);
    }
}

