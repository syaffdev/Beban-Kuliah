<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\AvailableSlotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class AvailableSlotServiceTest extends TestCase
{
    use RefreshDatabase;

    private AvailableSlotService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new AvailableSlotService;
    }

    public function test_weekly_availability_uses_iso_weekday(): void
    {
        $user = User::factory()->create();

        $user->weeklyAvailabilities()->create([
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '10:00',
        ]);

        $user->weeklyAvailabilities()->create([
            'day_of_week' => 7,
            'start_time' => '14:00',
            'end_time' => '16:00',
        ]);

        // 2026-10-26 is a Monday, 2026-11-01 is a Sunday.
        $slots = $this->service->getSlots(
            $user->id,
            '2026-10-26',
            '2026-11-01'
        );

        $this->assertSame([
            [
                'start' => '2026-10-26T08:00:00+07:00',
                'end' => '2026-10-26T10:00:00+07:00',
            ],
            [
                'start' => '2026-11-01T14:00:00+07:00',
                'end' => '2026-11-01T16:00:00+07:00',
            ],
        ], $slots);
    }

    public function test_date_range_is_inclusive(): void
    {
        $user = User::factory()->create();

        $user->weeklyAvailabilities()->create([
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '10:00',
        ]);

        // Both range ends are Mondays.
        $slots = $this->service->getSlots(
            $user->id,
            '2026-10-26',
            '2026-11-02'
        );

        $this->assertCount(2, $slots);
        $this->assertSame('2026-10-26T08:00:00+07:00', $slots[0]['start']);
        $this->assertSame('2026-11-02T08:00:00+07:00', $slots[1]['start']);
    }

    public function test_timestamps_use_jakarta_offset(): void
    {
        $user = User::factory()->create();

        $user->weeklyAvailabilities()->create([
            'day_of_week' => 1,
            'start_time' => '19:00',
            'end_time' => '21:00',
        ]);

        $slots = $this->service->getSlots(
            $user->id,
            '2026-10-26',
            '2026-10-26'
        );

        $this->assertCount(1, $slots);
        $this->assertStringEndsWith('+07:00', $slots[0]['start']);
        $this->assertStringEndsWith('+07:00', $slots[0]['end']);
        $this->assertSame('2026-10-26T19:00:00+07:00', $slots[0]['start']);
    }

    public function test_partial_unavailable_splits_slot(): void
    {
        $user = User::factory()->create();

        $user->weeklyAvailabilities()->create([
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '12:00',
        ]);

        $user->availabilityExceptions()->create([
            'date' => '2026-10-26',
            'type' => 'unavailable',
            'start_time' => '09:00',
            'end_time' => '10:00',
        ]);

        $slots = $this->service->getSlots(
            $user->id,
            '2026-10-26',
            '2026-10-26'
        );

        $this->assertSame([
            [
                'start' => '2026-10-26T08:00:00+07:00',
                'end' => '2026-10-26T09:00:00+07:00',
            ],
            [
                'start' => '2026-10-26T10:00:00+07:00',
                'end' => '2026-10-26T12:00:00+07:00',
            ],
        ], $slots);
    }

    public function test_unavailable_overlapping_start_of_slot(): void
    {
        $user = User::factory()->create();

        $user->weeklyAvailabilities()->create([
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '12:00',
        ]);

        $user->availabilityExceptions()->create([
            'date' => '2026-10-26',
            'type' => 'unavailable',
            'start_time' => '07:00',
            'end_time' => '09:00',
        ]);

        $slots = $this->service->getSlots(
            $user->id,
            '2026-10-26',
            '2026-10-26'
        );

        $this->assertSame([
            [
                'start' => '2026-10-26T09:00:00+07:00',
                'end' => '2026-10-26T12:00:00+07:00',
            ],
        ], $slots);
    }

    public function test_unavailable_overlapping_end_of_slot(): void
    {
        $user = User::factory()->create();

        $user->weeklyAvailabilities()->create([
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '12:00',
        ]);

        $user->availabilityExceptions()->create([
            'date' => '2026-10-26',
            'type' => 'unavailable',
            'start_time' => '11:00',
            'end_time' => '13:00',
        ]);

        $slots = $this->service->getSlots(
            $user->id,
            '2026-10-26',
            '2026-10-26'
        );

        $this->assertSame([
            [
                'start' => '2026-10-26T08:00:00+07:00',
                'end' => '2026-10-26T11:00:00+07:00',
            ],
        ], $slots);
    }

    public function test_unavailable_covering_entire_slot(): void
    {
        $user = User::factory()->create();

        $user->weeklyAvailabilities()->create([
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '12:00',
        ]);

        $user->availabilityExceptions()->create([
            'date' => '2026-10-26',
            'type' => 'unavailable',
            'start_time' => '07:00',
            'end_time' => '13:00',
        ]);

        $slots = $this->service->getSlots(
            $user->id,
            '2026-10-26',
            '2026-10-26'
        );

        $this->assertSame([], $slots);
    }

    public function test_full_day_unavailable_overrides_weekly_and_extra(): void
    {
        $user = User::factory()->create();

        $user->weeklyAvailabilities()->create([
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '12:00',
        ]);

        $user->availabilityExceptions()->create([
            'date' => '2026-10-26',
            'type' => 'extra_available',
            'start_time' => '13:00',
            'end_time' => '15:00',
        ]);

        $user->availabilityExceptions()->create([
            'date' => '2026-10-26',
            'type' => 'unavailable',
        ]);

        $slots = $this->service->getSlots(
            $user->id,
            '2026-10-26',
            '2026-10-26'
        );

        $this->assertSame([], $slots);
    }

    public function test_extra_availability_without_weekly_availability(): void
    {
        $user = User::factory()->create();

        $user->availabilityExceptions()->create([
            'date' => '2026-10-27',
            'type' => 'extra_available',
            'start_time' => '10:00',
            'end_time' => '12:00',
        ]);

        $slots = $this->service->getSlots(
            $user->id,
            '2026-10-27',
            '2026-10-27'
        );

        $this->assertSame([
            [
                'start' => '2026-10-27T10:00:00+07:00',
                'end' => '2026-10-27T12:00:00+07:00',
            ],
        ], $slots);
    }

    public function test_multiple_exceptions_on_same_date(): void
    {
        $user = User::factory()->create();

        $user->weeklyAvailabilities()->create([
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '12:00',
        ]);

        $user->availabilityExceptions()->create([
            'date' => '2026-10-26',
            'type' => 'unavailable',
            'start_time' => '09:00',
            'end_time' => '10:00',
        ]);

        $user->availabilityExceptions()->create([
            'date' => '2026-10-26',
            'type' => 'extra_available',
            'start_time' => '13:00',
            'end_time' => '15:00',
        ]);

        $user->availabilityExceptions()->create([
            'date' => '2026-10-26',
            'type' => 'unavailable',
            'start_time' => '14:00',
            'end_time' => '14:30',
        ]);

        $slots = $this->service->getSlots(
            $user->id,
            '2026-10-26',
            '2026-10-26'
        );

        $this->assertSame([
            [
                'start' => '2026-10-26T08:00:00+07:00',
                'end' => '2026-10-26T09:00:00+07:00',
            ],
            [
                'start' => '2026-10-26T10:00:00+07:00',
                'end' => '2026-10-26T12:00:00+07:00',
            ],
            [
                'start' => '2026-10-26T13:00:00+07:00',
                'end' => '2026-10-26T14:00:00+07:00',
            ],
            [
                'start' => '2026-10-26T14:30:00+07:00',
                'end' => '2026-10-26T15:00:00+07:00',
            ],
        ], $slots);
    }

    public function test_overlapping_and_adjacent_slots_merge(): void
    {
        $user = User::factory()->create();

        $user->weeklyAvailabilities()->create([
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '10:00',
        ]);

        $user->weeklyAvailabilities()->create([
            'day_of_week' => 1,
            'start_time' => '10:00',
            'end_time' => '12:00',
        ]);

        $user->availabilityExceptions()->create([
            'date' => '2026-10-26',
            'type' => 'extra_available',
            'start_time' => '11:00',
            'end_time' => '14:00',
        ]);

        $slots = $this->service->getSlots(
            $user->id,
            '2026-10-26',
            '2026-10-26'
        );

        $this->assertSame([
            [
                'start' => '2026-10-26T08:00:00+07:00',
                'end' => '2026-10-26T14:00:00+07:00',
            ],
        ], $slots);
    }

    public function test_slots_are_isolated_between_users(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();

        $owner->weeklyAvailabilities()->create([
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '10:00',
        ]);

        $otherUser->weeklyAvailabilities()->create([
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '10:00',
        ]);

        $otherUser->availabilityExceptions()->create([
            'date' => '2026-10-26',
            'type' => 'unavailable',
        ]);

        $ownerSlots = $this->service->getSlots(
            $owner->id,
            '2026-10-26',
            '2026-10-26'
        );

        $otherSlots = $this->service->getSlots(
            $otherUser->id,
            '2026-10-26',
            '2026-10-26'
        );

        $this->assertCount(1, $ownerSlots);
        $this->assertSame('2026-10-26T08:00:00+07:00', $ownerSlots[0]['start']);
        $this->assertSame([], $otherSlots);
    }

    public function test_empty_result_without_availability(): void
    {
        $user = User::factory()->create();

        $slots = $this->service->getSlots(
            $user->id,
            '2026-10-26',
            '2026-10-28'
        );

        $this->assertSame([], $slots);
    }

    public function test_invalid_date_range_throws(): void
    {
        $user = User::factory()->create();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'End date must be on or after start date.'
        );

        $this->service->getSlots($user->id, '2026-10-27', '2026-10-26');
    }

    public function test_invalid_weekly_interval_throws(): void
    {
        $user = User::factory()->create();

        $user->weeklyAvailabilities()->create([
            'day_of_week' => 1,
            'start_time' => '12:00',
            'end_time' => '12:00',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Slot end must be later than slot start.'
        );

        $this->service->getSlots($user->id, '2026-10-26', '2026-10-26');
    }

    public function test_invalid_exception_interval_throws(): void
    {
        $user = User::factory()->create();

        $user->availabilityExceptions()->create([
            'date' => '2026-10-27',
            'type' => 'extra_available',
            'start_time' => '15:00',
            'end_time' => '14:00',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Slot end must be later than slot start.'
        );

        $this->service->getSlots($user->id, '2026-10-27', '2026-10-27');
    }
}
