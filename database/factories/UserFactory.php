<?php

namespace Database\Factories;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state: an active Document Source.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'role_id' => fn () => Role::firstOrCreate(['name' => Role::DOCUMENT_SOURCE])->id,
            'full_name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'status' => User::STATUS_ACTIVE,
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * An account with this role, by its name (e.g. Role::SECTION_HEAD).
     */
    public function withRole(string $name): static
    {
        return $this->state(fn (array $attributes) => [
            'role_id' => Role::firstOrCreate(['name' => $name])->id,
        ]);
    }

    /**
     * A disabled account: it can't log in and isn't offered as a reviewer.
     */
    public function disabled(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => User::STATUS_DISABLED,
        ]);
    }
}
