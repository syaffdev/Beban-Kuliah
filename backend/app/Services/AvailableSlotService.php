<?php

namespace App\Services;

use App\Models\AvailabilityException;
use App\Models\WeeklyAvailability;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use InvalidArgumentException;

class AvailableSlotService
{
    private const TIMEZONE = 'Asia/Jakarta';

    /**
     * Build available time slots for a user within a date range.
     *
     * ISO weekday: Monday = 1, Sunday = 7.
     *
     * @return array<int, array{start: string, end: string}>
     */
    public function getSlots(
        int $userId,
        string $startDate,
        string $endDate
    ): array {
        $start = CarbonImmutable::parse(
            $startDate,
            self::TIMEZONE
        )->startOfDay();

        $end = CarbonImmutable::parse(
            $endDate,
            self::TIMEZONE
        )->startOfDay();

        if ($end->lessThan($start)) {
            throw new InvalidArgumentException(
                'End date must be on or after start date.'
            );
        }

        $weekly = WeeklyAvailability::query()
            ->where('user_id', $userId)
            ->get()
            ->groupBy('day_of_week');

        $exceptions = AvailabilityException::query()
            ->where('user_id', $userId)
            ->whereBetween('date', [
                $start->toDateTimeString(),
                $end->endOfDay()->toDateTimeString(),
            ])
            ->get()
            ->groupBy(
                fn (AvailabilityException $exception) => $exception->date->toDateString()
            );

        $slots = [];

        foreach (CarbonPeriod::create($start, $end) as $date) {
            $dateKey = $date->toDateString();
            $dayOfWeek = $date->dayOfWeekIso;

            $dailySlots = ($weekly->get($dayOfWeek) ?? collect())
                ->map(fn ($availability) => $this->toIsoSlot([
                    'start' => $dateKey.' '.$availability->start_time,
                    'end' => $dateKey.' '.$availability->end_time,
                ]))
                ->all();

            $dailyExceptions = $exceptions->get($dateKey, collect());

            // A full-day unavailable exception overrides all availability.
            $fullDayUnavailable = $dailyExceptions->contains(
                fn (AvailabilityException $exception) => $exception->type === 'unavailable'
                    && $exception->start_time === null
                    && $exception->end_time === null
            );

            if ($fullDayUnavailable) {
                continue;
            }

            // Add extra availability intervals.
            foreach ($dailyExceptions as $exception) {
                if ($exception->type !== 'extra_available') {
                    continue;
                }

                if (
                    $exception->start_time === null
                    || $exception->end_time === null
                ) {
                    continue;
                }

                $dailySlots[] = $this->toIsoSlot([
                    'start' => $dateKey.' '.$exception->start_time,
                    'end' => $dateKey.' '.$exception->end_time,
                ]);
            }

            // Subtract partial unavailable intervals.
            foreach ($dailyExceptions as $exception) {
                if (
                    $exception->type !== 'unavailable'
                    || $exception->start_time === null
                    || $exception->end_time === null
                ) {
                    continue;
                }

                $unavailable = $this->toIsoSlot([
                    'start' => $dateKey.' '.$exception->start_time,
                    'end' => $dateKey.' '.$exception->end_time,
                ]);

                $remainingSlots = [];

                foreach ($dailySlots as $slot) {
                    foreach (
                        $this->subtractSlot($slot, $unavailable) as $remaining
                    ) {
                        $remainingSlots[] = $remaining;
                    }
                }

                $dailySlots = $remainingSlots;
            }

            foreach ($dailySlots as $slot) {
                $slots[] = $slot;
            }
        }

        return $this->normalizeSlots($slots);
    }

    /**
     * Convert a date/time interval into ISO 8601 timestamps.
     *
     * @param  array{start: string, end: string}  $slot
     * @return array{start: string, end: string}
     */
    private function toIsoSlot(array $slot): array
    {
        $start = CarbonImmutable::parse(
            $slot['start'],
            self::TIMEZONE
        );

        $end = CarbonImmutable::parse(
            $slot['end'],
            self::TIMEZONE
        );

        if (! $end->greaterThan($start)) {
            throw new InvalidArgumentException(
                'Slot end must be later than slot start.'
            );
        }

        return [
            'start' => $start->toIso8601String(),
            'end' => $end->toIso8601String(),
        ];
    }

    /**
     * Subtract an unavailable interval from an available interval.
     *
     * @return array<int, array{start: string, end: string}>
     */
    private function subtractSlot(
        array $slot,
        array $unavailable
    ): array {
        $slotStart = CarbonImmutable::parse($slot['start']);
        $slotEnd = CarbonImmutable::parse($slot['end']);

        $blockedStart = CarbonImmutable::parse($unavailable['start']);
        $blockedEnd = CarbonImmutable::parse($unavailable['end']);

        // No overlap.
        if (
            $blockedEnd->lessThanOrEqualTo($slotStart)
            || $blockedStart->greaterThanOrEqualTo($slotEnd)
        ) {
            return [$slot];
        }

        $remaining = [];

        // Preserve the available interval before the exception.
        if ($blockedStart->greaterThan($slotStart)) {
            $remaining[] = [
                'start' => $slotStart->toIso8601String(),
                'end' => $blockedStart->toIso8601String(),
            ];
        }

        // Preserve the available interval after the exception.
        if ($blockedEnd->lessThan($slotEnd)) {
            $remaining[] = [
                'start' => $blockedEnd->toIso8601String(),
                'end' => $slotEnd->toIso8601String(),
            ];
        }

        return $remaining;
    }

    /**
     * Sort intervals and merge overlapping or adjacent intervals.
     *
     * @return array<int, array{start: string, end: string}>
     */
    private function normalizeSlots(array $slots): array
    {
        usort(
            $slots,
            fn (array $a, array $b) => strcmp($a['start'], $b['start'])
        );

        $normalized = [];

        foreach ($slots as $slot) {
            $lastIndex = count($normalized) - 1;

            if (
                $lastIndex >= 0
                && $slot['start'] <= $normalized[$lastIndex]['end']
            ) {
                if (
                    $slot['end'] > $normalized[$lastIndex]['end']
                ) {
                    $normalized[$lastIndex]['end'] = $slot['end'];
                }

                continue;
            }

            $normalized[] = $slot;
        }

        return $normalized;
    }
}
