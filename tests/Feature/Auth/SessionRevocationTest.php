<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\SessionRevocation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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

test('revokeOthersFor with an empty kept id deletes every session of the user and leaves the others', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();

    createSessionRowFor($user, 'sess-1');
    createSessionRowFor($user, 'sess-2');
    createSessionRowFor($other, 'sess-altro-utente');

    SessionRevocation::revokeOthersFor($user, '');

    expect(DB::table('sessions')->where('user_id', $user->getKey())->count())->toBe(0)
        ->and(DB::table('sessions')->where('user_id', $other->getKey())->count())->toBe(1);
});

test('revocation queries the configured session connection and table', function () {
    // Review test-automator 03/12/2026, I3.1: SessionRevocation::table()
    // segue config('session.connection') e config('session.table') — con un
    // secondo database dedicato alle sessioni l'SQL deve colpire quello, non
    // la connessione di default. Revertire a DB::table('sessions') farebbe
    // morire questo test.
    config([
        'database.connections.sessions_dedicated' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ],
        'session.connection' => 'sessions_dedicated',
        'session.table' => 'custom_sessions',
    ]);

    Schema::connection('sessions_dedicated')->create('custom_sessions', function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->foreignId('user_id')->nullable()->index();
        $table->string('ip_address', 45)->nullable();
        $table->text('user_agent')->nullable();
        $table->longText('payload');
        $table->integer('last_activity')->index();
    });

    $user = User::factory()->create();
    $other = User::factory()->create();

    $dedicatedCount = fn (User $rowUser): int => DB::connection('sessions_dedicated')
        ->table('custom_sessions')
        ->where('user_id', $rowUser->getKey())
        ->count();

    foreach ([$user, $other] as $rowUser) {
        DB::connection('sessions_dedicated')->table('custom_sessions')->insert([
            'id' => 'ded-'.($rowUser->is($user) ? 'user' : 'other'),
            'user_id' => $rowUser->getKey(),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Pest',
            'payload' => base64_encode('test'),
            'last_activity' => now()->timestamp,
        ]);
    }

    createSessionRowFor($user, 'sess-default');

    SessionRevocation::revokeAllFor($user);

    expect($dedicatedCount($user))->toBe(0)
        ->and($dedicatedCount($other))->toBe(1)
        ->and(DB::table('sessions')->where('user_id', $user->getKey())->count())->toBe(1);
});
