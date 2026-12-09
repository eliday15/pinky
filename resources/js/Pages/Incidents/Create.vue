<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import FormErrorBanner from '@/Components/FormErrorBanner.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref, computed, watch } from 'vue';

const props = defineProps({
    incidentTypes: Array,
    employees: Array,
    selectedEmployee: [Number, String],
});

const form = useForm({
    employee_id: props.selectedEmployee || '',
    incident_type_id: '',
    start_date: '',
    end_date: '',
    start_time: '',
    end_time: '',
    hours: '',
    reason: '',
    converts_to_vacation_hours: false,
    document: null,
});

const documentPreview = ref(null);

const handleDocumentChange = (event) => {
    const file = event.target.files[0];
    if (file) {
        form.document = file;
        if (file.type.startsWith('image/')) {
            documentPreview.value = URL.createObjectURL(file);
        } else {
            documentPreview.value = null;
        }
    }
};

const removeDocument = () => {
    form.document = null;
    documentPreview.value = null;
};

const requiresDocument = computed(() => {
    return selectedIncidentType.value?.requires_document === true;
});

const hasTimeRange = computed(() => {
    return selectedIncidentType.value?.has_time_range === true;
});

const permissionDate = ref('');
const permissionTime = ref('');
const permissionEndTime = ref('');

// Permiso DENTRO de jornada (PDJ, Dani 2026-08-24): sale y REGRESA, así que
// captura dos horas (salida y regreso). PSA/PEN siguen con una sola.
const isWindowPermission = computed(() => selectedIncidentType.value?.code === 'PDJ');

const windowHours = computed(() => {
    if (!isWindowPermission.value || !permissionTime.value || !permissionEndTime.value) return null;
    const [sh, sm] = permissionTime.value.split(':').map(Number);
    const [eh, em] = permissionEndTime.value.split(':').map(Number);
    const minutes = (eh * 60 + em) - (sh * 60 + sm);
    return minutes > 0 ? Math.round((minutes / 60) * 100) / 100 : null;
});

/** Sync permission date/time to form fields (skipped for uses_vacation_hours types). */
watch([permissionDate, permissionTime, permissionEndTime], ([date, time, endTime]) => {
    if (date && hasTimeRange.value && !usesVacationHours.value) {
        form.start_date = date;
        form.end_date = date;
        form.start_time = time || '';
        form.end_time = isWindowPermission.value ? (endTime || '') : (time || '');
    }
});

const selectedEmployeeData = computed(() => {
    if (!form.employee_id) return null;
    return props.employees.find(e => e.id == form.employee_id);
});

const selectedIncidentType = computed(() => {
    if (!form.incident_type_id) return null;
    return props.incidentTypes.find(t => t.id == form.incident_type_id);
});

/**
 * Parse a 'YYYY-MM-DD' string as a LOCAL date (midnight local time).
 * `new Date('YYYY-MM-DD')` parses as UTC; in Mexico City (UTC-6) that renders as
 * the previous day at 18:00 local, shifting every getDay() back one day and
 * corrupting the working-day count and the week grouping for the Saturday rule
 * (a Wednesday leaks into the prior week and falsely pushes it to 3 vacation
 * days). Building the Date from explicit local components avoids the shift.
 */
const parseLocalDate = (s) => {
    const [y, m, d] = String(s).split('-').map(Number);
    return new Date(y, m - 1, d);
};

/**
 * Calculate working days between two dates (excludes weekends).
 * Note: Backend also excludes holidays, but we can't access that data here.
 * This provides a close approximation for the user.
 */
const calculateWorkingDays = (startDate, endDate) => {
    let count = 0;
    const current = parseLocalDate(startDate);
    const end = parseLocalDate(endDate);

    while (current <= end) {
        const dayOfWeek = current.getDay();
        // 0 = Sunday, 6 = Saturday
        if (dayOfWeek !== 0 && dayOfWeek !== 6) {
            count++;
        }
        current.setDate(current.getDate() + 1);
    }

    return Math.max(1, count); // At least 1 day
};

/** Monday (YYYY-MM-DD) of the week a date belongs to — key to group by week. */
const mondayKey = (d) => {
    const x = new Date(d);
    const dow = (x.getDay() + 6) % 7; // 0=Mon … 6=Sun
    x.setDate(x.getDate() - dow);
    return x.toISOString().slice(0, 10);
};

/**
 * Sábados extra por la regla de vacaciones (Dani 2026-06-24, aclarada
 * 2026-07-01): en cada semana (lun–dom) con 3 o más días de vacaciones, el
 * sábado de esa semana también cuenta, AUNQUE quede fuera del rango solicitado
 * (p. ej. mié–vie suma también el sábado). Aproximación: asume lun–vie y no
 * contempla festivos; el backend descuenta el sábado si es festivo.
 */
const saturdayVacationBonus = (startDate, endDate) => {
    const perWeek = {};
    const current = parseLocalDate(startDate);
    const end = parseLocalDate(endDate);
    while (current <= end) {
        const dow = current.getDay(); // 0=Sun … 6=Sat
        const key = mondayKey(current);
        if (dow !== 0 && dow !== 6) perWeek[key] = (perWeek[key] || 0) + 1;
        current.setDate(current.getDate() + 1);
    }
    let extra = 0;
    for (const k in perWeek) {
        if (perWeek[k] >= 3) extra++;
    }
    return extra;
};

/** Días sábado sumados por la regla (solo para tipos que descuentan vacaciones). */
const saturdayBonusDays = computed(() => {
    if (!selectedIncidentType.value?.deducts_vacation) return 0;
    // Un vale de conversión a horas (HxV) no toma la semana → sin regla del sábado.
    if (form.converts_to_vacation_hours) return 0;
    if (!form.start_date || !form.end_date) return 0;
    return saturdayVacationBonus(form.start_date, form.end_date);
});

const daysCount = computed(() => {
    if (!form.start_date || !form.end_date) return 0;
    return calculateWorkingDays(form.start_date, form.end_date) + saturdayBonusDays.value;
});

// Calendar days for informational purposes
const calendarDaysCount = computed(() => {
    if (!form.start_date || !form.end_date) return 0;
    const start = parseLocalDate(form.start_date);
    const end = parseLocalDate(form.end_date);
    const diff = Math.ceil((end - start) / (1000 * 60 * 60 * 24)) + 1;
    return diff > 0 ? diff : 0;
});

// Saldo de vacaciones. Los dias APARTADOS para el cierre de diciembre y los
// ADELANTADOS (deuda de nuevo ingreso) NO se pueden solicitar, asi que se restan
// de lo disponible — mismo criterio que el backend (Dani 2026-07-17).
const vacationBalance = computed(() => {
    if (!selectedEmployeeData.value) {
        return { entitled: 0, used: 0, reserved: 0, advanced: 0, forEnjoyment: 0, available: 0 };
    }
    const e = selectedEmployeeData.value;
    const entitled = e.vacation_days_entitled || 0;
    const used = e.vacation_days_used || 0;
    const reserved = e.vacation_days_reserved || 0;
    const advanced = e.vacation_days_advanced || 0;
    return {
        entitled,
        used,
        reserved,
        advanced,
        forEnjoyment: e.vacation_days_for_enjoyment ?? Math.max(0, entitled - reserved),
        available: Math.max(0, entitled - used - reserved - advanced),
    };
});

const isVacationType = computed(() => {
    return selectedIncidentType.value?.deducts_vacation === true;
});

// La casilla "a cuenta de horas" solo aplica a Vacaciones; al cambiar a otro
// tipo se limpia para no mandar un flag colgado.
watch(isVacationType, (isVac) => {
    if (!isVac) form.converts_to_vacation_hours = false;
});

/** Horas que se acreditarán a la bolsa si se marca HxV (1 día = 8 h). */
const convertedHours = computed(() => daysCount.value * 8);

const usesVacationHours = computed(() => {
    return selectedIncidentType.value?.uses_vacation_hours === true;
});

const vacationHoursBank = computed(() => {
    if (!selectedEmployeeData.value) return { remaining: 0, enrolled: false };
    return {
        remaining: selectedEmployeeData.value.vacation_hours_bank_remaining ?? 0,
        enrolled: selectedEmployeeData.value.uses_vacation_hours_bank === true,
    };
});

const vacationHoursBankWarning = computed(() => {
    if (!usesVacationHours.value) return null;
    if (!selectedEmployeeData.value) return null;
    if (!vacationHoursBank.value.enrolled || vacationHoursBank.value.remaining === 0) {
        return 'El empleado no tiene bolsa de horas a cuenta de vacaciones activa.';
    }
    if (form.hours && parseFloat(form.hours) > vacationHoursBank.value.remaining) {
        return `El empleado solo tiene ${vacationHoursBank.value.remaining} h disponibles en su bolsa.`;
    }
    return null;
});

const submitDisabled = computed(() => {
    return form.processing || (usesVacationHours.value && vacationHoursBankWarning.value !== null);
});

const vacationWarning = computed(() => {
    if (!isVacationType.value) return null;
    // Luis 2026-12-09: se deja capturar, pero que diga claro que excede y que
    // lo de más se toma del próximo año (el admin lo adelanta al aprobar).
    const excess = daysCount.value - vacationBalance.value.available;
    if (excess > 0) {
        return `Excede sus días por ${excess}: tiene ${vacationBalance.value.available} disponibles y la solicitud toma ${daysCount.value}. `
            + `Los ${excess} días de más se tomarán de sus vacaciones del próximo año al aprobarla.`;
    }
    return null;
});

const submit = () => {
    form.post(route('incidents.store'));
};
</script>

<template>
    <Head title="Nueva Incidencia" />

    <AppLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                Nueva Incidencia
            </h2>
        </template>

        <div class="max-w-3xl">
            <div class="mb-6">
                <Link
                    :href="route('incidents.index')"
                    class="text-pink-600 hover:text-pink-800"
                >
                    &larr; Volver a incidencias
                </Link>
            </div>

            <form @submit.prevent="submit" class="bg-white rounded-lg shadow p-6 space-y-6">
                <FormErrorBanner :errors="form.errors" />

                <!-- Employee Selection -->
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">
                        Empleado <span class="text-red-500">*</span>
                    </label>
                    <SearchableSelect
                        v-model="form.employee_id"
                        :options="employees"
                        value-key="id"
                        label-key="full_name"
                        secondary-key="employee_number"
                        placeholder="Buscar empleado..."
                        :has-error="!!form.errors.employee_id"
                    />
                    <p v-if="form.errors.employee_id" class="mt-1 text-sm text-red-600">
                        {{ form.errors.employee_id }}
                    </p>
                </div>

                <!-- Employee Vacation Info -->
                <div v-if="selectedEmployeeData" class="bg-gray-50 rounded-lg p-4">
                    <h4 class="text-sm font-medium text-gray-700 mb-2">Saldo de Vacaciones</h4>
                    <div class="grid grid-cols-3 gap-4 text-sm">
                        <div>
                            <span class="text-gray-500">Derecho:</span>
                            <span class="ml-2 font-medium">{{ vacationBalance.entitled }} dias</span>
                        </div>
                        <!-- Cierre obligatorio de diciembre: apartados y "para disfrutar" -->
                        <template v-if="vacationBalance.reserved > 0">
                            <div>
                                <span class="text-gray-500">Obligatorios diciembre:</span>
                                <span class="ml-2 font-medium text-amber-600">{{ vacationBalance.reserved }} dias</span>
                            </div>
                            <div>
                                <span class="text-gray-500">Para disfrutar:</span>
                                <span class="ml-2 font-medium">{{ vacationBalance.forEnjoyment }} dias</span>
                            </div>
                        </template>
                        <div>
                            <span class="text-gray-500">Usados:</span>
                            <span class="ml-2 font-medium">{{ vacationBalance.used }} dias</span>
                        </div>
                        <div v-if="vacationBalance.advanced > 0">
                            <span class="text-gray-500">Adelantados:</span>
                            <span class="ml-2 font-medium text-amber-600">{{ vacationBalance.advanced }} dias</span>
                        </div>
                        <div>
                            <span class="text-gray-500">Disponibles:</span>
                            <span class="ml-2 font-medium text-green-600">{{ vacationBalance.available }} dias</span>
                        </div>
                    </div>
                    <p v-if="vacationBalance.reserved > 0" class="mt-2 text-xs text-amber-700">
                        Los {{ vacationBalance.reserved }} dias obligatorios de diciembre estan apartados y no se pueden solicitar en otra fecha.
                    </p>
                    <p v-if="vacationBalance.advanced > 0" class="mt-1 text-xs text-amber-700">
                        Tiene {{ vacationBalance.advanced }} dias adelantados pendientes de saldar con su derecho.
                    </p>
                </div>

                <!-- Vacation Hours Bank Info -->
                <div v-if="selectedEmployeeData && usesVacationHours" class="bg-gray-50 rounded-lg p-4">
                    <h4 class="text-sm font-medium text-gray-700 mb-2">Bolsa de horas a cuenta de vacaciones</h4>
                    <div class="grid grid-cols-2 gap-4 text-sm">
                        <div>
                            <span class="text-gray-500">Disponible en bolsa:</span>
                            <span
                                class="ml-2 font-medium"
                                :class="vacationHoursBank.remaining > 0 ? 'text-green-600' : 'text-gray-400'"
                            >
                                {{ vacationHoursBank.remaining }} h
                            </span>
                        </div>
                        <div>
                            <span class="text-gray-500">Estado:</span>
                            <span
                                class="ml-2 font-medium"
                                :class="vacationHoursBank.enrolled ? 'text-green-600' : 'text-red-600'"
                            >
                                {{ vacationHoursBank.enrolled ? 'Inscrito' : 'No inscrito' }}
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Incident Type -->
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">
                        Tipo de Incidencia <span class="text-red-500">*</span>
                    </label>
                    <select
                        v-model="form.incident_type_id"
                        class="w-full rounded-lg border-gray-300 shadow-sm focus:border-pink-500 focus:ring-pink-500"
                        :class="{ 'border-red-500': form.errors.incident_type_id }"
                    >
                        <option value="">Seleccionar tipo...</option>
                        <option v-for="type in incidentTypes" :key="type.id" :value="type.id">
                            {{ type.name }}
                        </option>
                    </select>
                    <p v-if="form.errors.incident_type_id" class="mt-1 text-sm text-red-600">
                        {{ form.errors.incident_type_id }}
                    </p>
                </div>

                <!-- Incident Type Info -->
                <div v-if="selectedIncidentType" class="flex flex-wrap gap-2">
                    <span
                        class="px-2 py-1 text-xs font-medium rounded-full"
                        :class="selectedIncidentType.is_paid ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'"
                    >
                        {{ selectedIncidentType.is_paid ? 'Con goce de sueldo' : 'Sin goce de sueldo' }}
                    </span>
                    <span
                        v-if="selectedIncidentType.deducts_vacation"
                        class="px-2 py-1 text-xs font-medium rounded-full bg-yellow-100 text-yellow-800"
                    >
                        Descuenta vacaciones
                    </span>
                    <span
                        v-if="selectedIncidentType.requires_approval"
                        class="px-2 py-1 text-xs font-medium rounded-full bg-blue-100 text-blue-800"
                    >
                        Requiere aprobacion
                    </span>
                </div>

                <!-- HxV: convertir la vacacion a la bolsa de horas en vez de tomar los dias -->
                <div v-if="isVacationType" class="rounded-lg border border-pink-200 bg-pink-50 p-4">
                    <label class="flex items-start gap-3 cursor-pointer">
                        <input
                            type="checkbox"
                            v-model="form.converts_to_vacation_hours"
                            class="mt-0.5 w-5 h-5 rounded border-gray-300 text-pink-600 focus:ring-pink-500"
                        />
                        <span class="text-sm">
                            <span class="font-medium text-gray-800">A cuenta de horas (HxV)</span>
                            <span class="block text-gray-600 mt-0.5">
                                En vez de tomar los dias como vacacion, se convierten a la bolsa de
                                horas (1 dia = 8 h) para usarse despues como permisos de
                                entrada/salida. Al aprobar la hoja, la bolsa se abona automaticamente.
                            </span>
                            <span
                                v-if="form.converts_to_vacation_hours && daysCount > 0"
                                class="block mt-1 font-medium text-pink-700"
                            >
                                Se acreditaran {{ convertedHours }} h ({{ daysCount }} x 8) a la bolsa.
                            </span>
                        </span>
                    </label>
                </div>

                <!-- Vacation hours type: single date + hours input -->
                <div v-if="usesVacationHours" class="grid grid-cols-2 gap-6">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">
                            Fecha <span class="text-red-500">*</span>
                        </label>
                        <input
                            v-model="form.start_date"
                            type="date"
                            class="w-full rounded-lg border-gray-300 shadow-sm focus:border-pink-500 focus:ring-pink-500"
                            :class="{ 'border-red-500': form.errors.start_date }"
                            @change="form.end_date = form.start_date"
                        />
                        <p v-if="form.errors.start_date" class="mt-1 text-sm text-red-600">
                            {{ form.errors.start_date }}
                        </p>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">
                            Horas a cuenta de vacaciones <span class="text-red-500">*</span>
                        </label>
                        <input
                            v-model.number="form.hours"
                            type="number"
                            step="0.5"
                            min="0.5"
                            max="24"
                            class="w-full rounded-lg border-gray-300 shadow-sm focus:border-pink-500 focus:ring-pink-500"
                            :class="{ 'border-red-500': form.errors.hours }"
                        />
                        <p v-if="form.errors.hours" class="mt-1 text-sm text-red-600">
                            {{ form.errors.hours }}
                        </p>
                    </div>
                </div>

                <!-- Date Range (normal types - date only) -->
                <div v-if="!hasTimeRange && !usesVacationHours">
                    <div class="grid grid-cols-2 gap-6">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">
                                Fecha Inicio <span class="text-red-500">*</span>
                            </label>
                            <input
                                v-model="form.start_date"
                                type="date"
                                class="w-full rounded-lg border-gray-300 shadow-sm focus:border-pink-500 focus:ring-pink-500"
                                :class="{ 'border-red-500': form.errors.start_date }"
                            />
                            <p v-if="form.errors.start_date" class="mt-1 text-sm text-red-600">
                                {{ form.errors.start_date }}
                            </p>
                        </div>

                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">
                                Fecha Fin <span class="text-red-500">*</span>
                            </label>
                            <input
                                v-model="form.end_date"
                                type="date"
                                class="w-full rounded-lg border-gray-300 shadow-sm focus:border-pink-500 focus:ring-pink-500"
                                :class="{ 'border-red-500': form.errors.end_date }"
                            />
                        <p v-if="form.errors.end_date" class="mt-1 text-sm text-red-600">
                            {{ form.errors.end_date }}
                        </p>
                    </div>
                    <button
                        v-if="form.start_date"
                        type="button"
                        @click="form.end_date = form.start_date"
                        class="mt-2 text-sm text-pink-600 hover:text-pink-800"
                    >
                        Mismo dia
                    </button>
                </div>
                </div>

                <!-- Permission type: single date + time (PDJ: salida Y regreso) -->
                <div v-if="hasTimeRange && !usesVacationHours" :class="isWindowPermission ? 'grid grid-cols-3 gap-6' : 'grid grid-cols-2 gap-6'">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">
                            Fecha <span class="text-red-500">*</span>
                        </label>
                        <input
                            v-model="permissionDate"
                            type="date"
                            class="w-full rounded-lg border-gray-300 shadow-sm focus:border-pink-500 focus:ring-pink-500"
                            :class="{ 'border-red-500': form.errors.start_date }"
                        />
                        <p v-if="form.errors.start_date" class="mt-1 text-sm text-red-600">
                            {{ form.errors.start_date }}
                        </p>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">
                            {{ isWindowPermission ? 'Hora de Salida' : (selectedIncidentType?.code === 'PSA' ? 'Hora de Salida' : 'Hora de Entrada') }} <span class="text-red-500">*</span>
                        </label>
                        <input
                            v-model="permissionTime"
                            type="time"
                            class="w-full rounded-lg border-gray-300 shadow-sm focus:border-pink-500 focus:ring-pink-500"
                            :class="{ 'border-red-500': form.errors.start_time }"
                        />
                        <p v-if="form.errors.start_time" class="mt-1 text-sm text-red-600">
                            {{ form.errors.start_time }}
                        </p>
                        <p class="mt-1 text-xs text-gray-500">
                            {{ isWindowPermission ? 'Hora a la que sale del área' : (selectedIncidentType?.code === 'PSA' ? 'Hora a la que se permite salir' : 'Hora a la que se permite entrar') }}
                        </p>
                    </div>
                    <div v-if="isWindowPermission">
                        <label class="block text-sm font-medium text-gray-700 mb-1">
                            Hora de Regreso <span class="text-red-500">*</span>
                        </label>
                        <input
                            v-model="permissionEndTime"
                            type="time"
                            class="w-full rounded-lg border-gray-300 shadow-sm focus:border-pink-500 focus:ring-pink-500"
                            :class="{ 'border-red-500': form.errors.end_time }"
                        />
                        <p v-if="form.errors.end_time" class="mt-1 text-sm text-red-600">
                            {{ form.errors.end_time }}
                        </p>
                        <p class="mt-1 text-xs text-gray-500">
                            Hora a la que regresa a trabajar{{ windowHours ? ` — ${windowHours} h de permiso` : '' }}
                        </p>
                    </div>
                </div>

                <!-- Days Count -->
                <div v-if="daysCount > 0" class="bg-blue-50 rounded-lg p-4">
                    <div class="flex items-center justify-between">
                        <div class="flex items-center">
                            <span class="text-sm text-gray-600">Dias habiles:</span>
                            <span class="ml-2 px-3 py-1 bg-pink-100 text-pink-800 font-medium rounded-full">
                                {{ daysCount }} {{ daysCount === 1 ? 'dia' : 'dias' }}
                            </span>
                        </div>
                        <div v-if="calendarDaysCount !== daysCount" class="text-xs text-gray-500">
                            ({{ calendarDaysCount }} dias calendario - {{ calendarDaysCount - daysCount }} dias de descanso)
                        </div>
                    </div>
                    <p v-if="saturdayBonusDays > 0" class="mt-2 text-xs text-pink-700">
                        Incluye {{ saturdayBonusDays }} {{ saturdayBonusDays === 1 ? 'sabado' : 'sabados' }} por la regla: en una semana con 3 o mas dias de vacaciones, el sabado tambien cuenta.
                    </p>
                    <p class="mt-2 text-xs text-gray-500">
                        * El calculo final del backend puede variar si hay dias festivos en el rango.
                    </p>
                </div>

                <!-- Vacation Warning -->
                <div v-if="vacationWarning" class="bg-yellow-50 border border-yellow-200 rounded-lg p-4">
                    <div class="flex">
                        <svg class="h-5 w-5 text-yellow-400" fill="currentColor" viewBox="0 0 20 20">
                            <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd" />
                        </svg>
                        <p class="ml-3 text-sm text-yellow-700">{{ vacationWarning }}</p>
                    </div>
                </div>

                <!-- Vacation Hours Bank Warning -->
                <div v-if="vacationHoursBankWarning" class="bg-yellow-50 border border-yellow-200 rounded-lg p-4">
                    <div class="flex">
                        <svg class="h-5 w-5 text-yellow-400 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                            <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd" />
                        </svg>
                        <p class="ml-3 text-sm text-yellow-700">{{ vacationHoursBankWarning }}</p>
                    </div>
                </div>

                <!-- Reason -->
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">
                        Motivo / Observaciones
                    </label>
                    <textarea
                        v-model="form.reason"
                        rows="3"
                        class="w-full rounded-lg border-gray-300 shadow-sm focus:border-pink-500 focus:ring-pink-500"
                        :class="{ 'border-red-500': form.errors.reason }"
                        placeholder="Descripcion o motivo de la incidencia..."
                    ></textarea>
                    <p v-if="form.errors.reason" class="mt-1 text-sm text-red-600">
                        {{ form.errors.reason }}
                    </p>
                </div>

                <!-- Document Upload -->
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-2">
                        Documento de Soporte
                        <span v-if="requiresDocument" class="text-red-500">*</span>
                    </label>
                    <div v-if="!form.document" class="mt-1 flex justify-center px-6 pt-5 pb-6 border-2 border-gray-300 border-dashed rounded-lg hover:border-pink-400 transition-colors">
                        <div class="space-y-1 text-center">
                            <svg class="mx-auto h-12 w-12 text-gray-400" stroke="currentColor" fill="none" viewBox="0 0 48 48">
                                <path d="M28 8H12a4 4 0 00-4 4v20m32-12v8m0 0v8a4 4 0 01-4 4H12a4 4 0 01-4-4v-4m32-4l-3.172-3.172a4 4 0 00-5.656 0L28 28M8 32l9.172-9.172a4 4 0 015.656 0L28 28m0 0l4 4m4-24h8m-4-4v8m-12 4h.02" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                            </svg>
                            <div class="flex text-sm text-gray-600">
                                <label class="relative cursor-pointer bg-white rounded-md font-medium text-pink-600 hover:text-pink-500 focus-within:outline-none">
                                    <span>Subir archivo</span>
                                    <input
                                        type="file"
                                        class="sr-only"
                                        accept=".pdf,.jpg,.jpeg,.png"
                                        @change="handleDocumentChange"
                                    />
                                </label>
                                <p class="pl-1">o arrastrar y soltar</p>
                            </div>
                            <p class="text-xs text-gray-500">PDF, JPG, PNG hasta 5MB</p>
                        </div>
                    </div>
                    <div v-else class="mt-2 p-4 bg-gray-50 rounded-lg flex items-center justify-between">
                        <div class="flex items-center">
                            <svg class="w-8 h-8 text-pink-600 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                            </svg>
                            <div>
                                <p class="text-sm font-medium text-gray-900">{{ form.document.name }}</p>
                                <p class="text-xs text-gray-500">{{ (form.document.size / 1024).toFixed(1) }} KB</p>
                            </div>
                        </div>
                        <button
                            type="button"
                            @click="removeDocument"
                            class="text-red-600 hover:text-red-800"
                        >
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </div>
                    <img v-if="documentPreview" :src="documentPreview" class="mt-3 max-h-40 rounded-lg" alt="Vista previa" />
                    <p v-if="form.errors.document" class="mt-1 text-sm text-red-600">
                        {{ form.errors.document }}
                    </p>
                    <p v-if="requiresDocument" class="mt-2 text-xs text-orange-600">
                        Este tipo de incidencia requiere documento de soporte (ej. comprobante medico).
                    </p>
                </div>

                <!-- Actions -->
                <div class="flex justify-end space-x-4 pt-4 border-t">
                    <Link
                        :href="route('incidents.index')"
                        class="px-6 py-2 border border-gray-300 text-gray-700 rounded-lg hover:bg-gray-50"
                    >
                        Cancelar
                    </Link>
                    <button
                        type="submit"
                        :disabled="submitDisabled"
                        class="px-6 py-2 bg-pink-600 text-white rounded-lg hover:bg-pink-700 disabled:opacity-50"
                    >
                        {{ form.processing ? 'Guardando...' : 'Crear Incidencia' }}
                    </button>
                </div>
            </form>
        </div>
    </AppLayout>
</template>
