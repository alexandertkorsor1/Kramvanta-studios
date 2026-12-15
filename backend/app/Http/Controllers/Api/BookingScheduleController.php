<?php

namespace App\Http\Controllers\Api;

use App\Contracts\BookingDateLock;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingBlockedDate;
use App\Models\BookingSetting;
use App\Models\BookingWorkingHour;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BookingScheduleController extends Controller
{
    public function __construct(
        private readonly BookingDateLock $dateLock
    ) {}

    /**
     * Return the current booking settings.
     */
    public function settings(): JsonResponse
    {
        $settings = BookingSetting::query()->findOrFail(1);

        return response()->json([
            'settings' => $settings,
        ]);
    }

    /**
     * Update booking settings.
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'timezone' => [
                'required',
                'string',
                Rule::in(timezone_identifiers_list()),
            ],
            'default_duration_minutes' => [
                'required',
                'integer',
                'between:1,720',
            ],
            'slot_interval_minutes' => [
                'required',
                'integer',
                'between:1,240',
            ],
        ]);

        $settings = DB::transaction(function () use ($validated) {
            $this->dateLock->lockSchedulingChanges();

            $settings = BookingSetting::query()
                ->whereKey(1)
                ->lockForUpdate()
                ->firstOrFail();

            if ($settings->timezone !== $validated['timezone']) {
                $today = CarbonImmutable::now($settings->timezone)
                    ->toDateString();

                $hasFutureBookings = Booking::query()
                    ->whereIn('status', ['pending', 'confirmed'])
                    ->whereDate('session_date', '>=', $today)
                    ->lockForUpdate()
                    ->first() !== null;
                if ($hasFutureBookings) {
                    throw ValidationException::withMessages([
                        'timezone' => [
                            'The timezone cannot be changed while future pending or confirmed bookings exist.',
                        ],
                    ]);
                }
            }

            $settings->update($validated);

            return $settings->fresh();
        });

        return response()->json([
            'message' => 'Booking settings updated successfully.',
            'settings' => $settings,
        ]);
    }

    /**
     * Return all seven days of working hours.
     */
    public function workingHours(): JsonResponse
    {
        return response()->json([
            'working_hours' => BookingWorkingHour::query()
                ->orderBy('weekday')
                ->get(),
        ]);
    }

    /**
     * Update the complete weekly working schedule.
     */
    public function updateWorkingHours(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'working_hours' => [
                'required',
                'array',
                'size:7',
            ],
            'working_hours.*.weekday' => [
                'required',
                'integer',
                'between:0,6',
            ],
            'working_hours.*.is_open' => [
                'required',
                'boolean',
            ],
            'working_hours.*.opens_at' => [
                'nullable',
                'date_format:H:i',
            ],
            'working_hours.*.closes_at' => [
                'nullable',
                'date_format:H:i',
            ],
        ]);

        $hours = collect($validated['working_hours']);

        if ($hours->pluck('weekday')->unique()->count() !== 7) {
            throw ValidationException::withMessages([
                'working_hours' => [
                    'Each weekday from 0 to 6 must appear exactly once.',
                ],
            ]);
        }

        $hoursByDay = [];

        foreach ($hours as $hour) {
            $weekday = (int) $hour['weekday'];
            $isOpen = (bool) $hour['is_open'];
            $opensAt = $hour['opens_at'] ?? null;
            $closesAt = $hour['closes_at'] ?? null;

            if ($isOpen) {
                if (! $opensAt || ! $closesAt) {
                    throw ValidationException::withMessages([
                        'working_hours' => [
                            "Opening and closing times are required for weekday {$weekday}.",
                        ],
                    ]);
                }

                if ($closesAt <= $opensAt) {
                    throw ValidationException::withMessages([
                        'working_hours' => [
                            "Closing time must be later than opening time for weekday {$weekday}.",
                        ],
                    ]);
                }
            } else {
                $opensAt = null;
                $closesAt = null;
            }

            $hoursByDay[$weekday] = [
                'is_open' => $isOpen,
                'opens_at' => $opensAt,
                'closes_at' => $closesAt,
            ];
        }

        DB::transaction(function () use ($hoursByDay) {
            $this->dateLock->lockSchedulingChanges();

            $settings = BookingSetting::query()
                ->whereKey(1)
                ->lockForUpdate()
                ->firstOrFail();

            $today = CarbonImmutable::now($settings->timezone)
                ->toDateString();

            $bookings = Booking::query()
                ->whereIn('status', ['pending', 'confirmed'])
                ->whereDate('session_date', '>=', $today)
                ->lockForUpdate()
                ->get();

            // Do not change hours in a way that invalidates an existing booking.
            foreach ($bookings as $booking) {
                $date = $booking->session_date->format('Y-m-d');
                $weekday = CarbonImmutable::parse($date, $settings->timezone)
                    ->dayOfWeek;

                $day = $hoursByDay[$weekday];

                if (! $day['is_open']) {
                    throw ValidationException::withMessages([
                        'working_hours' => [
                            "The new schedule closes a day containing booking {$booking->reference}.",
                        ],
                    ]);
                }

                $start = CarbonImmutable::parse(
                    $date.' '.$booking->session_time,
                    $settings->timezone
                );

                $end = $start->addMinutes(
                    (int) $booking->duration_minutes
                );

                $opensAt = CarbonImmutable::parse(
                    $date.' '.$day['opens_at'],
                    $settings->timezone
                );

                $closesAt = CarbonImmutable::parse(
                    $date.' '.$day['closes_at'],
                    $settings->timezone
                );

                if ($start->lt($opensAt) || $end->gt($closesAt)) {
                    throw ValidationException::withMessages([
                        'working_hours' => [
                            "The new hours conflict with booking {$booking->reference}.",
                        ],
                    ]);
                }
            }

            foreach ($hoursByDay as $weekday => $day) {
                BookingWorkingHour::query()->updateOrCreate(
                    ['weekday' => $weekday],
                    $day
                );
            }
        });

        return response()->json([
            'message' => 'Weekly working hours updated successfully.',
            'working_hours' => BookingWorkingHour::query()
                ->orderBy('weekday')
                ->get(),
        ]);
    }

    /**
     * List blocked dates.
     */
    public function blockedDates(): JsonResponse
    {
        return response()->json([
            'blocked_dates' => BookingBlockedDate::query()
                ->orderBy('blocked_date')
                ->get(),
        ]);
    }

    /**
     * Add a blocked date.
     */
    public function storeBlockedDate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'blocked_date' => [
                'required',
                'date_format:Y-m-d',
            ],
            'reason' => [
                'nullable',
                'string',
                'max:255',
            ],
        ]);

        $blockedDate = DB::transaction(function () use ($validated) {
            $this->dateLock->lockSchedulingChanges();
            $this->dateLock->lock($validated['blocked_date']);

            $settings = BookingSetting::query()->findOrFail(1);

            $today = CarbonImmutable::now($settings->timezone)
                ->toDateString();

            if ($validated['blocked_date'] < $today) {
                throw ValidationException::withMessages([
                    'blocked_date' => [
                        'A past date cannot be blocked.',
                    ],
                ]);
            }

            $hasBookings = Booking::query()
                ->whereDate('session_date', $validated['blocked_date'])
                ->whereIn('status', ['pending', 'confirmed'])
                ->lockForUpdate()
                ->first() !== null;

            if ($hasBookings) {
                throw ValidationException::withMessages([
                    'blocked_date' => [
                        'This date has pending or confirmed bookings and cannot be blocked.',
                    ],
                ]);
            }

            return BookingBlockedDate::query()->create($validated);
        });

        return response()->json([
            'message' => 'Blocked date added successfully.',
            'blocked_date' => $blockedDate,
        ], 201);
    }

    /**
     * Remove a blocked date.
     */
    public function destroyBlockedDate(int $blockedDate): JsonResponse
    {
        DB::transaction(function () use ($blockedDate) {
            $this->dateLock->lockSchedulingChanges();

            $record = BookingBlockedDate::query()
                ->lockForUpdate()
                ->findOrFail($blockedDate);

            $this->dateLock->lock(
                $record->blocked_date->format('Y-m-d')
            );

            $record->delete();
        });

        return response()->json([
            'message' => 'Blocked date removed successfully.',
        ]);
    }
}
