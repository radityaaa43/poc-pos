<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\DineOrder;
use App\Models\Outlet;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** REQ-014 success metrics (#709): sold-out marks per outlet and QR orders staff rejected as sold out. Read only. */
class MenuSoldOutMetricService
{
    private const DAYS = 30;

    private const TOP = 5;

    // The report's days are WIB whatever the app timezone is; stored timestamps are wall-clock in the app timezone.
    private const TIMEZONE = 'Asia/Jakarta';

    private const REASON_MARKER = '[Penolakan: ';

    /**
     * The outlet's marks in [from, to) and the five menus marked most often.
     *
     * @return array{marks: int, top: array<int, array{menu: string, marks: int}>}
     */
    public function usage(Outlet $outlet, CarbonInterface $from, CarbonInterface $to): array
    {
        $marks = $this->marks()
            ->where('created_at', '>=', $this->stored($from))
            ->where('created_at', '<', $this->stored($to))
            ->orderBy('id')
            ->get(['id', 'auditable_id', 'target_label', 'meta'])
            ->filter(fn (AuditLog $mark) => $this->ofOutlet($mark, $outlet));

        $top = $marks->groupBy('auditable_id')
            // The newest mark's name: a renamed menu shows its latest one, a deleted menu keeps it.
            ->map(fn (Collection $menu) => ['menu' => (string) $menu->last()->target_label, 'marks' => $menu->count()])
            ->sort(fn (array $a, array $b) => $b['marks'] <=> $a['marks'] ?: strcasecmp($a['menu'], $b['menu']))
            ->take(self::TOP)
            ->values()
            ->all();

        return ['marks' => $marks->count(), 'top' => $top];
    }

    /**
     * The 30 days before the outlet's first mark ever against that day and the 29 after it, up to today.
     *
     * @return array{state: string, started_on?: string, after_days?: int, before?: int, after?: int}
     */
    public function rejections(Outlet $outlet, CarbonInterface $today): array
    {
        $first = $this->marks()
            ->select(['id', 'meta', 'created_at'])
            ->lazyById(500)
            ->first(fn (AuditLog $mark) => $this->ofOutlet($mark, $outlet));

        if (! $first) {
            return ['state' => 'never'];
        }

        $start = $first->created_at->copy()->setTimezone(self::TIMEZONE)->startOfDay();
        $tomorrow = $today->copy()->setTimezone(self::TIMEZONE)->startOfDay()->addDay();

        return [
            'state' => 'on',
            'started_on' => $start->format('Y-m-d'),
            'after_days' => min(self::DAYS, (int) round($start->diffInDays($tomorrow))),
            'before' => $this->rejected($outlet, $start->copy()->subDays(self::DAYS), $start),
            'after' => $this->rejected($outlet, $start, $start->copy()->addDays(self::DAYS)->min($tomorrow)),
        ];
    }

    /** @return Builder<AuditLog> */
    private function marks(): Builder
    {
        return AuditLog::query()->where('module', 'products')->where('event', 'menu.sold_out_marked');
    }

    // Filtered in PHP: JSON paths compare differently per database.
    private function ofOutlet(AuditLog $mark, Outlet $outlet): bool
    {
        return (int) ($mark->meta['outlet_id'] ?? 0) === $outlet->id;
    }

    private function rejected(Outlet $outlet, CarbonInterface $from, CarbonInterface $to): int
    {
        return DineOrder::query()
            ->where('status', DineOrder::STATUS_REJECTED)
            ->whereHas('table.area', fn (Builder $area) => $area->where('outlet_id', $outlet->id))
            ->where('updated_at', '>=', $this->stored($from))
            ->where('updated_at', '<', $this->stored($to))
            ->where('notes', 'like', '%'.self::REASON_MARKER.'%')
            ->pluck('notes')
            ->filter(fn (string $notes) => $this->isSoldOutRejection($notes))
            ->count();
    }

    // The staff's reason is appended last, so a guest's own note earlier in `notes` is never read.
    private function isSoldOutRejection(string $notes): bool
    {
        $reason = substr($notes, (int) strrpos($notes, self::REASON_MARKER) + strlen(self::REASON_MARKER));

        return mb_stripos($reason, 'habis') !== false;
    }

    private function stored(CarbonInterface $moment): CarbonInterface
    {
        return $moment->copy()->setTimezone(config('app.timezone'));
    }
}
