<?php

namespace Tests\Feature\Incidents;

use App\Models\Employee;
use App\Models\Incident;
use App\Models\IncidentType;
use App\Models\TwoFactorDevice;
use App\Models\User;
use App\Services\DecemberVacationService;
use Illuminate\Support\Facades\Crypt;
use PragmaRX\Google2FA\Google2FA;
use Tests\FeatureTestCase;

/**
 * Adelantar vacaciones del próximo año (Luis 2026-12-03): "tengo que poder
 * adelantar vacaciones del proximo año, esto es para pagarles completo a todos
 * los empleados". Caso Diana Olague: 22 de derecho, 12 usados y 1 h gastada de
 * su bolsa → 9.875 disponibles; pidió 10 (21-dic al 2-ene) y no se podía
 * aprobar ni con la emergencia de diciembre.
 *
 * Al aprobar, el Administrador marca "Adelantar del próximo año": lo que el
 * saldo no alcance queda en `vacation_days_advanced` y se salda con su
 * siguiente derecho (Employee::settleVacationAdvance()).
 */
class AdvanceNextYearVacationTest extends FeatureTestCase
{
    private function employee(int $entitled, int $used = 0, float $hoursUsed = 0): Employee
    {
        return Employee::factory()->create([
            'status' => 'active',
            'hire_date' => '2018-02-26',
            'vacation_days_entitled' => $entitled,
            'vacation_days_used' => $used,
            'vacation_days_reserved' => 0,
            'vacation_days_advanced' => 0,
            'vacation_hours_used' => $hoursUsed,
            'vacation_hours_credited' => $hoursUsed,
        ]);
    }

    private function pendingVacation(Employee $e, int $days): Incident
    {
        $type = IncidentType::firstOrCreate(
            ['code' => 'VAC'],
            [
                'name' => 'Vacaciones',
                'category' => 'vacation',
                'is_paid' => true,
                'deducts_vacation' => true,
                'requires_approval' => true,
                'color' => '#10B981',
            ],
        );

        return Incident::factory()->create([
            'employee_id' => $e->id,
            'incident_type_id' => $type->id,
            'start_date' => '2026-12-21',
            'end_date' => '2027-01-02',
            'days_count' => $days,
            'status' => 'pending',
        ]);
    }

    private function attachRealTwoFactor(User $user): string
    {
        TwoFactorDevice::where('user_id', $user->id)->delete();

        $google = new Google2FA();
        $secret = $google->generateSecretKey();

        TwoFactorDevice::create([
            'user_id' => $user->id,
            'name' => 'Encrypted Authenticator',
            'secret' => Crypt::encryptString($secret),
            'confirmed_at' => now(),
        ]);

        return $google->getCurrentOtp($secret);
    }

    /** @param array<string, mixed> $extra */
    private function approveAsAdmin(Incident $incident, array $extra = []): \Illuminate\Testing\TestResponse
    {
        $admin = $this->actingAsAdmin();

        return $this->post(route('incidents.approve', $incident), [
            'two_factor_code' => $this->attachRealTwoFactor($admin),
            ...$extra,
        ]);
    }

    public function test_without_advance_the_short_balance_explains_the_hours_and_the_option(): void
    {
        $e = $this->employee(entitled: 22, used: 12, hoursUsed: 1);
        $incident = $this->pendingVacation($e, 10);

        $this->approveAsAdmin($incident)->assertSessionHasErrors('saldo');

        $error = session('errors')->first('saldo');
        $this->assertStringContainsString('1 h de su bolsa de horas', $error);
        $this->assertStringContainsString('Adelantar del proximo año', $error);
        $this->assertSame('pending', $incident->fresh()->status);
    }

    public function test_diana_case_is_approved_advancing_what_is_missing(): void
    {
        $e = $this->employee(entitled: 22, used: 12, hoursUsed: 1);
        $incident = $this->pendingVacation($e, 10);

        $this->approveAsAdmin($incident, ['advance_vacation_days' => true])->assertSessionHasNoErrors();

        $e->refresh();
        $this->assertSame('approved', $incident->fresh()->status);
        $this->assertSame(21, (int) $e->vacation_days_used);
        $this->assertSame(1, (int) $e->vacation_days_advanced, 'la hora que faltaba se adelanta como 1 día');
        $this->assertSame(0.0, $e->vacation_days_available_for_request);
    }

    public function test_veteran_without_days_gets_the_missing_ones_advanced_and_settled_next_year(): void
    {
        // Derecho 16, usó 10 → 6 disponibles; pide 10 para diciembre.
        $e = $this->employee(entitled: 16, used: 10);
        $incident = $this->pendingVacation($e, 10);

        $this->approveAsAdmin($incident, ['advance_vacation_days' => true])->assertSessionHasNoErrors();

        $e->refresh();
        $this->assertSame(16, (int) $e->vacation_days_used);
        $this->assertSame(4, (int) $e->vacation_days_advanced);

        // En su aniversario genera 18: la deuda de 4 se salda sola.
        $e->update(['vacation_days_entitled' => 34]);
        $this->assertSame(4, $e->settleVacationAdvance());
        $this->assertSame(20, (int) $e->fresh()->vacation_days_used);
        $this->assertSame(0, (int) $e->fresh()->vacation_days_advanced);
        $this->assertEquals(14, $e->fresh()->vacation_days_available_for_request, 'de los 18 nuevos le quedan 14');
    }

    public function test_advance_does_nothing_when_the_balance_is_enough(): void
    {
        $e = $this->employee(entitled: 16, used: 2);
        $incident = $this->pendingVacation($e, 10);

        $this->approveAsAdmin($incident, ['advance_vacation_days' => true])->assertSessionHasNoErrors();

        $e->refresh();
        $this->assertSame(12, (int) $e->vacation_days_used);
        $this->assertSame(0, (int) $e->vacation_days_advanced);
    }

    public function test_advance_combines_with_the_december_reserve(): void
    {
        // Derecho 16 con 10 apartados de diciembre; pide 20 con emergencia y
        // adelanto: 6 normales + 10 de la reserva + 4 adelantados.
        $e = $this->employee(entitled: 16);
        app(DecemberVacationService::class)->apply(10);
        $incident = $this->pendingVacation($e, 20);

        $this->approveAsAdmin($incident, [
            'use_reserved_days' => true,
            'advance_vacation_days' => true,
        ])->assertSessionHasNoErrors();

        $e->refresh();
        $this->assertSame(16, (int) $e->vacation_days_used);
        $this->assertSame(0, (int) $e->vacation_days_reserved);
        $this->assertSame(4, (int) $e->vacation_days_advanced);
        $this->assertSame(10, (int) $incident->fresh()->reserved_days_taken);
    }

    public function test_rrhh_cannot_approve_so_cannot_advance(): void
    {
        $e = $this->employee(entitled: 16, used: 10);
        $incident = $this->pendingVacation($e, 10);

        $rrhh = $this->actingAsRrhh();
        $this->post(route('incidents.approve', $incident), [
            'two_factor_code' => $this->attachRealTwoFactor($rrhh),
            'advance_vacation_days' => true,
        ])->assertForbidden();

        $this->assertSame(0, (int) $e->fresh()->vacation_days_advanced);
    }

    public function test_deleting_the_vacation_returns_the_advance_and_the_used_days(): void
    {
        $e = $this->employee(entitled: 16, used: 10);
        $incident = $this->pendingVacation($e, 10);
        $this->approveAsAdmin($incident, ['advance_vacation_days' => true])->assertSessionHasNoErrors();
        $this->assertSame(4, (int) $incident->fresh()->advanced_days_taken);

        $this->delete(route('incidents.destroy', $incident))->assertSessionHasNoErrors();

        $e->refresh();
        $this->assertSame(10, (int) $e->vacation_days_used, 'vuelve a los 10 usados de antes');
        $this->assertSame(0, (int) $e->vacation_days_advanced, 'la deuda se cancela');
    }

    public function test_the_vacation_sheet_shows_the_advanced_days_and_the_right_previous_days(): void
    {
        // Caso Alejandra García (Luis 2026-12-07): derecho 14, ya había tomado
        // 5, pidió 10 → 9 de saldo + 1 adelantado. La hoja debe decir 5
        // tomados antes (no 4) y mostrar el día adelantado.
        $e = $this->employee(entitled: 14, used: 5);
        $incident = $this->pendingVacation($e, 10);
        $this->approveAsAdmin($incident, ['advance_vacation_days' => true])->assertSessionHasNoErrors();

        $captured = [];
        \Barryvdh\DomPDF\Facade\Pdf::shouldReceive('loadView')->once()
            ->withArgs(function (string $view, array $data) use (&$captured): bool {
                $captured = $data;

                return true;
            })
            ->andReturnSelf();
        \Barryvdh\DomPDF\Facade\Pdf::shouldReceive('setPaper')->andReturnSelf();
        \Barryvdh\DomPDF\Facade\Pdf::shouldReceive('download')->andReturn(response('pdf'));

        $this->get(route('incidents.vacationForm', $incident))->assertOk();

        $this->assertSame('5', $captured['anteriores']);
        $this->assertSame(1, $captured['adelantados']);
        $this->assertStringContainsString(
            'Días adelantados del próximo año:',
            view('pdf.vacation-form', $captured)->render(),
        );
    }

    public function test_employee_pages_receive_the_advanced_days(): void
    {
        $e = $this->employee(entitled: 14, used: 14);
        $e->update(['vacation_days_advanced' => 1]);
        $this->actingAsAdmin();

        $this->get(route('employees.show', $e))->assertOk()
            ->assertInertia(fn ($page) => $page->where('employee.vacation_days_advanced', 1));
        $this->get(route('employees.edit', $e))->assertOk()
            ->assertInertia(fn ($page) => $page->where('employee.vacation_days_advanced', 1));
    }
}
