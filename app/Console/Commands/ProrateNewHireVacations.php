<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\VacationTable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Corrige el derecho de vacaciones de quien aún no cumple su primer año.
 *
 * El formulario de empleados le daba los 12 días completos del primer año a
 * todo nuevo ingreso (redondeaba la antigüedad a 1 año). Luis 2026-12-07:
 * "solo debería de la parte proporcional" (caso Eloy Pérez Oxca, ingreso
 * 15/06/2026). Este comando baja el derecho a lo proporcional; si ya había
 * usado más, el excedente queda como adelanto del próximo año (deuda que se
 * descuenta de su siguiente derecho) en lugar de dejar un saldo negativo.
 *
 * Sin --apply solo muestra la propuesta.
 */
class ProrateNewHireVacations extends Command
{
    protected $signature = 'vacations:prorate-new-hires {--apply : Aplicar los cambios}';

    protected $description = 'Ajusta el derecho de vacaciones de los nuevos ingresos (<1 año) a la parte proporcional';

    public function handle(): int
    {
        $table = VacationTable::orderBy('years_of_service')->get();
        $rows = [];

        Employee::where('status', 'active')
            ->whereNotNull('hire_date')
            ->where('hire_date', '>', now()->subYear())
            ->orderBy('hire_date')
            ->get()
            ->each(function (Employee $e) use ($table, &$rows): void {
                $proportional = (int) $e->calculateVacationEntitlement($table);
                $entitled = (int) $e->vacation_days_entitled;

                if ($entitled <= $proportional) {
                    return;
                }

                $used = (int) $e->vacation_days_used;
                $newUsed = min($used, $proportional);
                $advance = $used - $newUsed;

                $rows[] = [
                    'employee' => $e,
                    'hire' => $e->hire_date->format('d/m/Y'),
                    'from' => $entitled,
                    'to' => $proportional,
                    'used' => $used,
                    'new_used' => $newUsed,
                    'advance' => $advance,
                ];
            });

        $this->table(
            ['Empleado', 'Ingreso', 'Derecho', 'Proporcional', 'Usados', 'Pasa a adelanto'],
            array_map(fn (array $r): array => [
                $r['employee']->full_name, $r['hire'], $r['from'], $r['to'], $r['used'], $r['advance'],
            ], $rows),
        );
        $this->info(count($rows).' colaborador(es) con más días de los que han generado.');

        if (! $this->option('apply')) {
            $this->line('Vista previa: no se cambió nada. Usa --apply para aplicar.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($rows): void {
            foreach ($rows as $r) {
                /** @var Employee $e */
                $e = $r['employee'];
                $e->update([
                    'vacation_days_entitled' => $r['to'],
                    'vacation_days_used' => $r['new_used'],
                    'vacation_days_advanced' => (int) $e->vacation_days_advanced + $r['advance'],
                ]);
                $e->recordAuditEvent(
                    action: AuditLog::ACTION_UPDATE,
                    description: "Vacaciones proporcionales de nuevo ingreso: derecho {$r['from']} → {$r['to']}"
                        .($r['advance'] > 0 ? ", {$r['advance']} día(s) ya tomados pasan a adelanto del próximo año" : ''),
                );
            }
        });

        $this->info('Aplicado.');

        return self::SUCCESS;
    }
}
