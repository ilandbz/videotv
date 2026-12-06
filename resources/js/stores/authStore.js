import { defineStore } from 'pinia';
import { ref, computed } from 'vue';
import api from '@/services/api';

export const useAuthStore = defineStore('auth', () => {
    const token = ref(localStorage.getItem('videotv_token') || null);
    const user = ref(JSON.parse(localStorage.getItem('videotv_user') || 'null'));
    const profiles = ref([]);
    const activeProfile = ref(JSON.parse(localStorage.getItem('videotv_active_profile') || 'null'));
    const loading = ref(false);

    const isAuthenticated = computed(() => !!token.value);
    const canCreateProfile = computed(() => profiles.value.length < 5);
    const catalogPermissions = computed(() => ({
        movies: user.value?.catalog_permissions?.movies ?? true,
        series: user.value?.catalog_permissions?.series ?? true,
        adult: user.value?.catalog_permissions?.adult ?? false,
    }));
    const canViewAdult = computed(() => catalogPermissions.value.adult && !activeProfile.value?.is_kids);

    async function login(email, password) {
        loading.value = true;
        try {
            const { data } = await api.post('/auth/login', { email, password });
            token.value = data.token;
            user.value = data.user;
            profiles.value = data.profiles || [];

            localStorage.setItem('videotv_token', data.token);
            localStorage.setItem('videotv_user', JSON.stringify(data.user));
            return data;
        } finally {
            loading.value = false;
        }
    }

    async function refreshUser() {
        const { data } = await api.get('/auth/user');
        if (data.user) {
            user.value = data.user;
            localStorage.setItem('videotv_user', JSON.stringify(data.user));
        }
        if (Array.isArray(data.profiles)) {
            profiles.value = data.profiles;
            if (activeProfile.value) {
                const updated = profiles.value.find((p) => p.id === activeProfile.value.id);
                if (updated) {
                    selectProfile(updated);
                }
            }
        }
        return data;
    }

    async function changePassword(payload) {
        const { data } = await api.put('/auth/password', payload);
        return data;
    }

    async function ensureAuthenticated() {
        if (!token.value) {
            // Auto-login demo permitido únicamente en entorno de desarrollo local
            if (import.meta.env.DEV) {
                try {
                    await login('admin@videotv.app', 'admin123456');
                } catch {
                    // Si falla, el router redirigirá a /login
                }
            }
            return;
        }

        if (profiles.value.length === 0 || !user.value?.catalog_permissions) {
            try {
                await refreshUser();
            } catch (error) {
                if (error.response?.status === 401) {
                    clearSession();
                    if (import.meta.env.DEV) {
                        await login('admin@videotv.app', 'admin123456');
                    }
                }
            }
        }
    }

    async function fetchProfiles() {
        loading.value = true;
        try {
            const { data } = await api.get('/profiles');
            profiles.value = data.data || [];

            // Sincronizar activeProfile si fue editado
            if (activeProfile.value) {
                const updated = profiles.value.find((p) => p.id === activeProfile.value.id);
                if (updated) {
                    selectProfile(updated);
                }
            }
            return profiles.value;
        } finally {
            loading.value = false;
        }
    }

    async function createProfile(payload) {
        const { data } = await api.post('/profiles', payload);
        profiles.value.push(data.data);
        return data.data;
    }

    async function updateProfile(id, payload) {
        const { data } = await api.put(`/profiles/${id}`, payload);
        const idx = profiles.value.findIndex((p) => p.id === id);
        if (idx !== -1) {
            profiles.value[idx] = data.data;
        }
        if (activeProfile.value?.id === id) {
            selectProfile(data.data);
        }
        return data.data;
    }

    async function deleteProfile(id) {
        await api.delete(`/profiles/${id}`);
        profiles.value = profiles.value.filter((p) => p.id !== id);
        if (activeProfile.value?.id === id) {
            activeProfile.value = null;
            localStorage.removeItem('videotv_active_profile');
        }
    }

    async function verifyPin(id, pin) {
        const { data } = await api.post(`/profiles/${id}/verify-pin`, { pin });
        return data;
    }

    function selectProfile(profile) {
        activeProfile.value = profile;
        if (profile) {
            localStorage.setItem('videotv_active_profile', JSON.stringify(profile));
        } else {
            localStorage.removeItem('videotv_active_profile');
        }
    }

    function clearSession() {
        token.value = null;
        user.value = null;
        profiles.value = [];
        activeProfile.value = null;
        localStorage.removeItem('videotv_token');
        localStorage.removeItem('videotv_user');
        localStorage.removeItem('videotv_active_profile');
    }

    async function logout() {
        try {
            await api.post('/auth/logout');
        } catch {
            // ignorar error de red al cerrar sesión
        } finally {
            clearSession();
        }
    }

    return {
        token,
        user,
        profiles,
        activeProfile,
        loading,
        isAuthenticated,
        canCreateProfile,
        catalogPermissions,
        canViewAdult,
        login,
        refreshUser,
        changePassword,
        ensureAuthenticated,
        fetchProfiles,
        createProfile,
        updateProfile,
        deleteProfile,
        verifyPin,
        selectProfile,
        logout,
    };
});
