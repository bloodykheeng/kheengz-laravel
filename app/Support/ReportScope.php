<?php

namespace App\Support;

use App\Models\Shop;
use App\Models\ShopOrder;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * What a dashboard is about (docs/dashboard.md; after Letshego's ReportScope): a period of whole business days
 * (BUSINESS_TIMEZONE) or the exact moments a picker sent, and the shops counted, read and checked from the request.
 *
 * Reach is the lists' own: Kheengz (`view orders`) counts every shop, or the one asked for; a vendor's people count
 * the shops they run, or one of them, never another's.
 */
final class ReportScope
{
    /**
     * @param  list<string>|null  $shopIds  the shops counted; null for every shop
     */
    private function __construct(
        public readonly User $viewer,
        public readonly CarbonImmutable $fromDay,
        public readonly CarbonImmutable $toDay,
        public readonly ?array $shopIds,
        public readonly ?string $shopId,
        /** The exact first and last moments a picker sent (UTC instants from the person's device), used as they are. */
        public readonly ?Carbon $fromInstant = null,
        public readonly ?Carbon $toInstant = null,
    ) {}

    /**
     * The scope a request asks for, each problem answered on its own field:
     * - `from` / `to` as UTC instants (`2026-12-01T21:00:00Z`): a picker's first and last moments, used exactly;
     * - as bare days (`2026-12-01`), or left out (this month so far): the business's days, turned into UTC here.
     */
    public static function fromRequest(Request $request, int $maxDays = 366): self
    {
        $instants = [];
        foreach (['from', 'to'] as $key) {
            if ($request->filled($key) && preg_match('/^\d{4}-\d{2}-\d{2}T/', (string) $request->input($key))) {
                $instants[$key] = Carbon::parse((string) $request->input($key))->utc();
                // The business day it falls on, for the chart's days and the length check.
                $request->merge([$key => BusinessDate::dayOf($instants[$key])->toDateString()]);
            }
        }
        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'shop_id' => ['nullable', 'string', Rule::exists('shops', 'id')],
        ], [
            'from.date_format' => 'Choose the first day.',
            'to.date_format' => 'Choose the last day.',
            'shop_id.exists' => 'That shop is not there any more.',
        ]);

        /** @var User $viewer */
        $viewer = $request->user();
        $today = BusinessDate::calendarToday();
        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from']) : $today->startOfMonth();
        $to = isset($validated['to']) ? CarbonImmutable::parse($validated['to']) : $today;

        $errors = [];
        if ($to->lt($from)) {
            $errors['to'] = 'The last day is before the first.';
        } elseif ($from->diffInDays($to) + 1 > $maxDays) {
            $errors['to'] = "At most {$maxDays} days at a time.";
        }

        $shopId = $validated['shop_id'] ?? null;
        if ($viewer->can('view orders')) {
            $shopIds = $shopId ? [$shopId] : null;
        } elseif ($viewer->can('run shops')) {
            /** @var list<string> $mine */
            $mine = Shop::query()->runBy($viewer)->pluck('id')->all();
            if ($shopId && ! in_array($shopId, $mine, true)) {
                $errors['shop_id'] = 'That shop is not one you run.';
            }
            $shopIds = $shopId ? [$shopId] : $mine;
        } else {
            abort(403);
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return new self($viewer, $from, $to, $shopIds, $shopId, $instants['from'] ?? null, $instants['to'] ?? null);
    }

    /**
     * A period's UTC bounds from what a link carries: bare business days (`2026-12-01`) or a picker's UTC instants
     * (`2026-12-01T21:00:00Z`), the same values the dashboard was read with. For lists a dashboard's card opens.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function rangeOf(string $from, string $to): array
    {
        $isInstant = fn (string $v) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}T/', $v);

        return [
            $isInstant($from) ? Carbon::parse($from)->utc() : BusinessDate::startOfDayUtc($from),
            $isInstant($to) ? Carbon::parse($to)->utc() : BusinessDate::endOfDayUtc($to),
        ];
    }

    /** Whether the figures cover more than one shop (so "by shop" means something). */
    public function manyShops(): bool
    {
        return $this->shopIds === null || count($this->shopIds) > 1;
    }

    /**
     * The shop orders this scope counts.
     *
     * @return Builder<ShopOrder>
     */
    public function shopOrders(): Builder
    {
        return ShopOrder::query()->when($this->shopIds !== null, fn (Builder $q) => $q->whereIn('shop_orders.shop_id', $this->shopIds ?? []));
    }

    /** The query's first moment: the picker's instant as sent, else the first business day's start, in UTC. */
    public function fromUtc(): Carbon
    {
        return $this->fromInstant?->copy() ?? BusinessDate::startOfDayUtc($this->fromDay->toDateString());
    }

    /** The query's last moment: the picker's instant as sent, else the last business day's end, in UTC. */
    public function toUtc(): Carbon
    {
        return $this->toInstant?->copy() ?? BusinessDate::endOfDayUtc($this->toDay->toDateString());
    }

    /** @return array{0: Carbon, 1: Carbon} */
    public function range(): array
    {
        return [$this->fromUtc(), $this->toUtc()];
    }

    public function days(): int
    {
        return (int) $this->fromDay->diffInDays($this->toDay) + 1;
    }

    /** The same number of days just before, for "against the period before". */
    public function previous(): self
    {
        if ($this->fromInstant && $this->toInstant) {
            $length = (int) $this->fromInstant->diffInSeconds($this->toInstant) + 1;
            $to = $this->fromInstant->copy()->subSecond();
            $from = $this->fromInstant->copy()->subSeconds($length);

            return new self($this->viewer, BusinessDate::dayOf($from), BusinessDate::dayOf($to), $this->shopIds, $this->shopId, $from, $to);
        }
        $days = $this->days();

        return new self($this->viewer, $this->fromDay->subDays($days), $this->fromDay->subDay(), $this->shopIds, $this->shopId);
    }

    /** How a trend groups this period: days up to a month, weeks up to half a year, months beyond. */
    public function bucket(): string
    {
        return $this->days() <= 31 ? 'day' : ($this->days() <= 183 ? 'week' : 'month');
    }

    /**
     * SQL for the business day (`2026-12-14`) a UTC column falls on, on MySQL and SQLite alike (the suite runs on
     * both). Days are rolled into weeks or months in PHP (bucketOf), so no week arithmetic differs between them.
     */
    public function daySql(string $column): string
    {
        $seconds = (int) CarbonImmutable::now(BusinessDate::timezone())->getOffset();

        return DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m-%d', {$column}, '{$seconds} seconds')"
            : "DATE_FORMAT(DATE_ADD({$column}, INTERVAL {$seconds} SECOND), '%Y-%m-%d')";
    }

    /** The trend bucket a business day belongs to (matching buckets()). */
    public function bucketOf(string $day): string
    {
        $date = CarbonImmutable::parse($day);

        return match ($this->bucket()) {
            'day' => $date->format('Y-m-d'),
            'week' => $date->format('oW'),
            default => $date->format('Y-m'),
        };
    }

    /**
     * The trend's buckets in order, each with its key (bucketOf), a label and its days.
     *
     * @return list<array{key: string, label: string, from: string, to: string}>
     */
    public function buckets(): array
    {
        $buckets = [];
        $cursor = $this->fromDay;
        while ($cursor->lte($this->toDay)) {
            [$end, $label] = match ($this->bucket()) {
                'day' => [$cursor, $cursor->format('j M')],
                'week' => [$cursor->endOfWeek(), 'Wk '.$cursor->isoWeek().' · '.$cursor->startOfWeek()->format('j M')],
                default => [$cursor->endOfMonth(), $cursor->format('M Y')],
            };
            $end = $end->gt($this->toDay) ? $this->toDay : $end->startOfDay();
            $buckets[] = ['key' => $this->bucketOf($cursor->toDateString()), 'label' => $label, 'from' => $cursor->toDateString(), 'to' => $end->toDateString()];
            $cursor = $end->addDay();
        }

        return $buckets;
    }

    /**
     * The period as the response describes it.
     *
     * @return array{from: string, to: string, days: int, bucket: string, previous: array{from: string, to: string}, shop_id: string|null}
     */
    public function describe(): array
    {
        $previous = $this->previous();

        return [
            'from' => $this->fromDay->toDateString(),
            'to' => $this->toDay->toDateString(),
            'days' => $this->days(),
            'bucket' => $this->bucket(),
            'previous' => ['from' => $previous->fromDay->toDateString(), 'to' => $previous->toDay->toDateString()],
            'shop_id' => $this->shopId,
        ];
    }
}
