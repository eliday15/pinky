<?php

namespace App\Models;

use App\Traits\Auditable;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Incident model for tracking employee incidents (vacations, sick leave, etc.).
 */
class Incident extends Model
{
    use HasFactory, SoftDeletes, Auditable;

    /**
     * The module name for audit logging.
     */
    protected string $auditModule = 'incidents';

    /**
     * Fields to exclude from audit logs.
     */
    protected array $auditExcluded = ['created_at', 'updated_at', 'deleted_at'];

    /**
     * Human readable name of this incident for the audit trail.
     */
    public function auditSubjectLabel(): string
    {
        $type = $this->incidentType?->name ?? 'Incidencia';
        $employee = $this->employee?->full_name;
        $start = $this->auditDate($this->start_date);
        $end = $this->auditDate($this->end_date);

        $range = $start && $end && $start !== $end ? "{$start} al {$end}" : ($start ?? '');

        return trim($type
            . ($employee ? " de {$employee}" : '')
            . ($range ? " ({$range})" : ''));
    }

    protected $fillable = [
        'employee_id',
        'incident_type_id',
        'start_date',
        'end_date',
        'days_count',
        'reserved_days_taken',
        'advanced_days_taken',
        'reason',
        'late_month',
        'document_path',
        'start_time',
        'end_time',
        'hours',
        'status',
        'approved_by',
        'approved_at',
        'rejection_reason',
        'pay_worked_days',
        'converts_to_vacation_hours',
        'migrated_from_authorization_id',
    ];

    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'approved_at' => 'datetime',
        'pay_worked_days' => 'boolean',
        'converts_to_vacation_hours' => 'boolean',
        'reserved_days_taken' => 'integer',
        'advanced_days_taken' => 'integer',
    ];

    /**
     * Get the employee this incident belongs to.
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * Get the incident type.
     */
    public function incidentType(): BelongsTo
    {
        return $this->belongsTo(IncidentType::class);
    }

    /**
     * Get the user who approved this incident.
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * Scope for pending incidents.
     */
    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    /**
     * Scope for approved incidents.
     */
    public function scopeApproved($query)
    {
        return $query->where('status', 'approved');
    }

    /**
     * Incidencias activas del mismo concepto que se cruzan con un rango.
     *
     * Conceptos distintos pueden coexistir el mismo día: por ejemplo, una FRT
     * fechada el primer día del mes es un cargo contable del mes anterior y no
     * debe impedir capturar un PEN real de ese día. Los vales HxV tampoco
     * ocupan fechas, por lo que quedan fuera del conflicto.
     */
    public function scopeActiveConceptOverlap(
        $query,
        int $employeeId,
        int $incidentTypeId,
        string $startDate,
        string $endDate,
        ?int $exceptIncidentId = null,
    ) {
        return $query
            ->where('employee_id', $employeeId)
            ->where('incident_type_id', $incidentTypeId)
            ->whereIn('status', ['pending', 'approved'])
            ->where('converts_to_vacation_hours', false)
            ->where('start_date', '<=', $endDate)
            ->where('end_date', '>=', $startDate)
            ->when($exceptIncidentId !== null, fn ($q) => $q->whereKeyNot($exceptIncidentId));
    }

    /**
     * Scope for incidents in date range.
     */
    public function scopeDateRange($query, $startDate, $endDate)
    {
        return $query->where(function ($q) use ($startDate, $endDate) {
            $q->whereBetween('start_date', [$startDate, $endDate])
              ->orWhereBetween('end_date', [$startDate, $endDate])
              ->orWhere(function ($q2) use ($startDate, $endDate) {
                  $q2->where('start_date', '<=', $startDate)
                     ->where('end_date', '>=', $endDate);
              });
        });
    }

    /**
     * ¿El tipo de incidencia JUSTIFICA la ausencia/retardo del día para
     * efectos de bonos y reportes? (DECISIONES_NEGOCIO_2026-06-04.md §8:
     * "lo justificado no rompe el bono"; solo lo SIN justificar penaliza.)
     *
     * - vacation / sick_leave / permission: siempre justifican.
     * - absence: solo con goce (FJU "falta justificada"); FIN/SUS son
     *   disciplinarias y no justifican.
     * - late_accumulation (FRT): es una sanción, nunca justifica.
     */
    public static function typeJustifiesAbsence(IncidentType $type): bool
    {
        return match ($type->category) {
            'vacation', 'sick_leave', 'permission' => true,
            'absence' => (bool) $type->is_paid,
            default => false,
        };
    }

    /**
     * Precedencia de una incidencia que representa el estado económico real
     * de un día. Una incapacidad sustituye cualquier hoja/permiso ordinario;
     * vacaciones sustituyen permisos, y un permiso justificado sustituye una
     * falta del mismo día. FRT no participa: su fecha es el cargo contable del
     * mes anterior y se procesa por separado.
     */
    public static function dailyEconomicCategoryRank(?IncidentType $type): int
    {
        return match ($type?->category) {
            'sick_leave' => 500,
            'vacation' => 400,
            'permission' => 300,
            'absence' => 200,
            'special' => 100,
            default => 0,
        };
    }

    /**
     * Decide de forma estable qué fila aporta el efecto de una fecha.
     *
     * Dentro de la misma categoría se honra el orden del catálogo
     * (priority ascendente); los ids resuelven empates para que el resultado no
     * dependa del orden de una consulta.
     */
    public static function preferredDailyEconomicIncident(?self $current, self $candidate): self
    {
        if ($current === null) {
            return $candidate;
        }

        $currentKey = [
            -self::dailyEconomicCategoryRank($current->incidentType),
            (int) ($current->incidentType?->priority ?? 0),
            (int) $current->incident_type_id,
            (int) $current->id,
        ];
        $candidateKey = [
            -self::dailyEconomicCategoryRank($candidate->incidentType),
            (int) ($candidate->incidentType?->priority ?? 0),
            (int) $candidate->incident_type_id,
            (int) $candidate->id,
        ];

        return $candidateKey < $currentKey ? $candidate : $current;
    }

    /**
     * Fechas cubiertas por incidencias aprobadas que justifican, por empleado,
     * acotadas al rango dado: [employee_id => ['Y-m-d' => true, ...]].
     *
     * Única fuente de la regla de justificación para reportes (faltas,
     * salidas tempranas) — debe coincidir siempre con lo que nómina respeta.
     */
    public static function justifiedDatesByEmployee(iterable $employeeIds, string $startDate, string $endDate): array
    {
        return self::coveredDatesByEmployee($employeeIds, $startDate, $endDate, false);
    }

    /**
     * Fechas en las que un RETARDO queda justificado, por empleado — la regla
     * de los reportes de retardos (web, CSV y "llegadas tarde").
     *
     * Más estricta que justifiedDatesByEmployee: solo cuenta la incidencia de
     * DÍA COMPLETO (sin horario) que no sea "a cuenta de horas" (HxV). Un
     * permiso con horario (PDJ de mediodía, PSA de salida) no tiene que ver
     * con la hora de entrada, y una vacación HxV solo manda horas a la bolsa:
     * el empleado sí trabajó. Antes esos días borraban el retardo del reporte
     * mientras la nómina sí lo contaba para la falta por retardos (Luis
     * 2026-10-28, Lorenzo Tapia: 8 retardos en octubre, el reporte decía 3).
     * El permiso de entrada (PEN) ya lo resuelve el sync quitando el retardo.
     */
    public static function lateExcusedDatesByEmployee(iterable $employeeIds, string $startDate, string $endDate): array
    {
        return self::coveredDatesByEmployee($employeeIds, $startDate, $endDate, true);
    }

    private static function coveredDatesByEmployee(iterable $employeeIds, string $startDate, string $endDate, bool $fullDayOnly): array
    {
        $incidents = self::query()
            ->where('status', 'approved')
            ->whereIn('employee_id', collect($employeeIds)->all())
            ->where('start_date', '<=', $endDate)
            ->where('end_date', '>=', $startDate)
            ->with('incidentType')
            ->get();

        $map = [];

        foreach ($incidents as $incident) {
            if (! $incident->incidentType || ! self::typeJustifiesAbsence($incident->incidentType)) {
                continue;
            }
            if ($fullDayOnly && ($incident->start_time !== null || $incident->converts_to_vacation_hours)) {
                continue;
            }

            $from = Carbon::parse($incident->start_date)->max(Carbon::parse($startDate));
            $to = Carbon::parse($incident->end_date)->min(Carbon::parse($endDate));

            for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
                $map[$incident->employee_id][$day->toDateString()] = true;
            }
        }

        return $map;
    }

    /**
     * Como justifiedDatesByEmployee, pero con la CATEGORÍA visible por fecha:
     * [employee_id => ['Y-m-d' => 'vacation'|'sick_leave'|'permission']].
     * La usa Asistencia para mostrar "Vacaciones"/"Incapacidad"/"Permiso" en
     * lugar de "Ausente" (Dani 2026-08-13) — solo DISPLAY: el status crudo del
     * registro no cambia, así nómina y reportes siguen con su propia regla
     * (typeJustifiesAbsence). La categoría 'absence' (falta justificada
     * pagada) NO se mapea a propósito: sigue viéndose como falta.
     */
    public static function coveredStatusByEmployee(iterable $employeeIds, string $startDate, string $endDate): array
    {
        $displayable = ['vacation', 'sick_leave', 'permission'];

        $incidents = self::query()
            ->where('status', 'approved')
            ->whereIn('employee_id', collect($employeeIds)->all())
            ->where('start_date', '<=', $endDate)
            ->where('end_date', '>=', $startDate)
            ->with('incidentType')
            ->get();

        $winners = [];

        foreach ($incidents as $incident) {
            $category = $incident->incidentType?->category;
            if (! in_array($category, $displayable, true)) {
                continue;
            }

            $from = Carbon::parse($incident->start_date)->max(Carbon::parse($startDate));
            $to = Carbon::parse($incident->end_date)->min(Carbon::parse($endDate));

            for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
                $date = $day->toDateString();
                $current = $winners[$incident->employee_id][$date] ?? null;
                $winners[$incident->employee_id][$date] = self::preferredDailyEconomicIncident($current, $incident);
            }
        }

        $map = [];
        foreach ($winners as $employeeId => $dates) {
            foreach ($dates as $date => $incident) {
                $map[$employeeId][$date] = $incident->incidentType->category;
            }
        }

        return $map;
    }

    /**
     * Días de ESTA incidencia que solapan el rango [start, end], contados
     * según el count_mode del tipo (DECISIONES §6): calendario para
     * incapacidades (estándar IMSS), hábiles para vacaciones/permisos.
     *
     * Fuente ÚNICA del prorrateo: la consumen la nómina y los reportes
     * (auditoría #86 — el reporte mensual sumaba days_count crudo).
     *
     * @param  list<string>  $holidayDates  fechas 'Y-m-d' festivas del rango
     */
    public function overlapDays(Carbon $startDate, Carbon $endDate, Employee $employee, array $holidayDates = []): int
    {
        $from = Carbon::parse($this->start_date)->max($startDate);
        $to = Carbon::parse($this->end_date)->min($endDate);

        if ($from->gt($to)) {
            return 0;
        }

        $countMode = $this->incidentType->count_mode ?? IncidentType::COUNT_WORKING_DAYS;

        if ($countMode === IncidentType::COUNT_CALENDAR_DAYS) {
            return (int) $from->diffInDays($to) + 1;
        }

        $days = 0;

        for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
            if (in_array($day->toDateString(), $holidayDates, true)) {
                continue;
            }
            if ($employee->isEffectiveWorkingDay($day->englishDayOfWeek)) {
                $days++;
            }
        }

        // Regla de vacaciones (Dani, 2026-06-24): en una semana con 3+ días de
        // vacaciones, el sábado de esa semana también cuenta. Solo aplica a
        // vacaciones (descuentan saldo) y solo sobre el solape [from, to].
        if ($this->incidentType->deducts_vacation) {
            $days += self::saturdayVacationBonusDays($from, $to, $employee, $holidayDates);
        }

        return $days;
    }

    /**
     * Sábados extra que las vacaciones suman por la regla de Dani (2026-06-24,
     * aclarada 2026-07-01): en cada semana (lun–dom) con 3 o más días de
     * vacaciones, el sábado de esa semana también se cuenta como vacación,
     * INDEPENDIENTEMENTE de qué días sean y aunque el sábado quede FUERA del
     * rango solicitado (p. ej. vacaciones mié–vie suman también el sábado). No
     * se cuenta si el sábado es festivo, ni si el empleado ya lo trabaja (para
     * no duplicarlo con el conteo de días hábiles).
     *
     * @param  list<string>  $holidayDates  fechas 'Y-m-d' festivas del rango
     */
    public static function saturdayVacationBonusDays(Carbon $from, Carbon $to, Employee $employee, array $holidayDates = []): int
    {
        // Si el sábado ya es día laborable del empleado, su jornada ya lo cuenta
        // como hábil: la regla no suma nada (evita doble conteo).
        if ($employee->isEffectiveWorkingDay('Saturday')) {
            return 0;
        }

        $perWeek = []; // lunes de la semana => # de días de vacaciones hábiles

        for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
            $weekKey = $day->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
            $isHoliday = in_array($day->toDateString(), $holidayDates, true);

            if (! $isHoliday && $employee->isEffectiveWorkingDay($day->englishDayOfWeek)) {
                $perWeek[$weekKey] = ($perWeek[$weekKey] ?? 0) + 1;
            }
        }

        $extra = 0;
        foreach ($perWeek as $weekKey => $count) {
            if ($count < 3) {
                continue;
            }

            // El sábado de esa semana (lunes + 5), aunque caiga fuera del rango.
            $saturday = Carbon::parse($weekKey)->addDays(5)->toDateString();
            if (in_array($saturday, $holidayDates, true) || Holiday::isHoliday($saturday)) {
                continue;
            }

            $extra++;
        }

        return $extra;
    }

    /**
     * Approve this incident.
     */
    public function approve(User $user): void
    {
        $this->update([
            'status' => 'approved',
            'approved_by' => $user->id,
            'approved_at' => now(),
        ]);
    }

    /**
     * Reject this incident.
     */
    public function reject(User $user, string $reason): void
    {
        $this->update([
            'status' => 'rejected',
            'approved_by' => $user->id,
            'approved_at' => now(),
            'rejection_reason' => $reason,
        ]);
    }
}
