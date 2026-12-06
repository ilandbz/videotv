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
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { computed } from 'vue';
import { useCatalogStore } from '@/stores/catalogStore';

const props = defineProps({
    media: {
        type: Object,
        default: null,
    },
});

defineEmits(['close', 'play', 'toggle-list']);

const catalogStore = useCatalogStore();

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
