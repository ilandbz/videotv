<template>
    <div v-if="items && items.length > 0" class="carousel-row">
        <h3 class="carousel-title">
            <i v-if="icon" :class="[icon, 'text-videotv-red']"></i>
            <span>{{ title }}</span>
            <span class="badge bg-dark text-secondary border border-secondary border-opacity-25 ms-1" style="font-size: 0.72rem;">
                {{ items.length }}
            </span>
        </h3>

        <div class="carousel-track-container">
            <button
                type="button"
                class="carousel-nav-btn prev"
                aria-label="Anterior"
                @click="scrollTrack(-650)"
            >
                <i class="fa-solid fa-chevron-left"></i>
            </button>

            <div ref="trackRef" class="carousel-track">
                <div
                    v-for="entry in normalizedItems"
                    :key="entry.media.jellyfin_item_id"
                    class="media-card"
                    @click="$emit('select-media', entry.media)"
                >
                    <div class="media-card-thumb">
                        <img
                            :src="getCardImage(entry.media)"
                            :alt="entry.media.title"
                            loading="lazy"
                        />

                        <!-- Badge tipo Movie / Series / +18 -->
                        <div class="position-absolute top-0 start-0 m-2 d-flex align-items-center gap-1">
                            <span
                                class="badge"
                                :class="entry.media.type === 'Series' ? 'bg-primary' : 'bg-danger'"
                                style="font-size: 0.65rem; letter-spacing: 0.4px;"
                            >
                                {{ entry.media.type === 'Series' ? 'SERIE' : 'PELÍCULA' }}
                            </span>
                            <span
                                v-if="entry.media.is_adult"
                                class="badge bg-dark text-danger border border-danger"
                                style="font-size: 0.65rem; letter-spacing: 0.4px;"
                            >
                                +18
                            </span>
                        </div>

                        <!-- Badge Rating -->
                        <span
                            v-if="entry.media.rating"
                            class="position-absolute top-0 end-0 m-2 badge bg-dark bg-opacity-75 border border-secondary border-opacity-50"
                            style="font-size: 0.65rem;"
                        >
                            {{ entry.media.rating }}
                        </span>

                        <!-- Overlay interactivo al pasar el cursor -->
                        <div class="media-card-overlay">
                            <div class="d-flex align-items-center gap-2 mb-1">
                                <button
                                    type="button"
                                    class="btn btn-sm btn-videotv-red rounded-circle d-flex align-items-center justify-content-center"
                                    style="width: 32px; height: 32px;"
                                    title="Reproducir"
                                    @click.stop="$emit('play-media', entry.media)"
                                >
                                    <i class="fa-solid fa-play" style="font-size: 0.78rem;"></i>
                                </button>

                                <button
                                    type="button"
                                    class="btn btn-sm btn-dark border border-secondary rounded-circle d-flex align-items-center justify-content-center"
                                    style="width: 32px; height: 32px;"
                                    :title="catalogStore.isInMyList(entry.media.jellyfin_item_id) ? 'Quitar de Mi Lista' : 'Añadir a Mi Lista'"
                                    @click.stop="$emit('toggle-list', entry.media)"
                                >
                                    <i
                                        class="fa-solid"
                                        :class="catalogStore.isInMyList(entry.media.jellyfin_item_id) ? 'fa-check text-success' : 'fa-plus'"
                                        style="font-size: 0.78rem;"
                                    ></i>
                                </button>

                                <button
                                    type="button"
                                    class="btn btn-sm btn-dark border border-secondary rounded-circle d-flex align-items-center justify-content-center ms-auto"
                                    style="width: 32px; height: 32px;"
                                    title="Más información"
                                    @click.stop="$emit('select-media', entry.media)"
                                >
                                    <i class="fa-solid fa-chevron-down" style="font-size: 0.78rem;"></i>
                                </button>
                            </div>
                        </div>

                        <!-- Barra de progreso roja en la base de cada tarjeta ('Seguir viendo') -->
                        <div
                            v-if="isContinueWatching && entry.percentage !== null"
                            class="media-card-progress-container"
                        >
                            <div
                                class="media-card-progress-bar"
                                :style="{ width: Math.min(Math.max(entry.percentage, 3), 100) + '%' }"
                            ></div>
                        </div>
                    </div>

                    <div class="p-2 px-3">
                        <div class="fw-bold text-white text-truncate" style="font-size: 0.92rem;">
                            {{ entry.media.title }}
                        </div>
                        <div class="d-flex align-items-center justify-content-between mt-1 small text-secondary" style="font-size: 0.76rem;">
                            <span>
                                {{ entry.media.year || '2026' }}
                                <span v-if="entry.media.genres?.length"> · {{ entry.media.genres[0] }}</span>
                            </span>
                            <span v-if="isContinueWatching && entry.percentage !== null" class="text-videotv-red fw-semibold">
                                {{ Math.round(entry.percentage) }}% visto
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <button
                type="button"
                class="carousel-nav-btn next"
                aria-label="Siguiente"
                @click="scrollTrack(650)"
            >
                <i class="fa-solid fa-chevron-right"></i>
            </button>
        </div>
    </div>
</template>

<script setup>
import { ref, computed } from 'vue';
import { useCatalogStore } from '@/stores/catalogStore';

const props = defineProps({
    title: {
        type: String,
        required: true,
    },
    icon: {
        type: String,
        default: '',
    },
    items: {
        type: Array,
        default: () => [],
    },
    isContinueWatching: {
        type: Boolean,
        default: false,
    },
});

defineEmits(['play-media', 'select-media', 'toggle-list']);

const catalogStore = useCatalogStore();
const trackRef = ref(null);

const normalizedItems = computed(() => {
    return props.items
        .map((entry) => {
            if (props.isContinueWatching && entry.item) {
                return {
                    media: entry.item,
                    percentage: entry.percentage ?? 0,
                    positionSeconds: entry.position_seconds ?? 0,
                };
            }
            return {
                media: entry,
                percentage: entry.percentage ?? null,
                positionSeconds: entry.position_seconds ?? 0,
            };
        })
        .filter((e) => e.media && e.media.jellyfin_item_id);
});

function getCardImage(media) {
    return (
        media.metadata?.BackdropImageUrl ||
        media.metadata?.PrimaryImageUrl ||
        'https://images.unsplash.com/photo-1518709268805-4e9042af9f23?auto=format&fit=crop&w=800&q=80'
    );
}

function scrollTrack(offset) {
    if (trackRef.value) {
        trackRef.value.scrollBy({ left: offset, behavior: 'smooth' });
    }
}
</script>
