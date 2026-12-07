<template>
    <div
        v-if="media"
        class="modal fade show d-block"
        tabindex="-1"
        style="background-color: rgba(0, 0, 0, 0.8); backdrop-filter: blur(4px);"
        @click.self="$emit('close')"
    >
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content bg-videotv-card border border-secondary border-opacity-25 rounded-4 overflow-hidden shadow-lg">
                <!-- Imagen Backdrop Superior -->
                <div
                    class="position-relative"
                    style="height: 330px; background-size: cover; background-position: center;"
                    :style="{ backgroundImage: `url('${backdropUrl}')` }"
                >
                    <div
                        class="position-absolute inset-0 w-100 h-100"
                        style="background: linear-gradient(180deg, rgba(24,24,24,0.2) 0%, rgba(24,24,24,0.98) 95%);"
                    ></div>

                    <button
                        type="button"
                        class="btn btn-dark rounded-circle position-absolute top-0 end-0 m-3 d-flex align-items-center justify-content-center"
                        style="width: 38px; height: 38px; z-index: 5;"
                        @click="$emit('close')"
                    >
                        <i class="fa-solid fa-xmark"></i>
                    </button>

                    <div class="position-absolute bottom-0 start-0 p-4 w-100" style="z-index: 4;">
                        <div class="d-flex align-items-center gap-2 mb-2 flex-wrap">
                            <span class="badge bg-danger px-2 py-1">
                                {{ media.type === 'Series' ? 'SERIE DE TV' : 'PELÍCULA' }}
                            </span>
                            <span v-if="media.is_adult" class="badge bg-warning text-dark fw-bold px-2 py-1">
                                +18 ADULTOS
                            </span>
                            <span v-if="media.metadata?.CommunityRating" class="badge bg-success">
                                <i class="fa-solid fa-star me-1"></i>
                                {{ media.metadata.CommunityRating }} Match
                            </span>
                            <span class="badge bg-dark border border-secondary">{{ resolutionBadge }}</span>
                            <span class="badge bg-dark border border-secondary">Direct Play / HLS</span>
                        </div>
                        <h2 class="fw-black mb-3 text-white">{{ media.title }}</h2>

                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <button
                                type="button"
                                class="btn btn-videotv-red px-4 py-2 d-flex align-items-center gap-2"
                                @click="$emit('play', media)"
                            >
                                <i class="fa-solid fa-play"></i>
                                <span>Reproducir ahora</span>
                            </button>

                            <button
                                type="button"
                                class="btn btn-videotv-glass px-3 py-2 d-flex align-items-center gap-2"
                                @click="$emit('toggle-list', media)"
                            >
                                <i
                                    class="fa-solid"
                                    :class="catalogStore.isInMyList(media.jellyfin_item_id) ? 'fa-check text-success' : 'fa-plus'"
                                ></i>
                                <span>
                                    {{ catalogStore.isInMyList(media.jellyfin_item_id) ? 'En Mi Lista' : 'Añadir a Mi Lista' }}
                                </span>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Cuerpo con Sinopsis y Metadatos de Jellyfin -->
                <div class="modal-body p-4">
                    <div class="row g-4">
                        <div class="col-md-8">
                            <div class="d-flex align-items-center gap-3 mb-3 text-secondary small fw-semibold">
                                <span class="text-white">{{ media.year || '2026' }}</span>
                                <span v-if="media.rating" class="border border-secondary px-2 py-0 rounded text-white">
                                    {{ media.rating }}
                                </span>
                                <span v-if="formattedRuntime">{{ formattedRuntime }}</span>
                                <span class="text-info">
                                    <i class="fa-solid fa-closed-captioning me-1"></i>Subtítulos Multi
                                </span>
                            </div>

                            <p class="text-light lh-lg mb-0">
                                {{ media.overview || 'Sin descripción disponible en el servidor Jellyfin.' }}
                            </p>
                        </div>

                        <div class="col-md-4 small">
                            <div class="mb-3">
                                <span class="text-secondary d-block mb-1">Géneros:</span>
                                <div class="d-flex flex-wrap gap-1">
                                    <span
                                        v-for="g in (media.genres || ['General'])"
                                        :key="g"
                                        class="badge bg-dark border border-secondary border-opacity-50 text-light"
                                    >
                                        {{ g }}
                                    </span>
                                </div>
                            </div>

                            <div class="mb-3">
                                <span class="text-secondary d-block mb-1">Pistas de Audio (Jellyfin):</span>
                                <div class="text-white">
                                    Español Latino (5.1), English Original
                                </div>
                            </div>

                            <div>
                                <span class="text-secondary d-block mb-1">Jellyfin Item ID:</span>
                                <code class="text-secondary" style="font-size: 0.72rem;">{{ media.jellyfin_item_id }}</code>
                            </div>
                        </div>
                    </div>

                    <!-- Listado de Episodios para Series -->
                    <div
                        v-if="media.type === 'Series'"
                        class="mt-4 pt-3 border-top border-secondary border-opacity-25"
                    >
                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
                            <h5 class="fw-bold text-white mb-0">
                                <i class="fa-solid fa-list-ol text-videotv-red me-2"></i>
                                Episodios
                                <span v-if="!loadingEpisodes" class="badge bg-dark border border-secondary ms-1">
                                    {{ episodes.length }}
                                </span>
                            </h5>

                            <select
                                v-if="availableSeasons.length > 1"
                                v-model.number="selectedSeason"
                                class="form-select form-select-sm bg-dark text-white border-secondary"
                                style="width: auto;"
                            >
                                <option v-for="seasonNum in availableSeasons" :key="seasonNum" :value="seasonNum">
                                    Temporada {{ seasonNum }}
                                </option>
                            </select>
                        </div>

                        <div v-if="loadingEpisodes" class="text-center py-3 text-secondary small">
                            <div class="spinner-border spinner-border-sm text-videotv-red me-2"></div>
                            Cargando episodios desde Jellyfin...
                        </div>

                        <div v-else-if="filteredEpisodes.length === 0" class="text-secondary small py-2">
                            Aún no hay episodios indexados en Jellyfin para esta serie.
                        </div>

                        <div
                            v-else
                            class="d-flex flex-column gap-2 pe-1"
                            style="max-height: 280px; overflow-y: auto;"
                        >
                            <button
                                v-for="ep in filteredEpisodes"
                                :key="ep.jellyfin_item_id"
                                type="button"
                                class="flex-shrink-0 btn btn-dark text-start border border-secondary border-opacity-25 rounded-3 p-2 px-3 d-flex align-items-center justify-content-between gap-3"
                                @click="$emit('play', media, ep)"
                            >
                                <div class="overflow-hidden">
                                    <div class="fw-semibold text-white text-truncate">
                                        <span class="text-videotv-red me-2">T{{ ep.season }}·E{{ ep.episode }}</span>
                                        <span>{{ ep.title }}</span>
                                    </div>
                                    <div v-if="ep.overview" class="small text-secondary text-truncate mt-1">
                                        {{ ep.overview }}
                                    </div>
                                </div>
                                <div class="d-flex align-items-center gap-2 flex-shrink-0">
                                    <span v-if="ep.runtime_ticks" class="small text-secondary">
                                        {{ formatEpisodeRuntime(ep.runtime_ticks) }}
                                    </span>
                                    <span
                                        class="btn btn-sm btn-videotv-red rounded-circle d-inline-flex align-items-center justify-content-center"
                                        style="width: 30px; height: 30px;"
                                    >
                                        <i class="fa-solid fa-play" style="font-size: 0.72rem;"></i>
                                    </span>
                                </div>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, watch } from 'vue';
import { useCatalogStore } from '@/stores/catalogStore';

const props = defineProps({
    media: {
        type: Object,
        default: null,
    },
});

defineEmits(['close', 'play', 'toggle-list']);

const catalogStore = useCatalogStore();
const episodes = ref([]);
const loadingEpisodes = ref(false);
const selectedSeason = ref(1);

const availableSeasons = computed(() => {
    const unique = new Set(episodes.value.map((ep) => Number(ep.season) || 1));
    return Array.from(unique).sort((a, b) => a - b);
});

const filteredEpisodes = computed(() => {
    if (availableSeasons.value.length <= 1) {
        return episodes.value;
    }
    return episodes.value.filter((ep) => (Number(ep.season) || 1) === selectedSeason.value);
});

function formatEpisodeRuntime(ticks) {
    if (!ticks) return '';
    const mins = Math.max(1, Math.round(ticks / 600000000));
    return `${mins} min`;
}

watch(
    () => props.media?.jellyfin_item_id,
    async (itemId) => {
        episodes.value = [];
        if (!itemId || props.media?.type !== 'Series') {
            loadingEpisodes.value = false;
            return;
        }

        loadingEpisodes.value = true;
        try {
            const list = await catalogStore.fetchSeriesEpisodes(itemId);
            if (props.media?.jellyfin_item_id !== itemId) return;
            episodes.value = Array.isArray(list) ? list : [];
            if (episodes.value.length > 0) {
                selectedSeason.value = Number(episodes.value[0].season) || 1;
            }
        } catch {
            episodes.value = [];
        } finally {
            if (props.media?.jellyfin_item_id === itemId) {
                loadingEpisodes.value = false;
            }
        }
    },
    { immediate: true }
);

const backdropUrl = computed(() => {
    if (!props.media) return '';
    return (
        props.media.metadata?.BackdropImageUrl ||
        props.media.metadata?.PrimaryImageUrl ||
        'https://images.unsplash.com/photo-1518709268805-4e9042af9f23?auto=format&fit=crop&w=1400&q=80'
    );
});

const formattedRuntime = computed(() => {
    const ticks = props.media?.metadata?.RunTimeTicks;
    if (!ticks) return '1h 45m';
    const totalMinutes = Math.max(1, Math.round(ticks / 600000000));
    const hours = Math.floor(totalMinutes / 60);
    const minutes = totalMinutes % 60;
    return hours > 0 ? `${hours}h ${minutes}m` : `${minutes} min`;
});

const resolutionBadge = computed(() => {
    const sources = props.media?.metadata?.MediaSources || [];
    const streams = sources[0]?.MediaStreams || [];
    const video = streams.find((s) => s.Type === 'Video');
    const h = Number(video?.Height || 0);
    const w = Number(video?.Width || 0);
    if (w >= 3000 || h >= 1800) return '4K UHD';
    if (w >= 2400 || h >= 1350) return '1440p QHD';
    if (w >= 1800 || h >= 1000) return '1080p Full HD';
    if (w >= 1200 || h >= 680) return '720p HD';
    if (h > 0) return `${h}p SD`;
    return 'HD / 4K';
});
</script>
