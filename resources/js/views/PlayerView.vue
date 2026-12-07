<template>
    <div
        ref="playerContainerRef"
        class="videotv-player-wrapper"
        @mousemove="onUserActivity"
        @click="onUserActivity"
    >
        <!-- Elemento de Video HTML5 controlado por Direct Play, MP4 Progresivo o HLS.js -->
        <video
            ref="videoRef"
            class="videotv-video-element"
            playsinline
            :crossorigin="externalSubtitleTracks.length > 0 ? 'anonymous' : null"
            @timeupdate="onTimeUpdate"
            @loadedmetadata="onLoadedMetadata"
            @play="onVideoPlay"
            @pause="onVideoPause"
            @ended="onVideoEnded"
            @waiting="isBuffering = true"
            @playing="onVideoPlaying"
            @canplay="onVideoCanPlay"
            @error="onVideoElementError"
            @click.stop="togglePlay"
        >
            <track
                v-for="(sub, idx) in externalSubtitleTracks"
                :key="'track-' + sub.index + '-' + idx"
                kind="subtitles"
                :label="sub.display_title"
                :srclang="sub.language || 'es'"
                :src="sub.delivery_url"
            />
        </video>

        <!-- Spinner de Buffering / Carga -->
        <div
            v-if="(loading || isBuffering) && !playbackError"
            class="position-absolute top-50 start-50 translate-middle text-center"
            style="z-index: 2020; pointer-events: none;"
        >
            <div class="spinner-border text-videotv-red" style="width: 3.5rem; height: 3.5rem;" role="status"></div>
            <div class="small text-white mt-2 fw-semibold bg-dark bg-opacity-75 px-3 py-1 rounded-pill">
                {{ bufferingMessage }}
            </div>
        </div>

        <!-- Overlay de recuperación si todos los modos fallan -->
        <div
            v-if="playbackError"
            class="position-absolute top-50 start-50 translate-middle text-center bg-dark bg-opacity-95 border border-secondary border-opacity-50 rounded-4 p-4 shadow-lg"
            style="z-index: 2030; max-width: 500px; width: 92%;"
            @click.stop
        >
            <i class="fa-solid fa-triangle-exclamation text-warning display-5 mb-3 d-block"></i>
            <h5 class="fw-bold text-white mb-2">No se pudo reproducir este video</h5>
            <p class="small text-secondary mb-2">
                {{ playbackError }}
            </p>
            <div
                v-if="playbackDiagnostic"
                class="small text-warning bg-black bg-opacity-75 border border-secondary border-opacity-25 rounded-3 px-3 py-2 mb-3 text-start text-break"
                style="font-family: monospace; font-size: 0.74rem;"
            >
                {{ playbackDiagnostic }}
            </div>
            <div class="d-flex justify-content-center gap-2 flex-wrap">
                <button
                    type="button"
                    class="btn btn-sm btn-videotv-red px-3"
                    @click="forceProgressiveMode"
                >
                    <i class="fa-solid fa-film me-1"></i>
                    Probar MP4 Transcodificado (Sin HLS)
                </button>
                <button
                    type="button"
                    class="btn btn-sm btn-outline-warning px-3"
                    @click="forceCompatibilityMode"
                >
                    <i class="fa-solid fa-wand-magic-sparkles me-1"></i>
                    Reintentar HLS H.264
                </button>
                <button
                    type="button"
                    class="btn btn-sm btn-outline-light px-3"
                    @click="exitPlayer"
                >
                    Volver al catálogo
                </button>
            </div>
        </div>

        <!-- Feedback visual central al adelantar / retroceder 10s -->
        <div
            v-if="seekFeedback"
            class="position-absolute top-50 start-50 translate-middle bg-dark bg-opacity-75 text-white rounded-circle d-flex flex-column align-items-center justify-content-center shadow-lg"
            style="width: 110px; height: 110px; z-index: 2025; pointer-events: none;"
        >
            <i
                class="fa-solid fs-2 text-videotv-red mb-1"
                :class="seekFeedback === '+10s' ? 'fa-rotate-right' : 'fa-rotate-left'"
            ></i>
            <span class="fw-bold">{{ seekFeedback }}</span>
        </div>

        <!-- Popover Selector de Calidad y Modo de Reproducción (4K / Direct Play / Compatibilidad) -->
        <div
            v-if="showQualityPopover"
            class="tracks-menu-popover"
            style="width: 380px;"
            @click.stop
        >
            <div class="d-flex justify-content-between align-items-center pb-2 mb-3 border-bottom border-secondary border-opacity-25">
                <h6 class="fw-bold mb-0 text-white">
                    <i class="fa-solid fa-gauge-high text-videotv-red me-2"></i>
                    Calidad y Compatibilidad
                </h6>
                <button type="button" class="btn-close btn-close-white btn-sm" @click="showQualityPopover = false"></button>
            </div>

            <div v-if="videoInfoSummary" class="small text-secondary mb-3 px-2 py-2 rounded bg-black bg-opacity-50 border border-secondary border-opacity-25">
                <i class="fa-solid fa-circle-info text-info me-1"></i>
                Archivo fuente: <strong class="text-white">{{ videoInfoSummary }}</strong>
            </div>

            <div class="d-flex flex-column gap-1">
                <div
                    v-for="preset in qualityPresets"
                    :key="preset.id"
                    class="track-option-item"
                    :class="{ active: activePresetId === preset.id }"
                    @click="selectQualityPreset(preset)"
                >
                    <div class="d-flex align-items-center gap-2 overflow-hidden">
                        <span class="text-truncate">{{ preset.label }}</span>
                    </div>
                    <div class="d-flex align-items-center gap-2 flex-shrink-0 ms-2">
                        <span class="badge bg-dark border border-secondary" style="font-size: 0.65rem;">
                            {{ preset.badge }}
                        </span>
                        <i v-if="activePresetId === preset.id" class="fa-solid fa-check text-videotv-red"></i>
                    </div>
                </div>
            </div>
        </div>

        <!-- Popover Selector de Episodios (cuando el contenido es una Serie con episodios) -->
        <div
            v-if="showEpisodesPopover && episodes.length > 0"
            class="tracks-menu-popover"
            style="width: 420px; max-height: 65vh; overflow-y: auto;"
            @click.stop
        >
            <div class="d-flex justify-content-between align-items-center pb-2 mb-3 border-bottom border-secondary border-opacity-25">
                <h6 class="fw-bold mb-0 text-white">
                    <i class="fa-solid fa-list-ol text-videotv-red me-2"></i>
                    Episodios ({{ episodes.length }})
                </h6>
                <button type="button" class="btn-close btn-close-white btn-sm" @click="showEpisodesPopover = false"></button>
            </div>

            <div class="d-flex flex-column gap-1">
                <div
                    v-for="ep in episodes"
                    :key="ep.jellyfin_item_id"
                    class="track-option-item"
                    :class="{ active: activeEpisode?.jellyfin_item_id === ep.jellyfin_item_id }"
                    @click="selectSeriesEpisode(ep)"
                >
                    <div class="overflow-hidden">
                        <div class="text-truncate">
                            <span class="text-secondary me-2">T{{ ep.season }}·E{{ ep.episode }}</span>
                            <span>{{ ep.title }}</span>
                        </div>
                    </div>
                    <i
                        v-if="activeEpisode?.jellyfin_item_id === ep.jellyfin_item_id"
                        class="fa-solid fa-play text-videotv-red ms-2"
                    ></i>
                </div>
            </div>
        </div>

        <!-- Popover Selector de Pistas de Audio y Subtítulos desde Jellyfin -->
        <div
            v-if="showTracksPopover"
            class="tracks-menu-popover"
            @click.stop
        >
            <div class="d-flex justify-content-between align-items-center pb-2 mb-3 border-bottom border-secondary border-opacity-25">
                <h6 class="fw-bold mb-0 text-white">
                    <i class="fa-solid fa-sliders text-videotv-red me-2"></i>
                    Pistas de Audio y Subtítulos (Jellyfin)
                </h6>
                <button type="button" class="btn-close btn-close-white btn-sm" @click="showTracksPopover = false"></button>
            </div>

            <div class="row g-3">
                <!-- Columna Audio -->
                <div class="col-sm-6 border-end border-secondary border-opacity-25">
                    <div class="small fw-bold text-secondary text-uppercase mb-2" style="font-size: 0.72rem;">
                        <i class="fa-solid fa-volume-high me-1"></i> Audio
                    </div>
                    <div v-if="audioTracks.length === 0" class="small text-secondary px-2 py-1">
                        Pista original del archivo
                    </div>
                    <div
                        v-for="(track, idx) in audioTracks"
                        :key="'audio-' + track.index + '-' + idx"
                        class="track-option-item"
                        :class="{ active: selectedAudioIndex === idx }"
                        @click="selectAudioTrack(idx, track)"
                    >
                        <span class="text-truncate">{{ track.display_title }}</span>
                        <i v-if="selectedAudioIndex === idx" class="fa-solid fa-check text-videotv-red ms-2"></i>
                    </div>
                </div>

                <!-- Columna Subtítulos -->
                <div class="col-sm-6">
                    <div class="small fw-bold text-secondary text-uppercase mb-2" style="font-size: 0.72rem;">
                        <i class="fa-solid fa-closed-captioning me-1"></i> Subtítulos
                    </div>

                    <div
                        class="track-option-item"
                        :class="{ active: selectedSubtitleIndex === -1 }"
                        @click="selectSubtitleTrack(-1, null)"
                    >
                        <span>Desactivados</span>
                        <i v-if="selectedSubtitleIndex === -1" class="fa-solid fa-check text-videotv-red ms-2"></i>
                    </div>

                    <div
                        v-for="(sub, idx) in subtitleTracks"
                        :key="'sub-' + sub.index + '-' + idx"
                        class="track-option-item"
                        :class="{ active: selectedSubtitleIndex === idx }"
                        @click="selectSubtitleTrack(idx, sub)"
                    >
                        <span class="text-truncate">{{ sub.display_title }}</span>
                        <i v-if="selectedSubtitleIndex === idx" class="fa-solid fa-check text-videotv-red ms-2"></i>
                    </div>
                </div>
            </div>
        </div>

        <!-- Tarjeta flotante de vista previa 'Siguiente episodio' -->
        <div
            v-if="showNextEpisodePreview && nextEpisode"
            class="position-absolute bg-videotv-card border border-secondary border-opacity-50 rounded-3 p-3 shadow-lg"
            style="bottom: 92px; right: 100px; width: 320px; z-index: 2050;"
            @click.stop
        >
            <div class="small text-videotv-red fw-bold text-uppercase mb-1" style="font-size: 0.7rem;">
                Siguiente contenido
            </div>
            <div class="fw-bold text-white mb-1">{{ nextEpisode.title }}</div>
            <p class="small text-secondary mb-2 text-truncate">{{ nextEpisode.overview }}</p>
            <button
                type="button"
                class="btn btn-sm btn-videotv-red w-100"
                @click="goToNextEpisode"
            >
                <i class="fa-solid fa-forward-step me-1"></i>Reproducir ahora
            </button>
        </div>

        <!-- Overlay de Controles Personalizados -->
        <div
            class="player-controls-overlay"
            :class="{ 'hidden-controls': !controlsVisible && isPlaying && !anyPopoverOpen }"
        >
            <!-- Barra Superior -->
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                <div class="d-flex align-items-center gap-3">
                    <button
                        type="button"
                        class="player-ctrl-btn d-flex align-items-center gap-2"
                        title="Volver al catálogo"
                        @click.stop="exitPlayer"
                    >
                        <i class="fa-solid fa-arrow-left"></i>
                        <span class="fs-6 fw-semibold d-none d-sm-inline">Catálogo</span>
                    </button>

                    <div v-if="media">
                        <h4 class="fw-bold mb-0 text-white d-flex align-items-center gap-2 flex-wrap">
                            <span>{{ media.title }}</span>
                            <span
                                v-if="activeEpisode"
                                class="badge bg-secondary bg-opacity-50 fs-6"
                                style="font-size: 0.75rem !important;"
                            >
                                T{{ activeEpisode.season }}·E{{ activeEpisode.episode }} · {{ activeEpisode.title }}
                            </span>
                            <span
                                v-if="media.rating"
                                class="badge bg-dark border border-secondary fs-6"
                                style="font-size: 0.7rem !important;"
                            >
                                {{ media.rating }}
                            </span>
                        </h4>
                        <div class="small text-secondary" style="font-size: 0.78rem;">
                            Audio: {{ activeAudioLabel }} · Subtítulos: {{ activeSubtitleLabel }}
                            <span v-if="actualResolutionLabel"> · Salida: {{ actualResolutionLabel }}</span>
                        </div>
                    </div>
                </div>

                <!-- Indicador de Telemetría y Modo Activo -->
                <div class="d-flex align-items-center gap-2">
                    <span
                        class="badge bg-dark bg-opacity-75 border border-secondary border-opacity-50 text-light px-3 py-2 d-none d-md-inline-flex align-items-center"
                        title="Reporte automático de progreso cada 15 segundos a POST /api/progress"
                    >
                        <i
                            class="fa-solid fa-circle me-1"
                            :class="syncingProgress ? 'text-warning fa-beat' : 'text-success'"
                            style="font-size: 0.55rem;"
                        ></i>
                        {{ lastSyncLabel }}
                    </span>
                    <span
                        class="badge px-2 py-2"
                        :class="activeModeBadgeClass"
                        :title="videoInfoSummary || 'Modo de reproducción activo'"
                    >
                        {{ activeModeBadge }}
                    </span>
                </div>
            </div>

            <!-- Barra Inferior de Controles -->
            <div @click.stop>
                <!-- Línea de tiempo (Seekbar) -->
                <div class="d-flex align-items-center gap-3 mb-2">
                    <span class="small fw-semibold text-white" style="min-width: 48px;">
                        {{ formatTime(currentTime) }}
                    </span>

                    <input
                        type="range"
                        class="player-seekbar flex-grow-1"
                        min="0"
                        :max="duration || 100"
                        step="0.5"
                        :value="currentTime"
                        @input="onSeekInput"
                    />

                    <span class="small text-secondary" style="min-width: 48px; text-align: right;">
                        {{ formatTime(duration) }}
                    </span>
                </div>

                <!-- Botonera de Controles -->
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                    <!-- Controles Izquierda: Play/Pause, -10s, +10s, Volumen -->
                    <div class="d-flex align-items-center gap-2">
                        <button
                            type="button"
                            class="player-ctrl-btn"
                            :title="isPlaying ? 'Pausar' : 'Reproducir'"
                            @click="togglePlay"
                        >
                            <i class="fa-solid" :class="isPlaying ? 'fa-pause' : 'fa-play'"></i>
                        </button>

                        <button
                            type="button"
                            class="player-ctrl-btn d-flex align-items-center gap-1"
                            title="Retroceder 10 segundos"
                            @click="skipSeconds(-10)"
                        >
                            <i class="fa-solid fa-rotate-left"></i>
                            <span class="small fw-bold" style="font-size: 0.78rem;">-10s</span>
                        </button>

                        <button
                            type="button"
                            class="player-ctrl-btn d-flex align-items-center gap-1"
                            title="Adelantar 10 segundos"
                            @click="skipSeconds(10)"
                        >
                            <i class="fa-solid fa-rotate-right"></i>
                            <span class="small fw-bold" style="font-size: 0.78rem;">+10s</span>
                        </button>

                        <div class="d-flex align-items-center gap-2 ms-2">
                            <button
                                type="button"
                                class="player-ctrl-btn"
                                :title="isMuted ? 'Activar sonido' : 'Silenciar'"
                                @click="toggleMute"
                            >
                                <i
                                    class="fa-solid"
                                    :class="isMuted || volume === 0 ? 'fa-volume-xmark text-danger' : 'fa-volume-high'"
                                ></i>
                            </button>
                            <input
                                v-model.number="volume"
                                type="range"
                                class="form-range d-none d-md-block"
                                style="width: 85px;"
                                min="0"
                                max="1"
                                step="0.05"
                                @input="onVolumeChange"
                            />
                        </div>
                    </div>

                    <!-- Controles Derecha: Episodios, Calidad, Audio/Subtítulos, Siguiente, Pantalla Completa -->
                    <div class="d-flex align-items-center gap-2">
                        <button
                            v-if="media?.type === 'Series' && episodes.length > 0"
                            type="button"
                            class="player-ctrl-btn d-flex align-items-center gap-2"
                            :class="{ 'text-videotv-red': showEpisodesPopover }"
                            title="Episodios"
                            @click="togglePopover('episodes')"
                        >
                            <i class="fa-solid fa-list-ol"></i>
                            <span class="small fw-semibold d-none d-lg-inline">Episodios ({{ episodes.length }})</span>
                        </button>

                        <button
                            v-if="qualityPresets.length > 0"
                            type="button"
                            class="player-ctrl-btn d-flex align-items-center gap-2"
                            :class="{ 'text-videotv-red': showQualityPopover }"
                            title="Calidad y Compatibilidad"
                            @click="togglePopover('quality')"
                        >
                            <i class="fa-solid fa-gauge-high"></i>
                            <span class="small fw-semibold d-none d-md-inline">Calidad</span>
                        </button>

                        <button
                            type="button"
                            class="player-ctrl-btn d-flex align-items-center gap-2"
                            :class="{ 'text-videotv-red': showTracksPopover }"
                            title="Audio y Subtítulos"
                            @click="togglePopover('tracks')"
                        >
                            <i class="fa-solid fa-closed-captioning"></i>
                            <span class="small fw-semibold d-none d-md-inline">Audio y Subtítulos</span>
                        </button>

                        <button
                            v-if="nextEpisode"
                            type="button"
                            class="player-ctrl-btn d-flex align-items-center gap-2"
                            title="Siguiente contenido"
                            @mouseenter="showNextEpisodePreview = true"
                            @mouseleave="showNextEpisodePreview = false"
                            @click="goToNextEpisode"
                        >
                            <i class="fa-solid fa-forward-step"></i>
                            <span class="small fw-semibold d-none d-sm-inline">Siguiente</span>
                        </button>

                        <button
                            type="button"
                            class="player-ctrl-btn"
                            title="Pantalla completa"
                            @click="toggleFullscreen"
                        >
                            <i class="fa-solid" :class="isFullscreen ? 'fa-compress' : 'fa-expand'"></i>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount, nextTick } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import Hls from 'hls.js';
import { useAuthStore } from '@/stores/authStore';
import { useCatalogStore } from '@/stores/catalogStore';
import { Toast } from '@/utils/swal';

const route = useRoute();
const router = useRouter();
const authStore = useAuthStore();
const catalogStore = useCatalogStore();

const playerContainerRef = ref(null);
const videoRef = ref(null);

const loading = ref(true);
const isBuffering = ref(false);
const isPlaying = ref(false);
const isMuted = ref(false);
const volume = ref(1);
const currentTime = ref(0);
const duration = ref(0);
const isFullscreen = ref(false);
const controlsVisible = ref(true);
const showTracksPopover = ref(false);
const showQualityPopover = ref(false);
const showEpisodesPopover = ref(false);
const showNextEpisodePreview = ref(false);
const seekFeedback = ref(null);
const playbackError = ref(null);
const playbackDiagnostic = ref('');

const media = ref(null);
const playSessionId = ref(null);
const audioTracks = ref([]);
const subtitleTracks = ref([]);
const selectedAudioIndex = ref(0);
const selectedSubtitleIndex = ref(-1);
const nextEpisode = ref(null);
const episodes = ref([]);
const activeEpisode = ref(null);

const videoInfo = ref(null);
const qualityPresets = ref([]);
const activePresetId = ref('');
const activePlaybackMode = ref('hls');
const actualResolutionLabel = ref('');

const syncingProgress = ref(false);
const lastSyncLabel = ref('Sincronización activa (cada 15s)');

let hlsInstance = null;
let progressIntervalId = null;
let controlsTimeoutId = null;
let seekFeedbackTimeoutId = null;
let blackScreenWatchdogId = null;
let playbackQueue = [];
let playbackQueueIndex = 0;
let pendingResumeSeconds = 0;

const anyPopoverOpen = computed(
    () => showTracksPopover.value || showQualityPopover.value || showEpisodesPopover.value
);

const externalSubtitleTracks = computed(() =>
    subtitleTracks.value.filter((sub) => Boolean(sub.delivery_url))
);

const activeAudioLabel = computed(() => {
    const track = audioTracks.value[selectedAudioIndex.value];
    return track ? track.display_title : 'Original';
});

const activeSubtitleLabel = computed(() => {
    if (selectedSubtitleIndex.value === -1) return 'Desactivados';
    const sub = subtitleTracks.value[selectedSubtitleIndex.value];
    return sub ? sub.display_title : 'Desactivados';
});

const videoInfoSummary = computed(() => {
    if (!videoInfo.value) return '';
    const parts = [];
    if (videoInfo.value.resolution_label && videoInfo.value.resolution_label !== 'Auto') {
        parts.push(videoInfo.value.resolution_label);
    }
    if (videoInfo.value.container) {
        parts.push(videoInfo.value.container.toUpperCase());
    }
    if (videoInfo.value.video_codec) {
        parts.push(videoInfo.value.video_codec.toUpperCase());
    }
    if (videoInfo.value.audio_codec) {
        parts.push(videoInfo.value.audio_codec.toUpperCase());
    }
    if (videoInfo.value.bitrate_mbps) {
        parts.push(`${videoInfo.value.bitrate_mbps} Mbps`);
    }
    return parts.join(' · ');
});

const activeModeBadge = computed(() => {
    const preset = qualityPresets.value.find((p) => p.id === activePresetId.value);
    if (preset?.badge) return preset.badge;
    if (activePlaybackMode.value === 'direct') return 'DIRECT PLAY';
    if (activePlaybackMode.value === 'progressive') return 'MP4 COMPAT';
    if (activePlaybackMode.value === 'compat_hls') return 'COMPAT H.264';
    return 'HLS.js';
});

const activeModeBadgeClass = computed(() => {
    if (activePlaybackMode.value === 'direct') return 'bg-success';
    if (activePlaybackMode.value === 'progressive') return 'bg-info text-dark fw-bold';
    if (activePlaybackMode.value === 'compat_hls') return 'bg-warning text-dark fw-bold';
    return 'bg-danger';
});

const bufferingMessage = computed(() => {
    if (loading.value) return 'Negociando reproducción con Jellyfin...';
    if (activePlaybackMode.value === 'progressive') {
        return 'Iniciando transcodificación MP4 compatible (H.264 + AAC)...';
    }
    if (activePlaybackMode.value === 'compat_hls') {
        return 'Transcodificando video a H.264 compatible (AVI / formato antiguo)...';
    }
    if (activePlaybackMode.value === 'direct') {
        return 'Cargando stream Direct Play en calidad original...';
    }
    return 'Cargando stream HLS de alta definición...';
});

function detectBrowserHevcSupport() {
    if (typeof document === 'undefined') return false;
    const probe = document.createElement('video');
    if (!probe?.canPlayType) return false;
    return (
        probe.canPlayType('video/mp4; codecs="hvc1.1.6.L120.90"') === 'probably' ||
        probe.canPlayType('video/mp4; codecs="hev1.1.6.L120.90"') === 'probably'
    );
}

function togglePopover(target) {
    showTracksPopover.value = target === 'tracks' ? !showTracksPopover.value : false;
    showQualityPopover.value = target === 'quality' ? !showQualityPopover.value : false;
    showEpisodesPopover.value = target === 'episodes' ? !showEpisodesPopover.value : false;
}

function formatTime(sec) {
    if (!sec || isNaN(sec)) return '00:00';
    const totalSeconds = Math.floor(sec);
    const hours = Math.floor(totalSeconds / 3600);
    const minutes = Math.floor((totalSeconds % 3600) / 60);
    const seconds = totalSeconds % 60;
    const mm = String(minutes).padStart(2, '0');
    const ss = String(seconds).padStart(2, '0');
    return hours > 0 ? `${hours}:${mm}:${ss}` : `${mm}:${ss}`;
}

function onUserActivity() {
    controlsVisible.value = true;
    if (controlsTimeoutId) clearTimeout(controlsTimeoutId);
    controlsTimeoutId = setTimeout(() => {
        if (isPlaying.value && !anyPopoverOpen.value) {
            controlsVisible.value = false;
        }
    }, 3500);
}

function buildPlaybackQueue(stream) {
    const queue = [];
    const seen = new Set();

    const pushCandidate = (candidate) => {
        if (!candidate?.url || seen.has(candidate.url)) return;
        seen.add(candidate.url);
        queue.push(candidate);
    };

    const recommended = stream?.recommended_mode || 'hls';

    if (recommended === 'direct' && stream?.direct_stream_url) {
        pushCandidate({
            presetId: 'original',
            mode: 'direct',
            url: stream.direct_stream_url,
            label: 'Direct Play Original',
        });
        pushCandidate({
            presetId: videoInfo.value?.is_4k ? '2160p' : '1080p',
            mode: 'hls',
            url: stream.hls_manifest_url,
            label: 'HLS Alta Calidad',
        });
        pushCandidate({
            presetId: 'compat',
            mode: 'compat_hls',
            url: stream.compat_hls_url,
            label: 'Compatibilidad Universal H.264',
        });
        pushCandidate({
            presetId: 'progressive',
            mode: 'progressive',
            url: stream.progressive_transcode_url,
            label: 'MP4 Transcodificado (Sin HLS)',
        });
    } else if (recommended === 'compat_hls') {
        pushCandidate({
            presetId: 'compat',
            mode: 'compat_hls',
            url: stream?.compat_hls_url || stream?.hls_manifest_url,
            label: 'Compatibilidad Universal H.264',
        });
        pushCandidate({
            presetId: 'progressive',
            mode: 'progressive',
            url: stream?.progressive_transcode_url,
            label: 'MP4 Transcodificado (Sin HLS)',
        });
        pushCandidate({
            presetId: '1080p',
            mode: 'hls',
            url: stream?.hls_manifest_url,
            label: 'HLS Estándar',
        });
    } else {
        pushCandidate({
            presetId: videoInfo.value?.is_4k ? '2160p' : '1080p',
            mode: 'hls',
            url: stream?.hls_manifest_url,
            label: 'HLS Alta Calidad',
        });
        pushCandidate({
            presetId: 'compat',
            mode: 'compat_hls',
            url: stream?.compat_hls_url,
            label: 'Compatibilidad Universal H.264',
        });
        pushCandidate({
            presetId: 'progressive',
            mode: 'progressive',
            url: stream?.progressive_transcode_url,
            label: 'MP4 Transcodificado (Sin HLS)',
        });
        if (stream?.can_direct_play && stream?.direct_stream_url) {
            pushCandidate({
                presetId: 'original',
                mode: 'direct',
                url: stream.direct_stream_url,
                label: 'Direct Play',
            });
        }
    }

    if (stream?.fallback_hls_url) {
        pushCandidate({
            presetId: 'demo',
            mode: 'hls',
            url: stream.fallback_hls_url,
            label: 'Stream de respaldo',
        });
    }

    return queue;
}

async function initializePlayer(itemId, options = {}) {
    loading.value = true;
    playbackError.value = null;
    playbackDiagnostic.value = '';
    actualResolutionLabel.value = '';
    clearBlackScreenWatchdog();
    destroyHls();

    try {
        await authStore.ensureAuthenticated();
        if (!authStore.activeProfile && authStore.profiles.length > 0) {
            authStore.selectProfile(authStore.profiles[0]);
        }

        const queryParams = {
            supports_hevc: detectBrowserHevcSupport() ? 1 : 0,
        };
        if (options.episodeId) {
            queryParams.episode_id = options.episodeId;
        }
        if (options.audioStreamIndex !== undefined && options.audioStreamIndex !== null) {
            queryParams.audio_stream_index = options.audioStreamIndex;
        }

        const details = await catalogStore.fetchStreamDetails(itemId, queryParams);
        media.value = details.media;
        playSessionId.value = details.stream?.play_session_id || null;
        videoInfo.value = details.stream?.video_info || null;
        qualityPresets.value = details.stream?.quality_presets || [];
        episodes.value = details.episodes || [];
        activeEpisode.value = details.active_episode || null;
        audioTracks.value = details.stream?.audio_tracks || [];
        subtitleTracks.value = details.stream?.subtitle_tracks || [];
        nextEpisode.value = details.next_episode || null;

        // Seleccionar pista de audio preferida
        if (options.audioStreamIndex !== undefined && options.audioStreamIndex !== null) {
            const explicitIdx = audioTracks.value.findIndex((t) => t.index === options.audioStreamIndex);
            selectedAudioIndex.value = explicitIdx !== -1 ? explicitIdx : 0;
        } else {
            const prefAudio = authStore.activeProfile?.preferences?.audio_language || 'es';
            const foundAudioIdx = audioTracks.value.findIndex((t) =>
                t.language?.toLowerCase().startsWith(prefAudio)
            );
            selectedAudioIndex.value = foundAudioIdx !== -1 ? foundAudioIdx : 0;
        }

        // Seleccionar subtítulos reales si existen
        const prefSub = authStore.activeProfile?.preferences?.subtitle_language || 'none';
        if (prefSub === 'none' || subtitleTracks.value.length === 0) {
            selectedSubtitleIndex.value = -1;
        } else {
            const foundSubIdx = subtitleTracks.value.findIndex((t) =>
                t.language?.toLowerCase().startsWith(prefSub)
            );
            selectedSubtitleIndex.value = foundSubIdx !== -1 ? foundSubIdx : -1;
        }

        const resumeSeconds =
            options.resumeAt !== undefined
                ? options.resumeAt
                : details.progress && !details.progress.completed
                    ? details.progress.position_seconds
                    : 0;

        playbackQueue = buildPlaybackQueue(details.stream);
        playbackQueueIndex = 0;
        pendingResumeSeconds = resumeSeconds;

        await nextTick();
        applyTextTrackSelection();

        if (playbackQueue.length === 0) {
            playbackError.value = 'Jellyfin no devolvió ninguna fuente reproducible para este título.';
            return;
        }

        startCandidate(playbackQueue[0], resumeSeconds);
    } catch {
        playbackError.value = 'No se pudo negociar el stream con el servidor Jellyfin.';
        Toast.fire({
            icon: 'error',
            title: 'No se pudo cargar el stream solicitado',
        });
    } finally {
        loading.value = false;
    }
}

function sanitizeUrlForDiagnostic(rawUrl) {
    if (!rawUrl) return '';
    try {
        const parsed = new URL(rawUrl, window.location.origin);
        parsed.searchParams.delete('api_key');
        return `${parsed.origin}${parsed.pathname}`;
    } catch {
        return rawUrl.split('?')[0];
    }
}

function startCandidate(candidate, resumeSeconds = 0) {
    const video = videoRef.value;
    if (!video || !candidate?.url) return;

    clearBlackScreenWatchdog();
    destroyHls();
    playbackError.value = null;
    isBuffering.value = true;
    activePlaybackMode.value = candidate.mode;
    activePresetId.value = candidate.presetId || '';
    pendingResumeSeconds = resumeSeconds;

    if (candidate.mode === 'direct' || candidate.mode === 'progressive') {
        playDirectSource(video, candidate.url, resumeSeconds);
        return;
    }

    attachHlsSource(video, candidate.url, resumeSeconds);
}

function advancePlaybackFallback(reason, diagnostic = '') {
    if (diagnostic) {
        playbackDiagnostic.value = diagnostic;
    }

    const nextIndex = playbackQueueIndex + 1;
    if (nextIndex < playbackQueue.length) {
        const resumeAt = Math.max(pendingResumeSeconds, currentTime.value || 0);
        playbackQueueIndex = nextIndex;
        const nextCandidate = playbackQueue[nextIndex];

        if (nextCandidate.mode === 'progressive') {
            Toast.fire({
                icon: 'info',
                title: 'HLS no respondió; probando MP4 transcodificado (H.264 + AAC)...',
            });
        } else if (nextCandidate.mode === 'compat_hls') {
            Toast.fire({
                icon: 'info',
                title: 'Activando modo compatibilidad H.264 para este video...',
            });
        }

        startCandidate(nextCandidate, resumeAt);
        return true;
    }

    isBuffering.value = false;
    isPlaying.value = false;
    playbackError.value =
        reason ||
        'El navegador no pudo decodificar el archivo original y la transcodificación de Jellyfin no respondió.';
    return false;
}

function playDirectSource(video, url, resumeSeconds = 0) {
    destroyHls();
    video.src = url;
    video.load();

    video.addEventListener(
        'loadedmetadata',
        () => {
            // Detectar pantalla negra por códec de video no soportado (audio sin imagen)
            if (video.videoWidth === 0 || video.videoHeight === 0) {
                advancePlaybackFallback('El navegador no soporta el códec de video en Direct Play.');
                return;
            }

            updateActualResolution(video);

            if (resumeSeconds > 0) {
                video.currentTime = resumeSeconds;
            }
            applyTextTrackSelection();
            video.play().catch(() => {
                isPlaying.value = false;
            });
        },
        { once: true }
    );
}

function attachHlsSource(video, manifestUrl, resumeSeconds = 0) {
    if (Hls.isSupported()) {
        hlsInstance = new Hls({
            enableWorker: true,
            lowLatencyMode: false,
            maxBufferLength: 30,
            maxMaxBufferLength: 60,
            manifestLoadingTimeOut: 25000,
            manifestLoadingMaxRetry: 3,
            levelLoadingTimeOut: 25000,
            fragLoadingTimeOut: 30000,
            fragLoadingMaxRetry: 4,
            startLevel: -1,
        });

        hlsInstance.loadSource(manifestUrl);
        hlsInstance.attachMedia(video);

        hlsInstance.on(Hls.Events.MANIFEST_PARSED, () => {
            if (resumeSeconds > 0) {
                video.currentTime = resumeSeconds;
                Toast.fire({
                    icon: 'info',
                    title: `Reanudando desde ${formatTime(resumeSeconds)}`,
                });
            }
            applyTextTrackSelection();
            video.play().catch(() => {
                isPlaying.value = false;
            });
            scheduleBlackScreenCheck();
        });

        hlsInstance.on(Hls.Events.ERROR, (_event, data) => {
            if (!data.fatal) return;

            if (data.type === Hls.ErrorTypes.MEDIA_ERROR) {
                // Un intento rápido de recuperación de media antes de saltar de modo
                if (!hlsInstance.__recoveredMediaOnce) {
                    hlsInstance.__recoveredMediaOnce = true;
                    hlsInstance.recoverMediaError();
                    return;
                }
            }

            const httpCode = data.response?.code;
            const targetEndpoint = sanitizeUrlForDiagnostic(data.url || manifestUrl);
            let hint = '';
            if (httpCode === 0) {
                hint = 'Bloqueo de red/CORS/HTTPS Mixed Content o URL de Jellyfin inaccesible desde el navegador.';
            } else if (httpCode === 401 || httpCode === 403) {
                hint = 'Jellyfin rechazó la autorización (revisa JELLYFIN_API_KEY).';
            } else if (httpCode === 400 || httpCode === 500) {
                hint = 'Jellyfin/FFmpeg devolvió error al transcodificar (revisa aceleración por hardware o logs de Jellyfin).';
            }
            const diagnostic = [
                `HLS ${data.details || data.type}`,
                httpCode !== undefined ? `HTTP ${httpCode}` : null,
                targetEndpoint || null,
                hint || null,
            ]
                .filter(Boolean)
                .join(' · ');

            advancePlaybackFallback(`Error HLS (${data.details || data.type}).`, diagnostic);
        });
    } else if (video.canPlayType('application/vnd.apple.mpegurl')) {
        playDirectSource(video, manifestUrl, resumeSeconds);
    } else {
        advancePlaybackFallback('Este navegador no soporta HLS.');
    }
}

function scheduleBlackScreenCheck() {
    clearBlackScreenWatchdog();
    blackScreenWatchdogId = setTimeout(() => {
        const video = videoRef.value;
        if (!video) return;
        if (video.readyState >= 2 && video.videoWidth === 0 && activePlaybackMode.value !== 'compat_hls') {
            advancePlaybackFallback('Sin señal de video decodificada (pantalla negra detectada).');
        }
    }, 3500);
}

function clearBlackScreenWatchdog() {
    if (blackScreenWatchdogId) {
        clearTimeout(blackScreenWatchdogId);
        blackScreenWatchdogId = null;
    }
}

function updateActualResolution(video) {
    if (!video || !video.videoHeight) return;
    const h = video.videoHeight;
    if (h >= 1800) {
        actualResolutionLabel.value = `4K (${video.videoWidth}×${h})`;
    } else if (h >= 1000) {
        actualResolutionLabel.value = `1080p (${video.videoWidth}×${h})`;
    } else if (h >= 680) {
        actualResolutionLabel.value = `720p (${video.videoWidth}×${h})`;
    } else {
        actualResolutionLabel.value = `${h}p (${video.videoWidth}×${h})`;
    }
}

function onVideoElementError() {
    // Evitar reaccionar si se destruyó la fuente al salir
    const video = videoRef.value;
    if (!video || !video.getAttribute('src')) return;
    if (activePlaybackMode.value === 'direct' || activePlaybackMode.value === 'progressive') {
        const code = video.error?.code;
        const endpoint = sanitizeUrlForDiagnostic(video.currentSrc || video.getAttribute('src'));
        const diag = `HTML5 Video Error (code ${code || '?'}) · ${endpoint}`;
        advancePlaybackFallback(
            activePlaybackMode.value === 'progressive'
                ? 'Jellyfin no pudo entregar el flujo MP4 transcodificado.'
                : 'El navegador no pudo reproducir el archivo directo.',
            diag
        );
    }
}

function selectQualityPreset(preset) {
    const resumeAt = currentTime.value || 0;
    showQualityPopover.value = false;

    const compatPreset = qualityPresets.value.find((p) => p.id === 'compat');
    const progressivePreset = qualityPresets.value.find((p) => p.id === 'progressive');
    playbackQueue = [
        {
            presetId: preset.id,
            mode: preset.mode,
            url: preset.url,
            label: preset.label,
        },
        ...(compatPreset && compatPreset.id !== preset.id
            ? [
                  {
                      presetId: compatPreset.id,
                      mode: compatPreset.mode,
                      url: compatPreset.url,
                      label: compatPreset.label,
                  },
              ]
            : []),
        ...(progressivePreset && progressivePreset.id !== preset.id
            ? [
                  {
                      presetId: progressivePreset.id,
                      mode: progressivePreset.mode,
                      url: progressivePreset.url,
                      label: progressivePreset.label,
                  },
              ]
            : []),
    ];
    playbackQueueIndex = 0;

    Toast.fire({
        icon: 'info',
        title: `Cambiando a ${preset.label}...`,
    });

    startCandidate(playbackQueue[0], resumeAt);
}

function forceProgressiveMode() {
    const progressivePreset = qualityPresets.value.find((p) => p.id === 'progressive');
    if (progressivePreset) {
        selectQualityPreset(progressivePreset);
    } else if (route.params.itemId) {
        initializePlayer(route.params.itemId, { resumeAt: currentTime.value || 0 });
    }
}

function forceCompatibilityMode() {
    const compatPreset = qualityPresets.value.find((p) => p.id === 'compat');
    if (compatPreset) {
        selectQualityPreset(compatPreset);
    } else if (route.params.itemId) {
        initializePlayer(route.params.itemId, { resumeAt: currentTime.value || 0 });
    }
}

async function selectSeriesEpisode(ep) {
    showEpisodesPopover.value = false;
    await sendProgressToApi(false);
    await initializePlayer(route.params.itemId, {
        episodeId: ep.jellyfin_item_id,
        resumeAt: 0,
    });
}

function togglePlay() {
    const video = videoRef.value;
    if (!video) return;
    if (video.paused) {
        video.play().catch(() => {});
    } else {
        video.pause();
    }
}

function skipSeconds(delta) {
    const video = videoRef.value;
    if (!video) return;
    const target = Math.min(Math.max(0, video.currentTime + delta), duration.value || 99999);
    video.currentTime = target;
    currentTime.value = target;

    seekFeedback.value = delta > 0 ? '+10s' : '-10s';
    if (seekFeedbackTimeoutId) clearTimeout(seekFeedbackTimeoutId);
    seekFeedbackTimeoutId = setTimeout(() => {
        seekFeedback.value = null;
    }, 650);

    sendProgressToApi(false);
}

function onSeekInput(event) {
    const val = parseFloat(event.target.value);
    const video = videoRef.value;
    if (video && !isNaN(val)) {
        video.currentTime = val;
        currentTime.value = val;
    }
}

function onTimeUpdate() {
    if (videoRef.value) {
        currentTime.value = videoRef.value.currentTime;
    }
}

function onLoadedMetadata() {
    if (videoRef.value) {
        if (isFinite(videoRef.value.duration) && videoRef.value.duration > 0) {
            duration.value = videoRef.value.duration;
        }
        updateActualResolution(videoRef.value);
    }
}

function onVideoPlay() {
    isPlaying.value = true;
}

function onVideoPlaying() {
    isBuffering.value = false;
    if (videoRef.value) {
        updateActualResolution(videoRef.value);
    }
}

function onVideoCanPlay() {
    isBuffering.value = false;
    if (videoRef.value) {
        updateActualResolution(videoRef.value);
    }
}

function toggleMute() {
    const video = videoRef.value;
    if (!video) return;
    video.muted = !video.muted;
    isMuted.value = video.muted;
}

function onVolumeChange() {
    const video = videoRef.value;
    if (!video) return;
    video.volume = volume.value;
    video.muted = volume.value === 0;
    isMuted.value = video.muted;
}

function applyTextTrackSelection() {
    const video = videoRef.value;
    if (!video || !video.textTracks) return;

    const selectedSub =
        selectedSubtitleIndex.value >= 0 ? subtitleTracks.value[selectedSubtitleIndex.value] : null;

    for (let i = 0; i < video.textTracks.length; i++) {
        const track = video.textTracks[i];
        if (selectedSub && track.label === selectedSub.display_title) {
            track.mode = 'showing';
        } else {
            track.mode = 'disabled';
        }
    }
}

async function selectAudioTrack(idx, track) {
    selectedAudioIndex.value = idx;
    showTracksPopover.value = false;

    if (hlsInstance && hlsInstance.audioTracks && hlsInstance.audioTracks.length > idx) {
        hlsInstance.audioTrack = idx;
        Toast.fire({ icon: 'success', title: `Audio: ${track.display_title}` });
        return;
    }

    // Re-negociar el stream con Jellyfin usando AudioStreamIndex real
    Toast.fire({ icon: 'info', title: `Cambiando pista de audio a ${track.display_title}...` });
    await initializePlayer(route.params.itemId, {
        episodeId: activeEpisode.value?.jellyfin_item_id || null,
        audioStreamIndex: track.index,
        resumeAt: currentTime.value || 0,
    });
}

function selectSubtitleTrack(idx, sub) {
    selectedSubtitleIndex.value = idx;
    applyTextTrackSelection();

    if (hlsInstance && hlsInstance.subtitleTracks && hlsInstance.subtitleTracks.length > 0) {
        hlsInstance.subtitleTrack = idx;
    }

    Toast.fire({
        icon: 'info',
        title: idx === -1 ? 'Subtítulos desactivados' : `Subtítulos: ${sub.display_title}`,
    });
}

async function sendProgressToApi(completed = false) {
    if (!media.value || !authStore.activeProfile) return;

    const total = duration.value > 0 ? duration.value : 596;
    const pos = currentTime.value;
    if (pos <= 0 && !completed) return;

    const percentage = completed ? 100 : Math.min(100, (pos / total) * 100);

    syncingProgress.value = true;
    try {
        await catalogStore.reportProgress({
            jellyfinItemId: media.value.jellyfin_item_id,
            positionSeconds: pos,
            percentage,
            completed: completed || percentage >= 90,
            isPaused: !isPlaying.value,
            playSessionId: playSessionId.value,
        });
        const nowStr = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
        lastSyncLabel.value = `Progreso guardado (${nowStr})`;
    } catch {
        lastSyncLabel.value = 'Reintentando sync...';
    } finally {
        syncingProgress.value = false;
    }
}

function onVideoPause() {
    isPlaying.value = false;
    sendProgressToApi(false);
}

function onVideoEnded() {
    isPlaying.value = false;
    sendProgressToApi(true);

    if (episodes.value.length > 1 && activeEpisode.value) {
        const currentIdx = episodes.value.findIndex(
            (e) => e.jellyfin_item_id === activeEpisode.value.jellyfin_item_id
        );
        if (currentIdx !== -1 && currentIdx + 1 < episodes.value.length) {
            const nextEp = episodes.value[currentIdx + 1];
            Toast.fire({ icon: 'info', title: `Siguiente episodio: ${nextEp.title}` });
            selectSeriesEpisode(nextEp);
            return;
        }
    }

    if (
        nextEpisode.value &&
        authStore.activeProfile?.preferences?.autoplay_next_episode !== false
    ) {
        Toast.fire({
            icon: 'info',
            title: `Iniciando siguiente: ${nextEpisode.value.title}`,
        });
        goToNextEpisode();
    }
}

async function goToNextEpisode() {
    if (episodes.value.length > 1 && activeEpisode.value) {
        const currentIdx = episodes.value.findIndex(
            (e) => e.jellyfin_item_id === activeEpisode.value.jellyfin_item_id
        );
        if (currentIdx !== -1 && currentIdx + 1 < episodes.value.length) {
            await selectSeriesEpisode(episodes.value[currentIdx + 1]);
            return;
        }
    }

    if (!nextEpisode.value) return;
    await sendProgressToApi(false);
    showNextEpisodePreview.value = false;
    router.push(`/watch/${nextEpisode.value.jellyfin_item_id}`);
}

function toggleFullscreen() {
    const el = playerContainerRef.value;
    if (!el) return;

    if (!document.fullscreenElement) {
        el.requestFullscreen?.();
        isFullscreen.value = true;
    } else {
        document.exitFullscreen?.();
        isFullscreen.value = false;
    }
}

async function exitPlayer() {
    await sendProgressToApi(false);
    router.push('/browse');
}

function handleKeydown(e) {
    if (e.key === 'ArrowRight') {
        e.preventDefault();
        skipSeconds(10);
    } else if (e.key === 'ArrowLeft') {
        e.preventDefault();
        skipSeconds(-10);
    } else if (e.key === ' ') {
        e.preventDefault();
        togglePlay();
    } else if (e.key === 'Escape' && anyPopoverOpen.value) {
        showTracksPopover.value = false;
        showQualityPopover.value = false;
        showEpisodesPopover.value = false;
    }
}

function destroyHls() {
    if (hlsInstance) {
        hlsInstance.destroy();
        hlsInstance = null;
    }
    if (videoRef.value) {
        videoRef.value.pause();
        videoRef.value.removeAttribute('src');
        videoRef.value.load();
    }
}

watch(
    () => [route.params.itemId, route.query.episode],
    ([newItemId, newEpisodeId]) => {
        if (newItemId) {
            initializePlayer(newItemId, {
                episodeId: typeof newEpisodeId === 'string' && newEpisodeId ? newEpisodeId : null,
            });
        }
    }
);

onMounted(() => {
    const initialEpisodeId = typeof route.query.episode === 'string' && route.query.episode ? route.query.episode : null;
    initializePlayer(route.params.itemId, { episodeId: initialEpisodeId });
    onUserActivity();
    window.addEventListener('keydown', handleKeydown);

    progressIntervalId = setInterval(() => {
        if (isPlaying.value && currentTime.value > 0) {
            sendProgressToApi(false);
        }
    }, 15000);
});

onBeforeUnmount(() => {
    window.removeEventListener('keydown', handleKeydown);
    if (progressIntervalId) clearInterval(progressIntervalId);
    if (controlsTimeoutId) clearTimeout(controlsTimeoutId);
    if (seekFeedbackTimeoutId) clearTimeout(seekFeedbackTimeoutId);
    clearBlackScreenWatchdog();
    sendProgressToApi(false);
    destroyHls();
});
</script>
