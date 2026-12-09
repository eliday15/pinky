<?php

namespace Tests\Feature\Incidents;

use App\Models\Employee;
use App\Models\Holiday;
use App\Models\Incident;
use App\Models\IncidentType;
use Tests\FeatureTestCase;

/**
 * Formato individual de vacaciones en MEDIA CARTA (Dani 2026-08-12): el
 * encargado imprime la hoja al capturar — fechas tomadas, desglose del saldo
 * y líneas de firma. Solo aplica a incidencias de categoría vacation y respeta
 * el scoping de visibilidad del módulo.
 */
class VacationFormPrintTest extends FeatureTestCase
{
    private function vacationIncident(): Incident
    {
        $type = IncidentType::factory()->create([
            'code' => 'VACX',
            'name' => 'Vacaciones',
            'category' => 'vacation',
        ]);
        $employee = Employee::factory()->create([
            'status' => 'active',
            'vacation_days_entitled' => 22,
            'vacation_days_used' => 10,
        ]);

        return Incident::factory()->approved()->create([
            'employee_id' => $employee->id,
            'incident_type_id' => $type->id,
            'start_date' => '2026-06-08',
            'end_date' => '2026-06-09',
            'days_count' => 2,
        ]);
    }

    public function test_vacation_form_downloads_as_half_letter_pdf(): void
    {
        $this->actingAsAdmin();
        $incident = $this->vacationIncident();

        $response = $this->get(route('incidents.vacationForm', $incident));

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('content-type'));
        $this->assertStringContainsString('attachment', (string) $response->headers->get('content-disposition'));
    }

    public function test_non_vacation_incident_returns_404(): void
    {
        $this->actingAsAdmin();
        $type = IncidentType::factory()->create(['code' => 'PERX', 'category' => 'permission']);
        $incident = Incident::factory()->approved()->create([
            'employee_id' => Employee::factory()->create()->id,
            'incident_type_id' => $type->id,
            'start_date' => '2026-06-08',
            'end_date' => '2026-06-08',
            'days_count' => 1,
        ]);

        $this->get(route('incidents.vacationForm', $incident))->assertNotFound();
    }

    public function test_supervisor_cannot_print_foreign_team_form(): void
    {
        $incident = $this->vacationIncident();
        $this->actingAsSupervisor(); // sin equipo que incluya al empleado

        $this->get(route('incidents.vacationForm', $incident))->assertForbidden();
    }

    public function test_holidays_are_not_listed_on_the_sheet(): void
    {
        // Dani 2026-12-08 (caso Candelaria 21/12–02/01): la hoja listaba el
        // 25/12 y el 01/01 y confundía a los empleados.
        Holiday::query()->whereIn('date', ['2032-12-25', '2033-01-01'])->delete();
        Holiday::factory()->create(['date' => '2032-12-25', 'name' => 'Navidad']);
        Holiday::factory()->create(['date' => '2033-01-01', 'name' => 'Año Nuevo']);
        $incident = $this->vacationIncident();
        $incident->update(['start_date' => '2032-12-23', 'end_date' => '2033-01-03', 'days_count' => 7]);
        $this->actingAsAdmin();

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

        $listed = array_map(fn ($d) => $d->toDateString(), $captured['dates']);
        $this->assertNotContains('2032-12-25', $listed);
        $this->assertNotContains('2033-01-01', $listed);
        $this->assertNotContains('2032-12-26', $listed, 'domingo tampoco');
        $this->assertContains('2032-12-24', $listed);
        $this->assertContains('2033-01-03', $listed);
    }

    /** @return array<string, mixed> datos que el controlador manda a la vista */
    private function captureSheetData(Incident $incident): array
    {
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

        return $captured;
    }

    public function test_pending_request_over_balance_says_it_exceeds_and_comes_from_next_year(): void
    {
        // Luis 2026-12-09 (su propio caso): tenía 13 días, la hoja de la
        // solicitud pendiente decía "toma 14 / pendientes 0" sin avisar.
        $incident = $this->vacationIncident();
        $incident->employee->update(['vacation_days_entitled' => 13, 'vacation_days_used' => 0]);
        $incident->update(['status' => 'pending', 'approved_by' => null, 'approved_at' => null, 'days_count' => 14]);
        $this->actingAsAdmin();

        $data = $this->captureSheetData($incident);

        $this->assertSame(1, $data['excede']);
        $html = view('pdf.vacation-form', $data)->render();
        $this->assertStringContainsString('Excede sus días por 1', $html);
        $this->assertStringContainsString('próximo año', $html);
    }

    public function test_request_within_balance_has_no_excess_line(): void
    {
        $incident = $this->vacationIncident(); // 22 de derecho, 10 usados, toma 2
        $incident->update(['status' => 'pending', 'approved_by' => null, 'approved_at' => null]);
        $this->actingAsAdmin();

        $data = $this->captureSheetData($incident);

        $this->assertSame(0, $data['excede']);
        $this->assertStringNotContainsString('Excede', view('pdf.vacation-form', $data)->render());
    }
}
