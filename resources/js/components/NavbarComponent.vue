<template>
    <nav class="videotv-navbar d-flex align-items-center justify-content-between" :class="{ scrolled: isScrolled }">
        <div class="d-flex align-items-center gap-4">
            <router-link to="/browse" class="videotv-logo d-flex align-items-center gap-2">
                <i class="fa-solid fa-play text-videotv-red"></i>
                <span>VIDEOTV</span>
            </router-link>

            <ul class="nav d-none d-md-flex align-items-center gap-1">
                <li class="nav-item">
                    <a
                        href="#"
                        class="nav-link px-3 py-1 text-white"
                        :class="{ 'fw-bold text-videotv-red': activeCategory === 'all' }"
                        @click.prevent="$emit('filter-category', 'all')"
                    >
                        Inicio
                    </a>
                </li>
                <li v-if="catalogStore.catalogPermissions.series" class="nav-item">
                    <a
                        href="#"
                        class="nav-link px-3 py-1 text-white"
                        :class="{ 'fw-bold text-videotv-red': activeCategory === 'Series' }"
                        @click.prevent="$emit('filter-category', 'Series')"
                    >
                        Series
                    </a>
                </li>
                <li v-if="catalogStore.catalogPermissions.movies" class="nav-item">
                    <a
                        href="#"
                        class="nav-link px-3 py-1 text-white"
                        :class="{ 'fw-bold text-videotv-red': activeCategory === 'Movie' }"
                        @click.prevent="$emit('filter-category', 'Movie')"
                    >
                        Películas
                    </a>
                </li>
                <li v-if="canShowAdultCatalog" class="nav-item">
                    <a
                        href="#"
                        class="nav-link px-3 py-1 text-white d-inline-flex align-items-center gap-1"
                        :class="{ 'fw-bold text-videotv-red': activeCategory === 'Adult' }"
                        @click.prevent="$emit('filter-category', 'Adult')"
                    >
                        <span>Adultos</span>
                        <span class="badge bg-danger" style="font-size: 0.62rem;">+18</span>
                    </a>
                </li>
                <li class="nav-item">
                    <a
                        href="#"
                        class="nav-link px-3 py-1 text-white"
                        :class="{ 'fw-bold text-videotv-red': activeCategory === 'my_list' }"
                        @click.prevent="$emit('filter-category', 'my_list')"
                    >
                        Mi Lista
                    </a>
                </li>
            </ul>
        </div>

        <div class="d-flex align-items-center gap-3">
            <!-- Buscador rápido -->
            <div class="position-relative d-none d-sm-block">
                <div class="input-group input-group-sm">
                    <span class="input-group-text bg-dark border-secondary border-opacity-50 text-secondary">
                        <i class="fa-solid fa-magnifying-glass"></i>
                    </span>
                    <input
                        type="text"
                        class="form-control bg-dark text-white border-secondary border-opacity-50"
                        placeholder="Títulos, géneros..."
                        :value="searchQuery"
                        @input="$emit('update:searchQuery', $event.target.value)"
                    />
                    <button
                        v-if="searchQuery"
                        class="btn btn-dark border-secondary border-opacity-50 text-secondary"
                        type="button"
                        @click="$emit('update:searchQuery', '')"
                    >
                        <i class="fa-solid fa-xmark"></i>
                    </button>
                </div>
            </div>

            <!-- Botón de carga directa a R2 solo visible para Administradores -->
            <router-link
                v-if="authStore.user?.is_admin"
                to="/admin/upload"
                class="btn btn-sm btn-videotv-red d-none d-md-inline-flex align-items-center gap-2 px-3"
                title="Subir películas o series a Cloudflare R2"
            >
                <i class="fa-solid fa-cloud-arrow-up"></i>
                <span>Subir video</span>
            </router-link>

            <!-- Badge Kids si el perfil activo es infantil -->
            <span
                v-if="authStore.activeProfile?.is_kids"
                class="badge rounded-pill px-3 py-2"
                style="background: linear-gradient(135deg, #0071eb, #00c6ff); font-weight: 800;"
            >
                <i class="fa-solid fa-child-reaching me-1"></i> KIDS
            </span>

            <!-- Selector de perfil activo -->
            <div class="dropdown">
                <button
                    class="btn btn-dark bg-transparent border-0 d-flex align-items-center gap-2 p-1 dropdown-toggle"
                    type="button"
                    data-bs-toggle="dropdown"
                    aria-expanded="false"
                >
                    <img
                        :src="authStore.activeProfile?.avatar_url || 'https://api.dicebear.com/7.x/bottts/svg?seed=VideoTV'"
                        alt="Avatar"
                        class="rounded-2 border border-secondary border-opacity-50"
                        style="width: 36px; height: 36px; object-fit: cover; background: #262626;"
                    />
                    <span class="d-none d-lg-inline small fw-semibold text-white">
                        {{ authStore.activeProfile?.name || 'Perfil' }}
                    </span>
                </button>
                <ul class="dropdown-menu dropdown-menu-end dropdown-menu-dark bg-videotv-card border-secondary border-opacity-25 shadow-lg mt-2">
                    <li class="px-3 py-2 border-bottom border-secondary border-opacity-25">
                        <div class="small text-secondary">Cuenta activa</div>
                        <div class="fw-semibold text-truncate" style="max-width: 190px;">
                            {{ authStore.user?.email }}
                        </div>
                    </li>
                    <li v-for="profile in authStore.profiles" :key="profile.id">
                        <a
                            class="dropdown-item d-flex align-items-center gap-2 py-2"
                            :class="{ active: profile.id === authStore.activeProfile?.id }"
                            href="#"
                            @click.prevent="handleSwitchProfile(profile)"
                        >
                            <img
                                :src="profile.avatar_url"
                                class="rounded-1"
                                style="width: 24px; height: 24px; object-fit: cover;"
                            />
                            <span class="small">{{ profile.name }}</span>
                            <span v-if="profile.is_kids" class="badge bg-info text-dark ms-auto" style="font-size: 0.62rem;">KIDS</span>
                            <i v-if="profile.has_pin" class="fa-solid fa-lock text-warning ms-auto small"></i>
                        </a>
                    </li>
                    <li><hr class="dropdown-divider border-secondary border-opacity-25" /></li>
                    <li v-if="authStore.user?.is_admin">
                        <router-link to="/admin/upload" class="dropdown-item py-2 small text-warning">
                            <i class="fa-solid fa-cloud-arrow-up me-2"></i>
                            Subir videos (Admin R2)
                        </router-link>
                    </li>
                    <li v-if="authStore.user?.is_admin">
                        <router-link to="/admin/users" class="dropdown-item py-2 small text-info">
                            <i class="fa-solid fa-user-shield me-2"></i>
                            Gestionar usuarios (Admin)
                        </router-link>
                    </li>
                    <li>
                        <a class="dropdown-item py-2 small" href="#" @click.prevent="showPasswordModal = true">
                            <i class="fa-solid fa-key me-2 text-secondary"></i>
                            Cambiar contraseña
                        </a>
                    </li>
                    <li>
                        <router-link to="/profiles" class="dropdown-item py-2 small">
                            <i class="fa-solid fa-users-gear me-2 text-secondary"></i>
                            ¿Quién está viendo ahora?
                        </router-link>
                    </li>
                    <li>
                        <a class="dropdown-item py-2 small text-danger" href="#" @click.prevent="handleLogout">
                            <i class="fa-solid fa-right-from-bracket me-2"></i>
                            Cerrar sesión en VideoTV
                        </a>
                    </li>
                </ul>
            </div>
        </div>
    </nav>

    <ChangePasswordModal :show="showPasswordModal" @close="showPasswordModal = false" />
</template>

<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue';
import { useRouter } from 'vue-router';
import { useAuthStore } from '@/stores/authStore';
import { useCatalogStore } from '@/stores/catalogStore';
import { DarkSwal, Toast } from '@/utils/swal';
import ChangePasswordModal from '@/components/ChangePasswordModal.vue';

defineProps({
    activeCategory: {
        type: String,
        default: 'all',
    },
    searchQuery: {
        type: String,
        default: '',
    },
});

defineEmits(['filter-category', 'update:searchQuery']);

const router = useRouter();
const authStore = useAuthStore();
const catalogStore = useCatalogStore();
const isScrolled = ref(false);
const showPasswordModal = ref(false);

const canShowAdultCatalog = computed(() => {
    return !!catalogStore.catalogPermissions.adult && !authStore.activeProfile?.is_kids;
});

function onWindowScroll() {
    isScrolled.value = window.scrollY > 35;
}

async function handleSwitchProfile(profile) {
    if (profile.id === authStore.activeProfile?.id) return;

    if (profile.has_pin) {
        const { value: enteredPin } = await DarkSwal.fire({
            title: `Perfil protegido: ${profile.name}`,
            text: 'Introduce el PIN de 4 dígitos de este perfil',
            input: 'password',
            inputAttributes: {
                maxlength: 4,
                autocapitalize: 'off',
                autocorrect: 'off',
            },
            showCancelButton: true,
            confirmButtonText: 'Acceder',
            cancelButtonText: 'Cancelar',
        });

        if (!enteredPin) return;

        try {
            await authStore.verifyPin(profile.id, enteredPin);
        } catch {
            DarkSwal.fire('PIN Incorrecto', 'El código ingresado no es válido.', 'error');
            return;
        }
    }

    authStore.selectProfile(profile);
    await catalogStore.fetchHomeCatalog();
    Toast.fire({
        icon: 'success',
        title: `Viendo ahora como ${profile.name}`,
    });
}

async function handleLogout() {
    await authStore.logout();
    router.push('/login');
}

onMounted(() => {
    window.addEventListener('scroll', onWindowScroll);
});

onUnmounted(() => {
    window.removeEventListener('scroll', onWindowScroll);
});
</script>
