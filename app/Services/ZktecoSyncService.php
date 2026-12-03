<?php

namespace App\Services;

use App\Models\AttendanceRecord;
use App\Models\CheckOmission;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\Incident;
use App\Models\Position;
use App\Models\Schedule;
use App\Models\SyncLog;
use App\Models\SystemSetting;
use App\Support\AuditContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Service for syncing ZKTeco data from the shared database.
 *
 * The Python script (pyzk) fills the `users` and `attendance` tables
 * directly in the same MySQL database. This service reads from those
 * tables and syncs to the `employees` and `attendance_records` tables.
 */
class ZktecoSyncService
{
    /**
     * Horas de holgura antes del inicio del turno dentro de las cuales una
     * checada sí cuenta como entrada. Una checada anterior a (inicio − estas
     * horas) es de madrugada y NO cuenta como entrada del turno (Dani
     * 2026-07-17).
     */
    private const MADRUGADA_ENTRY_GAP_HOURS = 3;

    /** Cuánto antes del TE matutino capturado puede llegar alguien y que su huella sea la entrada. */
    private const PRE_SHIFT_OVERTIME_ARRIVAL_MARGIN_MINUTES = 60;

    /**
     * Sync employees from the users table.
     *
     * Imports new employees and updates existing ones based on attendance activity.
     *
     * @param  int  $inactivityDays  Number of days without attendance to mark as inactive
     * @return array{imported: int, updated: int, inactive: int}
     */
    public function syncEmployees(int $inactivityDays = 60): array
    {
        // Get unique users from ZKTeco users table with the BEST name available
        // Priority: prefer names > 8 chars (ZK6 devices truncate to 8 bytes),
        // then most recently updated, then longest as tiebreaker
        $zktecoUsers = DB::table('users')
            ->select('user_id', DB::raw("
                (SELECT u2.name FROM users u2
                 WHERE u2.user_id = users.user_id
                 AND u2.name IS NOT NULL
                 AND u2.name != ''
                 AND u2.name NOT LIKE 'NN-%'
                 AND u2.name NOT REGEXP '^[0-9]+$'
                 ORDER BY CASE WHEN LENGTH(u2.name) <= 8 THEN 1 ELSE 0 END ASC,
                          u2.updated_at DESC,
                          LENGTH(u2.name) DESC
                 LIMIT 1) as name
            "), DB::raw('MAX(privilege) as privilege'), DB::raw('MAX(group_id) as group_id'))
            ->whereNotNull('user_id')
            ->groupBy('user_id')
            ->orderBy('user_id')
            ->get();

        // Get or create default department, position, schedule
        $defaultDepartment = Department::firstOrCreate(
            ['code' => 'GEN'],
            ['name' => 'General', 'is_active' => true]
        );

        $defaultPosition = Position::firstOrCreate(
            ['code' => 'OPR'],
            ['name' => 'Operador', 'department_id' => $defaultDepartment->id, 'base_salary' => 0, 'is_active' => true]
        );

        $defaultSchedule = Schedule::firstOrCreate(
            ['code' => 'TG'],
            [
                'name' => 'Turno General',
                'entry_time' => '07:00:00',
                'exit_time' => '17:00:00',
                'break_minutes' => 60,
                'daily_work_hours' => 9,
                'late_tolerance_minutes' => 10,
                'is_flexible' => false,
                'working_days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'],
                'is_active' => true,
            ]
        );

        // Get users with recent attendance to determine active status
        $cutoffDate = Carbon::now()->subDays($inactivityDays);
        $usersWithRecentAttendance = DB::table('attendance')
            ->where('timestamp', '>=', $cutoffDate)
            ->distinct()
            ->pluck('user_id')
            ->toArray();

        $imported = 0;

        // Pre-load all zkteco_user_ids that already exist (including soft-deleted)
        // to avoid duplicate key violations and to respect manual edits made in the UI.
        $existingUserIds = Employee::withTrashed()
            ->whereNotNull('zkteco_user_id')
            ->pluck('zkteco_user_id')
            ->map(fn ($id) => (int) $id)
            ->toArray();

        foreach ($zktecoUsers as $zkUser) {
            $userId = $zkUser->user_id;
            $name = trim($zkUser->name ?? '');

            if (! $userId) {
                continue;
            }

            // Skip employees that already exist in Pinky (active, inactive, or
            // soft-deleted). The UI is the source of truth — the sync never
            // modifies names, status, or restores deleted employees.
            if (in_array((int) $userId, $existingUserIds, true)) {
                continue;
            }

            $employeeNumber = 'EMP-'.str_pad($userId, 4, '0', STR_PAD_LEFT);

            // A device user whose EMP-XXXX number is already taken — or was
            // freed by the soft-delete rename to EMP-XXXX_deleted_<id> — belongs
            // to an employee RRHH deliberately detached: marking "No checa"
            // clears zkteco_user_id, and deleting renames the number. Importing
            // again would either hit the unique employee_number (one such
            // collision aborted every sync run 2026-07-08 → 2026-07-10) or
            // resurrect a baja as a ghost employee. The `_` LIKE wildcard is
            // fine here: a false positive only skips an auto-import.
            $numberTaken = Employee::withTrashed()
                ->where(function ($query) use ($employeeNumber) {
                    $query->where('employee_number', $employeeNumber)
                        ->orWhere('employee_number', 'like', $employeeNumber.'_deleted_%');
                })
                ->exists();

            if ($numberTaken) {
                Log::info("ZKTeco Sync: skipped device user {$userId} — {$employeeNumber} belongs to a detached or deleted employee");

                continue;
            }

            // Determine status based on recent attendance
            $hasRecentAttendance = in_array($userId, $usersWithRecentAttendance);
            $status = $hasRecentAttendance ? 'active' : 'inactive';

            // Parse name for new employee
            $nameParts = $this->parseName($name, $userId);

            try {
                Employee::create([
                    'employee_number' => $employeeNumber,
                    'zkteco_user_id' => $userId,
                    'first_name' => $nameParts['first_name'],
                    'last_name' => $nameParts['last_name'],
                    'full_name' => $nameParts['full_name'],
                    'hire_date' => Carbon::now()->subYears(1),
                    'department_id' => $defaultDepartment->id,
                    'position_id' => $defaultPosition->id,
                    'schedule_id' => $defaultSchedule->id,
                    'hourly_rate' => 125.00,
                    'status' => $status,
                ]);
            } catch (\Throwable $e) {
                // Isolate per-user failures (mirrors the per-day isolation in
                // syncAttendance) so one bad device user can never abort the
                // whole sync and freeze attendance processing for everyone.
                Log::error("ZKTeco Sync: failed to import device user {$userId}: ".$e->getMessage());

                continue;
            }

            $imported++;
            Log::info("Imported employee {$userId} ({$nameParts['full_name']}) - status: {$status}");
        }

        return [
            'imported' => $imported,
            'updated' => 0,
            'inactive' => 0,
        ];
    }

    /**
     * Sync attendance records from ZKTeco attendance table.
     *
     * @param  Carbon|null  $fromDate  Start date for syncing
     * @return array{fetched: int, processed: int, created: int}
     */
    public function syncAttendance(?Carbon $fromDate = null): array
    {
        $fromDate = $fromDate ?? $this->getLastSyncDate();

        // Fetch attendance records from ZKTeco
        $rawAttendance = DB::table('attendance')
            ->where('timestamp', '>=', $fromDate)
            ->orderBy('user_id')
            ->orderBy('timestamp')
            ->get()
            ->toArray();

        $fetched = count($rawAttendance);
        $processed = 0;
        $created = 0;

        // Group records by user_id and date
        $groupedRecords = $this->groupRecordsByUserAndDate($rawAttendance);

        foreach ($groupedRecords as $userId => $dateRecords) {
            $employee = Employee::where('zkteco_user_id', $userId)->first();

            if (! $employee) {
                continue;
            }

            // Respect bajas: don't generate new attendance for employees the user
            // marked as inactive/terminated, even if the device still records punches.
            // Soft-deleted employees are filtered out by the default scope already.
            if ($employee->status !== 'active') {
                continue;
            }

            foreach ($dateRecords as $date => $punches) {
                try {
                    $wasCreated = $this->processEmployeeDayRecords($employee, $date, $punches);
                    $processed++;
                    if ($wasCreated) {
                        $created++;
                    }
                } catch (\Throwable $e) {
                    // Isolate per-employee/day failures (including \Error such as a
                    // null dereference) so one bad record can never abort the whole sync.
                    Log::error("Error processing attendance for employee {$employee->id} on {$date}: ".$e->getMessage());
                }
            }
        }

        // Detect absences
        $this->detectAbsences($fromDate, Carbon::yesterday());

        return [
            'fetched' => $fetched,
            'processed' => $processed,
            'created' => $created,
        ];
    }

    /**
     * Run full sync process.
     *
     * @param  Carbon|null  $fromDate  Start date for attendance sync
     * @param  int|null  $triggeredBy  User ID who triggered the sync
     * @param  int|null  $syncLogId  Existing SyncLog ID to reuse (remote agent mode)
     */
    public function sync(?Carbon $fromDate = null, ?int $triggeredBy = null, ?int $syncLogId = null): SyncLog
    {
        if ($syncLogId) {
            $log = SyncLog::findOrFail($syncLogId);
            $log->update(['status' => 'running', 'started_at' => now()]);
        } else {
            $log = SyncLog::create([
                'type' => 'zkteco',
                'started_at' => now(),
                'status' => 'running',
                'triggered_by' => $triggeredBy,
            ]);
        }

        // Everything this sync touches is attributed to the clock sync rather
        // than to a bare "Sistema", so the audit trail distinguishes an
        // automatic import from a person editing attendance by hand.
        AuditContext::setActor(
            $triggeredBy ? 'Sincronizacion de relojes (manual)' : 'Sincronizacion de relojes',
            AuditContext::CONTEXT_SYNC,
        );

        try {
            // Bound every DB operation in this sync so a blocked query or a
            // metadata-lock wait can NEVER hang the process indefinitely. This is
            // the root-cause fix for the 2026-05/06 freezes (runs hung 30 min–6 h
            // with no timeout; MySQL's lock_wait_timeout defaults to 1 YEAR).
            // Session-scoped: web requests use separate connections and are unaffected.
            $this->applySessionTimeouts();

            // Step 1: Sync employees
            Log::info('ZKTeco Sync: Syncing employees...');
            $employeeStats = $this->syncEmployees();
            Log::info("ZKTeco Sync: Employees - Imported: {$employeeStats['imported']}, Updated: {$employeeStats['updated']}, Marked inactive: {$employeeStats['inactive']}");

            // Step 2: Sync attendance
            $fromDate = $fromDate ?? $this->getLastSyncDate();
            Log::info("ZKTeco Sync: Syncing attendance from {$fromDate}...");
            $attendanceStats = $this->syncAttendance($fromDate);
            Log::info("ZKTeco Sync: Attendance - Fetched: {$attendanceStats['fetched']}, Processed: {$attendanceStats['processed']}, Created: {$attendanceStats['created']}");

            // Step 3: Detect anomalies
            Log::info('ZKTeco Sync: Detecting anomalies...');
            $anomalyDetector = app(AnomalyDetectorService::class);
            $anomalyCount = $anomalyDetector->detectForDateRange($fromDate, Carbon::now());
            Log::info("ZKTeco Sync: Detected {$anomalyCount} new anomalies.");

            $log->update([
                'completed_at' => now(),
                'status' => 'completed',
                'records_fetched' => $attendanceStats['fetched'],
                'records_processed' => $attendanceStats['processed'],
                'records_created' => $attendanceStats['created'],
                'employees_imported' => $employeeStats['imported'],
                'employees_updated' => $employeeStats['updated'],
                'employees_marked_inactive' => $employeeStats['inactive'],
            ]);

        } catch (\Exception $e) {
            Log::error('ZKTeco Sync failed: '.$e->getMessage());

            $log->update([
                'completed_at' => now(),
                'status' => 'failed',
                'errors' => ['message' => $e->getMessage(), 'trace' => $e->getTraceAsString()],
            ]);

            throw $e;
        } finally {
            AuditContext::clear();
        }

        return $log;
    }

    /**
     * Apply conservative per-session DB timeouts so a single blocked statement
     * or metadata-lock wait cannot hang the sync process indefinitely. Each SET
     * is best-effort: a failure is logged, never thrown, so it can never abort a sync.
     */
    private function applySessionTimeouts(): void
    {
        $statements = [
            'SET SESSION max_execution_time = 120000',   // SELECTs: 120s (milliseconds)
            'SET SESSION lock_wait_timeout = 60',        // metadata locks: 60s (server default is 1 year)
            'SET SESSION innodb_lock_wait_timeout = 30', // row locks: 30s
        ];

        foreach ($statements as $sql) {
            try {
                DB::statement($sql);
            } catch (\Throwable $e) {
                Log::warning("ZKTeco Sync: could not apply session timeout [{$sql}]: ".$e->getMessage());
            }
        }
    }

    /**
     * Get the last sync date.
     */
    private function getLastSyncDate(): Carbon
    {
        $lastSync = SyncLog::completed()
            ->where('type', 'zkteco')
            ->latest('completed_at')
            ->first();

        if ($lastSync) {
            return $lastSync->completed_at->subHours(1);
        }

        return Carbon::now()->subDays(7);
    }

    /**
     * Parse name into parts.
     */
    private function parseName(string $name, int $userId): array
    {
        // Handle empty or placeholder names
        if (empty($name) || preg_match('/^NN-\d+$/', $name) || preg_match('/^\d+$/', $name)) {
            return [
                'first_name' => 'Empleado',
                'last_name' => (string) $userId,
                'full_name' => 'Empleado '.$userId,
            ];
        }

        // Clean and normalize the name
        $name = mb_convert_case(trim($name), MB_CASE_TITLE, 'UTF-8');

        // Split into parts
        $parts = preg_split('/\s+/', $name);

        if (count($parts) >= 4) {
            $firstName = $parts[0].' '.$parts[1];
            $lastName = implode(' ', array_slice($parts, 2));
        } elseif (count($parts) >= 2) {
            $firstName = $parts[0];
            $lastName = implode(' ', array_slice($parts, 1));
        } else {
            $firstName = $name;
            $lastName = '';
        }

        return [
            'first_name' => $firstName,
            'last_name' => $lastName,
            'full_name' => trim("{$firstName} {$lastName}"),
        ];
    }

    /**
     * Mark employees that don't exist in ZKTeco as inactive.
     */
    private function markMissingEmployeesAsInactive(array $seenUserIds): int
    {
        if (empty($seenUserIds)) {
            return 0;
        }

        $count = Employee::where('status', 'active')
            ->whereNotNull('zkteco_user_id')
            ->whereNotIn('zkteco_user_id', $seenUserIds)
            ->update(['status' => 'inactive']);

        if ($count > 0) {
            Log::info("Marked {$count} employees as inactive (not found in ZKTeco)");
        }

        return $count;
    }

    /**
     * Group records by user and date.
     *
     * For night shifts, punches between 00:00-06:00 are assigned to the previous day
     * only when they close an unmatched punch from the previous evening after 20:00.
     */
    private function groupRecordsByUserAndDate(array $records): array
    {
        $grouped = [];

        // First pass: group by actual date
        foreach ($records as $record) {
            $record = (array) $record;
            $userId = $record['user_id'];
            $timestamp = Carbon::parse($record['timestamp']);
            $date = $timestamp->toDateString();
            $hour = $timestamp->hour;

            if (! isset($grouped[$userId])) {
                $grouped[$userId] = [];
            }

            if (! isset($grouped[$userId][$date])) {
                $grouped[$userId][$date] = [];
            }

            $grouped[$userId][$date][] = $record;
        }

        // Second pass: merge early morning punches (00:00-06:00) with previous day's night punches
        foreach ($grouped as $userId => $dates) {
            $sortedDates = array_keys($dates);
            sort($sortedDates);

            foreach ($sortedDates as $date) {
                $punches = $dates[$date];

                // Huellas de madrugada (00:00–06:00) del día: son la SALIDA de la
                // velada del día anterior si éste tuvo huella nocturna (≥ 20:00)
                // y la madrugada la continúa (< 12 h después de la última huella
                // de esa noche). Antes solo se fusionaba cuando TODO el día era
                // madrugada; si D+1 también se trabajaba completo (Luis
                // 2026-08-27, Almacén PT — Luis Ortega, Policarpo, Miguel), la
                // huella de las 05:00 se quedaba en D+1 como "entrada" y la
                // velada de D perdía su cierre (noche aprobada sin pagar). Ahora
                // se mueven SOLO las huellas de madrugada que continúan la
                // noche; las demás siguen siendo el día D+1.
                $previousDate = Carbon::parse($date)->subDay()->toDateString();
                if (! isset($grouped[$userId][$previousDate])) {
                    continue;
                }

                $prevPunches = $grouped[$userId][$previousDate];
                usort($prevPunches, fn ($a, $b) => strcmp($a['timestamp'], $b['timestamp']));

                // Una huella nocturna no basta para concluir que la primera
                // huella de D+1 es su salida. Si D ya tiene pares completos
                // (entrada/salida), su última huella nocturna cerró ese día y
                // la madrugada pertenece a D+1. Eso fue lo que pasó con Norma
                // Reyes (24/09: 08:55–21:05; 25/09: 05:56–20:03): 05:56 se
                // robaba como salida del 24 y el 25 quedaba ausente.
                //
                // Sólo se arrastra la madrugada cuando, después de colapsar
                // reintentos del lector, D deja una huella sin pareja. Así se
                // conservan las veladas reales: jornada + reentrada nocturna
                // (número impar de eventos) o entrada nocturna pura.
                $distinctPrevPunches = $this->filterDuplicatePunches($prevPunches, 5);
                if (count($distinctPrevPunches) % 2 === 0) {
                    continue;
                }

                $lastNight = null;
                foreach ($distinctPrevPunches as $punch) {
                    $stamp = Carbon::parse($punch['timestamp']);
                    if ($stamp->hour >= 20 && ($lastNight === null || $stamp->gt($lastNight))) {
                        $lastNight = $stamp;
                    }
                }
                if ($lastNight === null) {
                    continue;
                }

                $moved = [];
                $kept = [];
                foreach ($punches as $punch) {
                    $stamp = Carbon::parse($punch['timestamp']);
                    $isMadrugada = $stamp->hour < 6;
                    $continuesNight = $isMadrugada && $stamp->diffInHours($lastNight) < 12;
                    if ($continuesNight) {
                        $moved[] = $punch;
                    } else {
                        $kept[] = $punch;
                    }
                }

                if ($moved !== []) {
                    $grouped[$userId][$previousDate] = array_merge($prevPunches, $moved);
                    if ($kept === []) {
                        unset($grouped[$userId][$date]);
                    } else {
                        $grouped[$userId][$date] = $kept;
                    }
                }
            }
        }

        return $grouped;
    }

    /**
     * Process all punches for an employee on a specific date.
     *
     * Simple and robust logic:
     * 1. Filter duplicate punches (fingerprint retries within 5 minutes)
     * 2. First punch = check_in
     * 3. Last punch = check_out (if different from first)
     * 4. Middle punches during lunch hours (11:30-14:00) = lunch out/in
     */
    private function processEmployeeDayRecords(Employee $employee, string $date, array $punches): bool
    {
        // Load any existing record FIRST so we can MERGE the incoming window of punches
        // with what was already saved on a previous sync run. Previously this method only
        // saw the latest sync window's punches and overwrote check_in/check_out, which
        // erased earlier punches when sync ran multiple times the same day.
        $attendance = AttendanceRecord::firstOrNew([
            'employee_id' => $employee->id,
            'work_date' => $date,
        ]);
        $wasCreated = ! $attendance->exists;

        // Skip records that were manually edited — never overwrite human corrections.
        if ($attendance->exists && ! empty($attendance->manually_edited_at)) {
            return false;
        }

        // Reconstruct prior punches from the stored payload and merge with incoming.
        // La checada guarda su FECHA propia porque una velada arrastra la madrugada
        // del día siguiente a este registro: sin la fecha, al re-sincronizar se
        // reinterpretaba como del mismo día y se colaba una checada fantasma que
        // dejaba check_in = check_out (Dani 2026-07-15). Los registros viejos no
        // traen 'date': para ellos se conserva el comportamiento anterior.
        foreach (($attendance->raw_punches ?? []) as $rp) {
            $time = $rp['time'] ?? null;
            if (! $time) {
                continue;
            }
            $punches[] = [
                'timestamp' => ($rp['date'] ?? $date).' '.$time,
                'device_id' => $rp['device'] ?? null,
                'status' => match ($rp['method'] ?? 'fingerprint') {
                    'fingerprint' => 0,
                    'password' => 1,
                    default => 2,
                },
            ];
        }

        // Sort punches chronologically BEFORE deduping — the duplicate filter relies on
        // consecutive ordering to collapse retries within the 5-minute window.
        usort($punches, fn ($a, $b) => strcmp($a['timestamp'], $b['timestamp']));

        // Filter duplicate punches (retries within 5 minutes — also collapses the
        // overlap that the merge can introduce when consecutive sync windows share punches).
        $punches = $this->filterDuplicatePunches($punches, 5);

        if (empty($punches)) {
            return false;
        }

        $schedule = $employee->schedule;
        $dayName = strtolower(Carbon::parse($date)->format('l'));
        $daySchedule = $employee->getEffectiveScheduleForDay($dayName);
        $isNightShift = $this->isNightShiftSchedule($daySchedule);

        // Regla de madrugada (Dani 2026-07-17): una checada de madrugada NO cuenta
        // como entrada del turno si éste empieza 3 h o más después. Evita que un
        // badge de madrugada (trabajo foráneo / entrega autorizada) se tome como la
        // entrada y oculte el retardo: p. ej. turno 10:00 con checada 02:12 → la
        // entrada real es la de las 11:32 (retardo), no las 02:12 (presente). Las
        // checadas previas quedan en raw_punches como badges, no como la entrada.
        // No aplica a turnos nocturnos/velada (su entrada ES de madrugada).
        $entryIndex = $this->resolveEntryIndex($punches, $date, $daySchedule, $isNightShift, (int) $employee->id);

        // Simple logic: first = in, last = out (arrancando en la entrada resuelta).
        $firstPunch = $punches[$entryIndex];
        $lastIndex = count($punches) - 1;
        $lastPunch = $lastIndex > $entryIndex ? $punches[$lastIndex] : null;

        $firstCheckIn = Carbon::parse($firstPunch['timestamp'])->format('H:i:s');
        $lastCheckOut = null;

        // Se identifican por INSTANTE completo, no por hora: en una velada la
        // entrada (22:00 del día D) y la salida (02:00 del día D+1) conviven en
        // el mismo registro, y comparar sólo 'H:i:s' etiquetaba como "in" a dos
        // checadas distintas con el mismo reloj (Dani 2026-07-15).
        $firstStamp = Carbon::parse($firstPunch['timestamp'])->format('Y-m-d H:i:s');
        $lastStamp = null;

        // Only set check_out if it's a different punch and at least 10 minutes after check_in
        // (to avoid treating quick duplicate punches as entry/exit)
        if ($lastPunch) {
            $lastTime = Carbon::parse($lastPunch['timestamp']);
            $firstTime = Carbon::parse($firstPunch['timestamp']);
            $diffMinutes = abs($lastTime->diffInMinutes($firstTime));

            if ($diffMinutes >= 10) {
                $lastCheckOut = $lastTime->format('H:i:s');
                $lastStamp = $lastTime->format('Y-m-d H:i:s');
            }
        }

        // Detect lunch breaks (middle punches between 11:00 and 14:30)
        $lunchOut = null;
        $lunchIn = null;
        $actualBreakMinutes = 0;

        // Se cuentan las checadas EFECTIVAS del turno (desde la entrada resuelta),
        // para que los badges de madrugada previos no alteren la detección.
        if (($lastIndex - $entryIndex + 1) >= 4) {
            // With 4+ punches, look for lunch pattern in the middle
            $middlePunches = array_slice($punches, $entryIndex + 1, -1);
            $lunchPunches = [];

            foreach ($middlePunches as $punch) {
                $hour = Carbon::parse($punch['timestamp'])->hour;
                if ($hour >= 11 && $hour < 15) {
                    $lunchPunches[] = $punch;
                }
            }

            if (count($lunchPunches) >= 2) {
                $lunchOut = Carbon::parse($lunchPunches[0]['timestamp'])->format('H:i:s');
                $lunchIn = Carbon::parse(end($lunchPunches)['timestamp'])->format('H:i:s');
                $actualBreakMinutes = abs(Carbon::parse($lunchIn)->diffInMinutes(Carbon::parse($lunchOut)));
            }
        }

        // Store raw punches with type annotations
        // ($attendance + $wasCreated were resolved at the top of this method, before merging)
        $rawPunches = [];
        foreach ($punches as $punch) {
            $stamp = Carbon::parse($punch['timestamp']);
            $time = $stamp->format('H:i:s');
            $fullStamp = $stamp->format('Y-m-d H:i:s');

            $type = 'punch';
            if ($fullStamp === $firstStamp) {
                $type = 'in';
            } elseif ($lastStamp !== null && $fullStamp === $lastStamp) {
                $type = 'out';
            } elseif ($time === $lunchOut) {
                $type = 'lunch_out';
            } elseif ($time === $lunchIn) {
                $type = 'lunch_in';
            }

            $rawPunches[] = [
                'time' => $time,
                // Fecha real de la checada: puede NO ser la del registro cuando la
                // velada arrastra la madrugada del día siguiente. Sin ella, el
                // siguiente sync la reinterpreta y corrompe el registro.
                'date' => $stamp->toDateString(),
                'type' => $type,
                'device' => $punch['device_id'] ?? null,
                'method' => $this->getAuthMethod($punch['status'] ?? 0),
            ];
        }

        $attendance->check_in = $firstCheckIn;
        $attendance->check_out = $lastCheckOut;
        $attendance->lunch_out = $lunchOut;
        $attendance->lunch_in = $lunchIn;
        $attendance->actual_break_minutes = $actualBreakMinutes;
        $attendance->is_night_shift = $isNightShift;
        $attendance->raw_punches = $rawPunches;
        $attendance->is_holiday = Holiday::isHoliday($date);
        // is_weekend_work flags Sat/Sun outside the employee's schedule — except
        // for weekend-unit departments (Almacén PT), where ANY worked Sat/Sun is a
        // fin de semana regardless of schedule. See Employee::isWeekendWorkDay.
        $attendance->is_weekend_work = $employee->isWeekendWorkDay(Carbon::parse($date));

        $attendance->save();

        $this->calculateAttendanceMetrics($attendance);

        return $wasCreated;
    }

    /**
     * Calculate attendance metrics for a record.
     *
     * This method now:
     * 1. Uses actual break minutes when available instead of fixed deduction
     * 2. Handles night shift calculations correctly
     * 3. Qualifies night shift employees for bonus
     */
    private function calculateAttendanceMetrics(AttendanceRecord $attendance, bool $preserveStatus = false): void
    {
        $employee = $attendance->employee;

        // Defensive: a record can outlive its employee (soft-delete or orphan FK).
        // Don't blow up the whole sync — flag the record for review and move on.
        if (! $employee) {
            $attendance->update(['requires_review' => true]);

            return;
        }

        $schedule = $employee->schedule;

        if (! $schedule) {
            $attendance->update(['requires_review' => true]);

            return;
        }

        $dayName = strtolower(Carbon::parse($attendance->work_date)->format('l'));
        // Día obligatorio = laborable de su horario y NO fin de semana. Sábado y
        // domingo dejaron de ser obligatorios (Dani 2026-07-08): no presentarse
        // un fin de semana ya no es falta.
        $isObligatoryDay = $employee->isObligatoryWorkDay(Carbon::parse($attendance->work_date));

        if (! $attendance->check_in && $isObligatoryDay && ! $attendance->is_holiday) {
            // Una omisión de checada APROBADA justifica la falta por no registrar
            // la entrada: "entrega de mercancía" paga completo (present) y "otro"
            // la convierte en retardo (late). (Dani 2026-07-09)
            $omissionStatus = $this->approvedOmissionStatus($attendance);
            if (! $preserveStatus) {
                $attendance->update(['status' => $omissionStatus ?? 'absent']);
            }

            return;
        }

        if (! $attendance->check_in) {
            return;
        }

        $dateStr = Carbon::parse($attendance->work_date)->toDateString();
        $workDate = Carbon::parse($attendance->work_date);

        $checkInTime = $this->extractTime($attendance->check_in);
        $checkOutTime = $this->extractTime($attendance->check_out);
        $dayName = strtolower($workDate->format('l'));
        $daySchedule = $employee->getEffectiveScheduleForDay($dayName);
        $entryTime = $this->extractTime($daySchedule->entry_time);
        $exitTime = $this->extractTime($daySchedule->exit_time);
        $isNightShift = $attendance->is_night_shift ?? $this->isNightShiftSchedule($daySchedule);

        if (! $checkInTime || ! $entryTime) {
            return;
        }

        // Calculate late minutes
        $expectedEntry = Carbon::parse($dateStr.' '.$entryTime);
        $actualEntry = Carbon::parse($dateStr.' '.$checkInTime);
        $tolerance = $employee->getEffectiveLateTolerance();

        $lateMinutes = 0;

        // For night shifts, adjust expected entry handling
        if ($isNightShift) {
            $checkInHour = Carbon::parse($checkInTime)->hour;
            // If check-in is at night (after 18:00) and entry time is also night, compare directly
            if ($checkInHour >= 18 || $checkInHour < 6) {
                if ($actualEntry->gt($expectedEntry->copy()->addMinutes($tolerance))) {
                    $lateMinutes = max(0, (int) abs($actualEntry->diffInMinutes($expectedEntry)) - $tolerance);
                }
            }
        } else {
            // Don't count as late if check-in is after scheduled exit (overtime/different shift)
            $scheduledExit = Carbon::parse($dateStr.' '.$exitTime);
            if ($actualEntry->gt($expectedEntry->copy()->addMinutes($tolerance)) && $actualEntry->lt($scheduledExit)) {
                $lateMinutes = max(0, (int) abs($actualEntry->diffInMinutes($expectedEntry)) - $tolerance);
            }
        }

        // Punctuality bonus
        // Default 10: lo que promete la propuesta comercial (auditoría #76).
        $punctualityBonusMinutes = (int) SystemSetting::get('punctuality_bonus_minutes', 10);
        $qualifiesForPunctualityBonus = $actualEntry->lte($expectedEntry->copy()->subMinutes($punctualityBonusMinutes));

        // Early departure
        $earlyDepartureMinutes = 0;
        if ($checkOutTime && $exitTime) {
            $expectedExit = Carbon::parse($dateStr.' '.$exitTime);
            $actualExit = Carbon::parse($dateStr.' '.$checkOutTime);

            // Salida que cruza la medianoche (velada sobre un horario de DÍA: el
            // mismo colaborador puede tener horas extra y además una velada que
            // arranca ~10pm y termina de madrugada): si la salida es anterior a la
            // entrada, fue al día siguiente y NO es salida temprana. Antes esto
            // solo se contemplaba para horarios nocturnos, así que una salida de
            // madrugada marcaba "falta" por salir 13h antes de su horario, en un
            // día que en realidad se trabajó completo (Elias 2026-08-03, Almacén PT).
            if ($checkInTime) {
                $actualEntry = Carbon::parse($dateStr.' '.$checkInTime);
                // La fecha REAL de la huella de salida manda (caso Miguel
                // 2026-08-27): una velada que termina 05:08 tras entrar 05:00
                // no cruza medianoche por comparación de horas y el día quedaba
                // en 7 minutos, marcado ausente.
                if ($actualExit->lt($actualEntry) || $attendance->outPunchCrossesMidnight()) {
                    $actualExit->addDay();
                }
            }

            // Handle night shift exit (next day)
            if ($isNightShift && $actualExit->lt($expectedExit)) {
                $expectedExit->addDay();
            }

            if ($actualExit->lt($expectedExit)) {
                $earlyDepartureMinutes = (int) abs($expectedExit->diffInMinutes($actualExit));
            }
        }

        // Worked hours calculation with actual break
        $workedMinutes = 0;
        if ($checkInTime && $checkOutTime) {
            $checkIn = Carbon::parse($dateStr.' '.$checkInTime);
            $checkOut = Carbon::parse($dateStr.' '.$checkOutTime);

            // Handle midnight crossing for night shifts. La fecha real de la
            // huella de salida manda (caso Miguel 2026-08-27, ver arriba).
            if ($checkOut->lt($checkIn) || $attendance->outPunchCrossesMidnight()) {
                $checkOut->addDay();
            }

            $workedMinutes = $checkIn->diffInMinutes($checkOut);

            // Determine break to deduct:
            // 1. Use actual_break_minutes if lunch was tracked
            // 2. Fall back to lunch_out/lunch_in calculation
            // 3. Only deduct schedule break if worked > 5 hours and no lunch data
            if ($attendance->actual_break_minutes > 0) {
                $workedMinutes -= $attendance->actual_break_minutes;
            } elseif ($attendance->lunch_out && $attendance->lunch_in) {
                $lunchOutTime = $this->extractTime($attendance->lunch_out);
                $lunchInTime = $this->extractTime($attendance->lunch_in);
                if ($lunchOutTime && $lunchInTime) {
                    $breakMinutes = (int) abs(Carbon::parse($lunchInTime)->diffInMinutes(Carbon::parse($lunchOutTime)));
                    $workedMinutes -= $breakMinutes;
                }
            } else {
                // No lunch data - only deduct break if worked full day (> 5 hours)
                // Fallback: schedule break -> department break -> 60
                $totalMinutes = $checkIn->diffInMinutes($checkOut);
                if ($totalMinutes > 300) {
                    $departmentBreak = $employee->department?->default_break_minutes;
                    $workedMinutes -= ($daySchedule->break_minutes ?? $departmentBreak ?? 60);
                }
            }
        }

        $workedMinutes = max(0, $workedMinutes);

        // Calculate lunch deviation
        $lunchDeviationMinutes = 0;
        if ($attendance->actual_break_minutes > 0 && $daySchedule->break_minutes > 0) {
            $lunchDeviationMinutes = max(0, $attendance->actual_break_minutes - $daySchedule->break_minutes);
        }

        // Check for approved permission incidents (exit/entry/ventana)
        $permissionHours = 0;
        $approvedPermissions = Incident::where('employee_id', $employee->id)
            ->whereDate('start_date', '<=', $workDate->toDateString())
            ->whereDate('end_date', '>=', $workDate->toDateString())
            ->where('status', 'approved')
            ->whereHas('incidentType', fn ($q) => $q->where('affects_attendance', true)->orWhere('uses_vacation_hours', true))
            ->with('incidentType')
            ->get();

        $hasApprovedExitPermission = $approvedPermissions->contains(function (Incident $permission): bool {
            $permissionType = $permission->incidentType;
            // "Horas a cuenta de vacaciones" cubre entrada tarde Y salida temprano
            // (Dani 2026-07-01): mientras el empleado tenga saldo de horas, no se
            // marca falta por umbral. PEN/PSA siguen cubriendo solo su lado.
            $usesVacationHours = (bool) ($permissionType->uses_vacation_hours ?? false);

            return $usesVacationHours || $permissionType->code === 'PSA';
        });
        $hasApprovedEntryPermission = $approvedPermissions->contains(function (Incident $permission): bool {
            $permissionType = $permission->incidentType;

            return (bool) ($permissionType->uses_vacation_hours ?? false) || $permissionType->code === 'PEN';
        });
        // Permiso DENTRO de jornada (Dani 2026-08-24): una incidencia aprobada
        // con hora inicio Y fin distintas define una VENTANA de permiso (p. ej.
        // 13:00–15:00, el colaborador sale y regresa). La ventana:
        //   - descuenta sus minutos de las horas trabajadas (el hueco no es
        //     jornada ni genera TE fantasma; lo ya restado como comida no se
        //     resta doble),
        //   - descuenta del retardo la parte cubierta (permiso 08:00–10:00 y
        //     llega 10:00 → sin retardo),
        //   - descuenta de la salida temprana la parte cubierta (si NO regresa,
        //     la salida temprana se mide desde el fin de la ventana — puede
        //     seguir siendo falta).
        // Las horas de la ventana quedan en permission_hours (pagadas: el tipo
        // es is_paid y el día sigue 'present'). Fuera de turnos nocturnos.
        $rawPermissionWindows = $approvedPermissions
            ->map(fn (Incident $permission) => $this->permissionWindowMinutes($permission))
            ->filter()
            ->values()
            ->all();
        $permissionWindows = $this->mergeMinuteWindows($rawPermissionWindows);
        $windowPermissionHours = array_sum(array_map(
            fn (array $window): float => ($window[1] - $window[0]) / 60,
            $permissionWindows,
        ));
        $scalarPermissionHours = (float) $approvedPermissions
            ->reject(fn (Incident $permission) => $this->permissionWindowMinutes($permission) !== null)
            ->sum(fn (Incident $permission) => (float) ($permission->hours ?? 0));
        $permissionHours = $windowPermissionHours + $scalarPermissionHours;

        foreach ($permissionWindows as $permissionWindow) {
            if ($isNightShift) {
                break;
            }
            [$winStart, $winEnd] = $permissionWindow;
            $toMin = fn (string $time): int => ((int) substr($time, 0, 2)) * 60 + ((int) substr($time, 3, 2));

            if ($lateMinutes > 0 && $entryTime && $checkInTime) {
                $coveredLate = $this->minutesOverlap($winStart, $winEnd, $toMin($entryTime), $toMin($checkInTime));
                $lateMinutes = max(0, $lateMinutes - $coveredLate);
            }

            if ($earlyDepartureMinutes > 0 && $checkOutTime && $exitTime) {
                $coveredEarly = $this->minutesOverlap($winStart, $winEnd, $toMin($checkOutTime), $toMin($exitTime));
                $earlyDepartureMinutes = max(0, $earlyDepartureMinutes - $coveredEarly);
            }

            if ($workedMinutes > 0 && $checkInTime && $checkOutTime) {
                $inMin = $toMin($checkInTime);
                $outMin = $toMin($checkOutTime);
                if ($outMin < $inMin) {
                    $outMin = 1440; // salida tras medianoche: la ventana es diurna
                }
                $gapInWorked = $this->minutesOverlap($winStart, $winEnd, $inMin, $outMin);
                if ($attendance->lunch_out && $attendance->lunch_in) {
                    $lunchOutT = $this->extractTime($attendance->lunch_out);
                    $lunchInT = $this->extractTime($attendance->lunch_in);
                    if ($lunchOutT && $lunchInT) {
                        // La parte de la ventana ya restada como comida no se resta doble.
                        $gapInWorked -= $this->minutesOverlap($winStart, $winEnd, $toMin($lunchOutT), $toMin($lunchInT));
                    }
                }
                $workedMinutes = max(0, $workedMinutes - max(0, $gapInWorked));
            }
        }

        $workedHours = max(0, $workedMinutes / 60);
        $dailyHours = $daySchedule->daily_work_hours ?? 8;
        $regularHours = min($workedHours, $dailyHours);
        $overtimeHours = max(0, $workedHours - $dailyHours);

        // Calculate velada split
        $veladaCalculator = app(VeladaCalculatorService::class);
        $veladaSplit = $veladaCalculator->calculate($attendance, $employee);

        $totalPayrollHours = $workedHours + $permissionHours;

        // Determine status
        $status = 'present';
        // Sábado, domingo y días festivos NO son obligatorios (Dani 2026-07-08):
        // haber trabajado un fin de semana/festivo nunca genera retardo ni falta
        // (ni por llegar tarde ni por salir temprano). Se conserva 'present'.
        $isNonObligatoryDay = Carbon::parse($attendance->work_date)->isWeekend() || $attendance->is_holiday;
        $maxLateBeforeAbsence = (int) SystemSetting::get('max_late_minutes_before_absence', 60);
        if ($lateMinutes > 0 && ! $hasApprovedEntryPermission && ! $isNonObligatoryDay) {
            if ($lateMinutes >= $maxLateBeforeAbsence) {
                $status = 'absent';
                $qualifiesForPunctualityBonus = false;
            } else {
                $status = 'late';
            }
        }
        // El estado "Parcial" se eliminó por regla de negocio (2026-06-18): un
        // día es FALTA o no lo es, sin limbo intermedio. La falta la deciden
        // EXCLUSIVAMENTE las reglas de retardo y salida temprana:
        //   - retardo  <  max_late_minutes_before_absence    -> 'late'   (retardo)
        //   - retardo  >= max_late_minutes_before_absence    -> 'absent' (falta)
        //   - salida temprana >= early_departure_absence_threshold -> 'absent' (falta)
        // Antes, una jornada corta (<4 h) se marcaba 'parcial' y sobreescribía el
        // 'absent' del retardo extremo (p. ej. llegar ~6 h tarde y trabajar 3.68 h):
        // como el reporte de faltas y la nómina solo miran status='absent', la
        // falta desaparecía por completo (caso Cecilia Miranda, 2026-06-09).
        if ($attendance->is_holiday) {
            $status = 'holiday';
        }

        // La salida temprana solo escala a falta si el negocio así lo decidió
        // (early_departure_is_absence) — el mismo flag que ya respetan los
        // reportes de faltas y salidas tempranas (DECISIONES, derivadas).
        // Operador >= : el umbral mismo ya cuenta como falta — el MISMO
        // criterio que usan los reportes de faltas y salidas tempranas
        // (auditoría: un registro exactamente en el umbral era falta en el
        // reporte pero no para el sync).
        $earlyDepartureThreshold = (int) SystemSetting::get('early_departure_absence_threshold', 30);
        $earlyDepartureIsAbsence = (bool) SystemSetting::get('early_departure_is_absence', true);
        if ($earlyDepartureIsAbsence && $earlyDepartureMinutes >= $earlyDepartureThreshold && ! $hasApprovedExitPermission && ! $isNonObligatoryDay) {
            $status = 'absent';
            $qualifiesForPunctualityBonus = false;
        }

        // Falta por SALIDA faltante (Dani 2026-07-09): registró entrada pero NO
        // salida en un día obligatorio → falta, igual que la entrada faltante. Se
        // excluyen los turnos nocturnos/velada (cruzan medianoche y no siempre
        // cierran checada) y los días no obligatorios (fin de semana/festivo).
        if ($checkInTime && ! $checkOutTime && $isObligatoryDay && ! $attendance->is_holiday
            && ! $isNightShift && ! $isNonObligatoryDay) {
            $status = 'absent';
            $qualifiesForPunctualityBonus = false;
        }

        // Una omisión de checada APROBADA sobreescribe el status del día:
        // "entrega de mercancía" lo deja como present (paga completo) y "otro" lo
        // convierte en retardo (late), que sí cuenta para el acumulado mensual de
        // retardos → falta. (Dani 2026-07-09)
        $omissionStatus = $this->approvedOmissionStatus($attendance);
        if ($omissionStatus !== null) {
            $status = $omissionStatus;
            if ($omissionStatus === 'present') {
                $qualifiesForPunctualityBonus = false;
            }
        }

        $requiresReview = ! $checkOutTime && $checkInTime;

        // Night shift bonus qualification
        $qualifiesForNightShiftBonus = $isNightShift && $workedHours >= 6;

        $updates = [
            'worked_hours' => round($regularHours, 2),
            'overtime_hours' => round($overtimeHours, 2),
            'velada_hours' => $veladaSplit['velada_hours'] ?? 0,
            'overtime_authorized_hours' => $veladaSplit['overtime_authorized'] ?? 0,
            'velada_authorized_hours' => $veladaSplit['velada_authorized'] ?? 0,
            'permission_hours' => round($permissionHours, 2),
            'total_payroll_hours' => round($totalPayrollHours, 2),
            // En días NO obligatorios (fin de semana / festivo) no hay retardo ni
            // salida temprana: se guardan en 0 para que los reportes de retardos y
            // salidas tempranas no muestren anomalías de esos días (Dani 2026-07-08).
            'late_minutes' => $isNonObligatoryDay ? 0 : $lateMinutes,
            'early_departure_minutes' => $isNonObligatoryDay ? 0 : $earlyDepartureMinutes,
            'lunch_deviation_minutes' => $lunchDeviationMinutes,
            'qualifies_for_punctuality_bonus' => $qualifiesForPunctualityBonus,
            'qualifies_for_night_shift_bonus' => $qualifiesForNightShiftBonus,
            'is_night_shift' => $isNightShift,
            'status' => $status,
            'requires_review' => $requiresReview,
        ];

        // "Manual edit wins": el status elegido explícitamente por el editor
        // no se sobreescribe; las métricas derivadas sí se mantienen canónicas.
        if ($preserveStatus) {
            unset($updates['status']);
        }

        $attendance->update($updates);

        // NOTA: la conversión retardos→falta es ahora MENSUAL al cierre y vive
        // exclusivamente en LateAbsenceService (DECISIONES_NEGOCIO §1). El sync
        // ya no mantiene contadores semanales ni genera incidencias FRT — eso
        // también elimina el re-incremento de retardos que ocurría en cada
        // recalculateAttendanceRecord() (p.ej. al aprobar una autorización).
    }

    /**
     * Si hay una omisión de checada APROBADA para el día, devuelve el status que
     * debe forzarse: 'present' para los motivos que pagan el día completo
     * ("entrega de mercancía" / "trabajo foráneo") y 'late' para "otro"
     * (retardo). Devuelve null si no hay omisión aprobada.
     */
    private function approvedOmissionStatus(AttendanceRecord $attendance): ?string
    {
        $omission = CheckOmission::query()
            ->where('employee_id', $attendance->employee_id)
            ->whereDate('work_date', Carbon::parse($attendance->work_date)->toDateString())
            ->where('status', CheckOmission::STATUS_APPROVED)
            ->orderByDesc('approved_at')
            ->first();

        if (! $omission) {
            return null;
        }

        return $omission->paysFullDay() ? 'present' : 'late';
    }

    /**
     * Recalculate attendance metrics for a specific record.
     *
     * Si el registro fue editado manualmente, el STATUS elegido por el editor
     * se preserva ("manual edit wins") pero las métricas derivadas (horas,
     * retardo, salida temprana, velada y horas autorizadas) sí se recalculan
     * con la fórmula canónica — así la nómina nunca paga métricas obsoletas
     * ni divergentes (Fase E, auditoría hallazgos 10/45/63/64).
     */
    public function recalculateAttendanceRecord(AttendanceRecord $attendance, ?bool $preserveStatus = null): void
    {
        $preserveStatus = $preserveStatus ?? ($attendance->manually_edited_at !== null);

        $this->calculateAttendanceMetrics($attendance, $preserveStatus);
    }

    /**
     * Ventana de permiso dentro de jornada de una incidencia aprobada, en
     * minutos del día [inicio, fin], o null si la incidencia no define una
     * ventana real (sin horas, horas iguales — PSA/PEN capturan una sola — o
     * un rango invertido que cruzaría medianoche).
     *
     * @return array{0: int, 1: int}|null
     */
    private function permissionWindowMinutes(?Incident $incident): ?array
    {
        if (! $incident || ! $incident->start_time || ! $incident->end_time) {
            return null;
        }

        $start = $this->extractTime($incident->start_time);
        $end = $this->extractTime($incident->end_time);
        if (! $start || ! $end || $start === $end) {
            return null;
        }

        $toMin = fn (string $time): int => ((int) substr($time, 0, 2)) * 60 + ((int) substr($time, 3, 2));
        $startMin = $toMin($start);
        $endMin = $toMin($end);

        return $endMin > $startMin ? [$startMin, $endMin] : null;
    }

    /**
     * Unión de ventanas [inicio, fin) para no sumar ni restar dos veces la
     * porción donde conceptos distintos se enciman.
     *
     * @param  list<array{0: int, 1: int}>  $windows
     * @return list<array{0: int, 1: int}>
     */
    private function mergeMinuteWindows(array $windows): array
    {
        if ($windows === []) {
            return [];
        }

        usort($windows, fn (array $left, array $right): int => $left[0] <=> $right[0] ?: $left[1] <=> $right[1]);
        $merged = [];

        foreach ($windows as [$start, $end]) {
            $last = array_key_last($merged);
            if ($last === null || $start > $merged[$last][1]) {
                $merged[] = [$start, $end];

                continue;
            }

            $merged[$last][1] = max($merged[$last][1], $end);
        }

        return $merged;
    }

    /**
     * Minutos de traslape entre dos rangos [aStart, aEnd) y [bStart, bEnd)
     * expresados en minutos del día. 0 si no se tocan o si algún rango es
     * inválido (fin antes del inicio).
     */
    private function minutesOverlap(int $aStart, int $aEnd, int $bStart, int $bEnd): int
    {
        if ($aEnd <= $aStart || $bEnd <= $bStart) {
            return 0;
        }

        return max(0, min($aEnd, $bEnd) - max($aStart, $bStart));
    }

    /**
     * Extract time portion from a value.
     */
    private function extractTime(mixed $value): ?string
    {
        if (empty($value)) {
            return null;
        }

        $str = (string) $value;

        if (str_contains($str, ' ')) {
            $parts = explode(' ', $str);
            foreach (array_reverse($parts) as $part) {
                if (preg_match('/^\d{2}:\d{2}(:\d{2})?$/', trim($part))) {
                    return trim($part);
                }
            }
        }

        if (preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $str)) {
            return $str;
        }

        try {
            return Carbon::parse($str)->format('H:i:s');
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Detect absences for dates without records.
     */
    private function detectAbsences(Carbon $fromDate, Carbon $toDate): void
    {
        $yesterday = Carbon::yesterday();

        // Don't short-circuit on Sat/Sun — per-employee isEffectiveWorkingDay()
        // below decides whether yesterday was actually a working day for each
        // employee (some have L-S or L-D schedules).
        if ($yesterday->lt($fromDate)) {
            return;
        }

        $employeesWithRecords = AttendanceRecord::where('work_date', $yesterday->toDateString())
            ->pluck('employee_id')
            ->toArray();

        // Los empleados exentos de asistencia (sin checador / ZKTeco) NUNCA
        // generan falta automática: no marcan, se les paga el sueldo completo y
        // sus faltas se capturan manualmente por incidencia. Sin este filtro
        // detectAbsences les crearía una falta cada día laborable en cada sync.
        $employeesWithoutRecords = Employee::active()
            ->requiresAttendance()
            ->with('schedule')
            ->whereNotIn('id', $employeesWithRecords)
            ->get();

        foreach ($employeesWithoutRecords as $employee) {
            if (! $employee->schedule) {
                continue;
            }

            // Sábado y domingo no son obligatorios (Dani 2026-07-08): no se crea
            // una falta fantasma por no checar un fin de semana.
            $isObligatoryDay = $employee->isObligatoryWorkDay($yesterday);
            $isHoliday = Holiday::isHoliday($yesterday);

            if ($isObligatoryDay && ! $isHoliday) {
                AttendanceRecord::create([
                    'employee_id' => $employee->id,
                    'work_date' => $yesterday->toDateString(),
                    'status' => 'absent',
                ]);
            }
        }
    }

    /**
     * Get authentication method name.
     */
    private function getAuthMethod(int $status): string
    {
        return match ($status) {
            0 => 'fingerprint',
            1 => 'password',
            default => 'other',
        };
    }

    /**
     * Group duplicate punches (fingerprint retries) within time window.
     *
     * When employees scan their fingerprint multiple times in quick succession
     * (retries due to failed reads), we need to group these as a single event.
     *
     * @param  array  $punches  List of punches ordered by timestamp
     * @param  int  $windowMinutes  Window in minutes to consider as duplicate (default 5)
     * @return array Array of groups, each containing punches within the window
     */
    private function groupDuplicatePunches(array $punches, int $windowMinutes = 5): array
    {
        if (empty($punches)) {
            return [];
        }

        $groups = [];
        $currentGroup = [$punches[0]];
        $groupStartTime = Carbon::parse($punches[0]['timestamp']);

        for ($i = 1; $i < count($punches); $i++) {
            $currentTime = Carbon::parse($punches[$i]['timestamp']);

            // Use absolute value for time difference
            $diffMinutes = abs($currentTime->diffInMinutes($groupStartTime));

            if ($diffMinutes < $windowMinutes) {
                $currentGroup[] = $punches[$i];
            } else {
                $groups[] = $currentGroup;
                $currentGroup = [$punches[$i]];
                $groupStartTime = $currentTime;
            }
        }

        $groups[] = $currentGroup;

        return $groups;
    }

    /**
     * Select the correct punch from a group of duplicates based on context.
     *
     * - Entry periods (morning): keep FIRST (arrived at that time)
     * - Exit periods (afternoon): keep LAST (left at that time)
     *
     * @param  array  $group  Group of duplicate punches
     * @return array The selected punch
     */
    private function selectPunchFromGroup(array $group): array
    {
        if (count($group) === 1) {
            return $group[0];
        }

        $hour = Carbon::parse($group[0]['timestamp'])->hour;

        // Entry periods: morning (5-10), lunch return (13-14), night shift entry (22-24, 0-2)
        // Exit periods: lunch out (11-13), afternoon/evening (15-22)
        $isEntryPeriod = ($hour >= 5 && $hour < 11) ||
                         ($hour >= 13 && $hour < 15) ||
                         ($hour >= 22 || $hour < 3);

        if ($isEntryPeriod) {
            return $group[0];  // FIRST for entry
        }

        return end($group);  // LAST for exit
    }

    /**
     * Índice de la checada que cuenta como ENTRADA del turno.
     *
     * Regla de madrugada (Dani 2026-07-17): las checadas anteriores a
     * (inicio de turno − MADRUGADA_ENTRY_GAP_HOURS) no cuentan como entrada; son
     * badges de madrugada (trabajo foráneo/entrega autorizada). La entrada es la
     * primera checada dentro de esa ventana o posterior. Si TODAS quedan antes
     * del corte (o el turno es nocturno / no hay horario), se conserva la primera
     * checada (comportamiento anterior).
     *
     * @param  array  $punches  Checadas ordenadas cronológicamente
     * @param  string  $date  Fecha del registro (Y-m-d)
     * @param  object|null  $daySchedule  Horario efectivo del día
     * @param  bool  $isNightShift  Si el turno es nocturno/velada
     */
    private function resolveEntryIndex(array $punches, string $date, ?object $daySchedule, bool $isNightShift, int $employeeId = 0): int
    {
        if ($isNightShift || ! $daySchedule || empty($daySchedule->entry_time)) {
            return 0;
        }

        $shiftStart = Carbon::parse($date.' '.Carbon::parse($daySchedule->entry_time)->format('H:i:s'));
        $cutoff = $shiftStart->copy()->subHours(self::MADRUGADA_ENTRY_GAP_HOURS);

        // TE MATUTINO capturado/aprobado (Elias 2026-08-13 / Luis 2026-08-27,
        // Almacén PT): "muchas veces hacen horas extras antes de su horario
        // que no son veladas". Si hay una autorización de TE ese día cuya
        // ventana arranca antes del turno, la checada de madrugada que cae en
        // esa ventana (hasta 1 h antes de que arranque) SÍ es la entrada — la
        // regla de madrugada solo protege contra badges sin respaldo. Sin
        // captura, la regla de siempre. Margen de 1 h (Luis 2026-12-02, Elsa
        // 30/11: TE desde las 6:00 y llegó a las 5:28; con 30 min su huella
        // quedaba fuera por 2 minutos, la entrada pasaba a su comida de las
        // 13:30 y el día salía como falta).
        $preShiftStart = $this->earliestPreShiftOvertimeStart($employeeId, $date, $shiftStart);
        if ($preShiftStart !== null) {
            $cutoff = $preShiftStart->copy()->subMinutes(self::PRE_SHIFT_OVERTIME_ARRIVAL_MARGIN_MINUTES);
        }

        // Cota superior: la entrada no puede ser una checada POSTERIOR al fin del
        // turno (esa es una salida). Sin esta cota, un día con solo checada de
        // madrugada + una de la tarde tomaría la de la tarde como entrada y
        // volvería falta a quien sí trabajó (p. ej. Martha Flores 03:02 y 19:40).
        $shiftEnd = ! empty($daySchedule->exit_time)
            ? Carbon::parse($date.' '.Carbon::parse($daySchedule->exit_time)->format('H:i:s'))
            : null;

        foreach ($punches as $i => $punch) {
            // "3 horas o más" antes del turno NO cuenta como entrada: la entrada
            // válida es la primera checada después del corte y dentro del turno
            // (no posterior a su fin).
            $stamp = Carbon::parse($punch['timestamp']);
            if ($stamp->gt($cutoff) && ($shiftEnd === null || $stamp->lte($shiftEnd))) {
                return $i;
            }
        }

        return 0;
    }

    /**
     * Inicio de la ventana de TE más temprana capturada (pendiente o
     * aprobada) para ese día que arranque ANTES del turno, o null si no hay.
     * Es lo que vuelve "entrada" a una checada de madrugada respaldada.
     */
    private function earliestPreShiftOvertimeStart(int $employeeId, string $date, Carbon $shiftStart): ?Carbon
    {
        if ($employeeId <= 0) {
            return null;
        }

        $starts = \App\Models\Authorization::query()
            ->where('employee_id', $employeeId)
            ->whereDate('date', $date)
            ->where('type', \App\Models\Authorization::TYPE_OVERTIME)
            ->whereIn('status', [
                \App\Models\Authorization::STATUS_PENDING,
                \App\Models\Authorization::STATUS_APPROVED,
                \App\Models\Authorization::STATUS_PAID,
            ])
            ->whereNotNull('start_time')
            ->get(['start_time'])
            ->map(fn ($a) => Carbon::parse($date.' '.Carbon::parse($a->start_time)->format('H:i:s')))
            ->filter(fn (Carbon $c) => $c->lt($shiftStart))
            ->sort()
            ->values();

        return $starts->first();
    }

    /**
     * Filter and select correct punches from groups of duplicates.
     *
     * @param  array  $punches  Raw punches from ZKTeco
     * @param  int  $windowMinutes  Window for duplicate detection
     * @return array Filtered punches
     */
    private function filterDuplicatePunches(array $punches, int $windowMinutes = 5): array
    {
        $groups = $this->groupDuplicatePunches($punches, $windowMinutes);

        return array_map(
            fn ($group) => $this->selectPunchFromGroup($group),
            $groups
        );
    }

    /**
     * Check if an employee's schedule is a night shift.
     *
     * Night shifts are detected when:
     * - Entry time is after 18:00
     * - Exit time is before 06:00 (crosses midnight)
     * - Exit hour < entry hour (crosses midnight)
     *
     * @param  Schedule|null  $schedule  Employee's schedule
     * @return bool True if night shift schedule
     */
    private function isNightShiftSchedule(?object $schedule): bool
    {
        if (! $schedule) {
            return false;
        }

        $entryHour = Carbon::parse($schedule->entry_time)->hour;
        $exitHour = Carbon::parse($schedule->exit_time)->hour;

        return $entryHour >= 18 || $exitHour < 6 || $exitHour < $entryHour;
    }

    /**
     * Reprocess an attendance record from its raw punches.
     *
     * Used by the recalculation command to reprocess existing records
     * with the new algorithms.
     *
     * @param  AttendanceRecord  $record  The record to reprocess
     * @param  array  $rawPunches  Raw punches data
     */
    public function reprocessAttendanceRecord(AttendanceRecord $record, array $rawPunches): void
    {
        $employee = $record->employee;

        // Convert raw_punches format to the format expected by processEmployeeDayRecords.
        // Se honra la fecha propia de la checada cuando existe (velada que cruza
        // medianoche); los registros viejos sin 'date' caen al día del registro.
        $punches = [];
        foreach ($rawPunches as $punch) {
            $punches[] = [
                'timestamp' => ($punch['date'] ?? $record->work_date->toDateString()).' '.($punch['time'] ?? '00:00:00'),
                'device_id' => $punch['device'] ?? null,
                'status' => match ($punch['method'] ?? 'fingerprint') {
                    'fingerprint' => 0,
                    'password' => 1,
                    default => 2,
                },
            ];
        }

        if (! empty($punches)) {
            $this->processEmployeeDayRecords($employee, $record->work_date->toDateString(), $punches);
        }
    }

    /**
     * Fetch users from ZKTeco users table.
     */
    public function fetchZktecoUsers(): array
    {
        return DB::table('users')
            ->select('user_id', 'name', 'privilege', 'group_id')
            ->distinct()
            ->orderBy('user_id')
            ->get()
            ->toArray();
    }

    /**
     * Test the connection and get stats.
     */
    public function testConnection(): array
    {
        try {
            $attendanceCount = DB::table('attendance')->count();
            $usersCount = DB::table('users')->distinct('user_id')->count('user_id');
            $devicesCount = DB::table('devices')->count();
            $lastRecord = DB::table('attendance')->orderBy('timestamp', 'desc')->first();

            return [
                'success' => true,
                'attendance_records' => $attendanceCount,
                'unique_users' => $usersCount,
                'devices' => $devicesCount,
                'last_record' => $lastRecord->timestamp ?? null,
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }
}
