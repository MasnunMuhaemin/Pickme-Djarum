<?php

namespace Tests\Feature;

use App\Models\Area;
use App\Models\Claim;
use App\Models\Outlet;
use App\Models\Participant;
use App\Models\Slot;
use App\Support\Waktu;
use Carbon\CarbonImmutable;
use Database\Seeders\CustomerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Waktu tersimpan UTC; tampilan dan batas hari/pekan memakai WIB. */
class WaktuTest extends TestCase
{
    use RefreshDatabase;

    public function test_utc_night_is_shown_as_next_wib_date(): void
    {
        $at = CarbonImmutable::parse('2026-12-10 18:30:00', 'UTC');

        $this->assertSame('11/12/2026 01:30', Waktu::wib($at));
        $this->assertSame('11 Dec 2026 01:30', Waktu::wib($at, 'd M Y H:i'));
    }

    public function test_week_starts_monday_midnight_wib(): void
    {
        // Minggu 18:00 UTC = Senin 01:00 WIB: sudah masuk pekan berikutnya.
        $week = Waktu::startOfWeek(CarbonImmutable::parse('2026-12-13 18:00:00', 'UTC'));

        $this->assertSame('2026-12-14', $week->toDateString());
        $this->assertSame('2026-12-13 17:00:00', $week->utc()->toDateTimeString());
    }

    public function test_daily_claim_count_resets_at_wib_midnight(): void
    {
        $this->seed(CustomerSeeder::class);
        // 06:00 WIB 11 Des = 23:00 UTC 10 Des.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-11 06:00:00', Waktu::TZ));

        $participant = Participant::create([
            'name' => 'Raka Pratama', 'whatsapp' => '081234567890', 'birth_date' => '2000-01-01',
            'area_id' => Area::first()->id, 'pin_hash' => Hash::make('4826'),
        ]);
        $slots = Slot::orderBy('id')->take(2)->pluck('id');
        $outlet = Outlet::first()->id;

        $claim = fn (int $i, string $submittedAt) => Claim::create([
            'participant_id' => $participant->id, 'outlet_id' => $outlet, 'slot_id' => $slots[$i],
            'code' => 'AAA'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), 'status' => 'approved',
            'submitted_at' => CarbonImmutable::parse($submittedAt, 'UTC'),
        ]);

        // 23:59 WIB 10 Des: masih hari sebelumnya.
        $claim(0, '2026-12-10 16:59:00');
        $this->assertSame(0, Participant::claimsTodayOf($participant->id));

        // 00:01 WIB 11 Des: sudah hari baru.
        $claim(1, '2026-12-10 17:01:00');
        $this->assertSame(1, Participant::claimsTodayOf($participant->id));

        CarbonImmutable::setTestNow();
    }
}
