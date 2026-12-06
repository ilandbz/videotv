<template>
    <div class="min-vh-100 bg-videotv text-white pb-5">
        <!-- Barra superior Admin -->
        <header class="border-bottom border-secondary border-opacity-25 bg-black bg-opacity-75 sticky-top" style="backdrop-filter: blur(10px);">
            <div class="container-fluid px-4 py-3 d-flex align-items-center justify-content-between flex-wrap gap-3">
                <div class="d-flex align-items-center gap-3">
                    <router-link to="/browse" class="videotv-logo d-inline-flex align-items-center gap-2">
                        <i class="fa-solid fa-play text-videotv-red"></i>
                        <span>VIDEOTV</span>
                    </router-link>
                    <span class="badge bg-danger bg-opacity-25 text-videotv-red border border-danger border-opacity-50 px-3 py-2">
                        <i class="fa-solid fa-users-gear me-1"></i>
                        ADMIN · GESTIÓN DE USUARIOS
                    </span>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <router-link to="/admin/upload" class="btn btn-sm btn-outline-warning">
                        <i class="fa-solid fa-cloud-arrow-up me-1"></i>
                        Subir videos (R2)
                    </router-link>
                    <router-link to="/browse" class="btn btn-sm btn-videotv-glass">
                        <i class="fa-solid fa-arrow-left me-1"></i>
                        Volver al catálogo
                    </router-link>
                </div>
            </div>
        </header>

        <main class="container-fluid px-4 pt-4">
            <!-- Tarjetas KPI -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-3">
                    <div class="bg-videotv-card border border-secondary border-opacity-25 rounded-4 p-3 text-center">
                        <div class="small text-secondary">Total usuarios</div>
                        <div class="fs-2 fw-bold text-white">{{ summary.total }}</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="bg-videotv-card border border-secondary border-opacity-25 rounded-4 p-3 text-center">
                        <div class="small text-secondary">Cuentas activas</div>
                        <div class="fs-2 fw-bold text-success">{{ summary.active }}</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="bg-videotv-card border border-secondary border-opacity-25 rounded-4 p-3 text-center">
                        <div class="small text-secondary">Administradores</div>
                        <div class="fs-2 fw-bold text-warning">{{ summary.admins }}</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="bg-videotv-card border border-secondary border-opacity-25 rounded-4 p-3 text-center">
                        <div class="small text-secondary">Con acceso +18</div>
                        <div class="fs-2 fw-bold text-videotv-red">{{ summary.adult_enabled }}</div>
                    </div>
                </div>
            </div>

            <!-- Panel Principal de Usuarios -->
            <div class="bg-videotv-card border border-secondary border-opacity-25 rounded-4 p-4 shadow-lg">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-3 mb-4">
                    <div>
                        <h4 class="fw-bold mb-1">
                            <i class="fa-solid fa-user-shield text-videotv-red me-2"></i>
                            Cuentas y privilegios de catálogo
                        </h4>
                        <p class="text-secondary small mb-0">
                            Crea cuentas, restablece contraseñas y define exactamente qué catálogos (Películas, Series y Videos Adultos +18) puede ver cada usuario.
                        </p>
                    </div>

                    <button type="button" class="btn btn-videotv-red fw-semibold px-4" @click="openCreateModal">
                        <i class="fa-solid fa-user-plus me-2"></i>
                        Nuevo usuario
                    </button>
                </div>

                <!-- Filtros y buscador -->
                <div class="row g-2 align-items-center mb-4">
                    <div class="col-md-5">
                        <div class="input-group input-group-sm">
                            <span class="input-group-text bg-dark border-secondary border-opacity-50 text-secondary">
                                <i class="fa-solid fa-magnifying-glass"></i>
                            </span>
                            <input
                                v-model="searchQuery"
                                type="text"
                                class="form-control bg-dark text-white border-secondary border-opacity-50"
                                placeholder="Buscar por nombre o correo..."
                            />
                            <button
                                v-if="searchQuery"
                                type="button"
                                class="btn btn-dark border-secondary border-opacity-50 text-secondary"
                                @click="searchQuery = ''"
                            >
                                <i class="fa-solid fa-xmark"></i>
                            </button>
                        </div>
                    </div>

                    <div class="col-md-7 d-flex justify-content-md-end flex-wrap gap-2">
                        <button
                            v-for="tab in filterTabs"
                            :key="tab.value"
                            type="button"
                            class="btn btn-sm"
                            :class="activeFilter === tab.value ? 'btn-videotv-red' : 'btn-dark border-secondary border-opacity-50 text-secondary'"
                            @click="activeFilter = tab.value"
                        >
                            {{ tab.label }}
                        </button>
                        <button
                            type="button"
                            class="btn btn-sm btn-dark border-secondary border-opacity-50"
                            :disabled="loading"
                            title="Recargar lista"
                            @click="fetchUsers"
                        >
                            <i class="fa-solid fa-rotate" :class="{ 'fa-spin': loading }"></i>
                        </button>
                    </div>
                </div>

                <!-- Tabla de usuarios -->
                <div v-if="loading && users.length === 0" class="text-center py-5 text-secondary">
                    <div class="spinner-border spinner-border-sm text-videotv-red me-2"></div>
                    Cargando usuarios...
                </div>

                <div v-else-if="filteredUsers.length === 0" class="text-center py-5 text-secondary">
                    <i class="fa-solid fa-users-slash display-5 mb-2 d-block opacity-50"></i>
                    No se encontraron usuarios con los criterios seleccionados.
                </div>

                <div v-else class="table-responsive">
                    <table class="table table-dark table-hover align-middle mb-0" style="--bs-table-bg: transparent;">
                        <thead class="small text-secondary text-uppercase border-bottom border-secondary border-opacity-25">
                            <tr>
                                <th>Usuario</th>
                                <th>Rol / Estado</th>
                                <th>Privilegios de Catálogo</th>
                                <th class="text-center">Perfiles</th>
                                <th class="text-end">Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="item in filteredUsers"
                                :key="item.id"
                                class="border-bottom border-secondary border-opacity-10"
                            >
                                <td>
                                    <div class="d-flex align-items-center gap-3">
                                        <div
                                            class="rounded-circle d-flex align-items-center justify-content-center fw-bold flex-shrink-0"
                                            :style="{
                                                width: '40px',
                                                height: '40px',
                                                background: item.is_admin ? 'linear-gradient(135deg, #e50914, #b20710)' : '#2b2b2b',
                                            }"
                                        >
                                            {{ getInitials(item.name) }}
                                        </div>
                                        <div>
                                            <div class="fw-semibold text-white d-flex align-items-center gap-2">
                                                <span>{{ item.name }}</span>
                                                <span
                                                    v-if="item.id === authStore.user?.id"
                                                    class="badge bg-info bg-opacity-25 text-info border border-info border-opacity-50"
                                                    style="font-size: 0.64rem;"
                                                >
                                                    TÚ
                                                </span>
                                            </div>
                                            <div class="small text-secondary">{{ item.email }}</div>
                                        </div>
                                    </div>
                                </td>

                                <td>
                                    <div class="d-flex flex-wrap gap-1">
                                        <span
                                            class="badge"
                                            :class="item.is_admin ? 'bg-warning text-dark' : 'bg-secondary bg-opacity-50 text-light'"
                                        >
                                            <i class="fa-solid me-1" :class="item.is_admin ? 'fa-crown' : 'fa-user'"></i>
                                            {{ item.is_admin ? 'ADMIN' : 'USUARIO' }}
                                        </span>
                                        <span
                                            class="badge"
                                            :class="item.subscription_status === 'active' ? 'bg-success bg-opacity-75' : 'bg-danger bg-opacity-75'"
                                        >
                                            {{ item.subscription_status === 'active' ? 'ACTIVO' : 'SUSPENDIDO' }}
                                        </span>
                                    </div>
                                </td>

                                <td>
                                    <div class="d-flex flex-wrap gap-1">
                                        <span
                                            class="badge border"
                                            :class="
                                                item.catalog_permissions?.movies
                                                    ? 'bg-danger bg-opacity-25 text-white border-danger border-opacity-50'
                                                    : 'bg-dark text-secondary border-secondary border-opacity-25 opacity-50'
                                            "
                                        >
                                            <i class="fa-solid fa-clapperboard me-1"></i>
                                            Películas
                                        </span>
                                        <span
                                            class="badge border"
                                            :class="
                                                item.catalog_permissions?.series
                                                    ? 'bg-primary bg-opacity-25 text-white border-primary border-opacity-50'
                                                    : 'bg-dark text-secondary border-secondary border-opacity-25 opacity-50'
                                            "
                                        >
                                            <i class="fa-solid fa-tv me-1"></i>
                                            Series
                                        </span>
                                        <span
                                            class="badge border"
                                            :class="
                                                item.catalog_permissions?.adult
                                                    ? 'bg-danger text-white border-danger'
                                                    : 'bg-dark text-secondary border-secondary border-opacity-25 opacity-50'
                                            "
                                        >
                                            <i class="fa-solid fa-fire-flame-curved me-1"></i>
                                            Adultos +18
                                        </span>
                                    </div>
                                </td>

                                <td class="text-center">
                                    <span class="badge bg-dark border border-secondary border-opacity-50 px-2 py-1">
                                        {{ item.profiles_count }} / 5
                                    </span>
                                </td>

                                <td class="text-end">
                                    <div class="d-inline-flex gap-1">
                                        <button
                                            type="button"
                                            class="btn btn-sm btn-outline-light"
                                            title="Editar usuario y privilegios"
                                            @click="openEditModal(item)"
                                        >
                                            <i class="fa-solid fa-pen-to-square"></i>
                                        </button>
                                        <button
                                            type="button"
                                            class="btn btn-sm btn-outline-danger"
                                            :disabled="item.id === authStore.user?.id"
                                            :title="item.id === authStore.user?.id ? 'No puedes eliminar tu propia cuenta' : 'Eliminar usuario'"
                                            @click="confirmDeleteUser(item)"
                                        >
                                            <i class="fa-solid fa-trash-can"></i>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </main>

        <!-- Modal Crear / Editar Usuario -->
        <div
            v-if="showModal"
            class="modal fade show d-block"
            tabindex="-1"
            style="background-color: rgba(0, 0, 0, 0.85); backdrop-filter: blur(5px); z-index: 2050;"
            @click.self="closeModal"
        >
            <div class="modal-dialog modal-dialog-centered modal-lg">
                <div class="modal-content bg-videotv-card border border-secondary border-opacity-25 rounded-4 shadow-lg text-white">
                    <div class="modal-header border-secondary border-opacity-25">
                        <h5 class="modal-title fw-bold">
                            <i
                                class="fa-solid text-videotv-red me-2"
                                :class="editingUser ? 'fa-user-pen' : 'fa-user-plus'"
                            ></i>
                            {{ editingUser ? `Editar usuario: ${editingUser.name}` : 'Crear nuevo usuario' }}
                        </h5>
                        <button type="button" class="btn-close btn-close-white" :disabled="saving" @click="closeModal"></button>
                    </div>

                    <form @submit.prevent="saveUser">
                        <div class="modal-body p-4">
                            <div v-if="formError" class="alert alert-danger py-2 px-3 small mb-3">
                                <i class="fa-solid fa-circle-exclamation me-1"></i>
                                {{ formError }}
                            </div>

                            <div class="row g-3 mb-3">
                                <div class="col-md-6">
                                    <label class="form-label small text-secondary">Nombre completo</label>
                                    <input
                                        v-model="form.name"
                                        type="text"
                                        class="form-control bg-dark text-white border-secondary border-opacity-50"
                                        placeholder="Ej: Carlos Pérez"
                                        maxlength="120"
                                        required
                                    />
                                </div>

                                <div class="col-md-6">
                                    <label class="form-label small text-secondary">Correo electrónico</label>
                                    <input
                                        v-model="form.email"
                                        type="email"
                                        class="form-control bg-dark text-white border-secondary border-opacity-50"
                                        placeholder="usuario@videotv.app"
                                        required
                                    />
                                </div>
                            </div>

                            <div class="row g-3 mb-4">
                                <div class="col-md-6">
                                    <label class="form-label small text-secondary">
                                        {{ editingUser ? 'Restablecer contraseña (opcional)' : 'Contraseña inicial' }}
                                    </label>
                                    <div class="input-group">
                                        <input
                                            v-model="form.password"
                                            :type="showPassword ? 'text' : 'password'"
                                            class="form-control bg-dark text-white border-secondary border-opacity-50"
                                            :placeholder="editingUser ? 'Vacío = mantener contraseña actual' : 'Mínimo 8 caracteres'"
                                            :required="!editingUser"
                                            minlength="8"
                                        />
                                        <button
                                            type="button"
                                            class="btn btn-dark border-secondary border-opacity-50 text-secondary"
                                            @click="showPassword = !showPassword"
                                        >
                                            <i class="fa-solid" :class="showPassword ? 'fa-eye-slash' : 'fa-eye'"></i>
                                        </button>
                                    </div>
                                </div>

                                <div class="col-md-3">
                                    <label class="form-label small text-secondary">Estado de cuenta</label>
                                    <select
                                        v-model="form.subscription_status"
                                        class="form-select bg-dark text-white border-secondary border-opacity-50"
                                        :disabled="editingUser?.id === authStore.user?.id"
                                    >
                                        <option value="active">Activa</option>
                                        <option value="suspended">Suspendida</option>
                                    </select>
                                </div>

                                <div class="col-md-3 d-flex align-items-end">
                                    <div class="p-2 px-3 rounded-3 bg-dark border border-secondary border-opacity-25 w-100">
                                        <div class="form-check form-switch mb-0">
                                            <input
                                                id="userIsAdminSwitch"
                                                v-model="form.is_admin"
                                                class="form-check-input"
                                                type="checkbox"
                                                :disabled="editingUser?.id === authStore.user?.id"
                                            />
                                            <label class="form-check-label small fw-semibold text-warning" for="userIsAdminSwitch">
                                                Administrador
                                            </label>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Sección de Privilegios a Catálogos -->
                            <div class="p-3 rounded-4 bg-black bg-opacity-50 border border-secondary border-opacity-25">
                                <div class="d-flex align-items-center justify-content-between mb-3">
                                    <div>
                                        <div class="fw-bold small text-uppercase text-white" style="letter-spacing: 0.6px;">
                                            <i class="fa-solid fa-layer-group text-videotv-red me-2"></i>
                                            Privilegios de acceso a catálogos
                                        </div>
                                        <div class="small text-secondary" style="font-size: 0.76rem;">
                                            Define qué secciones del catálogo multimedia podrá ver y reproducir esta cuenta.
                                        </div>
                                    </div>
                                </div>

                                <div class="row g-3">
                                    <div class="col-md-4">
                                        <div class="p-3 rounded-3 bg-dark border border-secondary border-opacity-25 h-100">
                                            <div class="form-check form-switch">
                                                <input
                                                    id="permMovies"
                                                    v-model="form.catalog_permissions.movies"
                                                    class="form-check-input"
                                                    type="checkbox"
                                                />
                                                <label class="form-check-label fw-semibold text-white" for="permMovies">
                                                    <i class="fa-solid fa-clapperboard text-danger me-1"></i>
                                                    Películas
                                                </label>
                                            </div>
                                            <small class="text-secondary d-block mt-1" style="font-size: 0.74rem;">
                                                Acceso al catálogo estándar de películas.
                                            </small>
                                        </div>
                                    </div>

                                    <div class="col-md-4">
                                        <div class="p-3 rounded-3 bg-dark border border-secondary border-opacity-25 h-100">
                                            <div class="form-check form-switch">
                                                <input
                                                    id="permSeries"
                                                    v-model="form.catalog_permissions.series"
                                                    class="form-check-input"
                                                    type="checkbox"
                                                />
                                                <label class="form-check-label fw-semibold text-white" for="permSeries">
                                                    <i class="fa-solid fa-tv text-primary me-1"></i>
                                                    Series
                                                </label>
                                            </div>
                                            <small class="text-secondary d-block mt-1" style="font-size: 0.74rem;">
                                                Acceso al catálogo estándar de series de TV.
                                            </small>
                                        </div>
                                    </div>

                                    <div class="col-md-4">
                                        <div
                                            class="p-3 rounded-3 bg-dark border h-100"
                                            :class="form.catalog_permissions.adult ? 'border-danger' : 'border-secondary border-opacity-25'"
                                        >
                                            <div class="form-check form-switch">
                                                <input
                                                    id="permAdult"
                                                    v-model="form.catalog_permissions.adult"
                                                    class="form-check-input"
                                                    type="checkbox"
                                                />
                                                <label class="form-check-label fw-semibold text-white" for="permAdult">
                                                    <i class="fa-solid fa-fire-flame-curved text-videotv-red me-1"></i>
                                                    Videos Adultos (+18)
                                                </label>
                                            </div>
                                            <small class="text-secondary d-block mt-1" style="font-size: 0.74rem;">
                                                Habilita el catálogo +18 (siempre bloqueado en perfiles Kids).
                                            </small>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="modal-footer border-secondary border-opacity-25">
                            <button type="button" class="btn btn-secondary btn-sm px-3" :disabled="saving" @click="closeModal">
                                Cancelar
                            </button>
                            <button type="submit" class="btn btn-videotv-red btn-sm px-4 fw-semibold" :disabled="saving">
                                <i class="fa-solid me-1" :class="saving ? 'fa-circle-notch fa-spin' : 'fa-floppy-disk'"></i>
                                {{ saving ? 'Guardando...' : editingUser ? 'Guardar cambios' : 'Crear usuario' }}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import api from '@/services/api';
import { useAuthStore } from '@/stores/authStore';
import { DarkSwal, Toast } from '@/utils/swal';

const router = useRouter();
const authStore = useAuthStore();

const users = ref([]);
const summary = reactive({
    total: 0,
    active: 0,
    suspended: 0,
    admins: 0,
    adult_enabled: 0,
});
const loading = ref(false);
const searchQuery = ref('');
const activeFilter = ref('all');

const showModal = ref(false);
const editingUser = ref(null);
const saving = ref(false);
const formError = ref('');
const showPassword = ref(false);

const filterTabs = [
    { label: 'Todos', value: 'all' },
    { label: 'Admins', value: 'admins' },
    { label: 'Con +18', value: 'adult' },
    { label: 'Suspendidos', value: 'suspended' },
];

const form = reactive({
    name: '',
    email: '',
    password: '',
    is_admin: false,
    subscription_status: 'active',
    catalog_permissions: {
        movies: true,
        series: true,
        adult: false,
    },
});

const filteredUsers = computed(() => {
    const q = searchQuery.value.trim().toLowerCase();
    return users.value.filter((item) => {
        if (activeFilter.value === 'admins' && !item.is_admin) return false;
        if (activeFilter.value === 'adult' && !item.catalog_permissions?.adult) return false;
        if (activeFilter.value === 'suspended' && item.subscription_status === 'active') return false;

        if (!q) return true;
        return (
            item.name?.toLowerCase().includes(q) ||
            item.email?.toLowerCase().includes(q)
        );
    });
});

function getInitials(name) {
    if (!name) return 'U';
    return name
        .trim()
        .split(/\s+/)
        .slice(0, 2)
        .map((part) => part[0]?.toUpperCase() || '')
        .join('');
}

async function fetchUsers() {
    loading.value = true;
    try {
        const { data } = await api.get('/admin/users');
        users.value = data.data || [];
        Object.assign(summary, data.summary || { total: 0, active: 0, suspended: 0, admins: 0, adult_enabled: 0 });
    } catch (error) {
        if (error.response?.status === 403) {
            DarkSwal.fire('Acceso denegado', 'Solo los administradores pueden gestionar usuarios.', 'error');
            router.push('/browse');
            return;
        }
        Toast.fire({ icon: 'error', title: 'No se pudo cargar la lista de usuarios.' });
    } finally {
        loading.value = false;
    }
}

function openCreateModal() {
    editingUser.value = null;
    formError.value = '';
    showPassword.value = false;
    form.name = '';
    form.email = '';
    form.password = '';
    form.is_admin = false;
    form.subscription_status = 'active';
    form.catalog_permissions = {
        movies: true,
        series: true,
        adult: false,
    };
    showModal.value = true;
}

function openEditModal(item) {
    editingUser.value = item;
    formError.value = '';
    showPassword.value = false;
    form.name = item.name;
    form.email = item.email;
    form.password = '';
    form.is_admin = !!item.is_admin;
    form.subscription_status = item.subscription_status || 'active';
    form.catalog_permissions = {
        movies: item.catalog_permissions?.movies ?? true,
        series: item.catalog_permissions?.series ?? true,
        adult: item.catalog_permissions?.adult ?? false,
    };
    showModal.value = true;
}

function closeModal() {
    if (saving.value) return;
    showModal.value = false;
    editingUser.value = null;
}

async function saveUser() {
    formError.value = '';
    saving.value = true;

    const payload = {
        name: form.name.trim(),
        email: form.email.trim(),
        is_admin: form.is_admin,
        subscription_status: form.subscription_status,
        catalog_permissions: {
            movies: !!form.catalog_permissions.movies,
            series: !!form.catalog_permissions.series,
            adult: !!form.catalog_permissions.adult,
        },
    };

    if (form.password.trim()) {
        payload.password = form.password;
    }

    try {
        if (editingUser.value) {
            await api.put(`/admin/users/${editingUser.value.id}`, payload);
            Toast.fire({ icon: 'success', title: 'Usuario actualizado correctamente' });
            if (editingUser.value.id === authStore.user?.id) {
                await authStore.refreshUser();
            }
        } else {
            await api.post('/admin/users', payload);
            Toast.fire({ icon: 'success', title: 'Usuario creado con perfil inicial' });
        }

        showModal.value = false;
        editingUser.value = null;
        await fetchUsers();
    } catch (error) {
        const errors = error.response?.data?.errors;
        if (errors) {
            const firstKey = Object.keys(errors)[0];
            formError.value = errors[firstKey]?.[0] || 'Error de validación.';
        } else {
            formError.value = error.response?.data?.message || 'No se pudo guardar el usuario.';
        }
    } finally {
        saving.value = false;
    }
}

async function confirmDeleteUser(item) {
    const result = await DarkSwal.fire({
        title: `¿Eliminar a ${item.name}?`,
        text: `Se eliminará la cuenta ${item.email} junto con sus perfiles e historial de reproducción.`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Sí, eliminar',
        cancelButtonText: 'Cancelar',
    });

    if (!result.isConfirmed) return;

    try {
        await api.delete(`/admin/users/${item.id}`);
        Toast.fire({ icon: 'info', title: 'Usuario eliminado' });
        await fetchUsers();
    } catch (error) {
        DarkSwal.fire('No permitido', error.response?.data?.message || 'No se pudo eliminar el usuario.', 'error');
    }
}

onMounted(async () => {
    await authStore.ensureAuthenticated();
    if (!authStore.user?.is_admin) {
        router.push('/browse');
        return;
    }
    await fetchUsers();
});
</script>
