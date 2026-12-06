import { createRouter, createWebHistory } from 'vue-router';
import LoginView from '@/views/LoginView.vue';
import ProfilesView from '@/views/ProfilesView.vue';
import HomeView from '@/views/HomeView.vue';
import PlayerView from '@/views/PlayerView.vue';
import AdminUploadView from '@/views/AdminUploadView.vue';
import AdminUsersView from '@/views/AdminUsersView.vue';

const routes = [
    {
        path: '/',
        redirect: '/profiles',
    },
    {
        path: '/login',
        name: 'login',
        component: LoginView,
    },
    {
        path: '/profiles',
        name: 'profiles',
        component: ProfilesView,
    },
    {
        path: '/browse',
        name: 'browse',
        component: HomeView,
    },
    {
        path: '/watch/:itemId',
        name: 'watch',
        component: PlayerView,
        props: true,
    },
    {
        path: '/admin/upload',
        name: 'admin-upload',
        component: AdminUploadView,
        meta: { requiresAdmin: true },
    },
    {
        path: '/admin/users',
        name: 'admin-users',
        component: AdminUsersView,
        meta: { requiresAdmin: true },
    },
];

const router = createRouter({
    history: createWebHistory(),
    routes,
    scrollBehavior() {
        return { top: 0 };
    },
});

router.beforeEach((to) => {
    const hasToken = !!localStorage.getItem('videotv_token');

    if (to.name !== 'login' && !hasToken && !import.meta.env.DEV) {
        return { name: 'login' };
    }

    if (to.name === 'login' && hasToken) {
        return { name: 'profiles' };
    }

    if (to.meta?.requiresAdmin) {
        try {
            const user = JSON.parse(localStorage.getItem('videotv_user') || 'null');
            if (!user?.is_admin) {
                return { name: 'browse' };
            }
        } catch {
            return { name: 'browse' };
        }
    }

    return true;
});

export default router;
