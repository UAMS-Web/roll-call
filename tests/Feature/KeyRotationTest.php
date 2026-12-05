<?php

use App\Models\Identity;
use App\Models\Install;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/*
| Encrypted columns stay readable after APP_KEY is rotated, as long as the old key is listed in
| APP_PREVIOUS_KEYS (config `app.previous_keys`).
*/

/** A fresh application key in the form APP_KEY takes. */
function rotationKey(): string
{
    return 'base64:'.base64_encode(random_bytes(32));
}

/**
 * Rebuilds the encrypter from config, as a restarted application would.
 *
 * @param  list<string>  $previous
 */
function useKeys(string $current, array $previous = []): void
{
    config(['app.key' => $current, 'app.previous_keys' => $previous]);
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstance('encrypter');
}

dataset('encrypted columns', [
    'identity email' => [fn (): array => [Identity::create(['display_name' => 'Rae Marlowe', 'email' => 'rmarlowe@example.org']), 'email']],
    'install key' => [fn (): array => [Install::factory()->create(), 'key']],
    'user TOTP secret' => [fn (): array => [User::factory()->create(), 'totp_secret']],
]);

it('reads a column written under a key that is now listed as previous', function (Closure $write): void {
    $first = rotationKey();
    useKeys($first);
    [$model, $column] = $write();
    $written = $model->{$column};
    $stored = $model->getRawOriginal($column);

    useKeys(rotationKey(), [$first]);
    $read = $model->newQuery()->findOrFail($model->getKey());

    expect($written)->toBeString()->not->toBe('')
        ->and($stored)->not->toBe($written)
        ->and($read->getRawOriginal($column))->toBe($stored)
        ->and($read->{$column})->toBe($written);
})->with('encrypted columns');

it('cannot read a column when the key that wrote it is not listed', function (Closure $write): void {
    useKeys(rotationKey());
    [$model, $column] = $write();

    useKeys(rotationKey(), [rotationKey()]);
    $read = $model->newQuery()->findOrFail($model->getKey());

    expect(fn () => $read->{$column})->toThrow(DecryptException::class);
})->with('encrypted columns');
