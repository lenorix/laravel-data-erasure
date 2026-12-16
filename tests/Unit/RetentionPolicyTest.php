<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Config\Repository;
use Lenorix\LaravelDataErasure\ErasureConfig;
use Lenorix\LaravelDataErasure\Retention\RetentionPolicy;
use Lenorix\LaravelDataErasure\Tests\Support\RandomRecords;

function retentionPolicy(?int $years): RetentionPolicy
{
    $config = new Repository(['data-erasure' => ['retention' => ['years' => $years]]]);

    return new RetentionPolicy(new ErasureConfig($config, app('filesystem')));
}

function retentionRecord(?string $executed, ?string $deleted)
{
    $base = (new RandomRecords(5))->record();

    return $base->withState(
        $executed ? CarbonImmutable::parse($executed) : null,
        $deleted ? CarbonImmutable::parse($deleted) : null,
        CarbonImmutable::parse('2020-01-01'),
        CarbonImmutable::parse('2020-01-01'),
    );
}

it('never expires pending or scheduled requests however old they are', function () {
    $pending = retentionRecord(null, null);

    expect(retentionPolicy(1)->expiresAt($pending))->toBeNull()
        ->and(retentionPolicy(1)->isExpired($pending, CarbonImmutable::parse('2100-01-01')))->toBeFalse()
        ->and(retentionPolicy(1)->startsAt($pending))->toBeNull();
})->group('INV-080', 'INV-081');

it('counts the retention of an executed request from executed_at', function () {
    $executed = retentionRecord('2026-12-20', null);

    expect(retentionPolicy(20)->expiresAt($executed)->toDateString())->toBe('2046-12-20')
        ->and(retentionPolicy(5)->expiresAt($executed)->toDateString())->toBe('2031-12-20')
        ->and(retentionPolicy(1)->expiresAt($executed)->toDateString())->toBe('2027-12-20');
})->group('INV-082');

it('counts the retention of a cancelled request from deleted_at, even if it was executed', function () {
    $cancelled = retentionRecord(null, '2026-12-21');
    $both = retentionRecord('2026-12-20', '2030-01-01');

    expect(retentionPolicy(20)->expiresAt($cancelled)->toDateString())->toBe('2046-12-21')
        ->and(retentionPolicy(20)->expiresAt($both)->toDateString())->toBe('2050-01-01');
})->group('INV-083', 'INV-084');

it('is expired exactly when the expiry date has been reached', function () {
    $executed = retentionRecord('2026-12-20 00:00:00', null);

    expect(retentionPolicy(1)->isExpired($executed, CarbonImmutable::parse('2027-12-19 23:59:59')))->toBeFalse()
        ->and(retentionPolicy(1)->isExpired($executed, CarbonImmutable::parse('2027-12-20 00:00:00')))->toBeTrue();
});

it('has the default of 20 years', function () {
    config()->set('data-erasure.retention', (require __DIR__.'/../../config/data-erasure.php')['retention']);

    expect(app(RetentionPolicy::class)->expiresAt(retentionRecord('2026-12-20', null))->year)->toBe(2046);
})->group('INV-079');

it('does nothing when disabled', function () {
    $executed = retentionRecord('1990-01-01', null);

    expect(retentionPolicy(null)->enabled())->toBeFalse()
        ->and(retentionPolicy(null)->expiresAt($executed))->toBeNull()
        ->and(retentionPolicy(null)->isExpired($executed))->toBeFalse()
        ->and(retentionPolicy(null)->cutoff())->toBeNull();
})->group('INV-093');

it('computes the cutoff from the current configuration', function () {
    expect(retentionPolicy(5)->cutoff(CarbonImmutable::parse('2026-12-20 10:00:00'))->toDateTimeString())->toBe('2021-12-20 10:00:00');
})->group('INV-078');
