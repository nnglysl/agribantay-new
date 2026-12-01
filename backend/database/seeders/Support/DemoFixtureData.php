<?php

namespace Database\Seeders\Support;

use App\Models\Farm;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

final class DemoFixtureData
{
    public static function createUser(string $identity, string $role, ?Command $command = null): User
    {
        DemoSeederGuard::assertActive();

        $password = bin2hex(random_bytes(32));
        if (config('demo_seeding.prompt_passwords')) {
            if (! app()->environment('local') || $command === null) {
                throw new \RuntimeException('Demo password prompts require an interactive local seeder command.');
            }
            $password = $command->secret('Set a unique temporary password for '.$identity.'@example.invalid', false);
            if (! is_string($password) || strlen($password) < 12) {
                throw new \RuntimeException('A temporary demo password of at least 12 characters is required.');
            }
        }

        return User::create([
            'first_name' => 'Synthetic',
            'last_name' => $identity,
            'email' => $identity.'@example.invalid',
            'mobile_number' => null, // No dialable fixture numbers, even in demo environments.
            'password' => Hash::make($password),
            'must_change_password' => true,
            'role' => $role,
            'status' => 'active',
        ]);
    }

    public static function user(string $identity): User
    {
        DemoSeederGuard::assertActive();

        return User::where('email', $identity.'@example.invalid')->firstOrFail();
    }

    public static function createFarm(int $number, string $size, string $status): Farm
    {
        $owner = self::user('owner-'.$number);

        return Farm::create([
            'user_id' => $owner->id,
            'farm_name' => 'Synthetic Demo Farm '.$number,
            'owner_name' => $owner->full_name,
            'mobile_number' => null,
            'barangay' => 'Synthetic Demo Barangay',
            'municipality' => 'Synthetic Demo Municipality',
            'province' => 'Synthetic Demo Province',
            'address' => 'Fictional fixture site '.$number.'; not a real farm',
            'latitude' => null,
            'longitude' => null,
            'farm_size' => $size,
            'status' => $status,
        ]);
    }

    public static function farm(int $number): Farm
    {
        $owner = self::user('owner-'.$number);

        return Farm::where('user_id', $owner->id)
            ->where('farm_name', 'Synthetic Demo Farm '.$number)->firstOrFail();
    }
}
