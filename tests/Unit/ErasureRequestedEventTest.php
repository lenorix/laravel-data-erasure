<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Lenorix\LaravelDataErasure\Events\ErasureRequested;
use Lenorix\LaravelDataErasure\Tests\Support\RandomRecords;

it('starts unconfirmed and is confirmed by a listener', function () {
    $event = new ErasureRequested((new RandomRecords(1))->record());

    expect($event->isConfirmed())->toBeFalse();

    $event->confirm();
    $event->confirm();

    expect($event->isConfirmed())->toBeTrue();
})->group('INV-026');

it('stops the remaining listeners when one returns false', function () {
    $event = new ErasureRequested((new RandomRecords(1))->record());

    Event::listen(ErasureRequested::class, fn () => false);
    Event::listen(ErasureRequested::class, fn (ErasureRequested $e) => $e->confirm());

    event($event);

    // This is why the docblock tells listeners that do not handle a request to just return.
    expect($event->isConfirmed())->toBeFalse();
})->group('INV-026');

it('confirms when a listener that does not handle the request simply returns', function () {
    $event = new ErasureRequested((new RandomRecords(1))->record());

    Event::listen(ErasureRequested::class, function () {});
    Event::listen(ErasureRequested::class, fn (ErasureRequested $e) => $e->confirm());

    event($event);

    expect($event->isConfirmed())->toBeTrue();
})->group('INV-026', 'INV-028');
