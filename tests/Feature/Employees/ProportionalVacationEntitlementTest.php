<?php

namespace Tests\Feature\Employees;

use App\Models\Employee;
use App\Models\VacationTable;
use Illuminate\Support\Carbon;
use Tests\FeatureTestCase;

/**
 * Nuevo ingreso = parte proporcional (Luis 2026-12-07, caso Eloy Pérez Oxca:
 * ingresó 15/06/2026 y el sistema le daba 12 días completos).
 */
class ProportionalVacationEntitlementTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-07 12:00:00');
        VacationTable::query()->delete();
        VacationTable::insert([
            ['years_of_service' => 1, 'vacation_days' => 12, 'created_at' => now(), 'updated_at' => now()],
            ['years_of_service' => 2, 'vacation_days' => 14, 'created_at' => now(), 'updated_at' => now()],
            ['years_of_service' => 3, 'vacation_days' => 16, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function hire(string $date, int $entitled = 12, int $used = 0): Employee
    {
        return Employee::factory()->create([
            'status' => 'active',
            'hire_date' => $date,
            'vacation_days_entitled' => $entitled,
            'vacation_days_used' => $used,
            'vacation_days_reserved' => 0,
            'vacation_days_advanced' => 0,
        ]);
    }

    public function test_less_than_a_year_gets_the_proportional_part(): void
    {
        // 15/06 → 07/12 = 175 días: 12 × 175 / 365 = 5.75 → 5 completos.
        $this->assertSame(5, $this->hire('2026-06-15')->calculateVacationEntitlement());
        $this->assertSame(0, $this->hire('2026-12-30')->calculateVacationEntitlement(), 'aún no entra');
    }

    public function test_completed_years_keep_the_lft_table(): void
    {
        $this->assertSame(12, $this->hire('2025-12-07')->calculateVacationEntitlement());
        $this->assertSame(14, $this->hire('2024-09-16')->calculateVacationEntitlement());
    }

    public function test_preview_changes_nothing(): void
    {
        $e = $this->hire('2026-06-15');

        $this->artisan('vacations:prorate-new-hires')->assertSuccessful();

        $this->assertSame(12, (int) $e->fresh()->vacation_days_entitled);
    }

    public function test_apply_lowers_entitlement_and_moves_excess_used_to_advance(): void
    {
        $eloy = $this->hire('2026-06-15');
        // Ya tomó los 12 de enero a hoy: generó 10 (12 × 329 / 365 = 10.8).
        $took = $this->hire('2026-01-12', used: 12);
        $veteran = $this->hire('2020-01-01', entitled: 16, used: 4);

        $this->artisan('vacations:prorate-new-hires', ['--apply' => true])->assertSuccessful();

        $this->assertSame(5, (int) $eloy->fresh()->vacation_days_entitled);
        $this->assertSame(0, (int) $eloy->fresh()->vacation_days_advanced);

        $took->refresh();
        $this->assertSame(10, (int) $took->vacation_days_entitled);
        $this->assertSame(10, (int) $took->vacation_days_used);
        $this->assertSame(2, (int) $took->vacation_days_advanced, 'los 2 que tomó de más quedan como adelanto');

        $this->assertSame(16, (int) $veteran->fresh()->vacation_days_entitled, 'antigüedad mayor a 1 año no se toca');
    }
}
