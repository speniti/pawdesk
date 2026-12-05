<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AdminDemotedNotification;
use App\Notifications\AdminGrantedNotification;
use App\Notifications\SessionsRevokedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Le notifiche di detection auth/sicurezza viaggiano in coda (#183): la
 * latenza SMTP non cade sulla risposta dell'attore e i dispatch multipli
 * (AdminGranted/AdminDemoted) non tengono la request occupata per N invii.
 * Il pattern è quello di BaseAppointmentNotification: ShouldQueue +
 * afterCommit() + retries. Nei test QUEUE_CONNECTION=sync esegue inline,
 * quindi le assert di comportamento delle suite esistenti restano valide.
 */
test('le notifiche di detection auth implementano ShouldQueue con semantica transazionale', function (string $notificationClass, array $arguments) {
    $notification = new $notificationClass(...$arguments);

    expect($notification)->toBeInstanceOf(ShouldQueue::class)
        ->and($notification->afterCommit)->toBeTrue()
        ->and($notification->tries)->toBe(3)
        ->and($notification->backoff)->toBe(60);
})->with([
    'AdminGrantedNotification' => [AdminGrantedNotification::class, [
        'actor' => new User(),
        'target' => new User(),
        'tenant' => new Tenant(),
        'promotion' => true,
    ]],
    'AdminDemotedNotification' => [AdminDemotedNotification::class, [
        'actor' => new User(),
        'target' => new User(),
        'tenant' => new Tenant(),
    ]],
    'SessionsRevokedNotification' => [SessionsRevokedNotification::class, [
        'count' => 2,
        'device' => 'MacBook Pro — Safari',
    ]],
]);

test('il fallimento dopo i retry finisce in log esplicito, non nel silenzio di failed_jobs', function (string $notificationClass, array $arguments, string $message, array $context) {
    $log = Log::spy();

    $notification = new $notificationClass(...$arguments);
    $notification->failed(new RuntimeException('smtp down'));

    $log->shouldHaveReceived('error')
        ->once()
        ->with($message, $context);
})->with([
    'AdminGrantedNotification' => [AdminGrantedNotification::class, [
        'actor' => new User(),
        'target' => new User(['email' => 'target@example.com']),
        'tenant' => new Tenant(),
        'promotion' => true,
    ], 'AdminGrantedNotification: invio fallito dopo i retry', [
        'exception' => 'smtp down',
        'target' => 'target@example.com',
    ]],
    'AdminDemotedNotification' => [AdminDemotedNotification::class, [
        'actor' => new User(),
        'target' => new User(['email' => 'target@example.com']),
        'tenant' => new Tenant(),
    ], 'AdminDemotedNotification: invio fallito dopo i retry', [
        'exception' => 'smtp down',
        'target' => 'target@example.com',
    ]],
    'SessionsRevokedNotification' => [SessionsRevokedNotification::class, [
        'count' => 2,
        'device' => 'MacBook Pro — Safari',
    ], 'SessionsRevokedNotification: invio fallito dopo i retry', [
        'exception' => 'smtp down',
    ]],
]);
