<?php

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
    ->not->toUse('Lenorix\LaravelDataErasure\Models');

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

arch('the package does not depend on the logging system of Laravel')
    ->expect('Lenorix\LaravelDataErasure')
    ->not->toUse(['Illuminate\Support\Facades\Log', 'Psr\Log', 'Illuminate\Log'])
    ->group('INV-017');

arch('the package needs no external service client')
    ->expect('Lenorix\LaravelDataErasure')
    ->not->toUse(['GuzzleHttp', 'Illuminate\Support\Facades\Http', 'Illuminate\Http\Client', 'Aws'])
    ->group('INV-047');

it('does not hard-code any legislation in code or configuration', function () {
    $files = array_merge(glob(__DIR__.'/../src/*.php'), glob(__DIR__.'/../src/*/*.php'), glob(__DIR__.'/../src/*/*/*.php'), [__DIR__.'/../config/data-erasure.php']);
    $text = strtolower(implode("\n", array_map('file_get_contents', $files)));

    foreach (['gdpr', 'lgpd', 'ccpa', 'cpra', 'pipl', 'appi', 'pdpa'] as $law) {
        expect($text)->not->toContain($law);
    }
})->group('INV-045');

it('documents that it does not guarantee recovery when every persistence source is lost', function () {
    expect(file_get_contents(__DIR__.'/../README.md'))->toContain('cannot be rescued if every copy is lost');
})->group('INV-068');
