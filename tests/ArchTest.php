<?php

use Illuminate\Database\Eloquent\Model;
use Lenorix\LaravelDataErasure\Exceptions\ErasureException;

arch('it will not use debugging functions')
    ->expect(['dd', 'dump', 'ray'])
    ->each->not->toBeUsed();

arch('every package exception extends the base exception')
    ->expect('Lenorix\LaravelDataErasure\Exceptions')
    ->toExtend(ErasureException::class);

arch('events are final and do not depend on persistence')
    ->expect('Lenorix\LaravelDataErasure\Events')
    ->toBeFinal()
    ->not->toUse([Model::class, 'Lenorix\LaravelDataErasure\Models']);

arch('enums are enums')
    ->expect('Lenorix\LaravelDataErasure\Enums')
    ->toBeEnums();

arch('the portable record does not depend on journal, recovery or registration')
    ->expect('Lenorix\LaravelDataErasure\ErasureRecord')
    ->not->toUse([
        'Lenorix\LaravelDataErasure\Journal',
        'Lenorix\LaravelDataErasure\Recovery',
        'Lenorix\LaravelDataErasure\Registration',
    ]);

arch('the merge rule is pure')
    ->expect('Lenorix\LaravelDataErasure\Recovery\Reconciler')
    ->not->toUse(['Illuminate\Support\Facades', 'Illuminate\Database']);

arch('production code never depends on tests')
    ->expect('Lenorix\LaravelDataErasure')
    ->not->toUse('Lenorix\LaravelDataErasure\Tests');
