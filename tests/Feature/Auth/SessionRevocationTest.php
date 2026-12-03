<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\SessionRevocation;
use Illuminate\Support\Facades\DB;

test('revokeAllFor deletes every session row of the user and leaves the others', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();

    createSessionRowFor($user, 'sess-user-1');
    createSessionRowFor($user, 'sess-user-2');
    createSessionRowFor($other, 'sess-other-1');

    SessionRevocation::revokeAllFor($user);

    expect(DB::table('sessions')->where('user_id', $user->getKey())->count())->toBe(0)
        ->and(DB::table('sessions')->where('user_id', $other->getKey())->count())->toBe(1);
});

test('revokeOthersFor keeps only the session id it is given', function () {
    $user = User::factory()->create();

    createSessionRowFor($user, 'sess-corrente');
    createSessionRowFor($user, 'sess-altro-1');
    createSessionRowFor($user, 'sess-altro-2');

    SessionRevocation::revokeOthersFor($user, 'sess-corrente');

    expect(DB::table('sessions')->where('user_id', $user->getKey())->pluck('id')->all())
        ->toBe(['sess-corrente']);
});

test('revokeOthersFor deletes everything when the kept id has no row', function () {
    // Caso del flusso Disable in test con SESSION_DRIVER=array: la sessione
    // corrente esiste solo in memoria, nessuna riga la rappresenta — tutte
    // le righe della tabella per l'utente muoiono comunque.
    $user = User::factory()->create();

    createSessionRowFor($user, 'sess-1');
    createSessionRowFor($user, 'sess-2');

    SessionRevocation::revokeOthersFor($user, 'sess-assente');

    expect(DB::table('sessions')->where('user_id', $user->getKey())->count())->toBe(0);
});
