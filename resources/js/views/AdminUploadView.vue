<template>
    <div class="min-vh-100 bg-videotv text-white pb-5">
        <!-- Barra superior -->
        <header class="border-bottom border-secondary border-opacity-25 bg-black bg-opacity-75 sticky-top" style="backdrop-filter: blur(10px);">
            <div class="container-fluid px-4 py-3 d-flex align-items-center justify-content-between flex-wrap gap-3">
                <div class="d-flex align-items-center gap-3">
                    <router-link to="/browse" class="videotv-logo d-inline-flex align-items-center gap-2">
                        <i class="fa-solid fa-play text-videotv-red"></i>
                        <span>VIDEOTV</span>
                    </router-link>
                    <span class="badge bg-danger bg-opacity-25 text-videotv-red border border-danger border-opacity-50 px-3 py-2">
                        <i class="fa-solid fa-cloud-arrow-up me-1"></i>
                        ESTUDIO ADMIN · R2 + JELLYFIN
                    </span>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <router-link to="/admin/users" class="btn btn-sm btn-outline-info">
                        <i class="fa-solid fa-user-shield me-1"></i>
                        Gestionar usuarios
                    </router-link>

                    <button
                        type="button"
                        class="btn btn-sm btn-outline-light"
                        :disabled="syncingCatalog"
                        @click="handleSyncCatalog(true)"
                    >
                        <i
                            class="fa-solid me-1"
                            :class="syncingCatalog ? 'fa-circle-notch fa-spin' : 'fa-arrows-rotate'"
                        ></i>
                        {{ syncingCatalog ? 'Sincronizando...' : 'Escanear Jellyfin y Sincronizar' }}
                    </button>

                    <router-link to="/browse" class="btn btn-sm btn-videotv-glass">
                        <i class="fa-solid fa-arrow-left me-1"></i>
                        Volver al catálogo
                    </router-link>
                </div>
            </div>
        </header>

        <main class="container-fluid px-4 pt-4">
            <div class="row g-4">
                <!-- Columna Izquierda: Formulario de carga directa a Cloudflare R2 -->
                <div class="col-lg-7">
                    <div class="bg-videotv-card border border-secondary border-opacity-25 rounded-4 p-4 shadow-lg">
                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-4">
                            <div>
                                <h4 class="fw-bold mb-1">
                                    <i class="fa-solid fa-film text-videotv-red me-2"></i>
                                    Subir nuevo contenido a Cloudflare R2
                                </h4>
                                <p class="text-secondary small mb-0">
                                    El video sube directo desde tu navegador a Cloudflare R2 por Presigned URL sin saturar tu VPS.
                                </p>
                            </div>
                        </div>

                        <!-- Selector Película / Serie / Adultos +18 -->
                        <div class="btn-group w-100 mb-4" role="group">
                            <button
                                type="button"
                                class="btn py-2 fw-semibold"
                                :class="form.type === 'movie' ? 'btn-videotv-red' : 'btn-dark border-secondary border-opacity-50 text-secondary'"
                                :disabled="uploading"
                                @click="selectUploadType('movie')"
                            >
                                <i class="fa-solid fa-clapperboard me-2"></i>Película (movies/)
                            </button>
                            <button
                                type="button"
                                class="btn py-2 fw-semibold"
                                :class="form.type === 'show' ? 'btn-videotv-red' : 'btn-dark border-secondary border-opacity-50 text-secondary'"
                                :disabled="uploading"
                                @click="selectUploadType('show')"
                            >
                                <i class="fa-solid fa-tv me-2"></i>Serie (shows/)
                            </button>
                            <button
                                type="button"
                                class="btn py-2 fw-semibold"
                                :class="form.type === 'adult' ? 'btn-videotv-red' : 'btn-dark border-secondary border-opacity-50 text-secondary'"
                                :disabled="uploading"
                                @click="selectUploadType('adult')"
                            >
                                <i class="fa-solid fa-fire-flame-curved me-2"></i>Adultos +18 (adult/)
                            </button>
                        </div>

                        <form @submit.prevent="startUploadFlow">
                            <!-- Zona Drag & Drop para el Video -->
                            <div
                                class="rounded-4 p-4 text-center mb-4 border-2"
                                :class="isDraggingVideo ? 'border-danger bg-danger bg-opacity-10' : 'border-secondary border-opacity-50 bg-black bg-opacity-50'"
                                style="border-style: dashed; cursor: pointer; transition: all 0.2s ease;"
                                @dragover.prevent="isDraggingVideo = true"
                                @dragleave.prevent="isDraggingVideo = false"
                                @drop.prevent="onVideoDrop"
                                @click="!uploading && videoInputRef?.click()"
                            >
                                <input
                                    ref="videoInputRef"
                                    type="file"
                                    class="d-none"
                                    accept=".mp4,.m4v,.mkv,.webm,.mov,.avi,.wmv,.flv,.mpg,.mpeg,.ts,.m2ts,.3gp,.ogv,.divx,video/*"
                                    :disabled="uploading"
                                    @change="onVideoSelected"
                                />

                                <template v-if="!videoFile">
                                    <i class="fa-solid fa-cloud-arrow-up display-4 text-videotv-red mb-3 d-block"></i>
                                    <h6 class="fw-bold mb-1">Arrastra tu archivo de video aquí o haz clic para buscar</h6>
                                    <p class="small text-secondary mb-0">
                                        Soporta <strong>4K / HD (.MP4, .MKV, .WEBM)</strong> y <strong>formatos antiguos (.AVI, .WMV, .MPG, .FLV)</strong> · Subida Multipart automática para archivos &gt; 4.5 GB
                                    </p>
                                </template>

                                <template v-else>
                                    <div class="d-flex align-items-center justify-content-between gap-3 text-start px-2">
                                        <div class="d-flex align-items-center gap-3 overflow-hidden">
                                            <div class="rounded-3 bg-danger bg-opacity-25 p-3 text-videotv-red">
                                                <i class="fa-solid fa-file-video fs-3"></i>
                                            </div>
                                            <div class="overflow-hidden">
                                                <div class="fw-bold text-white text-truncate">{{ videoFile.name }}</div>
                                                <div class="small text-secondary">
                                                    {{ formatBytes(videoFile.size) }} · {{ videoFile.type || videoExtension.toUpperCase() }}
                                                </div>
                                                <div v-if="isLargeMultipartFile" class="small text-info mt-1">
                                                    <i class="fa-solid fa-layer-group me-1"></i>
                                                    Modo <strong>Multipart 4K</strong> activo (divide automáticamente archivos &gt; 4.5 GB en bloques para R2).
                                                </div>
                                                <div v-if="isLegacyVideoExtension" class="small text-warning mt-1">
                                                    <i class="fa-solid fa-wand-magic-sparkles me-1"></i>
                                                    Formato antiguo detectado (.{{ videoExtension }}): VideoTV activará transcodificación compatible H.264 + AAC automáticamente.
                                                </div>
                                            </div>
                                        </div>
                                        <button
                                            v-if="!uploading"
                                            type="button"
                                            class="btn btn-sm btn-outline-secondary"
                                            @click.stop="clearVideoFile"
                                        >
                                            <i class="fa-solid fa-xmark"></i>
                                        </button>
                                    </div>
                                </template>
                            </div>

                            <!-- Metadatos para la estructura de Jellyfin -->
                            <div v-if="form.type !== 'show'" class="row g-3 mb-3">
                                <div class="col-md-8">
                                    <label class="form-label small text-secondary">
                                        {{
                                            form.type === 'adult'
                                                ? 'Título del Video Adultos (+18)'
                                                : 'Título de la Película'
                                        }}
                                    </label>
                                    <input
                                        v-model="form.title"
                                        type="text"
                                        class="form-control bg-dark text-white border-secondary border-opacity-50"
                                        placeholder="Ej: Días de Santiago"
                                        :disabled="uploading"
                                        required
                                    />
                                </div>

                                <div class="col-md-4">
                                    <label class="form-label small text-secondary">Año de estreno</label>
                                    <input
                                        v-model.number="form.year"
                                        type="number"
                                        min="1900"
                                        max="2100"
                                        class="form-control bg-dark text-white border-secondary border-opacity-50"
                                        placeholder="2024"
                                        :disabled="uploading"
                                        required
                                    />
                                </div>
                            </div>

                            <!-- Selector de Series disponibles o Creación de nueva serie -->
                            <div v-else class="mb-3">
                                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                                    <label class="form-label small text-secondary mb-0">
                                        <i class="fa-solid fa-tv text-videotv-red me-1"></i>
                                        {{ seriesMode === 'existing' ? 'Serie disponible' : 'Nueva serie' }}
                                        <span v-if="availableSeries.length > 0" class="badge bg-secondary bg-opacity-25 text-light ms-1">
                                            {{ availableSeries.length }}
                                        </span>
                                    </label>

                                    <div class="d-flex align-items-center gap-2">
                                        <button
                                            v-if="seriesMode === 'existing'"
                                            type="button"
                                            class="btn btn-sm btn-outline-danger py-1 px-2"
                                            :disabled="uploading || creatingSeries"
                                            @click="switchToNewSeriesMode"
                                        >
                                            <i class="fa-solid fa-plus me-1"></i>Nueva serie
                                        </button>
                                        <button
                                            v-else-if="availableSeries.length > 0"
                                            type="button"
                                            class="btn btn-sm btn-outline-light py-1 px-2"
                                            :disabled="uploading || creatingSeries"
                                            @click="switchToExistingSeriesMode"
                                        >
                                            <i class="fa-solid fa-list me-1"></i>Elegir existente
                                        </button>
                                        <button
                                            type="button"
                                            class="btn btn-sm btn-dark border-secondary border-opacity-50 py-1 px-2"
                                            title="Actualizar series disponibles"
                                            :disabled="uploading || loadingSeries"
                                            @click="fetchAvailableSeries"
                                        >
                                            <i class="fa-solid fa-rotate" :class="{ 'fa-spin': loadingSeries }"></i>
                                        </button>
                                    </div>
                                </div>

                                <!-- Modo 1: Seleccionar una serie existente -->
                                <template v-if="seriesMode === 'existing'">
                                    <select
                                        :value="selectedSeriesId"
                                        class="form-select bg-dark text-white border-secondary border-opacity-50"
                                        :disabled="uploading || loadingSeries"
                                        required
                                        @change="onSeriesSelectChange"
                                    >
                                        <option value="" disabled>
                                            {{ loadingSeries ? 'Cargando series disponibles...' : '-- Selecciona una serie disponible --' }}
                                        </option>
                                        <option
                                            v-for="series in availableSeries"
                                            :key="series.id"
                                            :value="series.id"
                                        >
                                            {{ formatSeriesOptionLabel(series) }}
                                        </option>
                                        <option value="__create_new__">+ Crear nueva serie...</option>
                                    </select>

                                    <div
                                        v-if="selectedSeries"
                                        class="mt-2 p-2 px-3 rounded-3 bg-dark border border-secondary border-opacity-25"
                                    >
                                        <div class="d-flex align-items-center gap-3">
                                            <img
                                                v-if="selectedSeries.poster_url"
                                                :src="selectedSeries.poster_url"
                                                :alt="selectedSeries.title"
                                                class="rounded-2 flex-shrink-0"
                                                style="width: 36px; height: 50px; object-fit: cover; background: #222;"
                                            />
                                            <div
                                                v-else
                                                class="rounded-2 flex-shrink-0 bg-primary bg-opacity-25 text-primary d-flex align-items-center justify-content-center"
                                                style="width: 36px; height: 50px;"
                                            >
                                                <i class="fa-solid fa-tv"></i>
                                            </div>
                                            <div class="overflow-hidden flex-grow-1">
                                                <div class="fw-semibold text-white text-truncate small">
                                                    {{ selectedSeries.title }}
                                                    <span v-if="selectedSeries.year" class="text-secondary fw-normal">({{ selectedSeries.year }})</span>
                                                </div>
                                                <div class="text-secondary text-truncate" style="font-size: 0.75rem;">
                                                    <i class="fa-solid fa-folder text-warning me-1"></i>
                                                    shows/{{ selectedSeries.folder_name }}
                                                    <span
                                                        v-if="selectedSeries.source === 'r2'"
                                                        class="badge bg-info bg-opacity-25 text-info ms-1"
                                                        style="font-size: 0.65rem;"
                                                    >
                                                        En R2
                                                    </span>
                                                </div>
                                                <div class="d-flex align-items-center flex-wrap gap-2 mt-1" style="font-size: 0.72rem;">
                                                    <span v-if="seriesEpisodesState.loading" class="text-secondary">
                                                        <i class="fa-solid fa-circle-notch fa-spin me-1"></i>Verificando episodios en R2 y Jellyfin...
                                                    </span>
                                                    <template v-else>
                                                        <span class="badge bg-secondary bg-opacity-25 text-light">
                                                            <i class="fa-solid fa-cloud me-1 text-info"></i>
                                                            R2: {{ seriesEpisodesState.r2Episodes.length }} ep.
                                                        </span>
                                                        <span class="badge bg-secondary bg-opacity-25 text-light">
                                                            <i class="fa-solid fa-play me-1 text-success"></i>
                                                            Jellyfin: {{ seriesEpisodesState.jellyfinEpisodes.length }} ep.
                                                        </span>
                                                        <button
                                                            type="button"
                                                            class="btn btn-link btn-sm p-0 text-secondary text-decoration-none"
                                                            style="font-size: 0.72rem;"
                                                            :disabled="seriesEpisodesState.loading || syncingCatalog"
                                                            @click="fetchSeriesEpisodesInfo(selectedSeries, { applyNext: false })"
                                                        >
                                                            <i class="fa-solid fa-rotate me-1"></i>Verificar
                                                        </button>
                                                    </template>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- Lista compacta de episodios detectados (verde = indexado en Jellyfin, amarillo = solo en R2) -->
                                        <div
                                            v-if="!seriesEpisodesState.loading && mergedSeriesEpisodeBadges.length > 0"
                                            class="mt-2 pt-2 border-top border-secondary border-opacity-25 d-flex flex-wrap gap-1"
                                        >
                                            <span
                                                v-for="badge in mergedSeriesEpisodeBadges"
                                                :key="badge.key"
                                                class="badge"
                                                :class="badge.indexedInJellyfin ? 'bg-success bg-opacity-25 text-success border border-success border-opacity-25' : 'bg-warning bg-opacity-25 text-warning border border-warning border-opacity-50'"
                                                :title="badge.tooltip"
                                                style="font-size: 0.68rem;"
                                            >
                                                <i
                                                    class="fa-solid me-1"
                                                    :class="badge.indexedInJellyfin ? 'fa-check' : 'fa-clock'"
                                                ></i>
                                                {{ badge.label }}
                                            </span>
                                        </div>

                                        <!-- Alerta clara si hay archivos en R2 que Jellyfin aún no detecta (ej. caché Rclone --dir-cache-time) -->
                                        <div
                                            v-if="!seriesEpisodesState.loading && seriesEpisodesState.pendingR2Episodes.length > 0"
                                            class="mt-2 p-2 rounded-2 bg-warning bg-opacity-10 border border-warning border-opacity-50 text-warning"
                                            style="font-size: 0.74rem;"
                                        >
                                            <div class="d-flex align-items-start justify-content-between gap-2 flex-wrap">
                                                <div>
                                                    <i class="fa-solid fa-triangle-exclamation me-1"></i>
                                                    <strong>{{ seriesEpisodesState.pendingR2Episodes.length }} archivo(s) ya están en Cloudflare R2</strong>
                                                    ({{ seriesEpisodesState.pendingR2Episodes.map((e) => e.code || e.filename).join(', ') }}),
                                                    pero Jellyfin aún no los indexa. Si persiste, revisa que Rclone use <code>--dir-cache-time 30s</code> y vuelve a escanear.
                                                </div>
                                                <button
                                                    type="button"
                                                    class="btn btn-sm btn-outline-warning py-0 px-2 flex-shrink-0"
                                                    :disabled="syncingCatalog"
                                                    @click="rescanSelectedSeries"
                                                >
                                                    <i class="fa-solid fa-arrows-rotate me-1" :class="{ 'fa-spin': syncingCatalog }"></i>
                                                    Re-escanear serie
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </template>

                                <!-- Modo 2: Crear una nueva serie -->
                                <div v-else class="p-3 rounded-3 bg-dark border border-danger border-opacity-25">
                                    <div v-if="!loadingSeries && availableSeries.length === 0" class="small text-secondary mb-2">
                                        <i class="fa-solid fa-circle-info text-info me-1"></i>
                                        No hay series disponibles todavía. Crea la primera serie aquí abajo.
                                    </div>

                                    <div class="row g-3">
                                        <div class="col-md-8">
                                            <label class="form-label small text-secondary">Nombre de la nueva serie</label>
                                            <input
                                                ref="newSeriesTitleInputRef"
                                                v-model="form.title"
                                                type="text"
                                                class="form-control bg-black text-white border-secondary border-opacity-50"
                                                placeholder="Ej: Breaking Bad"
                                                :disabled="uploading || creatingSeries"
                                                required
                                            />
                                        </div>

                                        <div class="col-md-4">
                                            <label class="form-label small text-secondary">Año de estreno</label>
                                            <input
                                                v-model.number="form.year"
                                                type="number"
                                                min="1900"
                                                max="2100"
                                                class="form-control bg-black text-white border-secondary border-opacity-50"
                                                placeholder="2026"
                                                :disabled="uploading || creatingSeries"
                                                required
                                            />
                                        </div>
                                    </div>

                                    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mt-3 pt-2 border-top border-secondary border-opacity-25">
                                        <span class="small text-secondary" style="font-size: 0.76rem;">
                                            Puedes crearla ahora en R2 o subir directamente el episodio.
                                        </span>
                                        <button
                                            type="button"
                                            class="btn btn-sm btn-videotv-red"
                                            :disabled="uploading || creatingSeries || !form.title?.trim() || !form.year"
                                            @click="createNewSeries"
                                        >
                                            <i
                                                class="fa-solid me-1"
                                                :class="creatingSeries ? 'fa-circle-notch fa-spin' : 'fa-folder-plus'"
                                            ></i>
                                            {{ creatingSeries ? 'Creando serie...' : 'Crear y seleccionar serie' }}
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <!-- Campos adicionales solo para Series -->
                            <div v-if="form.type === 'show'" class="row g-3 mb-3">
                                <div class="col-sm-3">
                                    <label class="form-label small text-secondary">Temporada</label>
                                    <input
                                        v-model.number="form.season"
                                        type="number"
                                        min="0"
                                        max="99"
                                        class="form-control bg-dark text-white border-secondary border-opacity-50"
                                        :disabled="uploading"
                                        required
                                    />
                                </div>
                                <div class="col-sm-3">
                                    <label class="form-label small text-secondary">Episodio</label>
                                    <input
                                        v-model.number="form.episode"
                                        type="number"
                                        min="1"
                                        max="999"
                                        class="form-control bg-dark text-white border-secondary border-opacity-50"
                                        :disabled="uploading"
                                        required
                                    />
                                </div>
                                <div class="col-sm-6">
                                    <label class="form-label small text-secondary">Título del episodio (opcional)</label>
                                    <input
                                        v-model="form.episodeTitle"
                                        type="text"
                                        class="form-control bg-dark text-white border-secondary border-opacity-50"
                                        placeholder="Ej: Pilot"
                                        :disabled="uploading"
                                    />
                                </div>
                            </div>

                            <!-- Subtítulo externo opcional (.srt / .vtt) -->
                            <div class="p-3 rounded-3 bg-dark border border-secondary border-opacity-25 mb-3">
                                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                                    <div>
                                        <div class="small fw-semibold text-white">
                                            <i class="fa-solid fa-closed-captioning text-info me-1"></i>
                                            Subtítulo externo (opcional)
                                        </div>
                                        <div class="small text-secondary" style="font-size: 0.76rem;">
                                            {{ subtitleFile ? `${subtitleFile.name} (${formatBytes(subtitleFile.size)})` : 'Adjunta un archivo .srt o .vtt para subirlo junto al video' }}
                                        </div>
                                    </div>
                                    <div class="d-flex align-items-center gap-2">
                                        <select
                                            v-model="form.subtitleLanguage"
                                            class="form-select form-select-sm bg-black text-white border-secondary"
                                            style="width: 115px;"
                                            :disabled="uploading"
                                        >
                                            <option value="es">Español (es)</option>
                                            <option value="en">English (en)</option>
                                            <option value="pt">Português (pt)</option>
                                            <option value="fr">Français (fr)</option>
                                        </select>
                                        <input
                                            ref="subtitleInputRef"
                                            type="file"
                                            class="d-none"
                                            accept=".srt,.vtt"
                                            :disabled="uploading"
                                            @change="onSubtitleSelected"
                                        />
                                        <button
                                            v-if="!subtitleFile"
                                            type="button"
                                            class="btn btn-sm btn-outline-light"
                                            :disabled="uploading"
                                            @click="subtitleInputRef?.click()"
                                        >
                                            <i class="fa-solid fa-plus me-1"></i>Adjuntar
                                        </button>
                                        <button
                                            v-else
                                            type="button"
                                            class="btn btn-sm btn-outline-danger"
                                            :disabled="uploading"
                                            @click="clearSubtitleFile"
                                        >
                                            <i class="fa-solid fa-trash-can"></i>
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <!-- Vista previa de la ruta exacta en Cloudflare R2 -->
                            <div class="p-3 rounded-3 bg-black border border-secondary border-opacity-25 mb-4">
                                <div class="small text-secondary mb-1">
                                    <i class="fa-solid fa-folder-tree text-warning me-1"></i>
                                    Ruta destino en Cloudflare R2 (estándar Jellyfin):
                                </div>
                                <code class="text-info d-block text-break">{{ previewTargetPath }}</code>
                                <code v-if="previewSubtitlePath" class="text-secondary d-block text-break mt-1" style="font-size: 0.78rem;">
                                    + {{ previewSubtitlePath }}
                                </code>
                            </div>

                            <!-- Panel de progreso en vivo -->
                            <div
                                v-if="uploadStage !== 'idle'"
                                class="p-4 rounded-4 bg-black border border-secondary border-opacity-50 mb-4"
                            >
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span class="fw-semibold small text-white">
                                        <i
                                            class="fa-solid me-2"
                                            :class="stageIcon"
                                        ></i>
                                        {{ stageMessage }}
                                    </span>
                                    <span class="fw-bold text-videotv-red">{{ uploadProgress }}%</span>
                                </div>

                                <div class="progress bg-dark mb-3" style="height: 10px;">
                                    <div
                                        class="progress-bar"
                                        :class="uploadStage === 'done' ? 'bg-success' : 'bg-danger progress-bar-striped progress-bar-animated'"
                                        role="progressbar"
                                        :style="{ width: uploadProgress + '%' }"
                                    ></div>
                                </div>

                                <div v-if="uploadStage === 'uploading'" class="d-flex justify-content-between align-items-center small text-secondary flex-wrap gap-2">
                                    <span>{{ formatBytes(uploadedBytes) }} / {{ formatBytes(totalBytes) }}</span>
                                    <span>{{ uploadSpeedLabel }}</span>
                                    <button
                                        type="button"
                                        class="btn btn-sm btn-outline-danger py-0 px-2"
                                        @click="cancelUpload"
                                    >
                                        <i class="fa-solid fa-stop me-1"></i>Cancelar
                                    </button>
                                </div>

                                <!-- Cuenta regresiva de sincronización automática tras subir -->
                                <div
                                    v-if="autoSyncCountdown > 0"
                                    class="d-flex align-items-center justify-content-between flex-wrap gap-2 mt-2 pt-2 border-top border-secondary border-opacity-25 small"
                                >
                                    <span class="text-warning">
                                        <i class="fa-solid fa-hourglass-half me-1"></i>
                                        Esperando caché Rclone/Jellyfin: sincronización automática en <strong>{{ autoSyncCountdown }}s</strong>...
                                    </span>
                                    <button
                                        type="button"
                                        class="btn btn-sm btn-outline-warning py-0 px-2"
                                        @click="triggerImmediateSync"
                                    >
                                        Sincronizar ahora
                                    </button>
                                </div>
                            </div>

                            <!-- Botón principal de acción -->
                            <button
                                type="submit"
                                class="btn btn-videotv-red btn-lg w-100 py-3 fw-bold"
                                :disabled="uploading || !canSubmitUpload"
                            >
                                <span v-if="uploading">
                                    <i class="fa-solid fa-circle-notch fa-spin me-2"></i>
                                    Subiendo a Cloudflare R2 ({{ uploadProgress }}%)...
                                </span>
                                <span v-else>
                                    <i class="fa-solid fa-rocket me-2"></i>
                                    Subir a Cloudflare R2 y Publicar en VideoTV
                                </span>
                            </button>
                        </form>
                    </div>
                </div>

                <!-- Columna Derecha: Estado del catálogo sincronizado -->
                <div class="col-lg-5">
                    <!-- Tarjetas de resumen -->
                    <div class="row g-2 mb-4">
                        <div class="col-3">
                            <div class="bg-videotv-card border border-secondary border-opacity-25 rounded-4 p-3 text-center">
                                <div class="small text-secondary">Total</div>
                                <div class="fs-3 fw-black text-white">{{ counts.total }}</div>
                            </div>
                        </div>
                        <div class="col-3">
                            <div class="bg-videotv-card border border-secondary border-opacity-25 rounded-4 p-3 text-center">
                                <div class="small text-secondary">Películas</div>
                                <div class="fs-3 fw-black text-videotv-red">{{ counts.movies }}</div>
                            </div>
                        </div>
                        <div class="col-3">
                            <div class="bg-videotv-card border border-secondary border-opacity-25 rounded-4 p-3 text-center">
                                <div class="small text-secondary">Series</div>
                                <div class="fs-3 fw-black text-primary">{{ counts.series }}</div>
                            </div>
                        </div>
                        <div class="col-3">
                            <div class="bg-videotv-card border border-danger border-opacity-50 rounded-4 p-3 text-center">
                                <div class="small text-secondary">+18</div>
                                <div class="fs-3 fw-black text-warning">{{ counts.adult }}</div>
                            </div>
                        </div>
                    </div>

                    <!-- Lista de ítems sincronizados en PostgreSQL -->
                    <div class="bg-videotv-card border border-secondary border-opacity-25 rounded-4 p-4 shadow-lg">
                        <div class="d-flex align-items-center justify-content-between mb-3">
                            <h5 class="fw-bold mb-0">
                                <i class="fa-solid fa-database text-videotv-red me-2"></i>
                                Catálogo en VideoTV
                            </h5>
                            <button
                                type="button"
                                class="btn btn-sm btn-dark border-secondary border-opacity-50"
                                :disabled="loadingCatalog"
                                @click="fetchAdminCatalog"
                            >
                                <i class="fa-solid fa-rotate" :class="{ 'fa-spin': loadingCatalog }"></i>
                            </button>
                        </div>

                        <div v-if="loadingCatalog && catalogItems.length === 0" class="text-center py-5 text-secondary">
                            <div class="spinner-border spinner-border-sm text-videotv-red me-2"></div>
                            Cargando catálogo...
                        </div>

                        <div v-else-if="catalogItems.length === 0" class="text-center py-5 text-secondary">
                            <i class="fa-solid fa-film display-5 mb-2 d-block opacity-50"></i>
                            Aún no hay videos sincronizados en PostgreSQL.
                        </div>

                        <div v-else class="d-flex flex-column gap-2 pe-1" style="max-height: 680px; overflow-y: auto;">
                            <div
                                v-for="item in catalogItems"
                                :key="item.jellyfin_item_id"
                                class="flex-shrink-0 rounded-3 bg-dark border border-secondary border-opacity-25 overflow-hidden"
                            >
                                <div class="d-flex align-items-center gap-3 p-2">
                                    <img
                                        :src="item.metadata?.PrimaryImageUrl || item.metadata?.BackdropImageUrl"
                                        :alt="item.title"
                                        class="rounded-2 flex-shrink-0"
                                        style="width: 48px; height: 68px; object-fit: cover; background: #222;"
                                    />
                                    <div class="flex-grow-1 overflow-hidden">
                                        <div class="fw-semibold text-white text-truncate">{{ item.title }}</div>
                                        <div class="small text-secondary d-flex align-items-center gap-2 flex-wrap">
                                            <span
                                                class="badge"
                                                :class="item.type === 'Series' ? 'bg-primary' : 'bg-danger'"
                                                style="font-size: 0.65rem;"
                                            >
                                                {{ item.type === 'Series' ? 'SERIE' : 'PELÍCULA' }}
                                            </span>
                                            <span
                                                v-if="item.is_adult"
                                                class="badge bg-warning text-dark fw-bold"
                                                style="font-size: 0.65rem;"
                                            >
                                                +18
                                            </span>
                                            <span>{{ item.year || '—' }}</span>
                                            <span v-if="item.rating" class="border border-secondary px-1 rounded" style="font-size: 0.68rem;">
                                                {{ item.rating }}
                                            </span>
                                        </div>
                                    </div>
                                    <div class="d-flex align-items-center gap-1 flex-shrink-0">
                                        <button
                                            v-if="item.type === 'Series'"
                                            type="button"
                                            class="btn btn-sm"
                                            :class="expandedSeriesIds[item.jellyfin_item_id] ? 'btn-primary' : 'btn-outline-primary'"
                                            title="Gestionar episodios individuales"
                                            @click="toggleCatalogSeriesEpisodes(item)"
                                        >
                                            <i class="fa-solid fa-list-ol me-1"></i>
                                            <span class="d-none d-xl-inline">Episodios</span>
                                            <span
                                                v-if="catalogSeriesEpisodes[item.jellyfin_item_id]?.episodes"
                                                class="badge bg-black bg-opacity-50 ms-1"
                                                style="font-size: 0.65rem;"
                                            >
                                                {{ catalogSeriesEpisodes[item.jellyfin_item_id].episodes.length }}
                                            </span>
                                        </button>
                                        <button
                                            type="button"
                                            class="btn btn-sm fw-bold"
                                            :class="item.is_adult ? 'btn-warning text-dark' : 'btn-outline-secondary'"
                                            :title="item.is_adult ? 'Quitar etiqueta Adultos (+18)' : 'Marcar como Adultos (+18)'"
                                            @click="toggleAdultFlag(item)"
                                        >
                                            +18
                                        </button>
                                        <router-link
                                            :to="`/watch/${item.jellyfin_item_id}`"
                                            class="btn btn-sm btn-videotv-red"
                                            title="Reproducir"
                                        >
                                            <i class="fa-solid fa-play"></i>
                                        </router-link>
                                        <button
                                            type="button"
                                            class="btn btn-sm btn-outline-secondary"
                                            title="Quitar del catálogo local"
                                            @click="confirmRemoveItem(item)"
                                        >
                                            <i class="fa-solid fa-trash-can"></i>
                                        </button>
                                    </div>
                                </div>

                                <!-- Gestor expandible de episodios individuales para cada Serie -->
                                <div
                                    v-if="item.type === 'Series' && expandedSeriesIds[item.jellyfin_item_id]"
                                    class="border-top border-secondary border-opacity-25 bg-black bg-opacity-50 p-2 px-3"
                                >
                                    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                                        <div class="small text-secondary text-truncate" style="font-size: 0.74rem;">
                                            <i class="fa-solid fa-folder text-warning me-1"></i>
                                            shows/{{ resolveCatalogSeriesFolder(item) }}
                                        </div>
                                        <div class="d-flex align-items-center gap-1">
                                            <button
                                                type="button"
                                                class="btn btn-xs btn-outline-danger py-0 px-2"
                                                style="font-size: 0.72rem;"
                                                @click="prepareUploadForSeries(item)"
                                            >
                                                <i class="fa-solid fa-plus me-1"></i>Subir ep.
                                            </button>
                                            <button
                                                type="button"
                                                class="btn btn-xs btn-dark border-secondary border-opacity-50 py-0 px-2"
                                                style="font-size: 0.72rem;"
                                                :disabled="catalogSeriesEpisodes[item.jellyfin_item_id]?.loading"
                                                title="Actualizar episodios desde R2 y Jellyfin"
                                                @click="loadCatalogSeriesEpisodes(item)"
                                            >
                                                <i
                                                    class="fa-solid fa-rotate"
                                                    :class="{ 'fa-spin': catalogSeriesEpisodes[item.jellyfin_item_id]?.loading }"
                                                ></i>
                                            </button>
                                        </div>
                                    </div>

                                    <div
                                        v-if="catalogSeriesEpisodes[item.jellyfin_item_id]?.loading"
                                        class="text-center py-3 small text-secondary"
                                    >
                                        <i class="fa-solid fa-circle-notch fa-spin me-1 text-videotv-red"></i>
                                        Cargando episodios desde R2 y Jellyfin...
                                    </div>

                                    <div
                                        v-else-if="(catalogSeriesEpisodes[item.jellyfin_item_id]?.episodes || []).length === 0"
                                        class="text-center py-2 small text-secondary"
                                    >
                                        No se encontraron archivos de episodios en esta serie.
                                    </div>

                                    <div
                                        v-else
                                        class="d-flex flex-column gap-1 pe-1"
                                        style="max-height: 340px; overflow-y: auto;"
                                    >
                                        <div
                                            v-for="ep in catalogSeriesEpisodes[item.jellyfin_item_id].episodes"
                                            :key="ep.key"
                                            class="flex-shrink-0 d-flex align-items-center justify-content-between gap-2 p-2 rounded-2 bg-dark border"
                                            :class="ep.is_duplicate ? 'border-warning border-opacity-50' : 'border-secondary border-opacity-25'"
                                        >
                                            <div class="overflow-hidden flex-grow-1">
                                                <div class="d-flex align-items-center gap-1 flex-wrap">
                                                    <span class="badge bg-danger bg-opacity-75" style="font-size: 0.65rem;">
                                                        T{{ ep.season ?? '?' }}·E{{ ep.episode ?? '?' }}
                                                    </span>
                                                    <span class="small fw-semibold text-white text-truncate">
                                                        {{ ep.title }}
                                                    </span>
                                                    <span
                                                        v-if="ep.is_duplicate"
                                                        class="badge bg-warning text-dark fw-bold"
                                                        style="font-size: 0.6rem;"
                                                        title="Hay más de un archivo con este mismo número de episodio"
                                                    >
                                                        DUPLICADO
                                                    </span>
                                                    <span
                                                        v-if="!ep.indexed_in_jellyfin"
                                                        class="badge bg-info bg-opacity-25 text-info"
                                                        style="font-size: 0.6rem;"
                                                    >
                                                        Pendiente Jellyfin
                                                    </span>
                                                </div>
                                                <div class="text-secondary text-truncate mt-1" style="font-size: 0.7rem;">
                                                    <i class="fa-solid fa-file-video me-1"></i>{{ ep.filename }}
                                                    <span v-if="ep.size !== null && ep.size !== undefined"> · {{ formatBytes(ep.size) }}</span>
                                                </div>
                                            </div>

                                            <div class="d-flex align-items-center gap-1 flex-shrink-0">
                                                <router-link
                                                    v-if="ep.jellyfin_item_id"
                                                    :to="{ path: `/watch/${item.jellyfin_item_id}`, query: { episode: ep.jellyfin_item_id } }"
                                                    class="btn btn-sm btn-outline-light py-0 px-2"
                                                    title="Reproducir este episodio"
                                                >
                                                    <i class="fa-solid fa-play" style="font-size: 0.7rem;"></i>
                                                </router-link>
                                                <button
                                                    v-if="ep.r2_path"
                                                    type="button"
                                                    class="btn btn-sm btn-outline-info py-0 px-2"
                                                    :disabled="busyEpisodeKey === ep.key"
                                                    title="Editar temporada, número o título en R2"
                                                    @click="openRenameEpisodeModal(item, ep)"
                                                >
                                                    <i class="fa-solid fa-pen" style="font-size: 0.7rem;"></i>
                                                </button>
                                                <button
                                                    v-if="ep.r2_path"
                                                    type="button"
                                                    class="btn btn-sm btn-outline-danger py-0 px-2"
                                                    :disabled="busyEpisodeKey === ep.key"
                                                    title="Eliminar archivo de episodio en Cloudflare R2"
                                                    @click="confirmDeleteEpisode(item, ep)"
                                                >
                                                    <i
                                                        class="fa-solid"
                                                        :class="busyEpisodeKey === ep.key ? 'fa-circle-notch fa-spin' : 'fa-trash-can'"
                                                        style="font-size: 0.7rem;"
                                                    ></i>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </main>
    </div>
</template>

<script setup>
import { ref, reactive, computed, nextTick, onMounted, onBeforeUnmount } from 'vue';
import { useRouter } from 'vue-router';
import api from '@/services/api';
import { useAuthStore } from '@/stores/authStore';
import { DarkSwal, Toast } from '@/utils/swal';

const MULTIPART_THRESHOLD = Math.floor(4.5 * 1024 * 1024 * 1024);
const LEGACY_EXTENSIONS = ['avi', 'wmv', 'flv', 'mpg', 'mpeg', 'divx', '3gp', 'ogv', 'ts', 'm2ts'];

const router = useRouter();
const authStore = useAuthStore();

const videoInputRef = ref(null);
const subtitleInputRef = ref(null);
const newSeriesTitleInputRef = ref(null);

const isDraggingVideo = ref(false);
const videoFile = ref(null);
const subtitleFile = ref(null);

const availableSeries = ref([]);
const loadingSeries = ref(false);
const creatingSeries = ref(false);
const seriesMode = ref('existing'); // existing | new
const selectedSeriesId = ref('');
const seriesEpisodesState = reactive({
    loading: false,
    folderName: '',
    r2Episodes: [],
    jellyfinEpisodes: [],
    pendingR2Episodes: [],
    nextSeason: 1,
    nextEpisode: 1,
});

const form = reactive({
    type: 'movie',
    title: '',
    year: new Date().getFullYear(),
    season: 1,
    episode: 1,
    episodeTitle: '',
    subtitleLanguage: 'es',
});

const uploading = ref(false);
const uploadStage = ref('idle'); // idle | presigning | uploading | notifying | waiting_sync | syncing | done | error
const stageMessage = ref('');
const uploadProgress = ref(0);
const uploadedBytes = ref(0);
const totalBytes = ref(0);
const uploadSpeedBps = ref(0);
const autoSyncCountdown = ref(0);

const catalogItems = ref([]);
const counts = reactive({ movies: 0, series: 0, adult: 0, total: 0 });
const loadingCatalog = ref(false);
const syncingCatalog = ref(false);
const expandedSeriesIds = reactive({});
const catalogSeriesEpisodes = reactive({});
const busyEpisodeKey = ref('');

let activeXhr = null;
let uploadCancelled = false;
let activeMultipartContext = null;
let countdownTimerId = null;
let lastUploadedTargetPath = '';
let lastUploadedTitle = '';
let lastUploadedSeriesItemId = null;
let midCountdownRefreshSent = false;

const stageIcon = computed(() => {
    switch (uploadStage.value) {
        case 'done':
            return 'fa-circle-check text-success';
        case 'error':
            return 'fa-circle-xmark text-danger';
        case 'waiting_sync':
            return 'fa-clock text-warning';
        default:
            return 'fa-circle-notch fa-spin text-videotv-red';
    }
});

const uploadSpeedLabel = computed(() => {
    if (!uploadSpeedBps.value) return 'Calculando velocidad...';
    const mbps = uploadSpeedBps.value / (1024 * 1024);
    const remainingBytes = Math.max(0, totalBytes.value - uploadedBytes.value);
    const etaSec = uploadSpeedBps.value > 0 ? Math.round(remainingBytes / uploadSpeedBps.value) : 0;
    const etaText = etaSec > 60 ? `${Math.floor(etaSec / 60)}m ${etaSec % 60}s` : `${etaSec}s`;
    return `${mbps.toFixed(1)} MB/s · ~${etaText} restantes`;
});

const selectedSeries = computed(() => {
    if (!selectedSeriesId.value) return null;
    return availableSeries.value.find((s) => s.id === selectedSeriesId.value) || null;
});

const mergedSeriesEpisodeBadges = computed(() => {
    const byCode = new Map();

    for (const ep of seriesEpisodesState.jellyfinEpisodes) {
        const code = `S${String(ep.season ?? 1).padStart(2, '0')}E${String(ep.episode ?? 1).padStart(2, '0')}`;
        byCode.set(code, {
            key: `jf-${ep.jellyfin_item_id || code}`,
            label: code,
            indexedInJellyfin: true,
            tooltip: `Indexado en Jellyfin: ${code} · ${ep.title || 'Episodio'}`,
        });
    }

    for (const r2Ep of seriesEpisodesState.r2Episodes) {
        const code = r2Ep.code || r2Ep.filename;
        if (!byCode.has(code)) {
            byCode.set(code, {
                key: `r2-${r2Ep.path}`,
                label: r2Ep.code || r2Ep.filename,
                indexedInJellyfin: false,
                tooltip: `En Cloudflare R2 (pendiente de indexar en Jellyfin): ${r2Ep.path}`,
            });
        }
    }

    return Array.from(byCode.values()).sort((a, b) => a.label.localeCompare(b.label));
});

const canSubmitUpload = computed(() => {
    if (!videoFile.value || !form.title?.trim() || !form.year) return false;
    if (form.type === 'show' && seriesMode.value === 'existing' && !selectedSeries.value) {
        return false;
    }
    return true;
});

const sanitizedTitle = computed(() => {
    return (form.title || 'Titulo').trim().replace(/[\/\\:*?"<>|]/g, '');
});

const videoExtension = computed(() => {
    if (!videoFile.value) return 'mp4';
    const parts = videoFile.value.name.split('.');
    return parts.length > 1 ? parts.pop().toLowerCase() : 'mp4';
});

const isLargeMultipartFile = computed(() => Boolean(videoFile.value && videoFile.value.size >= MULTIPART_THRESHOLD));

const isLegacyVideoExtension = computed(() =>
    Boolean(videoFile.value && LEGACY_EXTENSIONS.includes(videoExtension.value))
);

const previewTargetPath = computed(() => {
    const title = sanitizedTitle.value;
    const year = form.year || 2024;
    if (form.type === 'movie') {
        return `movies/${title} (${year})/${title} (${year}).${videoExtension.value}`;
    }
    if (form.type === 'adult') {
        return `adult/${title} (${year})/${title} (${year}).${videoExtension.value}`;
    }
    const folderName =
        seriesMode.value === 'existing' && selectedSeries.value?.folder_name
            ? selectedSeries.value.folder_name
            : `${title} (${year})`;
    const s = String(form.season ?? 1).padStart(2, '0');
    const e = String(form.episode ?? 1).padStart(2, '0');
    const ep = form.episodeTitle?.trim() ? ` - ${form.episodeTitle.trim()}` : '';
    return `shows/${folderName}/Season ${s}/${title} - S${s}E${e}${ep}.${videoExtension.value}`;
});

const previewSubtitlePath = computed(() => {
    if (!subtitleFile.value) return '';
    const subExt = subtitleFile.value.name.split('.').pop()?.toLowerCase() || 'srt';
    const lang = form.subtitleLanguage || 'es';
    const base = previewTargetPath.value.replace(/\.[^.]+$/, '');
    return `${base}.${lang}.${subExt}`;
});

function formatBytes(bytes) {
    if (!bytes) return '0 B';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    const i = Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), units.length - 1);
    return `${(bytes / Math.pow(1024, i)).toFixed(i >= 2 ? 2 : 0)} ${units[i]}`;
}

function formatSeriesOptionLabel(series) {
    const yearPart = series.year ? ` (${series.year})` : '';
    const sourcePart = series.source === 'r2' ? ' · En R2' : '';
    return `${series.title}${yearPart}${sourcePart}`;
}

function resetSeriesEpisodesState() {
    seriesEpisodesState.loading = false;
    seriesEpisodesState.folderName = '';
    seriesEpisodesState.r2Episodes = [];
    seriesEpisodesState.jellyfinEpisodes = [];
    seriesEpisodesState.pendingR2Episodes = [];
    seriesEpisodesState.nextSeason = 1;
    seriesEpisodesState.nextEpisode = 1;
}

async function fetchSeriesEpisodesInfo(series, options = { applyNext: true }) {
    if (!series?.folder_name) {
        resetSeriesEpisodesState();
        return;
    }

    const targetFolder = series.folder_name;
    seriesEpisodesState.loading = true;
    seriesEpisodesState.folderName = targetFolder;

    try {
        const { data } = await api.get('/admin/media/series/episodes', {
            params: {
                folder_name: targetFolder,
                ...(series.jellyfin_item_id ? { jellyfin_item_id: series.jellyfin_item_id } : {}),
            },
        });

        // Evitar condición de carrera si el admin cambió de serie mientras cargaba
        if (selectedSeries.value?.folder_name !== targetFolder) {
            return;
        }

        const payload = data.data || {};
        seriesEpisodesState.r2Episodes = Array.isArray(payload.r2_episodes) ? payload.r2_episodes : [];
        seriesEpisodesState.jellyfinEpisodes = Array.isArray(payload.jellyfin_episodes) ? payload.jellyfin_episodes : [];
        seriesEpisodesState.pendingR2Episodes = Array.isArray(payload.pending_r2_episodes) ? payload.pending_r2_episodes : [];
        seriesEpisodesState.nextSeason = Number(payload.next_season) || 1;
        seriesEpisodesState.nextEpisode = Number(payload.next_episode) || 1;

        if (options.applyNext !== false) {
            form.season = seriesEpisodesState.nextSeason;
            form.episode = seriesEpisodesState.nextEpisode;
        }
    } catch {
        // Silencioso: no bloquear el formulario si falla la consulta de diagnóstico
    } finally {
        if (seriesEpisodesState.folderName === targetFolder) {
            seriesEpisodesState.loading = false;
        }
    }
}

function applySelectedSeries(series, options = { preserveEpisode: false }) {
    if (!series) return;
    selectedSeriesId.value = series.id;
    seriesMode.value = 'existing';
    form.title = series.title;
    form.year = series.year || new Date().getFullYear();
    fetchSeriesEpisodesInfo(series, { applyNext: !options.preserveEpisode });
}

function upsertAvailableSeries(series) {
    if (!series?.id) return;
    const key = series.folder_name?.toLowerCase();
    const index = availableSeries.value.findIndex(
        (item) => item.id === series.id || (key && item.folder_name?.toLowerCase() === key)
    );
    if (index >= 0) {
        availableSeries.value[index] = { ...availableSeries.value[index], ...series };
    } else {
        availableSeries.value.push(series);
    }
    availableSeries.value.sort((a, b) => a.title.localeCompare(b.title, 'es', { sensitivity: 'base' }));
}

function findMatchingAvailableSeries(title, year = null) {
    const normalized = (title || '').trim().toLowerCase();
    if (!normalized) return null;

    const exactMatches = availableSeries.value.filter(
        (s) => s.title.trim().toLowerCase() === normalized
    );
    if (exactMatches.length === 0) return null;
    if (year) {
        const yearMatch = exactMatches.find((s) => Number(s.year) === Number(year));
        if (yearMatch) return yearMatch;
    }
    return exactMatches[0];
}

function selectUploadType(nextType) {
    if (form.type === nextType) return;
    const prevType = form.type;
    form.type = nextType;

    if (nextType === 'show') {
        if (availableSeries.value.length === 0) {
            seriesMode.value = 'new';
            selectedSeriesId.value = '';
        } else if (selectedSeries.value) {
            applySelectedSeries(selectedSeries.value);
        } else {
            const matched = findMatchingAvailableSeries(form.title, form.year);
            if (matched) {
                applySelectedSeries(matched);
            } else {
                seriesMode.value = 'existing';
                selectedSeriesId.value = '';
                form.title = '';
            }
        }
    } else if (prevType === 'show') {
        if (selectedSeries.value && form.title === selectedSeries.value.title) {
            form.title = '';
        }
    }
}

async function switchToNewSeriesMode() {
    seriesMode.value = 'new';
    selectedSeriesId.value = '';
    resetSeriesEpisodesState();
    form.title = '';
    form.year = new Date().getFullYear();
    form.season = 1;
    form.episode = 1;
    await nextTick();
    newSeriesTitleInputRef.value?.focus();
}

function switchToExistingSeriesMode() {
    if (availableSeries.value.length === 0) return;
    seriesMode.value = 'existing';
    if (selectedSeries.value) {
        applySelectedSeries(selectedSeries.value);
    } else {
        form.title = '';
    }
}

async function onSeriesSelectChange(event) {
    const value = event.target.value;
    if (value === '__create_new__') {
        await switchToNewSeriesMode();
        return;
    }
    const found = availableSeries.value.find((s) => s.id === value);
    if (found) {
        applySelectedSeries(found);
    } else {
        selectedSeriesId.value = '';
        form.title = '';
    }
}

async function fetchAvailableSeries() {
    loadingSeries.value = true;
    try {
        const { data } = await api.get('/admin/media/series');
        const list = Array.isArray(data.data) ? data.data : [];
        availableSeries.value = list;

        if (list.length === 0) {
            seriesMode.value = 'new';
            selectedSeriesId.value = '';
            return;
        }

        if (selectedSeriesId.value) {
            const refreshed = list.find((s) => s.id === selectedSeriesId.value);
            if (refreshed) {
                applySelectedSeries(refreshed, { preserveEpisode: true });
            } else {
                selectedSeriesId.value = '';
                resetSeriesEpisodesState();
            }
        } else if (form.type === 'show' && seriesMode.value === 'new' && !form.title?.trim()) {
            seriesMode.value = 'existing';
        }
    } catch {
        // Fallback silencioso a las series del catálogo ya cargado
        if (availableSeries.value.length === 0 && catalogItems.value.length > 0) {
            availableSeries.value = catalogItems.value
                .filter((item) => item.type === 'Series')
                .map((item) => {
                    const sanitized = (item.title || '').trim().replace(/[\/\\:*?"<>|]/g, '');
                    const folderName = item.year ? `${sanitized} (${item.year})` : sanitized;
                    return {
                        id: `shows/${folderName}`,
                        jellyfin_item_id: item.jellyfin_item_id,
                        title: item.title,
                        year: item.year,
                        folder_name: folderName,
                        poster_url: item.metadata?.PrimaryImageUrl || item.metadata?.BackdropImageUrl || null,
                        is_adult: !!item.is_adult,
                        source: 'catalog',
                    };
                });
        }
        if (availableSeries.value.length === 0) {
            seriesMode.value = 'new';
        }
    } finally {
        loadingSeries.value = false;
    }
}

async function createNewSeries() {
    const cleanTitle = (form.title || '').trim();
    const year = Number(form.year);

    if (!cleanTitle || !year) {
        Toast.fire({ icon: 'warning', title: 'Ingresa el nombre y el año de estreno de la serie.' });
        return;
    }

    creatingSeries.value = true;
    try {
        const { data } = await api.post('/admin/media/series', {
            title: cleanTitle,
            year,
        });
        const created = data.data;
        if (created) {
            upsertAvailableSeries(created);
            applySelectedSeries(created);
        }
        Toast.fire({
            icon: 'success',
            title: data.message || `Serie "${cleanTitle}" creada y seleccionada.`,
        });
    } catch (error) {
        const msg = error.response?.data?.message || 'No se pudo crear la serie en Cloudflare R2.';
        DarkSwal.fire('Error al crear serie', msg, 'error');
    } finally {
        creatingSeries.value = false;
    }
}

function inferMetadataFromFilename(filename) {
    const nameWithoutExt = filename.replace(/\.[^.]+$/, '').trim();
    const keepSelectedSeries = form.type === 'show' && seriesMode.value === 'existing' && Boolean(selectedSeries.value);

    // Detectar patrón de serie con nombre (ej. Breaking.Bad.S01E02.Pilot o The Mask 1x01 The Terrible Twos)
    const seriesMatch = nameWithoutExt.match(
        /^(.+?)[\s._-]+(?:S(\d{1,2})E(\d{1,3})|(\d{1,2})x(\d{1,3}))(?:[\s._-]+(.+))?$/i
    );
    const bareEpisodeMatch = !seriesMatch
        ? nameWithoutExt.match(/^(?:S(\d{1,2})E(\d{1,3})|(\d{1,2})x(\d{1,3}))(?:[\s._-]+(.+))?$/i)
        : null;
    const spanishEpisodeMatch =
        !seriesMatch && !bareEpisodeMatch && keepSelectedSeries
            ? nameWithoutExt.match(/(?:cap[ií]tulo|cap\.?|episodio|ep\.?)\s*#?(\d{1,3})/i)
            : null;

    const yearMatch = nameWithoutExt.match(/\(?(19\d{2}|20\d{2})\)?/);
    const inferredYear = yearMatch ? parseInt(yearMatch[1], 10) : null;

    if (seriesMatch) {
        const inferredTitle = seriesMatch[1].replace(/[._]+/g, ' ').replace(/\(\d{4}\)/, '').trim();
        form.type = 'show';
        form.season = parseInt(seriesMatch[2] || seriesMatch[4], 10);
        form.episode = parseInt(seriesMatch[3] || seriesMatch[5], 10);
        if (seriesMatch[6]) {
            form.episodeTitle = seriesMatch[6].replace(/[._]+/g, ' ').trim();
        }

        const existingMatch = findMatchingAvailableSeries(inferredTitle, inferredYear);
        if (existingMatch) {
            applySelectedSeries(existingMatch, { preserveEpisode: true });
        } else if (!keepSelectedSeries) {
            seriesMode.value = 'new';
            selectedSeriesId.value = '';
            resetSeriesEpisodesState();
            form.title = inferredTitle;
            if (inferredYear) {
                form.year = inferredYear;
            }
        }
        return;
    }

    if (bareEpisodeMatch && form.type === 'show') {
        form.season = parseInt(bareEpisodeMatch[1] || bareEpisodeMatch[3], 10);
        form.episode = parseInt(bareEpisodeMatch[2] || bareEpisodeMatch[4], 10);
        if (bareEpisodeMatch[5]) {
            form.episodeTitle = bareEpisodeMatch[5].replace(/[._]+/g, ' ').trim();
        }
        return;
    }

    if (spanishEpisodeMatch) {
        form.episode = parseInt(spanishEpisodeMatch[1], 10);
        return;
    }

    // Si ya hay una serie seleccionada en la pestaña Serie, no sobrescribir el título/año con el nombre del archivo
    if (keepSelectedSeries) {
        return;
    }

    if (inferredYear) {
        form.year = inferredYear;
    }

    const cleanedTitle = nameWithoutExt
        .replace(/\(?(19\d{2}|20\d{2})\)?/g, '')
        .replace(/pel[ií]cula\s*completa/gi, '')
        .replace(/[-_]+/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();

    if (cleanedTitle) {
        if (form.type === 'show') {
            const existingMatch = findMatchingAvailableSeries(cleanedTitle, inferredYear);
            if (existingMatch) {
                applySelectedSeries(existingMatch);
            } else {
                seriesMode.value = 'new';
                selectedSeriesId.value = '';
                form.title = cleanedTitle;
            }
        } else {
            form.title = cleanedTitle;
        }
    }
}

function onVideoSelected(event) {
    const file = event.target.files?.[0];
    if (!file) return;
    videoFile.value = file;
    inferMetadataFromFilename(file.name);
}

function onVideoDrop(event) {
    isDraggingVideo.value = false;
    if (uploading.value) return;
    const file = event.dataTransfer?.files?.[0];
    if (!file) return;
    videoFile.value = file;
    inferMetadataFromFilename(file.name);
}

function clearVideoFile() {
    videoFile.value = null;
    if (videoInputRef.value) videoInputRef.value.value = '';
}

function onSubtitleSelected(event) {
    const file = event.target.files?.[0];
    if (!file) return;
    subtitleFile.value = file;
}

function clearSubtitleFile() {
    subtitleFile.value = null;
    if (subtitleInputRef.value) subtitleInputRef.value.value = '';
}

function putFileWithProgress(url, blob, contentType, options = {}) {
    return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest();
        activeXhr = xhr;
        const startTime = options.startTime || Date.now();
        const baseLoaded = options.baseLoaded || 0;
        const overallTotal = options.overallTotal || blob.size;

        xhr.open('PUT', url, true);
        if (contentType) {
            xhr.setRequestHeader('Content-Type', contentType);
        }

        xhr.upload.onprogress = (event) => {
            if (!event.lengthComputable) return;
            const currentLoaded = baseLoaded + event.loaded;
            uploadedBytes.value = currentLoaded;
            totalBytes.value = overallTotal;
            uploadProgress.value = Math.min(99, Math.round((currentLoaded / overallTotal) * 100));
            const elapsedSec = (Date.now() - startTime) / 1000;
            if (elapsedSec > 0.3) {
                uploadSpeedBps.value = currentLoaded / elapsedSec;
            }
        };

        xhr.onload = () => {
            activeXhr = null;
            if (xhr.status >= 200 && xhr.status < 300) {
                resolve({
                    etag: xhr.getResponseHeader('ETag') || xhr.getResponseHeader('etag') || null,
                });
            } else {
                reject(new Error(`Cloudflare R2 respondió HTTP ${xhr.status}`));
            }
        };

        xhr.onerror = () => {
            activeXhr = null;
            reject(new Error('Error de red o CORS al subir el archivo a Cloudflare R2.'));
        };

        xhr.onabort = () => {
            activeXhr = null;
            reject(new Error('CANCELLED'));
        };

        xhr.send(blob);
    });
}

function cancelUpload() {
    uploadCancelled = true;
    if (activeXhr) {
        activeXhr.abort();
    }
    if (activeMultipartContext) {
        const ctx = activeMultipartContext;
        activeMultipartContext = null;
        api.post('/admin/media/multipart/abort', {
            target_path: ctx.targetPath,
            upload_id: ctx.uploadId,
        }).catch(() => {});
    }
}

async function uploadLargeFileMultipart(basePayload, file, videoContentType) {
    uploadStage.value = 'presigning';
    stageMessage.value = 'Iniciando sesión Multipart 4K en Cloudflare R2...';

    const { data: init } = await api.post('/admin/media/multipart/initiate', {
        ...basePayload,
        filename: `${sanitizedTitle.value} (${form.year}).${videoExtension.value}`,
        content_type: videoContentType,
        file_size: file.size,
    });

    const partSize = init.part_size || 50 * 1024 * 1024;
    const totalParts = init.parts_count || Math.ceil(file.size / partSize);
    activeMultipartContext = {
        targetPath: init.target_path,
        uploadId: init.upload_id,
    };

    const completedParts = [];
    const uploadStartTime = Date.now();
    uploadStage.value = 'uploading';

    for (let partNumber = 1; partNumber <= totalParts; partNumber++) {
        if (uploadCancelled) {
            throw new Error('CANCELLED');
        }

        const start = (partNumber - 1) * partSize;
        const end = Math.min(start + partSize, file.size);
        const chunk = file.slice(start, end);

        stageMessage.value = `Subiendo "${form.title}" (bloque ${partNumber} de ${totalParts})...`;

        const { data: signedPart } = await api.post('/admin/media/multipart/presign-part', {
            target_path: init.target_path,
            upload_id: init.upload_id,
            part_number: partNumber,
            expires_in_minutes: 60,
        });

        const { etag } = await putFileWithProgress(signedPart.upload_url, chunk, null, {
            startTime: uploadStartTime,
            baseLoaded: start,
            overallTotal: file.size,
        });

        if (!etag) {
            throw new Error(
                'Cloudflare R2 no expuso la cabecera ETag en CORS. Agrega "ETag" en ExposeHeaders de la política CORS del bucket R2.'
            );
        }

        completedParts.push({
            part_number: partNumber,
            etag,
        });
    }

    uploadStage.value = 'notifying';
    uploadProgress.value = 100;
    stageMessage.value = 'Ensamblando archivo 4K en Cloudflare R2 y notificando a Jellyfin...';

    await api.post('/admin/media/multipart/complete', {
        target_path: init.target_path,
        upload_id: init.upload_id,
        title: form.title.trim(),
        parts: completedParts,
    });

    activeMultipartContext = null;

    return init.target_path;
}

async function startUploadFlow() {
    if (!videoFile.value) return;

    // Prevenir sobrescritura accidental si el episodio (Temporada/Episodio) ya existe en R2 o Jellyfin
    if (form.type === 'show' && seriesMode.value === 'existing' && selectedSeries.value) {
        const targetCode = `S${String(form.season ?? 1).padStart(2, '0')}E${String(form.episode ?? 1).padStart(2, '0')}`;
        const alreadyExistsInR2 = seriesEpisodesState.r2Episodes.some((ep) => ep.code === targetCode);
        const alreadyExistsInJf = seriesEpisodesState.jellyfinEpisodes.some(
            (ep) => Number(ep.season) === Number(form.season) && Number(ep.episode) === Number(form.episode)
        );

        if (alreadyExistsInR2 || alreadyExistsInJf) {
            const confirmOverwrite = await DarkSwal.fire({
                title: `El episodio ${targetCode} ya existe`,
                text: `Ya hay un archivo para ${selectedSeries.value.title} (${targetCode}). ¿Deseas reemplazarlo o prefieres cambiar el número de episodio?`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: `Sí, sobrescribir ${targetCode}`,
                cancelButtonText: 'Cancelar y cambiar número',
            });
            if (!confirmOverwrite.isConfirmed) {
                return;
            }
        }
    }

    stopCountdown();
    uploadCancelled = false;
    activeMultipartContext = null;
    uploading.value = true;
    uploadStage.value = 'presigning';
    stageMessage.value = 'Solicitando URL prefirmada a Laravel (Cloudflare R2)...';
    uploadProgress.value = 2;
    uploadedBytes.value = 0;
    totalBytes.value = videoFile.value.size;
    uploadSpeedBps.value = 0;

    try {
        const currentSeriesItemId =
            form.type === 'show' && seriesMode.value === 'existing'
                ? selectedSeries.value?.jellyfin_item_id || null
                : null;

        const basePayload = {
            type: form.type,
            title: form.title.trim(),
            year: Number(form.year),
            expires_in_minutes: 120,
            ...(form.type === 'show'
                ? {
                      season: Number(form.season),
                      episode: Number(form.episode),
                      episode_title: form.episodeTitle?.trim() || null,
                      series_folder:
                          seriesMode.value === 'existing' ? selectedSeries.value?.folder_name || null : null,
                  }
                : {}),
        };

        const videoContentType = videoFile.value.type || (videoExtension.value === 'mp4' ? 'video/mp4' : 'application/octet-stream');
        let uploadedTargetPath = '';
        let alreadyNotifiedJellyfin = false;

        if (videoFile.value.size >= MULTIPART_THRESHOLD) {
            uploadedTargetPath = await uploadLargeFileMultipart(basePayload, videoFile.value, videoContentType);
            alreadyNotifiedJellyfin = true;
        } else {
            // 1. Solicitar Presigned URL para el video
            const { data: presign } = await api.post('/admin/media/presigned-upload-url', {
                ...basePayload,
                filename: `${sanitizedTitle.value} (${form.year}).${videoExtension.value}`,
                content_type: videoContentType,
            });

            // 2. Subir video directo a Cloudflare R2
            uploadStage.value = 'uploading';
            stageMessage.value = `Subiendo "${form.title}" directo a Cloudflare R2...`;
            await putFileWithProgress(presign.upload_url, videoFile.value, presign.headers?.['Content-Type'] || videoContentType);
            uploadedTargetPath = presign.target_path;
        }

        // 2b. Si adjuntó subtítulo, subirlo también a la misma carpeta
        if (subtitleFile.value) {
            stageMessage.value = 'Subiendo archivo de subtítulos a Cloudflare R2...';
            const subExt = subtitleFile.value.name.split('.').pop()?.toLowerCase() || 'srt';
            const subMime = subExt === 'vtt' ? 'text/vtt' : 'application/x-subrip';
            const { data: subPresign } = await api.post('/admin/media/presigned-upload-url', {
                ...basePayload,
                filename: `subtitle.${subExt}`,
                content_type: subMime,
                subtitle_language: form.subtitleLanguage,
            });
            await putFileWithProgress(subPresign.upload_url, subtitleFile.value, subPresign.headers?.['Content-Type'] || subMime);
        }

        // 3. Notificar finalización a Laravel -> POST /Library/Refresh (+ refresco dirigido de la serie)
        if (!alreadyNotifiedJellyfin || subtitleFile.value) {
            uploadProgress.value = 100;
            uploadStage.value = 'notifying';
            stageMessage.value = 'Subida completada. Notificando escaneo a Jellyfin...';

            await api.post('/admin/media/notify-upload-complete', {
                target_path: uploadedTargetPath,
                title: form.title.trim(),
                ...(currentSeriesItemId ? { series_item_id: currentSeriesItemId } : {}),
            });
        }

        lastUploadedTargetPath = uploadedTargetPath;
        lastUploadedTitle = form.title.trim();
        lastUploadedSeriesItemId = currentSeriesItemId;
        midCountdownRefreshSent = false;

        Toast.fire({
            icon: 'success',
            title: 'Video subido a R2. Escaneo de Jellyfin iniciado.',
        });

        // Si se subió una serie nueva, registrarla en el selector y preparar el siguiente episodio
        if (form.type === 'show') {
            if (seriesMode.value === 'new') {
                const folderName = `${sanitizedTitle.value} (${Number(form.year)})`;
                const newSeriesEntry = {
                    id: `shows/${folderName}`,
                    jellyfin_item_id: null,
                    title: form.title.trim(),
                    year: Number(form.year),
                    folder_name: folderName,
                    poster_url: null,
                    is_adult: false,
                    source: 'r2',
                };
                upsertAvailableSeries(newSeriesEntry);
                applySelectedSeries(newSeriesEntry, { preserveEpisode: true });
            }
            form.episode = (Number(form.episode) || 1) + 1;
            form.episodeTitle = '';
            if (selectedSeries.value) {
                fetchSeriesEpisodesInfo(selectedSeries.value, { applyNext: false });
            }
        }

        // 4. Iniciar cuenta regresiva de 45s: a los 33s dispara refresco Jellyfin (tras expirar caché Rclone 30s) y a los 45s sincroniza
        clearVideoFile();
        clearSubtitleFile();
        startAutoSyncCountdown(45);
    } catch (error) {
        if (activeMultipartContext) {
            const ctx = activeMultipartContext;
            activeMultipartContext = null;
            api.post('/admin/media/multipart/abort', {
                target_path: ctx.targetPath,
                upload_id: ctx.uploadId,
            }).catch(() => {});
        }
        if (error?.message === 'CANCELLED') {
            uploadStage.value = 'idle';
            stageMessage.value = '';
            Toast.fire({ icon: 'info', title: 'Subida cancelada.' });
        } else {
            uploadStage.value = 'error';
            const msg = error.response?.data?.message || error.message || 'Ocurrió un error durante la subida.';
            stageMessage.value = msg;
            DarkSwal.fire('Error en la subida', msg, 'error');
        }
    } finally {
        uploading.value = false;
    }
}

function stopCountdown() {
    if (countdownTimerId) {
        clearInterval(countdownTimerId);
        countdownTimerId = null;
    }
    autoSyncCountdown.value = 0;
}

function startAutoSyncCountdown(seconds) {
    stopCountdown();
    uploadStage.value = 'waiting_sync';
    stageMessage.value = 'Video en Cloudflare R2. Esperando a que Rclone y Jellyfin detecten el archivo...';
    autoSyncCountdown.value = seconds;

    countdownTimerId = setInterval(async () => {
        autoSyncCountdown.value -= 1;

        // A 12s del final, disparar escaneo en Jellyfin (cuando la caché Rclone ya expiró) para darle tiempo de indexar
        if (autoSyncCountdown.value === 12 && !midCountdownRefreshSent && lastUploadedTargetPath) {
            midCountdownRefreshSent = true;
            stageMessage.value = 'Disparando escaneo en Jellyfin para indexar el nuevo episodio...';
            api.post('/admin/media/notify-upload-complete', {
                target_path: lastUploadedTargetPath,
                title: lastUploadedTitle || null,
                ...(lastUploadedSeriesItemId ? { series_item_id: lastUploadedSeriesItemId } : {}),
            }).catch(() => {});
        }

        if (autoSyncCountdown.value <= 0) {
            stopCountdown();
            await triggerImmediateSync();
        }
    }, 1000);
}

async function rescanSelectedSeries() {
    if (!selectedSeries.value) return;
    await handleSyncCatalog(true, selectedSeries.value.jellyfin_item_id || null);
}

async function triggerImmediateSync() {
    stopCountdown();
    uploadStage.value = 'syncing';
    stageMessage.value = 'Refrescando Jellyfin y sincronizando catálogo en PostgreSQL...';

    const ok = await handleSyncCatalog(true, lastUploadedSeriesItemId);
    if (ok) {
        uploadStage.value = 'done';
        if (form.type === 'show' && seriesEpisodesState.pendingR2Episodes.length > 0) {
            stageMessage.value =
                'El archivo ya está en Cloudflare R2, pero Jellyfin aún no lo detecta (posible caché Rclone).';
        } else {
            stageMessage.value = '¡Listo! Catálogo sincronizado. Tu contenido ya está disponible en VideoTV.';
        }
    } else {
        uploadStage.value = 'error';
        stageMessage.value = 'La subida a R2 terminó, pero falló la sincronización automática. Intenta sincronizar manualmente.';
    }
}

async function fetchAdminCatalog() {
    loadingCatalog.value = true;
    try {
        const { data } = await api.get('/admin/media/catalog');
        catalogItems.value = data.data || [];
        counts.movies = data.counts?.movies ?? 0;
        counts.series = data.counts?.series ?? 0;
        counts.adult = data.counts?.adult ?? 0;
        counts.total = data.counts?.total ?? catalogItems.value.length;
    } catch (error) {
        if (error.response?.status === 403) {
            DarkSwal.fire('Acceso restringido', 'Solo las cuentas administradoras pueden acceder a este módulo.', 'warning');
            router.push('/browse');
        }
    } finally {
        loadingCatalog.value = false;
    }
}

async function handleSyncCatalog(refreshJellyfin = true, seriesItemId = null) {
    syncingCatalog.value = true;
    try {
        const targetSeriesId = seriesItemId || selectedSeries.value?.jellyfin_item_id || null;
        const { data } = await api.post('/admin/media/sync-catalog', {
            refresh_jellyfin: refreshJellyfin,
            ...(targetSeriesId ? { series_item_id: targetSeriesId } : {}),
        });
        catalogItems.value = data.data || [];
        counts.movies = data.counts?.movies ?? 0;
        counts.series = data.counts?.series ?? 0;
        counts.adult = data.counts?.adult ?? 0;
        counts.total = data.counts?.total ?? catalogItems.value.length;
        await fetchAvailableSeries();
        if (selectedSeries.value) {
            await fetchSeriesEpisodesInfo(selectedSeries.value, { applyNext: false });
        }
        await refreshExpandedCatalogSeries();
        Toast.fire({
            icon: 'success',
            title: `Catálogo sincronizado (${counts.total} títulos)`,
        });
        return true;
    } catch (error) {
        const msg = error.response?.data?.message || 'No se pudo sincronizar el catálogo con Jellyfin.';
        Toast.fire({ icon: 'error', title: msg });
        return false;
    } finally {
        syncingCatalog.value = false;
    }
}

async function toggleAdultFlag(item) {
    const nextValue = !item.is_adult;
    try {
        const { data } = await api.patch(`/admin/media/catalog/${item.jellyfin_item_id}`, {
            is_adult: nextValue,
        });
        item.is_adult = !!data.data?.is_adult;
        if (data.counts) {
            counts.movies = data.counts.movies ?? counts.movies;
            counts.series = data.counts.series ?? counts.series;
            counts.adult = data.counts.adult ?? counts.adult;
            counts.total = data.counts.total ?? counts.total;
        }
        Toast.fire({
            icon: 'success',
            title: data.message || (item.is_adult ? 'Marcado como Adultos +18' : 'Movido al catálogo estándar'),
        });
    } catch (error) {
        DarkSwal.fire('Error', error.response?.data?.message || 'No se pudo actualizar la clasificación +18.', 'error');
    }
}

function resolveCatalogSeriesFolder(item) {
    if (item?.folder_name) {
        return item.folder_name;
    }
    const rawPath = item?.metadata?.Path;
    if (typeof rawPath === 'string') {
        const match = rawPath.replace(/\\/g, '/').match(/(?:^|\/)shows\/([^/]+)/i);
        if (match?.[1]) {
            return match[1].trim();
        }
    }
    const cleanTitle = (item?.title || '').trim().replace(/[\/\\:*?"<>|]/g, '');
    return item?.year ? `${cleanTitle} (${item.year})` : cleanTitle;
}

async function loadCatalogSeriesEpisodes(item) {
    if (!item?.jellyfin_item_id) return;
    const seriesId = item.jellyfin_item_id;
    const folderName = resolveCatalogSeriesFolder(item);

    catalogSeriesEpisodes[seriesId] = {
        ...(catalogSeriesEpisodes[seriesId] || {}),
        loading: true,
        folderName,
    };

    try {
        const { data } = await api.get('/admin/media/series/episodes', {
            params: {
                folder_name: folderName,
                jellyfin_item_id: seriesId,
            },
        });
        const payload = data.data || {};
        catalogSeriesEpisodes[seriesId] = {
            loading: false,
            folderName: payload.folder_name || folderName,
            episodes: Array.isArray(payload.managed_episodes) ? payload.managed_episodes : [],
            nextSeason: Number(payload.next_season) || 1,
            nextEpisode: Number(payload.next_episode) || 1,
        };
    } catch {
        catalogSeriesEpisodes[seriesId] = {
            loading: false,
            folderName,
            episodes: [],
            nextSeason: 1,
            nextEpisode: 1,
        };
        Toast.fire({ icon: 'error', title: 'No se pudieron cargar los episodios de esta serie.' });
    }
}

async function toggleCatalogSeriesEpisodes(item) {
    const seriesId = item.jellyfin_item_id;
    const nextOpen = !expandedSeriesIds[seriesId];
    expandedSeriesIds[seriesId] = nextOpen;
    if (nextOpen) {
        await loadCatalogSeriesEpisodes(item);
    }
}

async function refreshExpandedCatalogSeries() {
    const openSeries = catalogItems.value.filter(
        (item) => item.type === 'Series' && expandedSeriesIds[item.jellyfin_item_id]
    );
    await Promise.all(openSeries.map((item) => loadCatalogSeriesEpisodes(item)));
}

function prepareUploadForSeries(item) {
    const folderName = resolveCatalogSeriesFolder(item);
    form.type = 'show';
    const existing =
        availableSeries.value.find((s) => s.jellyfin_item_id === item.jellyfin_item_id) ||
        availableSeries.value.find((s) => s.folder_name?.toLowerCase() === folderName.toLowerCase());

    if (existing) {
        applySelectedSeries(existing);
    } else {
        const entry = {
            id: `shows/${folderName}`,
            jellyfin_item_id: item.jellyfin_item_id,
            title: item.title,
            year: item.year,
            folder_name: folderName,
            poster_url: item.metadata?.PrimaryImageUrl || item.metadata?.BackdropImageUrl || null,
            is_adult: !!item.is_adult,
            source: 'catalog',
        };
        upsertAvailableSeries(entry);
        applySelectedSeries(entry);
    }

    window.scrollTo({ top: 0, behavior: 'smooth' });
    Toast.fire({ icon: 'info', title: `Serie "${item.title}" lista para subir episodio.` });
}

function escapeHtmlAttr(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/"/g, '&quot;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;');
}

async function openRenameEpisodeModal(seriesItem, ep) {
    const folderName = resolveCatalogSeriesFolder(seriesItem);
    const defaultEpTitle =
        ep.title && !/^Episodio\s+\d+$/i.test(ep.title) && ep.title !== ep.filename.replace(/\.[^.]+$/, '')
            ? ep.title
            : '';

    const { value: formValues } = await DarkSwal.fire({
        title: `Editar episodio (${ep.code || ep.filename})`,
        html: `
            <div class="text-start">
                <div class="small text-secondary mb-3 text-break">
                    Archivo actual en R2: <code>${escapeHtmlAttr(ep.r2_path)}</code>
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label class="form-label small text-secondary mb-1">Temporada</label>
                        <input id="swal-ep-season" type="number" min="0" max="99" class="form-control bg-dark text-white border-secondary" value="${Number(ep.season ?? 1)}" />
                    </div>
                    <div class="col-6">
                        <label class="form-label small text-secondary mb-1">Episodio</label>
                        <input id="swal-ep-number" type="number" min="1" max="999" class="form-control bg-dark text-white border-secondary" value="${Number(ep.episode ?? 1)}" />
                    </div>
                </div>
                <div>
                    <label class="form-label small text-secondary mb-1">Título del episodio (opcional)</label>
                    <input id="swal-ep-title" type="text" class="form-control bg-dark text-white border-secondary" placeholder="Ej: Pilot" value="${escapeHtmlAttr(defaultEpTitle)}" />
                </div>
            </div>
        `,
        showCancelButton: true,
        confirmButtonText: 'Guardar cambios en R2',
        cancelButtonText: 'Cancelar',
        preConfirm: () => {
            const season = parseInt(document.getElementById('swal-ep-season')?.value, 10);
            const episode = parseInt(document.getElementById('swal-ep-number')?.value, 10);
            const episodeTitle = (document.getElementById('swal-ep-title')?.value || '').trim();
            if (isNaN(season) || season < 0 || season > 99) {
                DarkSwal.showValidationMessage('Ingresa una temporada válida (0-99).');
                return false;
            }
            if (isNaN(episode) || episode < 1 || episode > 999) {
                DarkSwal.showValidationMessage('Ingresa un número de episodio válido (1-999).');
                return false;
            }
            return { season, episode, episodeTitle };
        },
    });

    if (!formValues) return;

    busyEpisodeKey.value = ep.key;
    try {
        const { data } = await api.patch('/admin/media/series/episodes', {
            r2_path: ep.r2_path,
            folder_name: folderName,
            series_title: seriesItem.title,
            season: formValues.season,
            episode: formValues.episode,
            episode_title: formValues.episodeTitle || null,
            series_item_id: seriesItem.jellyfin_item_id,
        });

        Toast.fire({
            icon: 'success',
            title: data.message || 'Episodio renombrado en Cloudflare R2.',
        });

        await loadCatalogSeriesEpisodes(seriesItem);
        if (selectedSeries.value?.folder_name === folderName) {
            await fetchSeriesEpisodesInfo(selectedSeries.value, { applyNext: false });
        }

        // Tras expirar la caché Rclone (30s), volver a refrescar la serie para que Jellyfin indexe el nuevo nombre
        setTimeout(() => {
            api.post('/admin/media/notify-upload-complete', {
                target_path: data.new_path || ep.r2_path,
                title: seriesItem.title,
                series_item_id: seriesItem.jellyfin_item_id,
            })
                .then(() => setTimeout(() => loadCatalogSeriesEpisodes(seriesItem), 8000))
                .catch(() => {});
        }, 32000);
    } catch (error) {
        DarkSwal.fire('No se pudo editar', error.response?.data?.message || 'Error al renombrar episodio en R2.', 'error');
    } finally {
        busyEpisodeKey.value = '';
    }
}

async function confirmDeleteEpisode(seriesItem, ep) {
    const folderName = resolveCatalogSeriesFolder(seriesItem);
    const result = await DarkSwal.fire({
        title: `¿Eliminar ${ep.code || 'este episodio'} de Cloudflare R2?`,
        html: `
            <p class="small text-secondary mb-2">
                Esta acción elimina permanentemente el archivo de video (y sus subtítulos asociados) en Cloudflare R2 y solicita a Jellyfin actualizar la serie.
            </p>
            <code class="d-block small text-warning text-break">${escapeHtmlAttr(ep.r2_path)}</code>
        `,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Sí, eliminar de R2',
        cancelButtonText: 'Cancelar',
    });

    if (!result.isConfirmed) return;

    busyEpisodeKey.value = ep.key;
    try {
        const { data } = await api.delete('/admin/media/series/episodes', {
            data: {
                r2_path: ep.r2_path,
                series_item_id: seriesItem.jellyfin_item_id,
            },
        });

        Toast.fire({
            icon: 'success',
            title: data.message || 'Episodio eliminado de Cloudflare R2.',
        });

        await loadCatalogSeriesEpisodes(seriesItem);
        if (selectedSeries.value?.folder_name === folderName) {
            await fetchSeriesEpisodesInfo(selectedSeries.value, { applyNext: false });
        }

        // Tras expirar la caché Rclone (30s), volver a refrescar la serie para que Jellyfin quite el registro
        setTimeout(() => {
            api.post('/admin/media/notify-upload-complete', {
                target_path: ep.r2_path,
                title: seriesItem.title,
                series_item_id: seriesItem.jellyfin_item_id,
            })
                .then(() => setTimeout(() => loadCatalogSeriesEpisodes(seriesItem), 8000))
                .catch(() => {});
        }, 32000);
    } catch (error) {
        DarkSwal.fire('Error al eliminar', error.response?.data?.message || 'No se pudo eliminar el archivo en Cloudflare R2.', 'error');
    } finally {
        busyEpisodeKey.value = '';
    }
}

async function confirmRemoveItem(item) {
    const result = await DarkSwal.fire({
        title: `¿Quitar "${item.title}" del catálogo local?`,
        text: 'Esto elimina el registro de VideoTV (PostgreSQL), sin borrar el archivo de Cloudflare R2.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Sí, quitar',
        cancelButtonText: 'Cancelar',
    });

    if (!result.isConfirmed) return;

    try {
        await api.delete(`/admin/media/catalog/${item.jellyfin_item_id}`);
        catalogItems.value = catalogItems.value.filter((i) => i.jellyfin_item_id !== item.jellyfin_item_id);
        if (item.is_adult) {
            counts.adult = Math.max(0, counts.adult - 1);
        } else if (item.type === 'Series') {
            counts.series = Math.max(0, counts.series - 1);
        } else {
            counts.movies = Math.max(0, counts.movies - 1);
        }
        counts.total = counts.movies + counts.series + counts.adult;
        Toast.fire({ icon: 'info', title: 'Registro eliminado del catálogo local' });
    } catch {
        DarkSwal.fire('Error', 'No se pudo eliminar el registro.', 'error');
    }
}

onMounted(async () => {
    await authStore.ensureAuthenticated();
    if (!authStore.user?.is_admin) {
        router.replace('/browse');
        return;
    }
    await Promise.all([fetchAdminCatalog(), fetchAvailableSeries()]);
});

onBeforeUnmount(() => {
    stopCountdown();
    cancelUpload();
});
</script>
