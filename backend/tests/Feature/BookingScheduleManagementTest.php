<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BookingScheduleManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(
            Carbon::parse('2026-11-20 08:00:00', 'Asia/Kolkata')
        );

        CarbonImmutable::setTestNow(
            CarbonImmutable::parse('2026-11-20 08:00:00', 'Asia/Kolkata')
        );

        DB::table('booking_settings')->updateOrInsert(
            ['id' => 1],
            [
                'timezone' => 'Asia/Kolkata',
                'default_duration_minutes' => 90,
                'slot_interval_minutes' => 30,
            ]
        );

        foreach (range(0, 6) as $weekday) {
            DB::table('booking_working_hours')->updateOrInsert(
                ['weekday' => $weekday],
                [
                    'is_open' => $weekday >= 1 && $weekday <= 6,
                    'opens_at' => $weekday >= 1 && $weekday <= 6
                        ? '09:00:00'
                        : null,
                    'closes_at' => $weekday >= 1 && $weekday <= 6
                        ? '18:00:00'
                        : null,
                ]
            );
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    private function createAdmin(): User
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->actingAs($admin, 'web');

        return $admin;
    }

    private function createBooking(
        string $date = '2026-11-23',
        string $time = '10:00:00',
        string $status = 'pending',
        int $duration = 90
    ): Booking {
        return Booking::create([
            'reference' => 'KILO-'.strtoupper(bin2hex(random_bytes(4))),
            'customer_name' => 'Test Customer',
            'email' => 'customer@example.com',
            'phone' => '1234567890',
            'service_type' => 'Portrait',
            'session_date' => $date,
            'session_time' => $time,
            'location' => 'Test Location',
            'status' => $status,
            'duration_minutes' => $duration,
        ]);
    }

    private function workingHours(
        ?int $closedWeekday = 0,
        string $closingTime = '18:00'
    ): array {
        $hours = [];

        foreach (range(0, 6) as $weekday) {
            $isOpen = $weekday !== $closedWeekday;

            $hours[] = [
                'weekday' => $weekday,
                'is_open' => $isOpen,
                'opens_at' => $isOpen ? '09:00' : null,
                'closes_at' => $isOpen ? $closingTime : null,
            ];
        }

        return $hours;
    }

    public function test_unauthenticated_user_cannot_access_schedule_settings(): void
    {
        $this->getJson('/api/admin/booking-schedule/settings')
            ->assertUnauthorized();
    }

    public function test_staff_member_cannot_manage_booking_schedule(): void
    {
        $staff = User::factory()->create([
            'role' => 'staff',
            'is_active' => true,
        ]);

        $this->actingAs($staff, 'web');

        $this->getJson('/api/admin/booking-schedule/settings')
            ->assertForbidden();
    }

    public function test_inactive_admin_cannot_manage_booking_schedule(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => false,
        ]);

        $this->actingAs($admin, 'web');

        $this->getJson('/api/admin/booking-schedule/settings')
            ->assertForbidden();
    }

    public function test_admin_can_read_booking_settings(): void
    {
        $this->createAdmin();

        $this->getJson('/api/admin/booking-schedule/settings')
            ->assertOk()
            ->assertJsonPath('settings.timezone', 'Asia/Kolkata')
            ->assertJsonPath('settings.default_duration_minutes', 90)
            ->assertJsonPath('settings.slot_interval_minutes', 30);
    }

    public function test_admin_can_update_booking_settings(): void
    {
        $this->createAdmin();

        $this->putJson('/api/admin/booking-schedule/settings', [
            'timezone' => 'UTC',
            'default_duration_minutes' => 120,
            'slot_interval_minutes' => 60,
        ])
            ->assertOk()
            ->assertJsonPath('settings.timezone', 'UTC')
            ->assertJsonPath('settings.default_duration_minutes', 120)
            ->assertJsonPath('settings.slot_interval_minutes', 60);

        $this->assertDatabaseHas('booking_settings', [
            'id' => 1,
            'timezone' => 'UTC',
            'default_duration_minutes' => 120,
            'slot_interval_minutes' => 60,
        ]);
    }

    public function test_invalid_booking_settings_are_rejected(): void
    {
        $this->createAdmin();

        $this->putJson('/api/admin/booking-schedule/settings', [
            'timezone' => 'Invalid/Timezone',
            'default_duration_minutes' => 0,
            'slot_interval_minutes' => 300,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'timezone',
                'default_duration_minutes',
                'slot_interval_minutes',
            ]);
    }

    public function test_timezone_cannot_change_while_future_bookings_exist(): void
    {
        $this->createAdmin();

        $this->createBooking();

        $this->putJson('/api/admin/booking-schedule/settings', [
            'timezone' => 'UTC',
            'default_duration_minutes' => 90,
            'slot_interval_minutes' => 30,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('timezone');

        $this->assertDatabaseHas('booking_settings', [
            'id' => 1,
            'timezone' => 'Asia/Kolkata',
        ]);
    }

    public function test_admin_can_read_working_hours(): void
    {
        $this->createAdmin();

        $this->getJson('/api/admin/booking-schedule/working-hours')
            ->assertOk()
            ->assertJsonCount(7, 'working_hours');
    }

    public function test_admin_can_update_working_hours(): void
    {
        $this->createAdmin();

        $this->putJson('/api/admin/booking-schedule/working-hours', [
            'working_hours' => $this->workingHours(),
        ])
            ->assertOk()
            ->assertJsonCount(7, 'working_hours');
    }

    public function test_working_hours_cannot_invalidate_existing_booking(): void
    {
        $this->createAdmin();

        $this->createBooking(
            '2026-11-23',
            '10:00:00',
            'pending',
            90
        );

        $this->putJson('/api/admin/booking-schedule/working-hours', [
            'working_hours' => $this->workingHours(
                closedWeekday: 0,
                closingTime: '10:30'
            ),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('working_hours');

        $this->assertDatabaseHas('booking_working_hours', [
            'weekday' => 1,
            'closes_at' => '18:00:00',
        ]);
    }

    public function test_admin_can_read_blocked_dates(): void
    {
        $this->createAdmin();

        $this->getJson('/api/admin/booking-schedule/blocked-dates')
            ->assertOk()
            ->assertJsonCount(0, 'blocked_dates');
    }

    public function test_admin_can_create_and_remove_blocked_date(): void
    {
        $this->createAdmin();

        $response = $this->postJson(
            '/api/admin/booking-schedule/blocked-dates',
            [
                'blocked_date' => '2026-11-24',
                'reason' => 'Studio maintenance',
            ]
        );

        $response->assertCreated()
            ->assertJsonPath(
                'blocked_date.reason',
                'Studio maintenance'
            );

        $blockedDateId = $response->json('blocked_date.id');

        $this->assertDatabaseHas('booking_blocked_dates', [
            'id' => $blockedDateId,
            'blocked_date' => '2026-11-24 00:00:00',
        ]);
        $this->deleteJson(
            "/api/admin/booking-schedule/blocked-dates/{$blockedDateId}"
        )->assertOk();

        $this->assertDatabaseMissing('booking_blocked_dates', [
            'id' => $blockedDateId,
        ]);
    }

    public function test_date_with_active_booking_cannot_be_blocked(): void
    {
        $this->createAdmin();

        $this->createBooking('2026-11-23');

        $this->postJson(
            '/api/admin/booking-schedule/blocked-dates',
            [
                'blocked_date' => '2026-11-23',
                'reason' => 'Unexpected closure',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('blocked_date');

        $this->assertDatabaseMissing('booking_blocked_dates', [
            'blocked_date' => '2026-11-23',
        ]);
    }
}
