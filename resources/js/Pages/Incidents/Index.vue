<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import TwoFactorModal from '@/Components/TwoFactorModal.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { ref, computed, watch } from 'vue';
import debounce from 'lodash/debounce';
import { formatDate as fmtDate } from '@/utils/date';

const props = defineProps({
    incidents: Object,
    incidentTypes: Array,
    employees: Array,
    pendingCount: Number,
    filters: Object,
    can: Object,
});

const status = ref(props.filters.status || '');
const type = ref(props.filters.type || '');
const employee = ref(props.filters.employee || '');
const search = ref(props.filters.search || '');

const applyFilters = debounce(() => {
    router.get(route('incidents.index'), {
        status: status.value || undefined,
        type: type.value || undefined,
        employee: employee.value || undefined,
        search: search.value || undefined,
    }, {
        preserveState: true,
        replace: true,
    });
}, 300);

watch([status, type, employee, search], applyFilters);

const hasTwoFactor = computed(() => usePage().props.auth.has_two_factor);
const showApproveModal = ref(false);
const approveIncidentId = ref(null);
const approvingIncident = ref(null);
const showRejectModal = ref(false);
const selectedIncident = ref(null);

// Emergencia (Dani 2026-07-22): solo el Administrador puede "jalar" días de los
// obligatorios de diciembre. El checkbox se ofrece solo a admin y solo cuando la
// incidencia es de vacaciones y el colaborador tiene días apartados.
const isAdmin = computed(() =>
    (usePage().props.auth?.roles || []).some((r) => ['admin', 'superadmin'].includes(r)));
const approveExtra = ref({ use_reserved_days: false, advance_vacation_days: false });
// Adelantar del próximo año (Luis 2026-12-03): lo que el saldo no alcance queda
// como adelanto y se descuenta de su siguiente saldo. Solo admin, solo vacación
// normal (no vale HxV).
const canAdvance = computed(() =>
    isAdmin.value
    && approvingIncident.value?.incident_type?.deducts_vacation
    && !approvingIncident.value?.converts_to_vacation_hours);
// Días que la solicitud pide de más sobre su saldo (Luis 2026-12-09): se
// avisan en el modal para que el admin sepa que se tomarán del próximo año.
const approvingExcess = computed(() => {
    const inc = approvingIncident.value;
    if (!inc?.incident_type?.deducts_vacation || inc?.converts_to_vacation_hours) return 0;
    const e = inc.employee || {};
    const available = Math.max(0, Number(e.vacation_days_entitled || 0) - Number(e.vacation_days_used || 0)
        - Number(e.vacation_days_reserved || 0) - Number(e.vacation_days_advanced || 0));
    return Math.max(0, Number(inc.days_count || 0) - available);
});
const canPullReserve = computed(() =>
    isAdmin.value
    && approvingIncident.value?.incident_type?.deducts_vacation
    && Number(approvingIncident.value?.employee?.vacation_days_reserved || 0) > 0);

const rejectForm = useForm({
    rejection_reason: '',
    two_factor_code: '',
});

const statusColors = {
    pending: 'bg-yellow-100 text-yellow-800',
    approved: 'bg-green-100 text-green-800',
    rejected: 'bg-red-100 text-red-800',
};

const statusLabels = {
    pending: 'Pendiente',
    approved: 'Aprobada',
    rejected: 'Rechazada',
};

const formatDate = (date) => fmtDate(date);

const approveIncident = (incident) => {
    if (hasTwoFactor.value) {
        approveIncidentId.value = incident.id;
        approvingIncident.value = incident;
        approveExtra.value = { use_reserved_days: false, advance_vacation_days: false };
        showApproveModal.value = true;
    } else if (confirm('¿Aprobar esta incidencia?')) {
        router.post(route('incidents.approve', incident.id));
    }
};

const openRejectModal = (incident) => {
    selectedIncident.value = incident;
    rejectForm.rejection_reason = '';
    rejectForm.two_factor_code = '';
    rejectForm.clearErrors();
    showRejectModal.value = true;
};

const submitReject = () => {
    rejectForm.post(route('incidents.reject', selectedIncident.value.id), {
        onSuccess: () => {
            showRejectModal.value = false;
            selectedIncident.value = null;
        },
    });
};

const deleteIncident = (incident) => {
    if (confirm('¿Eliminar esta incidencia?')) {
        router.delete(route('incidents.destroy', incident.id));
    }
};
</script>

<template>
    <Head title="Incidencias" />

    <AppLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                Incidencias
                <span v-if="pendingCount > 0" class="ml-2 px-2 py-1 text-xs bg-yellow-500 text-white rounded-full">
                    {{ pendingCount }} pendientes
                </span>
            </h2>
        </template>

        <!-- Header -->
        <div class="flex flex-wrap items-center justify-between gap-4 mb-6">
            <div>
                <h1 class="text-2xl font-bold text-gray-800">Gestion de Incidencias</h1>
                <p class="text-gray-600">Vacaciones, permisos, incapacidades y faltas</p>
            </div>
            <div v-if="can?.create" class="flex space-x-2">
                <Link
                    :href="route('incidents.createBulk')"
                    class="px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition-colors"
                >
                    Masiva
                </Link>
                <Link
                    :href="route('incidents.create')"
                    class="inline-flex items-center px-4 py-2 bg-pink-600 text-white rounded-lg hover:bg-pink-700"
                >
                    <svg class="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6" />
                    </svg>
                    Nueva
                </Link>
            </div>
        </div>

        <!-- Filters -->
        <div class="bg-white rounded-lg shadow p-4 mb-6">
            <div class="grid grid-cols-1 md:grid-cols-5 gap-4">
                <input
                    v-model="search"
                    type="text"
                    placeholder="Buscar empleado..."
                    class="rounded-lg border-gray-300 shadow-sm focus:border-pink-500 focus:ring-pink-500"
                />
                <select
                    v-model="status"
                    class="rounded-lg border-gray-300 shadow-sm focus:border-pink-500 focus:ring-pink-500"
                >
                    <option value="">Todos los estados</option>
                    <option value="pending">Pendiente</option>
                    <option value="approved">Aprobada</option>
                    <option value="rejected">Rechazada</option>
                </select>
                <select
                    v-model="type"
                    class="rounded-lg border-gray-300 shadow-sm focus:border-pink-500 focus:ring-pink-500"
                >
                    <option value="">Todos los tipos</option>
                    <option v-for="t in incidentTypes" :key="t.id" :value="t.id">
                        {{ t.name }}
                    </option>
                </select>
                <select
                    v-model="employee"
                    class="rounded-lg border-gray-300 shadow-sm focus:border-pink-500 focus:ring-pink-500"
                >
                    <option value="">Todos los empleados</option>
                    <option v-for="emp in employees" :key="emp.id" :value="emp.id">
                        {{ emp.full_name }}
                    </option>
                </select>
                <button
                    @click="status = ''; type = ''; employee = ''; search = '';"
                    class="px-4 py-2 text-gray-600 bg-gray-100 rounded-lg hover:bg-gray-200"
                >
                    Limpiar
                </button>
            </div>
        </div>

        <!-- Table -->
        <div class="bg-white rounded-lg shadow overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200">
                <thead class="bg-gray-50">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Empleado</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Tipo</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Periodo</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Detalle</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Estado</th>
                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase">Acciones</th>
                    </tr>
                </thead>
                <tbody class="bg-white divide-y divide-gray-200">
                    <tr v-for="incident in incidents.data" :key="incident.id" class="hover:bg-gray-50">
                        <td class="px-6 py-4 whitespace-nowrap">
                            <div class="flex items-center">
                                <div class="w-8 h-8 rounded-full bg-pink-100 flex items-center justify-center">
                                    <span class="text-pink-600 text-sm font-medium">
                                        {{ incident.employee?.full_name?.charAt(0) || '?' }}
                                    </span>
                                </div>
                                <div class="ml-3">
                                    <p class="text-sm font-medium text-gray-900">{{ incident.employee?.full_name }}</p>
                                    <p class="text-xs text-gray-500">{{ incident.employee?.department?.name }}</p>
                                </div>
                            </div>
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap">
                            <span
                                class="px-2 py-1 text-xs font-medium rounded-full"
                                :style="{ backgroundColor: incident.incident_type?.color + '20', color: incident.incident_type?.color }"
                            >
                                {{ incident.incident_type?.name }}
                            </span>
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                            <template v-if="incident.incident_type?.has_time_range">
                                {{ formatDate(incident.start_date) }}
                                <span v-if="incident.start_time" class="text-xs text-gray-400 ml-1">
                                    {{ incident.start_time?.substring(0,5) }}
                                </span>
                            </template>
                            <template v-else>
                                {{ formatDate(incident.start_date) }} - {{ formatDate(incident.end_date) }}
                            </template>
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                            <template v-if="incident.incident_type?.has_time_range">
                                <span class="font-medium">{{ incident.hours || '-' }}</span>
                                <span class="text-gray-500 text-xs ml-1">horas</span>
                            </template>
                            <template v-else>
                                <span class="font-medium">{{ incident.days_count }}</span>
                                <span class="text-gray-500 text-xs ml-1">{{ incident.days_count === 1 ? 'dia' : 'dias' }}</span>
                            </template>
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap">
                            <span :class="[statusColors[incident.status], 'px-2 py-1 text-xs font-medium rounded-full']">
                                {{ statusLabels[incident.status] }}
                            </span>
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm space-x-2">
                            <template v-if="incident.status === 'pending'">
                                <button
                                    v-if="can?.approve"
                                    @click="approveIncident(incident)"
                                    class="text-green-600 hover:text-green-900"
                                >
                                    Aprobar
                                </button>
                                <button
                                    v-if="can?.reject"
                                    @click="openRejectModal(incident)"
                                    class="text-red-600 hover:text-red-900"
                                >
                                    Rechazar
                                </button>
                            </template>
                            <!-- Formato individual de vacaciones en media carta
                                 (Dani 2026-08-12): descarga directa, no Inertia. -->
                            <a
                                v-if="incident.incident_type?.category === 'vacation'"
                                :href="route('incidents.vacationForm', incident.id)"
                                class="text-blue-600 hover:text-blue-900"
                            >
                                Formato
                            </a>
                            <!-- Per-row desde la policy: hojas de vacaciones solo
                                 Admin/RRHH; aprobadas solo las corrige el admin. -->
                            <Link
                                v-if="incident.can_update"
                                :href="route('incidents.edit', incident.id)"
                                class="text-pink-600 hover:text-pink-900"
                            >
                                Editar
                            </Link>
                            <button
                                v-if="incident.can_delete"
                                @click="deleteIncident(incident)"
                                class="text-gray-600 hover:text-gray-900"
                            >
                                Eliminar
                            </button>
                        </td>
                    </tr>
                    <tr v-if="incidents.data.length === 0">
                        <td colspan="6" class="px-6 py-12 text-center text-gray-500">
                            No hay incidencias registradas
                        </td>
                    </tr>
                </tbody>
            </table>

            <!-- Pagination -->
            <div v-if="incidents.last_page > 1" class="px-6 py-4 border-t border-gray-200">
                <div class="flex items-center justify-between">
                    <p class="text-sm text-gray-700">
                        Mostrando {{ incidents.from }} a {{ incidents.to }} de {{ incidents.total }}
                    </p>
                    <div class="flex space-x-2">
                        <Link
                            v-for="link in incidents.links"
                            :key="link.label"
                            :href="link.url || '#'"
                            :class="[
                                'px-3 py-1 rounded text-sm',
                                link.active ? 'bg-pink-600 text-white' : link.url ? 'bg-gray-100 hover:bg-gray-200' : 'bg-gray-50 text-gray-400'
                            ]"
                            v-html="link.label"
                        />
                    </div>
                </div>
            </div>
        </div>

        <!-- Approve 2FA Modal -->
        <TwoFactorModal
            v-if="approveIncidentId"
            :show="showApproveModal"
            :action="route('incidents.approve', approveIncidentId)"
            method="post"
            title="Aprobar Incidencia"
            message="Ingresa tu codigo de verificacion para aprobar esta incidencia."
            :extra-data="approveExtra"
            @close="showApproveModal = false; approveIncidentId = null; approvingIncident = null;"
        >
            <template #extra>
                <div v-if="canPullReserve" class="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-3">
                    <label class="flex items-start gap-2 cursor-pointer">
                        <input
                            type="checkbox"
                            v-model="approveExtra.use_reserved_days"
                            class="mt-0.5 rounded border-gray-300 text-amber-600 focus:ring-amber-500"
                        />
                        <span class="text-sm text-amber-800">
                            <span class="font-medium">Emergencia:</span> tomar de los
                            {{ approvingIncident?.employee?.vacation_days_reserved }} días obligatorios de diciembre
                            si el saldo normal no alcanza.
                        </span>
                    </label>
                </div>
                <p v-if="approvingExcess > 0" class="mt-4 rounded-lg border border-yellow-200 bg-yellow-50 p-3 text-sm text-yellow-800">
                    Excede sus días por {{ approvingExcess }}. Para aprobarla marca «Adelantar del próximo año»:
                    esos {{ approvingExcess }} días se tomarán de sus vacaciones del próximo año.
                </p>
                <div v-if="canAdvance" class="mt-3 rounded-lg border border-pink-200 bg-pink-50 p-3">
                    <label class="flex items-start gap-2 cursor-pointer">
                        <input
                            type="checkbox"
                            v-model="approveExtra.advance_vacation_days"
                            class="mt-0.5 rounded border-gray-300 text-pink-600 focus:ring-pink-500"
                        />
                        <span class="text-sm text-pink-800">
                            <span class="font-medium">Adelantar del próximo año:</span> si su saldo no alcanza,
                            los días que falten se le adelantan y se descuentan de sus próximas vacaciones.
                        </span>
                    </label>
                </div>
            </template>
        </TwoFactorModal>

        <!-- Reject Modal -->
        <div v-if="showRejectModal" class="fixed inset-0 z-50 overflow-y-auto">
            <div class="flex items-center justify-center min-h-screen px-4">
                <div class="fixed inset-0 bg-gray-500 bg-opacity-75" @click="showRejectModal = false"></div>
                <div class="relative bg-white rounded-lg shadow-xl max-w-md w-full p-6">
                    <h3 class="text-lg font-semibold text-gray-900 mb-4">
                        Rechazar Incidencia
                    </h3>
                    <form @submit.prevent="submitReject">
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-1">
                                Motivo del rechazo *
                            </label>
                            <textarea
                                v-model="rejectForm.rejection_reason"
                                rows="3"
                                :class="{ 'border-red-500': rejectForm.errors.rejection_reason }"
                                class="w-full rounded-lg border-gray-300 shadow-sm focus:border-pink-500 focus:ring-pink-500"
                                required
                                placeholder="Indica el motivo por el cual se rechaza esta incidencia..."
                            ></textarea>
                            <p v-if="rejectForm.errors.rejection_reason" class="mt-1 text-sm text-red-600">
                                {{ rejectForm.errors.rejection_reason }}
                            </p>
                        </div>
                        <div v-if="hasTwoFactor" class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-1">
                                Codigo de verificacion *
                            </label>
                            <input
                                v-model="rejectForm.two_factor_code"
                                type="text"
                                inputmode="numeric"
                                autocomplete="one-time-code"
                                maxlength="6"
                                :class="{ 'border-red-500': rejectForm.errors.two_factor_code }"
                                class="w-full text-center text-lg tracking-widest rounded-lg border-gray-300 shadow-sm focus:border-pink-500 focus:ring-pink-500"
                                placeholder="000000"
                            />
                            <p v-if="rejectForm.errors.two_factor_code" class="mt-1 text-sm text-red-600">
                                {{ rejectForm.errors.two_factor_code }}
                            </p>
                        </div>
                        <div class="flex justify-end space-x-3">
                            <button
                                type="button"
                                @click="showRejectModal = false"
                                class="px-4 py-2 border border-gray-300 text-gray-700 rounded-lg hover:bg-gray-50"
                            >
                                Cancelar
                            </button>
                            <button
                                type="submit"
                                :disabled="rejectForm.processing"
                                class="px-4 py-2 bg-red-600 text-white rounded-lg hover:bg-red-700 disabled:opacity-50"
                            >
                                {{ rejectForm.processing ? 'Rechazando...' : 'Rechazar' }}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
