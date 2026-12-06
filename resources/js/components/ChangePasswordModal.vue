<template>
    <Teleport to="body">
        <div
            v-if="show"
            class="modal fade show d-block"
            tabindex="-1"
            style="background-color: rgba(0, 0, 0, 0.85); backdrop-filter: blur(5px); z-index: 2050;"
            @click.self="handleClose"
        >
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content bg-videotv-card border border-secondary border-opacity-25 rounded-4 shadow-lg text-white">
                    <div class="modal-header border-secondary border-opacity-25">
                        <h5 class="modal-title fw-bold">
                            <i class="fa-solid fa-key text-videotv-red me-2"></i>
                            Cambiar contraseña
                        </h5>
                        <button type="button" class="btn-close btn-close-white" :disabled="saving" @click="handleClose"></button>
                    </div>

                    <form @submit.prevent="submitChange">
                        <div class="modal-body p-4">
                            <p class="small text-secondary mb-3">
                                Actualiza la contraseña de acceso para <strong class="text-white">{{ authStore.user?.email }}</strong>.
                                Se cerrarán otras sesiones activas por seguridad.
                            </p>

                            <div v-if="errorMessage" class="alert alert-danger py-2 px-3 small mb-3">
                                <i class="fa-solid fa-circle-exclamation me-1"></i>
                                {{ errorMessage }}
                            </div>

                            <!-- Contraseña actual -->
                            <div class="mb-3">
                                <label class="form-label small text-secondary">Contraseña actual</label>
                                <div class="input-group">
                                    <input
                                        v-model="form.current_password"
                                        :type="showCurrent ? 'text' : 'password'"
                                        class="form-control bg-dark text-white border-secondary border-opacity-50"
                                        placeholder="Ingresa tu contraseña actual"
                                        autocomplete="current-password"
                                        :disabled="saving"
                                        required
                                    />
                                    <button
                                        type="button"
                                        class="btn btn-dark border-secondary border-opacity-50 text-secondary"
                                        @click="showCurrent = !showCurrent"
                                    >
                                        <i class="fa-solid" :class="showCurrent ? 'fa-eye-slash' : 'fa-eye'"></i>
                                    </button>
                                </div>
                            </div>

                            <!-- Nueva contraseña -->
                            <div class="mb-3">
                                <label class="form-label small text-secondary">Nueva contraseña</label>
                                <div class="input-group">
                                    <input
                                        v-model="form.password"
                                        :type="showNew ? 'text' : 'password'"
                                        class="form-control bg-dark text-white border-secondary border-opacity-50"
                                        placeholder="Mínimo 8 caracteres"
                                        autocomplete="new-password"
                                        minlength="8"
                                        :disabled="saving"
                                        required
                                    />
                                    <button
                                        type="button"
                                        class="btn btn-dark border-secondary border-opacity-50 text-secondary"
                                        @click="showNew = !showNew"
                                    >
                                        <i class="fa-solid" :class="showNew ? 'fa-eye-slash' : 'fa-eye'"></i>
                                    </button>
                                </div>
                                <div v-if="form.password" class="mt-2">
                                    <div class="progress bg-black" style="height: 5px;">
                                        <div
                                            class="progress-bar"
                                            :class="passwordStrength.barClass"
                                            :style="{ width: passwordStrength.percent + '%' }"
                                        ></div>
                                    </div>
                                    <div class="small mt-1" :class="passwordStrength.textClass" style="font-size: 0.74rem;">
                                        Seguridad: {{ passwordStrength.label }}
                                    </div>
                                </div>
                            </div>

                            <!-- Confirmación -->
                            <div class="mb-1">
                                <label class="form-label small text-secondary">Confirmar nueva contraseña</label>
                                <div class="input-group">
                                    <input
                                        v-model="form.password_confirmation"
                                        :type="showConfirm ? 'text' : 'password'"
                                        class="form-control bg-dark text-white border-secondary border-opacity-50"
                                        placeholder="Repite tu nueva contraseña"
                                        autocomplete="new-password"
                                        minlength="8"
                                        :disabled="saving"
                                        required
                                    />
                                    <button
                                        type="button"
                                        class="btn btn-dark border-secondary border-opacity-50 text-secondary"
                                        @click="showConfirm = !showConfirm"
                                    >
                                        <i class="fa-solid" :class="showConfirm ? 'fa-eye-slash' : 'fa-eye'"></i>
                                    </button>
                                </div>
                                <div
                                    v-if="form.password_confirmation && form.password !== form.password_confirmation"
                                    class="small text-danger mt-1"
                                    style="font-size: 0.75rem;"
                                >
                                    Las contraseñas no coinciden.
                                </div>
                            </div>
                        </div>

                        <div class="modal-footer border-secondary border-opacity-25">
                            <button type="button" class="btn btn-secondary btn-sm px-3" :disabled="saving" @click="handleClose">
                                Cancelar
                            </button>
                            <button
                                type="submit"
                                class="btn btn-videotv-red btn-sm px-4 fw-semibold"
                                :disabled="saving || !canSubmit"
                            >
                                <i class="fa-solid me-1" :class="saving ? 'fa-circle-notch fa-spin' : 'fa-shield-halved'"></i>
                                {{ saving ? 'Actualizando...' : 'Guardar nueva clave' }}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </Teleport>
</template>

<script setup>
import { ref, reactive, computed, watch } from 'vue';
import { useAuthStore } from '@/stores/authStore';
import { Toast } from '@/utils/swal';

const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
});

const emit = defineEmits(['close']);

const authStore = useAuthStore();
const saving = ref(false);
const errorMessage = ref('');
const showCurrent = ref(false);
const showNew = ref(false);
const showConfirm = ref(false);

const form = reactive({
    current_password: '',
    password: '',
    password_confirmation: '',
});

const passwordStrength = computed(() => {
    const val = form.password || '';
    let score = 0;
    if (val.length >= 8) score += 1;
    if (val.length >= 12) score += 1;
    if (/[A-Z]/.test(val) && /[a-z]/.test(val)) score += 1;
    if (/\d/.test(val)) score += 1;
    if (/[^A-Za-z0-9]/.test(val)) score += 1;

    if (score <= 2) {
        return { label: 'Débil', percent: 33, barClass: 'bg-danger', textClass: 'text-danger' };
    }
    if (score <= 3) {
        return { label: 'Media', percent: 66, barClass: 'bg-warning', textClass: 'text-warning' };
    }
    return { label: 'Fuerte', percent: 100, barClass: 'bg-success', textClass: 'text-success' };
});

const canSubmit = computed(() => {
    return (
        form.current_password.length > 0 &&
        form.password.length >= 8 &&
        form.password === form.password_confirmation
    );
});

watch(
    () => props.show,
    (visible) => {
        if (visible) {
            resetForm();
        }
    }
);

function resetForm() {
    form.current_password = '';
    form.password = '';
    form.password_confirmation = '';
    errorMessage.value = '';
    showCurrent.value = false;
    showNew.value = false;
    showConfirm.value = false;
}

function handleClose() {
    if (saving.value) return;
    emit('close');
}

async function submitChange() {
    errorMessage.value = '';

    if (form.password !== form.password_confirmation) {
        errorMessage.value = 'La confirmación de la contraseña no coincide.';
        return;
    }

    saving.value = true;
    try {
        await authStore.changePassword({
            current_password: form.current_password,
            password: form.password,
            password_confirmation: form.password_confirmation,
        });

        Toast.fire({
            icon: 'success',
            title: 'Contraseña actualizada correctamente',
        });
        emit('close');
    } catch (error) {
        const errors = error.response?.data?.errors;
        if (errors) {
            const firstKey = Object.keys(errors)[0];
            errorMessage.value = errors[firstKey]?.[0] || 'Error de validación.';
        } else {
            errorMessage.value = error.response?.data?.message || 'No se pudo actualizar la contraseña.';
        }
    } finally {
        saving.value = false;
    }
}
</script>
