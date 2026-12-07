<template>
    <div class="min-vh-100 bg-videotv">
        <!-- Barra de Navegación Superior -->
        <NavbarComponent
            v-model:search-query="searchQuery"
            :active-category="activeCategory"
            @filter-category="activeCategory = $event"
        />

        <!-- Estado de Carga -->
        <div
            v-if="catalogStore.loading && !catalogStore.heroItem"
            class="min-vh-100 d-flex flex-column justify-content-center align-items-center"
        >
            <div class="spinner-border text-videotv-red mb-3" style="width: 3rem; height: 3rem;" role="status"></div>
            <div class="text-secondary">Sincronizando catálogo multimedia de VideoTV...</div>
        </div>

        <template v-else>
            <!-- Hero Banner Superior Destacado -->
            <section
                v-if="heroItem"
                class="hero-banner"
                :style="{ backgroundImage: `url('${heroBackdropUrl}')` }"
            >
                <div class="hero-vignette"></div>

                <div class="hero-content">
                    <div class="d-flex align-items-center gap-2 mb-2">
                        <span class="badge bg-danger fw-bold px-2 py-1" style="letter-spacing: 1px;">
                            <i class="fa-solid fa-film me-1"></i>
                            {{ heroItem.type === 'Series' ? 'SERIE DESTACADA' : 'PELÍCULA DESTACADA' }}
                        </span>
                        <span v-if="heroItem.year" class="badge bg-dark border border-secondary">
                            {{ heroItem.year }}
                        </span>
                        <span v-if="heroItem.rating" class="badge bg-dark border border-secondary text-warning">
                            {{ heroItem.rating }}
                        </span>
                        <span v-if="heroItem.metadata?.CommunityRating" class="badge bg-success">
                            <i class="fa-solid fa-star me-1"></i>{{ heroItem.metadata.CommunityRating }}
                        </span>
                    </div>

                    <h1 class="hero-title mb-3 text-white">
                        {{ heroItem.title }}
                    </h1>

                    <p class="hero-overview mb-4">
                        {{ heroItem.overview }}
                    </p>

                    <div class="d-flex flex-wrap align-items-center gap-3">
                        <button
                            type="button"
                            class="btn btn-videotv-red btn-lg px-4 py-2 d-flex align-items-center gap-2 shadow"
                            @click="playMedia(heroItem)"
                        >
                            <i class="fa-solid fa-play"></i>
                            <span>Reproducir</span>
                        </button>

                        <button
                            type="button"
                            class="btn btn-videotv-glass btn-lg px-4 py-2 d-flex align-items-center gap-2"
                            @click="openMediaDetails(heroItem)"
                        >
                            <i class="fa-solid fa-circle-info"></i>
                            <span>Más información</span>
                        </button>

                        <button
                            type="button"
                            class="btn btn-videotv-glass btn-lg px-3 py-2 d-flex align-items-center gap-2"
                            :title="catalogStore.isInMyList(heroItem.jellyfin_item_id) ? 'Quitar de Mi Lista' : 'Añadir a Mi Lista'"
                            @click="handleToggleMyList(heroItem)"
                        >
                            <i
                                class="fa-solid"
                                :class="catalogStore.isInMyList(heroItem.jellyfin_item_id) ? 'fa-check text-success' : 'fa-plus'"
                            ></i>
                            <span class="d-none d-sm-inline">Mi Lista</span>
                        </button>
                    </div>

                    <!-- Indicadores de carrusel Hero -->
                    <div v-if="catalogStore.featured.length > 1" class="d-flex align-items-center gap-2 mt-4">
                        <button
                            v-for="(item, idx) in catalogStore.featured"
                            :key="item.jellyfin_item_id"
                            type="button"
                            class="border-0 rounded-pill transition"
                            :style="{
                                width: catalogStore.activeHeroIndex === idx ? '32px' : '12px',
                                height: '5px',
                                backgroundColor: catalogStore.activeHeroIndex === idx ? '#e50914' : 'rgba(255,255,255,0.35)',
                                transition: 'all 0.25s ease',
                            }"
                            @click="catalogStore.activeHeroIndex = idx"
                        ></button>
                    </div>
                </div>
            </section>

            <!-- Sección de Carruseles Horizontales por Categoría -->
            <main class="catalog-section">
                <!-- Resultados de búsqueda si hay texto en el buscador -->
                <div v-if="searchQuery.trim()" class="pt-5">
                    <MediaCarouselRow
                        :title="`Resultados para &quot;${searchQuery}&quot;`"
                        icon="fa-solid fa-magnifying-glass"
                        :items="filteredSearchResults"
                        @play-media="playMedia"
                        @select-media="openMediaDetails"
                        @toggle-list="handleToggleMyList"
                    />
                    <div v-if="filteredSearchResults.length === 0" class="text-center py-5 text-secondary">
                        <i class="fa-solid fa-film display-4 mb-3 d-block opacity-50"></i>
                        No se encontraron títulos que coincidan con "{{ searchQuery }}".
                    </div>
                </div>

                <template v-else>
                    <!-- 1. Carrusel 'Seguir viendo' con barra de progreso roja en la base de cada tarjeta -->
                    <MediaCarouselRow
                        v-if="(activeCategory === 'all') && catalogStore.continueWatching.length > 0"
                        :title="`Seguir viendo para ${authStore.activeProfile?.name || 'ti'}`"
                        icon="fa-solid fa-clock-rotate-left"
                        :items="catalogStore.continueWatching"
                        :is-continue-watching="true"
                        @play-media="playMedia"
                        @select-media="openMediaDetails"
                        @toggle-list="handleToggleMyList"
                    />

                    <!-- 2. Carrusel 'Mi Lista' -->
                    <MediaCarouselRow
                        v-if="(activeCategory === 'all' || activeCategory === 'my_list') && catalogStore.myList.length > 0"
                        title="Mi Lista"
                        icon="fa-solid fa-bookmark"
                        :items="catalogStore.myList"
                        @play-media="playMedia"
                        @select-media="openMediaDetails"
                        @toggle-list="handleToggleMyList"
                    />

                    <!-- Mensaje si filtró por Mi Lista y está vacía -->
                    <div
                        v-if="activeCategory === 'my_list' && catalogStore.myList.length === 0"
                        class="text-center py-5 mt-5 text-secondary"
                    >
                        <i class="fa-regular fa-bookmark display-4 mb-3 d-block"></i>
                        <h5>Tu lista está vacía</h5>
                        <p class="small">Agrega películas y series con el botón (+) para encontrarlas rápidamente aquí.</p>
                    </div>

                    <!-- 3. Carrusel 'Películas' -->
                    <MediaCarouselRow
                        v-if="(activeCategory === 'all' || activeCategory === 'Movie') && catalogStore.movies.length > 0"
                        title="Películas"
                        icon="fa-solid fa-clapperboard"
                        :items="catalogStore.movies"
                        @play-media="playMedia"
                        @select-media="openMediaDetails"
                        @toggle-list="handleToggleMyList"
                    />

                    <!-- 4. Carrusel 'Series' -->
                    <MediaCarouselRow
                        v-if="(activeCategory === 'all' || activeCategory === 'Series') && catalogStore.series.length > 0"
                        title="Series"
                        icon="fa-solid fa-tv"
                        :items="catalogStore.series"
                        @play-media="playMedia"
                        @select-media="openMediaDetails"
                        @toggle-list="handleToggleMyList"
                    />

                    <!-- 5. Carrusel 'Adultos (+18)' (solo si la cuenta tiene permiso y no es perfil Kids) -->
                    <MediaCarouselRow
                        v-if="(activeCategory === 'all' || activeCategory === 'Adult') && catalogStore.adult.length > 0"
                        title="Contenido Adultos (+18)"
                        icon="fa-solid fa-fire-flame-curved"
                        :items="catalogStore.adult"
                        @play-media="playMedia"
                        @select-media="openMediaDetails"
                        @toggle-list="handleToggleMyList"
                    />

                    <!-- Mensaje si filtró por Adultos +18 y aún no hay títulos marcados -->
                    <div
                        v-if="activeCategory === 'Adult' && catalogStore.adult.length === 0"
                        class="text-center py-5 mt-5 text-secondary"
                    >
                        <i class="fa-solid fa-fire-flame-curved display-4 mb-3 d-block text-videotv-red opacity-75"></i>
                        <h5>Aún no hay videos en el catálogo Adultos (+18)</h5>
                        <p class="small">Los administradores pueden subir videos a la biblioteca <code>adult/</code> o marcar títulos existentes como +18.</p>
                    </div>

                    <!-- Mensaje si el usuario no tiene ningún catálogo disponible -->
                    <div
                        v-if="activeCategory === 'all' && !catalogStore.loading && hasNoVisibleCatalog"
                        class="text-center py-5 mt-5 text-secondary"
                    >
                        <i class="fa-solid fa-lock display-4 mb-3 d-block opacity-50"></i>
                        <h5>Sin catálogos disponibles</h5>
                        <p class="small">Tu cuenta o perfil actual no tiene títulos habilitados. Contacta al administrador para revisar tus privilegios.</p>
                    </div>

                    <!-- 6. Carruseles por Género -->
                    <template v-if="activeCategory === 'all'">
                        <MediaCarouselRow
                            v-for="genreGroup in catalogStore.genres"
                            :key="genreGroup.genre"
                            :title="genreGroup.genre"
                            icon="fa-solid fa-compass"
                            :items="genreGroup.items"
                            @play-media="playMedia"
                            @select-media="openMediaDetails"
                            @toggle-list="handleToggleMyList"
                        />
                    </template>
                </template>
            </main>
        </template>

        <!-- Modal 'Más información' -->
        <MediaDetailModal
            :media="selectedMedia"
            @close="selectedMedia = null"
            @play="playMedia"
            @toggle-list="handleToggleMyList"
        />
    </div>
</template>

<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { useAuthStore } from '@/stores/authStore';
import { useCatalogStore } from '@/stores/catalogStore';
import { Toast } from '@/utils/swal';
import NavbarComponent from '@/components/NavbarComponent.vue';
import MediaCarouselRow from '@/components/MediaCarouselRow.vue';
import MediaDetailModal from '@/components/MediaDetailModal.vue';

const router = useRouter();
const authStore = useAuthStore();
const catalogStore = useCatalogStore();

const activeCategory = ref('all');
const searchQuery = ref('');
const selectedMedia = ref(null);

const heroItem = computed(() => catalogStore.heroItem);

const heroBackdropUrl = computed(() => {
    if (!heroItem.value) return '';
    return (
        heroItem.value.metadata?.BackdropImageUrl ||
        heroItem.value.metadata?.PrimaryImageUrl ||
        'https://images.unsplash.com/photo-1518709268805-4e9042af9f23?auto=format&fit=crop&w=1920&q=85'
    );
});

const hasNoVisibleCatalog = computed(() => {
    return (
        catalogStore.movies.length === 0 &&
        catalogStore.series.length === 0 &&
        catalogStore.adult.length === 0 &&
        catalogStore.continueWatching.length === 0
    );
});

const filteredSearchResults = computed(() => {
    const q = searchQuery.value.trim().toLowerCase();
    if (!q) return [];
    const all = [...catalogStore.movies, ...catalogStore.series, ...catalogStore.adult];
    const seen = new Set();
    return all.filter((item) => {
        if (seen.has(item.jellyfin_item_id)) return false;
        seen.add(item.jellyfin_item_id);
        const titleMatch = item.title?.toLowerCase().includes(q);
        const overviewMatch = item.overview?.toLowerCase().includes(q);
        const genreMatch = (item.genres || []).some((g) => g.toLowerCase().includes(q));
        return titleMatch || overviewMatch || genreMatch;
    });
});

watch(
    () => [catalogStore.catalogPermissions.movies, catalogStore.catalogPermissions.series, catalogStore.catalogPermissions.adult],
    ([canMovies, canSeries, canAdult]) => {
        if (
            (activeCategory.value === 'Movie' && !canMovies) ||
            (activeCategory.value === 'Series' && !canSeries) ||
            (activeCategory.value === 'Adult' && !canAdult)
        ) {
            activeCategory.value = 'all';
        }
    }
);

function playMedia(media, episode = null) {
    if (!media?.jellyfin_item_id) return;
    selectedMedia.value = null;
    if (episode?.jellyfin_item_id) {
        router.push({
            path: `/watch/${media.jellyfin_item_id}`,
            query: { episode: episode.jellyfin_item_id },
        });
        return;
    }
    router.push(`/watch/${media.jellyfin_item_id}`);
}

function openMediaDetails(media) {
    selectedMedia.value = media;
}

async function handleToggleMyList(media) {
    try {
        const res = await catalogStore.toggleMyList(media);
        Toast.fire({
            icon: res.in_my_list ? 'success' : 'info',
            title: res.message,
        });
    } catch {
        Toast.fire({
            icon: 'error',
            title: 'No se pudo actualizar Mi Lista',
        });
    }
}

onMounted(async () => {
    await authStore.ensureAuthenticated();

    if (!authStore.activeProfile && authStore.profiles.length > 0) {
        authStore.selectProfile(authStore.profiles[0]);
    }

    await catalogStore.fetchHomeCatalog();
});
</script>
