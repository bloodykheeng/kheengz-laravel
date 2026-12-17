<?php

/**
 * A business day's upper bound is its last whole second (BusinessDate::endOfDayUtc, bound to the database as
 * `20:59:59` UTC for 23:59:59 in Kampala), not the next day's start. That is exact only while no date column keeps
 * fractions of a second: a row at 23:59:59.4 would fall outside its day (MRDRS's note, coding-notes
 * project-inbox/kheengz/done/, 16 Dec 2026). These tests hold the rule, so a migration or a write that breaks it fails
 * here instead of dropping rows from a report (docs/timezone-handling.md "Day bounds").
 */

use App\Models\User;
use App\Support\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

it('declares no date or time column with fractions of a second in any migration', function () {
    // dateTime('x', 6), timestamp('x', 6), timestamps(6), softDeletes('deleted_at', 6) and their Tz twins.
    $shapes = '/(dateTime|dateTimeTz|timestamp|timestampTz|time|timeTz|softDeletes|softDeletesTz)\(\s*[\'"][a-z_]+[\'"]\s*,\s*[1-9]|(timestamps|timestampsTz|nullableTimestamps)\(\s*[1-9]|precision:\s*[1-9]/';
    $found = collect(File::allFiles(database_path('migrations')))
        ->filter(fn ($file) => preg_match($shapes, $file->getContents()))
        ->map(fn ($file) => $file->getFilename())
        ->values()
        ->all();

    expect($found)->toBe([])
        // The pattern itself catches the shapes it is meant to.
        ->and(preg_match($shapes, "\$table->dateTime('moved_at', 6)"))->toBe(1)
        ->and(preg_match($shapes, '$table->timestamps(6)'))->toBe(1)
        ->and(preg_match($shapes, "\$table->timestamp('paid_at', precision: 3)"))->toBe(1)
        ->and(preg_match($shapes, "\$table->dateTime('moved_at')"))->toBe(0);
});

it('keeps every date and time column to whole seconds on MySQL', function () {
    if (DB::connection()->getDriverName() !== 'mysql') {
        $this->markTestSkipped('information_schema is MySQL\'s; composer test:mysql runs this.');
    }

    $fractional = DB::select(
        "select TABLE_NAME as t, COLUMN_NAME as c from information_schema.COLUMNS
         where TABLE_SCHEMA = database() and DATA_TYPE in ('datetime', 'timestamp', 'time') and DATETIME_PRECISION > 0"
    );

    expect(collect($fractional)->map(fn ($r) => "{$r->t}.{$r->c}")->all())->toBe([]);
});

it('keeps a moment written with a fraction of a second inside its business day', function () {
    config(['app.business_timezone' => 'Africa/Kampala']);
    // 23:59:59.6 in Kampala on 16 Dec. MySQL would round .6 up into the next day; the write keeps the whole second.
    $late = User::factory()->create();
    $late->forceFill(['created_at' => CarbonImmutable::parse('2026-12-16 20:59:59.600', 'UTC')])->save();
    // 00:00:00 in Kampala on 17 Dec: the next day.
    $next = User::factory()->create();
    $next->forceFill(['created_at' => CarbonImmutable::parse('2026-12-16 21:00:00', 'UTC')])->save();

    $onThe16th = User::query()
        ->whereBetween('created_at', [BusinessDate::startOfDayUtc('2026-12-16'), BusinessDate::endOfDayUtc('2026-12-16')])
        ->pluck('id');

    expect($onThe16th)->toContain($late->id)->not->toContain($next->id)
        ->and($late->fresh()->created_at->format('H:i:s'))->toBe('20:59:59');
});

it('reads a bare day on the configured business zone, not a zone written in code', function () {
    config(['app.business_timezone' => 'Europe/London']);
    // 16 Dec in London (winter, UTC+0) runs 00:00:00 to 23:59:59 UTC.
    expect(BusinessDate::startOfDayUtc('2026-12-16')->toDateTimeString())->toBe('2026-12-16 00:00:00')
        ->and(BusinessDate::endOfDayUtc('2026-12-16')->startOfSecond()->toDateTimeString())->toBe('2026-12-16 23:59:59');

    config(['app.business_timezone' => 'Africa/Kampala']);
    expect(BusinessDate::startOfDayUtc('2026-12-16')->toDateTimeString())->toBe('2026-12-15 21:00:00');
});
