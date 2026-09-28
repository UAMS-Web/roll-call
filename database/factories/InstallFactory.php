<?php

namespace Database\Factories;

use App\Models\Install;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Install>
 */
class InstallFactory extends Factory
{
    protected $model = Install::class;

    public function definition(): array
    {
        $publicId = strtolower((string) Str::ulid());

        return [
            'public_id' => $publicId,
            'name' => 'Example install '.Str::random(4),
            'url' => 'https://'.Str::lower(Str::random(8)).'.example.org',
            'environment' => 'development',
            'key' => Install::makeKey($publicId),
            'key_rotated_at' => now(),
        ];
    }
}
