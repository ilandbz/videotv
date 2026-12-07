import { defineStore } from 'pinia';
import { ref, computed } from 'vue';
import api from '@/services/api';
import { useAuthStore } from './authStore';

export const useCatalogStore = defineStore('catalog', () => {
    const featured = ref([]);
    const continueWatching = ref([]);
    const myList = ref([]);
    const movies = ref([]);
    const series = ref([]);
    const adult = ref([]);
    const genres = ref([]);
    const catalogPermissions = ref({
        movies: true,
        series: true,
        adult: false,
    });
    const myListIds = ref([]);
    const loading = ref(false);
    const activeHeroIndex = ref(0);

    const heroItem = computed(() => {
        if (!featured.value.length) return null;
        return featured.value[activeHeroIndex.value % featured.value.length];
    });

    async function fetchHomeCatalog() {
        loading.value = true;
        try {
            const { data } = await api.get('/stream/home');
            const payload = data.data || {};

            featured.value = payload.featured || [];
            continueWatching.value = payload.continue_watching || [];
            myList.value = payload.my_list || [];
            movies.value = payload.movies || [];
            series.value = payload.series || [];
            adult.value = payload.adult || [];
            genres.value = payload.genres || [];
            catalogPermissions.value = data.catalog_permissions || {
                movies: true,
                series: true,
                adult: false,
            };
            myListIds.value = data.my_list_ids || myList.value.map((i) => i.jellyfin_item_id);

            return payload;
        } finally {
            loading.value = false;
        }
    }

    function isInMyList(jellyfinItemId) {
        return myListIds.value.includes(jellyfinItemId);
    }

    async function toggleMyList(item) {
        const authStore = useAuthStore();
        if (!authStore.activeProfile) return false;

        const { data } = await api.post('/my-list/toggle', {
            profile_id: authStore.activeProfile.id,
            jellyfin_item_id: item.jellyfin_item_id,
        });

        if (data.in_my_list) {
            if (!myListIds.value.includes(item.jellyfin_item_id)) {
                myListIds.value.push(item.jellyfin_item_id);
            }
            if (!myList.value.some((m) => m.jellyfin_item_id === item.jellyfin_item_id)) {
                myList.value.unshift(item);
            }
        } else {
            myListIds.value = myListIds.value.filter((id) => id !== item.jellyfin_item_id);
            myList.value = myList.value.filter((m) => m.jellyfin_item_id !== item.jellyfin_item_id);
        }

        return data;
    }

    async function fetchStreamDetails(itemId, params = {}) {
        const { data } = await api.get(`/stream/${itemId}`, { params });
        return data.data;
    }

    async function fetchSeriesEpisodes(itemId) {
        const { data } = await api.get(`/stream/${itemId}/episodes`);
        return data.data?.episodes || [];
    }

    async function reportProgress({
        jellyfinItemId,
        positionSeconds,
        percentage,
        completed = false,
        isPaused = false,
        playSessionId = null,
    }) {
        const authStore = useAuthStore();
        if (!authStore.activeProfile) return null;

        const positionTicks = Math.floor(positionSeconds * 10000000);

        const { data } = await api.post('/progress', {
            profile_id: authStore.activeProfile.id,
            jellyfin_item_id: jellyfinItemId,
            position_seconds: Math.floor(positionSeconds),
            position_ticks: positionTicks,
            percentage: Number(percentage.toFixed(2)),
            completed,
            is_paused: isPaused,
            play_session_id: playSessionId,
        });

        return data.data;
    }

    function nextHeroSlide() {
        if (featured.value.length > 1) {
            activeHeroIndex.value = (activeHeroIndex.value + 1) % featured.value.length;
        }
    }

    return {
        featured,
        continueWatching,
        myList,
        movies,
        series,
        adult,
        genres,
        catalogPermissions,
        myListIds,
        loading,
        activeHeroIndex,
        heroItem,
        fetchHomeCatalog,
        isInMyList,
        toggleMyList,
        fetchStreamDetails,
        fetchSeriesEpisodes,
        reportProgress,
        nextHeroSlide,
    };
});
