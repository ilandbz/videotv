<template>
    <div class="profiles-screen position-relative">
        <!-- Logo superior izquierdo -->
        <div class="position-absolute top-0 start-0 p-4 px-md-5 w-100 d-flex justify-content-between align-items-center">
            <router-link to="/browse" class="videotv-logo d-inline-flex align-items-center gap-2">
                <i class="fa-solid fa-play text-videotv-red"></i>
                <span>VIDEOTV</span>
            </router-link>

            <div v-if="authStore.user" class="small text-secondary d-flex align-items-center flex-wrap gap-2">
                <span class="me-1"><i class="fa-regular fa-user me-1"></i>{{ authStore.user.email }}</span>
                <router-link
                    v-if="authStore.user.is_admin"
                    to="/admin/users"
                    class="btn btn-sm btn-outline-info border-opacity-50"
                >
                    <i class="fa-solid fa-user-shield me-1"></i>Usuarios
                </router-link>
                <button
                    type="button"
                    class="btn btn-sm btn-outline-secondary text-light border-secondary border-opacity-50"
                    @click="showPasswordModal = true"
                >
                    <i class="fa-solid fa-key me-1"></i>Cambiar clave
                </button>
                <button
                    type="button"
                    class="btn btn-sm btn-outline-secondary text-light border-secondary border-opacity-50"
                    @click="handleLogout"
                >
                    <i class="fa-solid fa-right-from-bracket me-1"></i>Salir
                </button>
            </div>
        </div>

        <!-- Título Central -->
        <div class="text-center mb-5 mt-5">
            <h1 class="fw-bold display-5 mb-2 text-white">
                {{ isManageMode ? 'Administrar perfiles' : '¿Quién está viendo ahora?' }}
            </h1>
            <p class="text-secondary mb-0">
                {{
                    isManageMode
                        ? 'Selecciona un perfil para modificar su avatar, control parental PIN o preferencias de audio.'
                        : 'Elige tu perfil para cargar tu lista personalizada y continuar donde lo dejaste.'
                }}
            </p>
        </div>

        <!-- Grid de Perfiles (máximo 5 estilo Netflix) -->
        <div class="d-flex flex-wrap justify-content-center align-items-start gap-4 mb-5">
            <div
                v-for="profile in authStore.profiles"
                :key="profile.id"
                class="profile-card"
                @click="handleProfileClick(profile)"
            >
                <div class="profile-avatar-wrapper">
                    <img
                        :src="profile.avatar_url || defaultAvatar(profile.name)"
                        :alt="profile.name"
                        class="profile-avatar-img"
                    />

                    <!-- Badge Kids -->
                    <span v-if="profile.is_kids" class="profile-kids-badge">
                        KIDS
                    </span>

                    <!-- Indicador de PIN -->
                    <span v-if="profile.has_pin" class="profile-pin-badge" title="Protegido con PIN">
                        <i class="fa-solid fa-lock"></i>
                    </span>

                    <!-- Overlay de edición cuando estamos en modo Administrar -->
                    <div v-if="isManageMode" class="profile-edit-overlay">
                        <i class="fa-solid fa-pen"></i>
                    </div>
                </div>

                <div class="fw-semibold text-white fs-5 text-truncate">
                    {{ profile.name }}
                </div>
                <div class="small text-secondary" style="font-size: 0.75rem;">
                    Audio: {{ (profile.preferences?.audio_language || 'es').toUpperCase() }}
                    <span v-if="profile.has_pin"> · PIN activo</span>
                </div>
            </div>

            <!-- Tarjeta Agregar Nuevo Perfil (Hasta 5 perfiles por cuenta) -->
            <div
                v-if="authStore.canCreateProfile"
                class="profile-card"
                @click="openCreateModal"
            >
                <div
                    class="profile-avatar-wrapper d-flex align-items-center justify-content-center border border-secondary border-opacity-50"
                    style="background-color: rgba(255, 255, 255, 0.04);"
                >
                    <i class="fa-solid fa-circle-plus display-4 text-secondary"></i>
                </div>
                <div class="fw-semibold text-secondary fs-5">
                    Agregar perfil
                </div>
                <div class="small text-secondary" style="font-size: 0.75rem;">
                    {{ authStore.profiles.length }}/5 perfiles
                </div>
            </div>
        </div>

        <!-- Botón Administrar Perfiles / Listo -->
        <div>
            <button
                type="button"
                class="btn px-4 py-2 fw-semibold tracking-wide"
                :class="isManageMode ? 'btn-videotv-red' : 'btn-outline-secondary text-light'"
                style="letter-spacing: 1px;"
                @click="isManageMode = !isManageMode"
            >
                <i
                    class="fa-solid me-2"
                    :class="isManageMode ? 'fa-check' : 'fa-sliders'"
                ></i>
                {{ isManageMode ? 'LISTO' : 'ADMINISTRAR PERFILES' }}
            </button>
        </div>

        <!-- Modal de Creación / Edición de Perfil -->
        <div
            v-if="showModal"
            class="modal fade show d-block"
            tabindex="-1"
            style="background-color: rgba(0, 0, 0, 0.85); backdrop-filter: blur(5px);"
            @click.self="closeModal"
        >
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content bg-videotv-card border border-secondary border-opacity-25 rounded-4 shadow-lg">
                    <div class="modal-header border-secondary border-opacity-25">
                        <h5 class="modal-title fw-bold text-white">
                            <i
                                class="fa-solid me-2 text-videotv-red"
                                :class="editingProfile ? 'fa-user-pen' : 'fa-user-plus'"
                            ></i>
                            {{ editingProfile ? 'Editar perfil' : 'Crear nuevo perfil' }}
                        </h5>
                        <button type="button" class="btn-close btn-close-white" @click="closeModal"></button>
                    </div>

                    <form @submit.prevent="saveProfile">
                        <div class="modal-body p-4">
                            <!-- Vista previa y selector de Avatar -->
                            <div class="d-flex align-items-center gap-3 mb-4">
                                <img
                                    :src="form.avatar_url || defaultAvatar(form.name || 'Nuevo')"
                                    alt="Preview"
                                    class="rounded-3 border border-secondary"
                                    style="width: 84px; height: 84px; object-fit: cover; background: #262626;"
                                />
                                <div class="flex-grow-1">
                                    <label class="form-label small text-secondary mb-1">Elige un Avatar</label>
                                    <div class="d-flex flex-wrap gap-2">
                                        <button
                                            v-for="preset in avatarPresets"
                                            :key="preset.label"
                                            type="button"
                                            class="btn btn-sm p-1 rounded-2 border"
                                            :class="form.avatar_url === preset.url ? 'border-danger bg-danger bg-opacity-25' : 'border-secondary bg-dark'"
                                            @click="form.avatar_url = preset.url"
                                        >
                                            <img :src="preset.url" style="width: 34px; height: 34px; border-radius: 4px;" />
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <!-- Nombre del perfil -->
                            <div class="mb-3">
                                <label class="form-label small text-secondary">Nombre del perfil</label>
                                <input
                                    v-model="form.name"
                                    type="text"
                                    class="form-control bg-dark text-white border-secondary border-opacity-50"
                                    placeholder="Ej: Principal, Sala, Kids..."
                                    maxlength="50"
                                    required
                                />
                            </div>

                            <!-- Perfil Infantil (Kids) y PIN de 4 dígitos -->
                            <div class="row g-3 mb-3">
                                <div class="col-sm-6">
                                    <div class="p-3 rounded-3 bg-dark border border-secondary border-opacity-25 h-100 d-flex flex-column justify-content-center">
                                        <div class="form-check form-switch">
                                            <input
                                                id="isKidsSwitch"
                                                v-model="form.is_kids"
                                                class="form-check-input"
                                                type="checkbox"
                                            />
                                            <label class="form-check-label fw-semibold text-white" for="isKidsSwitch">
                                                Perfil Infantil (Kids)
                                            </label>
                                        </div>
                                        <small class="text-secondary mt-1" style="font-size: 0.75rem;">
                                            Filtra solo contenido familiar (G, PG, TV-Y).
                                        </small>
                                    </div>
                                </div>

                                <div class="col-sm-6">
                                    <div class="p-3 rounded-3 bg-dark border border-secondary border-opacity-25 h-100">
                                        <label class="form-label small text-secondary mb-1">
                                            <i class="fa-solid fa-lock text-warning me-1"></i>
                                            PIN opcional (4 dígitos)
                                        </label>
                                        <input
                                            v-model="form.pin"
                                            type="text"
                                            inputmode="numeric"
                                            pattern="\d{4}"
                                            maxlength="4"
                                            class="form-control form-control-sm bg-black text-white border-secondary"
                                            :placeholder="editingProfile && editingProfile.has_pin ? 'Nuevo PIN (vacío = mantener)' : 'Sin PIN (Ej: 1234)'"
                                        />
                                        <div v-if="editingProfile && editingProfile.has_pin" class="form-check mt-1">
                                            <input
                                                id="clearPinCheck"
                                                v-model="form.clear_pin"
                                                type="checkbox"
                                                class="form-check-input"
                                            />
                                            <label class="form-check-label small text-warning" for="clearPinCheck" style="font-size: 0.74rem;">
                                                Eliminar PIN actual
                                            </label>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Preferencias JSONB (Audio, Subtítulos, Autoplay) -->
                            <div class="p-3 rounded-3 bg-dark border border-secondary border-opacity-25">
                                <div class="small fw-bold text-secondary text-uppercase mb-2" style="font-size: 0.72rem; letter-spacing: 0.6px;">
                                    Preferencias de Reproducción (JSONB)
                                </div>
                                <div class="row g-2">
                                    <div class="col-6">
                                        <label class="form-label small text-secondary mb-1">Idioma de Audio</label>
                                        <select
                                            v-model="form.preferences.audio_language"
                                            class="form-select form-select-sm bg-black text-white border-secondary"
                                        >
                                            <option value="es">Español Latino</option>
                                            <option value="en">English (Original)</option>
                                            <option value="ja">Japonés / Multi</option>
                                        </select>
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label small text-secondary mb-1">Subtítulos</label>
                                        <select
                                            v-model="form.preferences.subtitle_language"
                                            class="form-select form-select-sm bg-black text-white border-secondary"
                                        >
                                            <option value="es">Español</option>
                                            <option value="en">English [CC]</option>
                                            <option value="none">Desactivados</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="form-check form-switch mt-2">
                                    <input
                                        id="autoplayCheck"
                                        v-model="form.preferences.autoplay_next_episode"
                                        class="form-check-input"
                                        type="checkbox"
                                    />
                                    <label class="form-check-label small text-light" for="autoplayCheck">
                                        Reproducir automáticamente el siguiente episodio
                                    </label>
                                </div>
                            </div>
                        </div>

                        <div class="modal-footer border-secondary border-opacity-25 d-flex justify-content-between">
                            <div>
                                <button
                                    v-if="editingProfile && authStore.profiles.length > 1"
                                    type="button"
                                    class="btn btn-outline-danger btn-sm"
                                    @click="confirmDeleteProfile"
                                >
                                    <i class="fa-solid fa-trash-can me-1"></i>Eliminar perfil
                                </button>
                            </div>
                            <div class="d-flex gap-2">
                                <button type="button" class="btn btn-secondary btn-sm px-3" @click="closeModal">
                                    Cancelar
                                </button>
                                <button type="submit" class="btn btn-videotv-red btn-sm px-4" :disabled="saving">
                                    <i class="fa-solid fa-floppy-disk me-1"></i>
                                    {{ saving ? 'Guardando...' : 'Guardar perfil' }}
                                </button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        <ChangePasswordModal :show="showPasswordModal" @close="showPasswordModal = false" />
    </div>
</template>

<script setup>
import { ref, reactive, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { useAuthStore } from '@/stores/authStore';
import { DarkSwal, Toast } from '@/utils/swal';
import ChangePasswordModal from '@/components/ChangePasswordModal.vue';

const router = useRouter();
const authStore = useAuthStore();

const isManageMode = ref(false);
const showModal = ref(false);
const showPasswordModal = ref(false);
const saving = ref(false);
const editingProfile = ref(null);

const avatarPresets = [
    { label: 'Red Bot', url: 'https://api.dicebear.com/7.x/bottts/svg?seed=Principal&backgroundColor=e50914' },
    { label: 'Kids Blue', url: 'https://api.dicebear.com/7.x/bottts/svg?seed=Kids&backgroundColor=0071eb' },
    { label: 'Cyber Gold', url: 'https://api.dicebear.com/7.x/bottts/svg?seed=Cyber&backgroundColor=f59e0b' },
    { label: 'Neon Green', url: 'https://api.dicebear.com/7.x/bottts/svg?seed=Neon&backgroundColor=10b981' },
    { label: 'Purple Violet', url: 'https://api.dicebear.com/7.x/bottts/svg?seed=Violet&backgroundColor=8b5cf6' },
];

const form = reactive({
    name: '',
    avatar_url: avatarPresets[0].url,
    is_kids: false,
    pin: '',
    clear_pin: false,
    preferences: {
        audio_language: 'es',
        subtitle_language: 'es',
        autoplay_next_episode: true,
        max_streaming_quality: '1080p',
    },
});

function defaultAvatar(name) {
    return `https://api.dicebear.com/7.x/bottts/svg?seed=${encodeURIComponent(name || 'VideoTV')}`;
}

async function handleProfileClick(profile) {
    if (isManageMode.value) {
        openEditModal(profile);
        return;
    }

    // Si tiene PIN configurado, solicitarlo con SweetAlert2
    if (profile.has_pin) {
        const { value: enteredPin } = await DarkSwal.fire({
            title: `Perfil protegido: ${profile.name}`,
            text: 'Ingresa el PIN de 4 dígitos para acceder',
            input: 'password',
            inputPlaceholder: '••••',
            inputAttributes: {
                maxlength: 4,
                autocapitalize: 'off',
                autocorrect: 'off',
            },
            showCancelButton: true,
            confirmButtonText: 'Entrar',
            cancelButtonText: 'Cancelar',
        });

        if (!enteredPin) return;

        try {
            await authStore.verifyPin(profile.id, enteredPin);
        } catch {
            DarkSwal.fire('PIN Incorrecto', 'El PIN ingresado no coincide con este perfil.', 'error');
            return;
        }
    }

    authStore.selectProfile(profile);
    Toast.fire({
        icon: 'success',
        title: `¡Hola, ${profile.name}!`,
    });
    router.push('/browse');
}

function openCreateModal() {
    editingProfile.value = null;
    form.name = '';
    form.avatar_url = avatarPresets[authStore.profiles.length % avatarPresets.length].url;
    form.is_kids = false;
    form.pin = '';
    form.clear_pin = false;
    form.preferences = {
        audio_language: 'es',
        subtitle_language: 'es',
        autoplay_next_episode: true,
        max_streaming_quality: '1080p',
    };
    showModal.value = true;
}

function openEditModal(profile) {
    editingProfile.value = profile;
    form.name = profile.name;
    form.avatar_url = profile.avatar_url || defaultAvatar(profile.name);
    form.is_kids = !!profile.is_kids;
    form.pin = '';
    form.clear_pin = false;
    form.preferences = {
        audio_language: profile.preferences?.audio_language || 'es',
        subtitle_language: profile.preferences?.subtitle_language || 'es',
        autoplay_next_episode: profile.preferences?.autoplay_next_episode ?? true,
        max_streaming_quality: profile.preferences?.max_streaming_quality || '1080p',
    };
    showModal.value = true;
}

function closeModal() {
    showModal.value = false;
    editingProfile.value = null;
}

async function saveProfile() {
    if (form.pin && !/^\d{4}$/.test(form.pin)) {
        DarkSwal.fire('PIN inválido', 'El PIN debe contener exactamente 4 dígitos numéricos.', 'warning');
        return;
    }

    saving.value = true;
    try {
        const payload = {
            name: form.name.trim(),
            avatar_url: form.avatar_url,
            is_kids: form.is_kids,
            pin: form.pin || null,
            clear_pin: form.clear_pin,
            preferences: { ...form.preferences },
        };

        if (editingProfile.value) {
            await authStore.updateProfile(editingProfile.value.id, payload);
            Toast.fire({ icon: 'success', title: 'Perfil actualizado' });
        } else {
            await authStore.createProfile(payload);
            Toast.fire({ icon: 'success', title: 'Perfil creado con éxito' });
        }
        closeModal();
    } catch (error) {
        const msg = error.response?.data?.message || 'Error al guardar el perfil.';
        DarkSwal.fire('Error', msg, 'error');
    } finally {
        saving.value = false;
    }
}

async function confirmDeleteProfile() {
    if (!editingProfile.value) return;

    const result = await DarkSwal.fire({
        title: `¿Eliminar el perfil "${editingProfile.value.name}"?`,
        text: 'Se perderá el historial de reproducción y Mi Lista asociados a este perfil.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Sí, eliminar',
        cancelButtonText: 'Cancelar',
    });

    if (!result.isConfirmed) return;

    try {
        await authStore.deleteProfile(editingProfile.value.id);
        Toast.fire({ icon: 'info', title: 'Perfil eliminado' });
        closeModal();
    } catch (error) {
        DarkSwal.fire('No permitido', error.response?.data?.message || 'No se pudo eliminar el perfil.', 'error');
    }
}

async function handleLogout() {
    await authStore.logout();
    router.push('/login');
}

onMounted(async () => {
    await authStore.ensureAuthenticated();
    await authStore.fetchProfiles();
});
</script>
