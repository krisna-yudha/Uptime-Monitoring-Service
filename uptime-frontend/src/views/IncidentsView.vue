<template>
  <div class="incidents">
    <!-- Page Header -->
    <div class="page-header">
      <div class="header-title-group">
        <h1>Incidents</h1>
        <p class="header-subtitle">
          Pantau riwayat gangguan layanan, status eskalasi alert, durasi downtime, dan tindak lanjut penanganan.
        </p>
      </div>

      <div class="header-actions">
        <div class="view-toggle" role="group" aria-label="Tampilan">
          <button
            class="toggle-btn"
            :class="{ active: viewMode === 'list' }"
            @click="viewMode = 'list'"
            title="Tampilan Tabel/Daftar"
          >
            ☰ List
          </button>
          <button
            class="toggle-btn"
            :class="{ active: viewMode === 'card' }"
            @click="viewMode = 'card'"
            title="Tampilan Kartu Detail"
          >
            ▦ Card
          </button>
        </div>

        <button class="action-btn refresh-btn" @click="fetchIncidents" :disabled="loading" title="Muat ulang data">
          <span class="icon">↻</span>
          <span>{{ loading ? 'Memuat...' : 'Refresh' }}</span>
        </button>
      </div>
    </div>

    <!-- Summary KPI Cards -->
    <div class="summary-grid">
      <button
        class="summary-card summary-total"
        :class="{ active: statusFilter === '' }"
        @click="statusFilter = ''"
      >
        <div class="summary-label">Total Insiden</div>
        <div class="summary-value">{{ computedSummary.total }}</div>
        <div class="summary-sub">{{ computedSummary.ongoing }} masih berlangsung</div>
      </button>

      <button
        class="summary-card summary-open"
        :class="{ active: statusFilter === 'open' }"
        @click="statusFilter = statusFilter === 'open' ? '' : 'open'"
      >
        <div class="summary-label">Down / Open</div>
        <div class="summary-value">{{ computedSummary.open }}</div>
        <div class="summary-sub">Butuh penanganan segera</div>
      </button>

      <button
        class="summary-card summary-pending"
        :class="{ active: statusFilter === 'pending' }"
        @click="statusFilter = statusFilter === 'pending' ? '' : 'pending'"
      >
        <div class="summary-label">Ditangani</div>
        <div class="summary-value">{{ computedSummary.pending }}</div>
        <div class="summary-sub">Sedang diinvestigasi</div>
      </button>

      <button
        class="summary-card summary-resolved"
        :class="{ active: statusFilter === 'resolved' }"
        @click="statusFilter = statusFilter === 'resolved' ? '' : 'resolved'"
      >
        <div class="summary-label">Selesai</div>
        <div class="summary-value">{{ computedSummary.resolved }}</div>
        <div class="summary-sub">Layanan kembali normal</div>
      </button>

      <div class="summary-card summary-mttr">
        <div class="summary-label">Rata-rata Pemulihan</div>
        <div class="summary-value">{{ formatDurationSeconds(computedSummary.avg_duration_seconds) }}</div>
        <div class="summary-sub">MTTR insiden selesai</div>
      </div>
    </div>

    <!-- Filter & Search Toolbar -->
    <div class="toolbar-card">
      <div class="search-box">
        <span class="search-icon">🔍</span>
        <input
          v-model="searchQuery"
          type="text"
          class="search-input"
          placeholder="Cari nama monitor, URL/target, grup, PIC, atau pesan error..."
        />
        <button v-if="searchQuery" class="clear-search-btn" @click="searchQuery = ''" title="Hapus pencarian">✕</button>
      </div>

      <div class="filter-controls">
        <select v-model="statusFilter" class="filter-select" aria-label="Filter Status">
          <option value="">Semua Status</option>
          <option value="open">Down / Open</option>
          <option value="pending">Ditangani (Pending)</option>
          <option value="resolved">Selesai (Resolved)</option>
        </select>

        <select v-model="monitorFilter" class="filter-select" aria-label="Filter Monitor">
          <option value="">Semua Monitor</option>
          <option v-for="monitor in availableMonitors" :key="monitor.id" :value="monitor.id">
            {{ monitor.name }}
          </option>
        </select>

        <select v-model="typeFilter" class="filter-select" aria-label="Filter Tipe Monitor">
          <option value="">Semua Tipe</option>
          <option value="http">HTTP</option>
          <option value="https">HTTPS</option>
          <option value="tcp">TCP</option>
          <option value="ping">PING</option>
          <option value="dns">DNS</option>
          <option value="ssl">SSL</option>
        </select>

        <select v-model="sortBy" class="filter-select" aria-label="Urutkan">
          <option value="date-desc">Terbaru</option>
          <option value="date-asc">Terlama</option>
          <option value="status">Prioritas Status</option>
          <option value="duration">Durasi Terlama</option>
          <option value="name">Nama Monitor (A-Z)</option>
        </select>

        <button v-if="hasActiveFilters" class="reset-filter-btn" @click="resetFilters">
          Reset Filter
        </button>
      </div>
    </div>

    <!-- Loading / Error / Empty States -->
    <div v-if="loading" class="loading-box">
      <div class="spinner"></div>
      <span>Memuat daftar insiden...</span>
    </div>

    <div v-else-if="serverError" class="server-error">
      <h2>Server Error</h2>
      <p>Tidak dapat terhubung ke server API. Pastikan backend berjalan dengan baik.</p>
      <button @click="retryConnection" class="btn btn-primary">Coba Lagi</button>
    </div>

    <div v-else-if="displayedIncidents.length === 0" class="no-incidents">
      <h2>Tidak ada insiden ditemukan</h2>
      <p>
        {{ hasActiveFilters ? 'Tidak ada insiden yang cocok dengan filter pencarian Anda.' : 'Semua monitor berjalan normal tanpa insiden tercatat.' }}
      </p>
      <button v-if="hasActiveFilters" @click="resetFilters" class="btn btn-secondary mt-btn">
        Tampilkan Semua Insiden
      </button>
    </div>

    <!-- Incidents Content -->
    <div v-else>
      <!-- List View -->
      <div v-if="viewMode === 'list'" class="list-wrapper">
        <div class="list-header">
          <div class="col col-monitor">Monitor &amp; Target</div>
          <div class="col col-status">Status &amp; Alert</div>
          <div class="col col-timing">Waktu &amp; Durasi</div>
          <div class="col col-message">Penyebab &amp; Catatan</div>
          <div class="col col-actions">Aksi</div>
        </div>

        <ul class="incidents-list view-list">
          <li
            v-for="incident in displayedIncidents"
            :key="incident.id"
            class="incident-card"
            :class="`incident-${incident.status || 'open'}`"
          >
            <div class="list-row">
              <!-- Monitor & Target -->
              <div class="col col-monitor">
                <div class="monitor-title-line">
                  <span
                    class="live-dot"
                    :class="incident.monitor?.last_status === 'up' ? 'dot-up' : 'dot-down'"
                    :title="`Status monitor saat ini: ${(incident.monitor?.last_status || 'unknown').toUpperCase()}`"
                  ></span>
                  <span class="incident-id-pill">#{{ incident.id }}</span>
                  <router-link :to="`/incidents/${incident.id}`" class="monitor-title-link">
                    {{ incident.monitor_name || `Monitor #${incident.monitor_id}` }}
                  </router-link>
                </div>

                <div class="monitor-meta-line">
                  <span v-if="incident.monitor?.type" class="meta-chip chip-type">
                    {{ incident.monitor.type.toUpperCase() }}
                  </span>
                  <span v-if="incident.monitor?.group_name" class="meta-chip chip-group">
                    {{ incident.monitor.group_name }}
                  </span>
                  <span v-if="incident.monitor?.priority" class="meta-chip chip-priority">
                    P{{ incident.monitor.priority }}
                  </span>
                  <span v-if="incident.monitor?.target" class="target-text" :title="incident.monitor.target">
                    {{ incident.monitor.target }}
                  </span>
                </div>
              </div>

              <!-- Status & Alert -->
              <div class="col col-status">
                <div class="status-stack">
                  <span class="status-badge" :class="`status-${incident.status || 'open'}`">
                    {{ getStatusLabel(incident.status || 'open') }}
                  </span>
                  <span class="alert-pill" :class="`alert-${incident.alert_status || 'none'}`">
                    {{ getAlertStatusLabel(incident.alert_status) }}
                  </span>
                  <span v-if="incident.acknowledged_by" class="pic-label">
                    PIC: <strong>{{ incident.acknowledged_by }}</strong>
                  </span>
                </div>
              </div>

              <!-- Timing & Duration -->
              <div class="col col-timing">
                <div class="timing-row">
                  <span class="timing-label">Mulai:</span>
                  <span class="timing-val">{{ formatDateTime(incident.started_at || incident.last_check_at) }}</span>
                </div>
                <div class="timing-row">
                  <span class="timing-label">Selesai:</span>
                  <span v-if="incident.resolved_at || incident.ended_at" class="timing-val">
                    {{ formatDateTime(incident.resolved_at || incident.ended_at) }}
                  </span>
                  <span v-else class="ongoing-pill">● Berlangsung</span>
                </div>
                <div class="timing-footer">
                  <span class="duration-chip" :class="{ ongoing: !(incident.resolved_at || incident.ended_at) }">
                    ⏱ {{ getIncidentDuration(incident, nowMs) }}
                  </span>
                  <span class="relative-time">{{ formatRelativeTime(incident.started_at, nowMs) }}</span>
                </div>
              </div>

              <!-- Error Message & Notes -->
              <div class="col col-message">
                <div class="message-primary" :title="getIncidentSummaryMessage(incident)">
                  {{ getIncidentSummaryMessage(incident) }}
                </div>
                <div
                  v-if="getIncidentLatestNote(incident) && getIncidentLatestNote(incident) !== getIncidentSummaryMessage(incident)"
                  class="message-note"
                  :title="getIncidentLatestNote(incident)"
                >
                  📝 {{ getIncidentLatestNote(incident) }}
                </div>
                <div class="message-meta-chips">
                  <span class="mini-info" v-if="incident.alert_log?.length">
                    📋 {{ incident.alert_log.length }} log aktivitas
                  </span>
                  <span
                    class="mini-info mini-warn"
                    v-if="!incident.resolved && (incident.failure_count || incident.monitor?.consecutive_failures)"
                  >
                    ⚠ {{ incident.failure_count || incident.monitor?.consecutive_failures }}x gagal beruntun
                  </span>
                  <router-link :to="`/monitors/${incident.monitor_id}`" class="mini-link">
                    Lihat Monitor ↗
                  </router-link>
                </div>
              </div>

              <!-- Actions -->
              <div class="col col-actions">
                <router-link
                  :to="`/incidents/${incident.id}`"
                  class="btn btn-primary btn-sm"
                  title="Lihat Detail Lengkap Insiden"
                >
                  Detail
                </router-link>

                <button
                  v-if="incident.status !== 'pending' && incident.status !== 'resolved'"
                  class="btn btn-warning btn-sm btn-action"
                  title="Tandai Sedang Ditangani"
                  @click="openActionModal('pending', incident)"
                >
                  Ditangani
                </button>

                <button
                  v-if="incident.status !== 'resolved'"
                  class="btn btn-success btn-sm btn-action"
                  title="Tandai Selesai"
                  @click="openActionModal('resolved', incident)"
                >
                  Selesai
                </button>

                <button
                  v-if="incident.status === 'resolved'"
                  class="btn btn-secondary btn-sm btn-action"
                  title="Buka Kembali Insiden"
                  @click="openActionModal('reopen', incident)"
                >
                  Buka Lagi
                </button>

                <button
                  class="btn btn-danger btn-sm btn-action"
                  title="Hapus Data Insiden"
                  @click="openClearModal(incident)"
                >
                  Hapus
                </button>
              </div>
            </div>
          </li>
        </ul>
      </div>

      <!-- Card View -->
      <div v-else class="incidents-grid view-card">
        <div
          v-for="incident in displayedIncidents"
          :key="incident.id"
          class="grid-card"
          :class="`incident-${incident.status || 'open'}`"
        >
          <div class="grid-card-header">
            <div>
              <div class="monitor-title-line">
                <span
                  class="live-dot"
                  :class="incident.monitor?.last_status === 'up' ? 'dot-up' : 'dot-down'"
                ></span>
                <span class="incident-id-pill">#{{ incident.id }}</span>
                <router-link :to="`/incidents/${incident.id}`" class="monitor-title-link">
                  {{ incident.monitor_name || `Monitor #${incident.monitor_id}` }}
                </router-link>
              </div>
              <div class="monitor-meta-line">
                <span v-if="incident.monitor?.type" class="meta-chip chip-type">
                  {{ incident.monitor.type.toUpperCase() }}
                </span>
                <span v-if="incident.monitor?.group_name" class="meta-chip chip-group">
                  {{ incident.monitor.group_name }}
                </span>
                <span v-if="incident.monitor?.target" class="target-text">{{ incident.monitor.target }}</span>
              </div>
            </div>
            <span class="status-badge" :class="`status-${incident.status || 'open'}`">
              {{ getStatusLabel(incident.status || 'open') }}
            </span>
          </div>

          <div class="grid-card-body">
            <div class="grid-stats-mini">
              <div class="mini-stat">
                <span class="mini-stat-label">Mulai</span>
                <span class="mini-stat-val">{{ formatDateTime(incident.started_at) }}</span>
              </div>
              <div class="mini-stat">
                <span class="mini-stat-label">Durasi</span>
                <span class="mini-stat-val">{{ getIncidentDuration(incident, nowMs) }}</span>
              </div>
              <div class="mini-stat">
                <span class="mini-stat-label">Alert Status</span>
                <span class="mini-stat-val">{{ getAlertStatusLabel(incident.alert_status) }}</span>
              </div>
              <div class="mini-stat">
                <span class="mini-stat-label">PIC / Log</span>
                <span class="mini-stat-val">
                  {{ incident.acknowledged_by || '-' }} ({{ incident.alert_log?.length || 0 }} log)
                </span>
              </div>
            </div>

            <div class="message-primary">
              {{ getIncidentSummaryMessage(incident) }}
            </div>
            <div
              v-if="getIncidentLatestNote(incident) && getIncidentLatestNote(incident) !== getIncidentSummaryMessage(incident)"
              class="message-note"
            >
              📝 {{ getIncidentLatestNote(incident) }}
            </div>
          </div>

          <div class="grid-card-footer">
            <router-link :to="`/incidents/${incident.id}`" class="btn btn-primary btn-sm">
              Detail Lengkap
            </router-link>
            <button
              v-if="incident.status !== 'pending' && incident.status !== 'resolved'"
              class="btn btn-warning btn-sm"
              @click="openActionModal('pending', incident)"
            >
              Ditangani
            </button>
            <button
              v-if="incident.status !== 'resolved'"
              class="btn btn-success btn-sm"
              @click="openActionModal('resolved', incident)"
            >
              Selesai
            </button>
            <button
              v-if="incident.status === 'resolved'"
              class="btn btn-secondary btn-sm"
              @click="openActionModal('reopen', incident)"
            >
              Buka Lagi
            </button>
            <button class="btn btn-danger btn-sm" @click="openClearModal(incident)">
              Hapus
            </button>
          </div>
        </div>
      </div>
    </div>

    <!-- Action Modal -->
    <div v-if="showActionModal" class="modal-overlay" @click.self="showActionModal = false">
      <div class="modal">
        <div class="modal-header">
          <h3>{{ actionModalTitle }}</h3>
          <button class="btn btn-secondary btn-sm" @click="showActionModal = false">✖</button>
        </div>
        <div class="modal-body">
          <p v-if="actionTargetIncident" class="modal-context">
            Insiden <strong>#{{ actionTargetIncident.id }}</strong> —
            {{ actionTargetIncident.monitor_name || `Monitor #${actionTargetIncident.monitor_id}` }}
          </p>
          <label class="form-label">
            {{ actionType === 'reopen' ? 'Alasan membuka kembali (opsional)' : 'Catatan penanganan (opsional)' }}
          </label>
          <textarea
            v-model="actionMessage"
            rows="4"
            class="form-control"
            placeholder="Tambahkan catatan investigasi, akar masalah, atau tindakan perbaikan..."
          ></textarea>
        </div>
        <div class="modal-footer">
          <button class="btn btn-secondary" @click="showActionModal = false">Batal</button>
          <button class="btn btn-primary" :disabled="actionLoading" @click="confirmAction">
            {{ actionLoading ? 'Memproses...' : actionModalSubmitLabel }}
          </button>
        </div>
      </div>
    </div>

    <!-- Clear Data Modal -->
    <div v-if="showClearModal" class="modal-overlay" @click.self="showClearModal = false">
      <div class="modal">
        <div class="modal-header">
          <h3>⚠ Konfirmasi Hapus Insiden</h3>
          <button class="btn btn-secondary btn-sm" @click="showClearModal = false">✖</button>
        </div>
        <div class="modal-body">
          <p class="warning-text">
            Apakah Anda yakin ingin menghapus insiden
            <span v-if="clearTargetIncident">
              #{{ clearTargetIncident.id }} ({{ clearTargetIncident.monitor_name }})
            </span>?
          </p>
          <p class="warning-subtext">Semua log aktivitas pada insiden ini akan ikut terhapus dan tidak dapat dikembalikan.</p>
        </div>
        <div class="modal-footer">
          <button class="btn btn-secondary" @click="showClearModal = false">Batal</button>
          <button class="btn btn-danger" :disabled="clearLoading" @click="confirmClearData">
            {{ clearLoading ? 'Menghapus...' : 'Ya, Hapus Insiden' }}
          </button>
        </div>
      </div>
    </div>

    <!-- Pagination -->
    <div v-if="!loading && displayedIncidents.length > 0" class="pagination-wrapper">
      <div class="pagination-left">
        <span class="pagination-showing">
          Menampilkan {{ paginationStart }} - {{ paginationEnd }} dari {{ pagination.total }} insiden
        </span>
      </div>

      <div class="pagination-right">
        <button @click="previousPage" :disabled="pagination.current_page === 1" class="pagination-nav-btn">
          Back
        </button>

        <div class="pagination-pages">
          <button
            v-for="(p, idx) in visiblePages"
            :key="`${p}-${idx}`"
            class="pagination-page-btn"
            :class="{ active: p === pagination.current_page, dots: p === '...' }"
            :disabled="p === '...'"
            @click="gotoPage(p)"
          >
            {{ p }}
          </button>
        </div>

        <button @click="nextPage" :disabled="pagination.current_page >= pagination.last_page" class="pagination-nav-btn">
          Next
        </button>

        <div class="pagination-perpage">
          <label>Per page:</label>
          <select v-model.number="pagination.per_page" @change="changePerPage" class="perpage-select">
            <option :value="10">10</option>
            <option :value="20">20</option>
            <option :value="50">50</option>
          </select>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, onUnmounted, watch } from 'vue'
import { useMonitorStore } from '../stores/monitors'
import api from '../services/api'
import {
  formatDurationSeconds,
  getIncidentDuration,
  formatDateTime,
  formatRelativeTime,
  getStatusLabel,
  getAlertStatusLabel,
  getIncidentLatestNote,
  getIncidentSummaryMessage
} from '../utils/incidentHelpers'

const monitorStore = useMonitorStore()

const loading = ref(true)
const incidents = ref([])
const apiSummary = ref(null)
const availableMonitors = ref([])
const statusFilter = ref('')
const monitorFilter = ref('')
const typeFilter = ref('')
const searchQuery = ref('')
const sortBy = ref('date-desc')
const serverError = ref(false)
const viewMode = ref('list')
const nowMs = ref(Date.now())

let tickerId = null
let searchDebounceId = null

const pagination = ref({
  current_page: 1,
  last_page: 1,
  per_page: 10,
  total: 0
})

// Action modal state
const showActionModal = ref(false)
const actionType = ref('') // 'pending' | 'resolved' | 'reopen'
const actionIncidentId = ref(null)
const actionTargetIncident = ref(null)
const actionMessage = ref('')
const actionLoading = ref(false)

// Clear data modal state
const showClearModal = ref(false)
const clearIncidentId = ref(null)
const clearTargetIncident = ref(null)
const clearLoading = ref(false)

const hasActiveFilters = computed(() => {
  return Boolean(statusFilter.value || monitorFilter.value || typeFilter.value || searchQuery.value.trim())
})

const computedSummary = computed(() => {
  if (apiSummary.value) return apiSummary.value
  const list = incidents.value
  const resolved = list.filter(i => i.status === 'resolved')
  const durations = resolved
    .filter(i => i.duration_seconds !== null && i.duration_seconds !== undefined)
    .map(i => i.duration_seconds)

  return {
    total: pagination.value.total || list.length,
    open: list.filter(i => (i.status || 'open') === 'open').length,
    pending: list.filter(i => i.status === 'pending' || i.status === 'investigating').length,
    resolved: resolved.length,
    ongoing: list.filter(i => !i.resolved).length,
    avg_duration_seconds: durations.length > 0 ? Math.round(durations.reduce((a, b) => a + b, 0) / durations.length) : null
  }
})

const actionModalTitle = computed(() => {
  if (actionType.value === 'pending') return 'Tandai: Sedang Ditangani'
  if (actionType.value === 'resolved') return 'Tandai: Insiden Selesai'
  return 'Buka Kembali Insiden'
})

const actionModalSubmitLabel = computed(() => {
  if (actionType.value === 'pending') return 'Tandai Ditangani'
  if (actionType.value === 'resolved') return 'Tandai Selesai'
  return 'Buka Kembali'
})

const paginationStart = computed(() => {
  if (pagination.value.total === 0) return 0
  return ((pagination.value.current_page - 1) * pagination.value.per_page) + 1
})

const paginationEnd = computed(() => {
  const end = pagination.value.current_page * pagination.value.per_page
  return Math.min(end, pagination.value.total)
})

const visiblePages = computed(() => {
  const current = pagination.value.current_page
  const last = pagination.value.last_page
  const pages = []

  pages.push(1)
  for (let i = Math.max(2, current - 1); i <= Math.min(current + 1, last); i++) {
    if (!pages.includes(i)) pages.push(i)
  }
  if (current + 2 < last) {
    if (current + 2 < last - 1) pages.push('...')
    if (!pages.includes(last - 1)) pages.push(last - 1)
  }
  if (last > 1 && !pages.includes(last)) {
    pages.push(last)
  }
  return pages
})

const displayedIncidents = computed(() => {
  return [...incidents.value]
})

onMounted(async () => {
  await Promise.all([fetchIncidents(), fetchMonitors()])
  tickerId = setInterval(() => {
    nowMs.value = Date.now()
  }, 15000)
})

onUnmounted(() => {
  if (tickerId) clearInterval(tickerId)
  if (searchDebounceId) clearTimeout(searchDebounceId)
})

watch([statusFilter, monitorFilter, typeFilter, sortBy], () => {
  pagination.value.current_page = 1
  fetchIncidents()
})

watch(searchQuery, () => {
  if (searchDebounceId) clearTimeout(searchDebounceId)
  searchDebounceId = setTimeout(() => {
    pagination.value.current_page = 1
    fetchIncidents()
  }, 350)
})

function resetFilters() {
  statusFilter.value = ''
  monitorFilter.value = ''
  typeFilter.value = ''
  searchQuery.value = ''
  sortBy.value = 'date-desc'
}

async function fetchIncidents() {
  loading.value = true
  serverError.value = false

  try {
    const params = {
      page: pagination.value.current_page,
      per_page: pagination.value.per_page,
      sort: sortBy.value
    }

    if (statusFilter.value) params.status = statusFilter.value
    if (monitorFilter.value) params.monitor_id = monitorFilter.value
    if (typeFilter.value) params.type = typeFilter.value
    if (searchQuery.value.trim()) params.search = searchQuery.value.trim()

    const response = await api.incidents.getAll(params)

    if (response.data && response.data.success) {
      const responseData = response.data.data
      apiSummary.value = response.data.summary || null

      if (responseData && typeof responseData === 'object' && 'data' in responseData) {
        incidents.value = responseData.data || []
        pagination.value = {
          current_page: responseData.current_page || 1,
          last_page: responseData.last_page || 1,
          per_page: responseData.per_page || pagination.value.per_page,
          total: responseData.total || 0
        }
      } else if (Array.isArray(responseData)) {
        incidents.value = responseData
        pagination.value = {
          current_page: 1,
          last_page: 1,
          per_page: pagination.value.per_page,
          total: responseData.length
        }
      } else {
        incidents.value = []
      }
    } else {
      incidents.value = []
    }
  } catch (err) {
    console.error('Failed to load incidents:', err)
    if (err.code === 'ERR_NETWORK') {
      serverError.value = true
    } else if (err.response?.status === 500) {
      alert('Server error. Silakan cek log server Laravel untuk detail error.')
    }
    incidents.value = []
  } finally {
    loading.value = false
  }
}

async function fetchMonitors() {
  try {
    await monitorStore.fetchMonitors()
    availableMonitors.value = Array.isArray(monitorStore.monitors) ? monitorStore.monitors : []
  } catch (err) {
    console.error('Failed to load monitors:', err)
  }
}

function openActionModal(type, incident) {
  actionType.value = type
  actionIncidentId.value = incident.id
  actionTargetIncident.value = incident
  actionMessage.value = ''
  showActionModal.value = true
}

async function confirmAction() {
  if (!actionIncidentId.value || !actionType.value) return
  actionLoading.value = true

  try {
    let response
    if (actionType.value === 'pending') {
      response = await api.incidents.acknowledge(actionIncidentId.value, { note: actionMessage.value })
    } else if (actionType.value === 'resolved') {
      response = await api.incidents.resolve(actionIncidentId.value, { note: actionMessage.value })
    } else if (actionType.value === 'reopen') {
      response = await api.incidents.reopen(actionIncidentId.value, { reason: actionMessage.value || 'Dibuka kembali dari daftar insiden' })
    }

    if (response?.data && response.data.success) {
      showActionModal.value = false
      await fetchIncidents()
    } else {
      alert(response?.data?.message || 'Gagal melakukan aksi pada incident')
    }
  } catch (err) {
    console.error('Action failed:', err)
    alert(`Terjadi kesalahan: ${err.response?.data?.message || err.message}`)
  } finally {
    actionLoading.value = false
  }
}

function openClearModal(incident) {
  clearIncidentId.value = incident.id
  clearTargetIncident.value = incident
  showClearModal.value = true
}

async function confirmClearData() {
  if (!clearIncidentId.value) return
  clearLoading.value = true

  try {
    const response = await api.incidents.delete(clearIncidentId.value)
    if (response?.data && response.data.success) {
      showClearModal.value = false
      await fetchIncidents()
    } else {
      alert(response?.data?.message || 'Gagal menghapus incident')
    }
  } catch (err) {
    console.error('Clear failed:', err)
    alert(`Terjadi kesalahan: ${err.response?.data?.message || err.message}`)
  } finally {
    clearLoading.value = false
  }
}

function previousPage() {
  if (pagination.value.current_page > 1) {
    pagination.value.current_page -= 1
    fetchIncidents()
  }
}

function nextPage() {
  if (pagination.value.current_page < pagination.value.last_page) {
    pagination.value.current_page += 1
    fetchIncidents()
  }
}

function gotoPage(n) {
  if (n === '...') return
  const page = Number(n)
  if (Number.isNaN(page) || page < 1 || page === pagination.value.current_page) return
  pagination.value.current_page = page
  fetchIncidents()
}

function changePerPage() {
  pagination.value.current_page = 1
  fetchIncidents()
}

async function retryConnection() {
  serverError.value = false
  await Promise.all([fetchIncidents(), fetchMonitors()])
}
</script>

<style scoped>
.incidents {
  max-width: 1320px;
  margin: 0 auto;
  padding: 24px 20px;
}

.page-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 16px;
  flex-wrap: wrap;
  padding: 22px 24px;
  background: #ffffff;
  border-radius: 14px;
  box-shadow: 0 4px 18px rgba(15, 23, 36, 0.05);
  margin-bottom: 18px;
}

.header-title-group h1 {
  margin: 0 0 4px 0;
  font-size: 1.75rem;
  font-weight: 700;
  color: #1e293b;
}

.header-subtitle {
  margin: 0;
  font-size: 0.9rem;
  color: #64748b;
}

.header-actions {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}

.view-toggle {
  display: inline-flex;
  background: #f1f5f9;
  padding: 3px;
  border-radius: 8px;
  border: 1px solid #e2e8f0;
}

.toggle-btn {
  padding: 6px 12px;
  border: none;
  background: transparent;
  color: #475569;
  font-size: 13px;
  font-weight: 600;
  border-radius: 6px;
  cursor: pointer;
  transition: all 0.2s;
}

.toggle-btn.active {
  background: #ffffff;
  color: #1d4ed8;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.1);
}

.action-btn {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 8px 14px;
  background: #ffffff;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  font-size: 13px;
  font-weight: 600;
  color: #334155;
  cursor: pointer;
  transition: all 0.2s;
}

.action-btn:hover:not(:disabled) {
  background: #f8fafc;
  border-color: #94a3b8;
}

.action-btn:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}

/* Summary KPI Cards */
.summary-grid {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 14px;
  margin-bottom: 18px;
}

.summary-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-top: 4px solid #cbd5e1;
  border-radius: 12px;
  padding: 14px 16px;
  text-align: left;
  cursor: pointer;
  transition: all 0.2s ease;
  box-shadow: 0 2px 8px rgba(15, 23, 36, 0.04);
}

.summary-card:hover {
  transform: translateY(-2px);
  box-shadow: 0 6px 16px rgba(15, 23, 36, 0.08);
}

.summary-card.active {
  box-shadow: 0 0 0 2px rgba(59, 130, 246, 0.25);
}

.summary-total { border-top-color: #3b82f6; }
.summary-open { border-top-color: #ef4444; }
.summary-pending { border-top-color: #f59e0b; }
.summary-resolved { border-top-color: #10b981; }
.summary-mttr { border-top-color: #8b5cf6; cursor: default; }
.summary-mttr:hover { transform: none; }

.summary-label {
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.6px;
  color: #64748b;
  margin-bottom: 6px;
}

.summary-value {
  font-size: 1.5rem;
  font-weight: 800;
  color: #0f172a;
  line-height: 1.2;
}

.summary-sub {
  font-size: 12px;
  color: #64748b;
  margin-top: 4px;
}

/* Filter Toolbar */
.toolbar-card {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  align-items: center;
  justify-content: space-between;
  background: #ffffff;
  padding: 14px 18px;
  border-radius: 12px;
  border: 1px solid #e2e8f0;
  margin-bottom: 18px;
  box-shadow: 0 2px 8px rgba(15, 23, 36, 0.03);
}

.search-box {
  position: relative;
  flex: 1 1 280px;
  min-width: 220px;
}

.search-icon {
  position: absolute;
  left: 12px;
  top: 50%;
  transform: translateY(-50%);
  font-size: 14px;
  color: #94a3b8;
  pointer-events: none;
}

.search-input {
  width: 100%;
  padding: 9px 34px 9px 36px;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  font-size: 13.5px;
  color: #1e293b;
  background: #f8fafc;
  transition: all 0.2s;
}

.search-input:focus {
  outline: none;
  background: #ffffff;
  border-color: #3b82f6;
  box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.12);
}

.clear-search-btn {
  position: absolute;
  right: 8px;
  top: 50%;
  transform: translateY(-50%);
  border: none;
  background: #e2e8f0;
  color: #475569;
  width: 20px;
  height: 20px;
  border-radius: 50%;
  font-size: 11px;
  cursor: pointer;
}

.filter-controls {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
}

.filter-select {
  padding: 8px 12px;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  font-size: 13px;
  color: #334155;
  background: #ffffff;
  cursor: pointer;
}

.filter-select:focus {
  outline: none;
  border-color: #3b82f6;
}

.reset-filter-btn {
  padding: 8px 12px;
  border: 1px dashed #cbd5e1;
  background: #f8fafc;
  color: #475569;
  border-radius: 8px;
  font-size: 12.5px;
  font-weight: 600;
  cursor: pointer;
}

.reset-filter-btn:hover {
  background: #e2e8f0;
}

/* Loading / Empty / Error */
.loading-box {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 12px;
  padding: 56px 20px;
  background: #ffffff;
  border-radius: 12px;
  color: #475569;
  font-weight: 600;
}

.spinner {
  width: 32px;
  height: 32px;
  border: 3px solid #e2e8f0;
  border-top-color: #3b82f6;
  border-radius: 50%;
  animation: spin 0.8s linear infinite;
}

@keyframes spin {
  to { transform: rotate(360deg); }
}

.no-incidents,
.server-error {
  text-align: center;
  padding: 48px 24px;
  background: #ffffff;
  border-radius: 12px;
  box-shadow: 0 2px 8px rgba(0, 0, 0, 0.05);
}

.server-error {
  border-left: 4px solid #ef4444;
}

.server-error h2 { color: #dc2626; margin-bottom: 10px; }
.no-incidents h2 { color: #1e293b; margin-bottom: 8px; }
.no-incidents p, .server-error p { color: #64748b; margin: 0; }
.mt-btn { margin-top: 16px; }

/* List View */
.list-wrapper {
  background: #ffffff;
  border-radius: 12px;
  border: 1px solid #e2e8f0;
  overflow: hidden;
  box-shadow: 0 4px 16px rgba(15, 23, 36, 0.04);
}

.list-header {
  display: grid;
  grid-template-columns: 2.2fr 1.25fr 1.5fr 2.1fr 1.6fr;
  gap: 12px;
  padding: 12px 18px;
  background: #f8fafc;
  border-bottom: 2px solid #e2e8f0;
  font-size: 12px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.5px;
  color: #475569;
}

.incidents-list {
  list-style: none;
  margin: 0;
  padding: 0;
}

.incident-card {
  border-left: 5px solid #cbd5e1;
  border-bottom: 1px solid #eef2f6;
  transition: background-color 0.15s ease;
}

.incident-card:last-child {
  border-bottom: none;
}

.incident-card:hover {
  background-color: #f8fafc;
}

.incident-card.incident-open { border-left-color: #ef4444; }
.incident-card.incident-pending,
.incident-card.incident-investigating { border-left-color: #f59e0b; }
.incident-card.incident-resolved { border-left-color: #10b981; }

.list-row {
  display: grid;
  grid-template-columns: 2.2fr 1.25fr 1.5fr 2.1fr 1.6fr;
  gap: 12px;
  padding: 14px 18px;
  align-items: start;
}

.col {
  min-width: 0;
}

/* Monitor column */
.monitor-title-line {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
  margin-bottom: 6px;
}

.live-dot {
  width: 9px;
  height: 9px;
  border-radius: 50%;
  flex-shrink: 0;
}

.dot-up {
  background: #10b981;
  box-shadow: 0 0 0 3px rgba(16, 185, 129, 0.18);
}

.dot-down {
  background: #ef4444;
  box-shadow: 0 0 0 3px rgba(239, 68, 68, 0.2);
}

.incident-id-pill {
  font-size: 11px;
  font-weight: 700;
  color: #475569;
  background: #f1f5f9;
  padding: 2px 6px;
  border-radius: 5px;
}

.monitor-title-link {
  font-weight: 700;
  font-size: 14.5px;
  color: #0f172a;
  text-decoration: none;
  word-break: break-word;
}

.monitor-title-link:hover {
  color: #2563eb;
  text-decoration: underline;
}

.monitor-meta-line {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.meta-chip {
  font-size: 10.5px;
  font-weight: 700;
  padding: 2px 7px;
  border-radius: 4px;
  text-transform: uppercase;
}

.chip-type { background: #e0f2fe; color: #0369a1; }
.chip-group { background: #ede9fe; color: #6d28d9; }
.chip-priority { background: #fef3c7; color: #92400e; }

.target-text {
  font-size: 12px;
  color: #64748b;
  font-family: 'Courier New', monospace;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  max-width: 230px;
}

/* Status column */
.status-stack {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 6px;
}

.status-badge {
  display: inline-block;
  padding: 4px 10px;
  border-radius: 6px;
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.4px;
  text-transform: uppercase;
}

.status-badge.status-open { background: #fee2e2; color: #b91c1c; }
.status-badge.status-pending,
.status-badge.status-investigating { background: #fef3c7; color: #b45309; }
.status-badge.status-resolved { background: #dcfce7; color: #15803d; }

.alert-pill {
  font-size: 11px;
  font-weight: 600;
  padding: 2px 8px;
  border-radius: 12px;
  background: #f1f5f9;
  color: #475569;
}

.alert-pill.alert-critical_sent,
.alert-pill.alert-escalated { background: #fef2f2; color: #dc2626; }
.alert-pill.alert-acknowledged { background: #eff6ff; color: #1d4ed8; }
.alert-pill.alert-notified { background: #fffbeb; color: #d97706; }

.pic-label {
  font-size: 11.5px;
  color: #475569;
}

/* Timing column */
.timing-row {
  display: flex;
  gap: 6px;
  font-size: 12.5px;
  margin-bottom: 3px;
  align-items: baseline;
}

.timing-label {
  color: #64748b;
  min-width: 44px;
  font-weight: 600;
}

.timing-val {
  color: #1e293b;
}

.ongoing-pill {
  color: #dc2626;
  font-weight: 700;
  font-size: 12px;
}

.timing-footer {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  margin-top: 6px;
}

.duration-chip {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 3px 8px;
  border-radius: 6px;
  font-size: 11.5px;
  font-weight: 700;
  background: #f1f5f9;
  color: #334155;
}

.duration-chip.ongoing {
  background: #fef2f2;
  color: #b91c1c;
}

.relative-time {
  font-size: 11.5px;
  color: #94a3b8;
}

/* Message column */
.message-primary {
  font-size: 13px;
  color: #1e293b;
  line-height: 1.45;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
  word-break: break-word;
}

.message-note {
  margin-top: 5px;
  padding: 5px 8px;
  background: #f8fafc;
  border-left: 3px solid #3b82f6;
  border-radius: 4px;
  font-size: 12px;
  color: #334155;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
}

.message-meta-chips {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  margin-top: 6px;
}

.mini-info {
  font-size: 11px;
  color: #64748b;
  background: #f1f5f9;
  padding: 2px 7px;
  border-radius: 4px;
}

.mini-warn {
  background: #fef2f2;
  color: #b91c1c;
  font-weight: 600;
}

.mini-link {
  font-size: 11.5px;
  color: #2563eb;
  text-decoration: none;
  font-weight: 600;
}

.mini-link:hover {
  text-decoration: underline;
}

/* Actions column */
.col-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  justify-content: flex-end;
}

/* Card View */
.incidents-grid.view-card {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(360px, 1fr));
  gap: 16px;
}

.grid-card {
  background: #ffffff;
  border-radius: 12px;
  border: 1px solid #e2e8f0;
  border-top: 4px solid #cbd5e1;
  padding: 16px;
  display: flex;
  flex-direction: column;
  gap: 12px;
  box-shadow: 0 2px 10px rgba(15, 23, 36, 0.04);
}

.grid-card.incident-open { border-top-color: #ef4444; }
.grid-card.incident-pending,
.grid-card.incident-investigating { border-top-color: #f59e0b; }
.grid-card.incident-resolved { border-top-color: #10b981; }

.grid-card-header {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 10px;
}

.grid-stats-mini {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
  margin-bottom: 10px;
}

.mini-stat {
  background: #f8fafc;
  padding: 8px 10px;
  border-radius: 8px;
  border: 1px solid #eef2f6;
}

.mini-stat-label {
  display: block;
  font-size: 10.5px;
  font-weight: 700;
  text-transform: uppercase;
  color: #64748b;
  margin-bottom: 2px;
}

.mini-stat-val {
  font-size: 12.5px;
  font-weight: 600;
  color: #0f172a;
}

.grid-card-footer {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: auto;
  padding-top: 10px;
  border-top: 1px solid #f1f5f9;
}

/* Buttons */
.btn {
  padding: 7px 14px;
  border: none;
  border-radius: 7px;
  font-size: 13px;
  font-weight: 600;
  text-decoration: none;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  transition: all 0.2s ease;
}

.btn-sm {
  padding: 6px 10px;
  font-size: 12px;
}

.btn-primary { background: #2563eb; color: #fff; }
.btn-primary:hover:not(:disabled) { background: #1d4ed8; }
.btn-secondary { background: #64748b; color: #fff; }
.btn-secondary:hover:not(:disabled) { background: #475569; }
.btn-warning { background: #f59e0b; color: #fff; }
.btn-warning:hover:not(:disabled) { background: #d97706; }
.btn-success { background: #10b981; color: #fff; }
.btn-success:hover:not(:disabled) { background: #059669; }
.btn-danger { background: #ef4444; color: #fff; }
.btn-danger:hover:not(:disabled) { background: #dc2626; }
.btn:disabled { opacity: 0.55; cursor: not-allowed; }

/* Modals */
.modal-overlay {
  position: fixed;
  inset: 0;
  background: rgba(15, 23, 42, 0.55);
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 1000;
}

.modal {
  background: #ffffff;
  border-radius: 12px;
  max-width: 500px;
  width: 92%;
  box-shadow: 0 20px 45px rgba(0, 0, 0, 0.2);
  overflow: hidden;
}

.modal-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 16px 20px;
  border-bottom: 1px solid #e2e8f0;
}

.modal-header h3 {
  margin: 0;
  font-size: 1.05rem;
  color: #0f172a;
}

.modal-body {
  padding: 20px;
}

.modal-context {
  margin: 0 0 12px 0;
  padding: 10px 12px;
  background: #f8fafc;
  border-radius: 8px;
  font-size: 13px;
  color: #334155;
}

.form-label {
  display: block;
  margin-bottom: 6px;
  font-weight: 600;
  font-size: 13px;
  color: #334155;
}

.form-control {
  width: 100%;
  padding: 10px 12px;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  font-size: 13.5px;
  font-family: inherit;
}

.form-control:focus {
  outline: none;
  border-color: #3b82f6;
}

.modal-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
  padding: 14px 20px;
  background: #f8fafc;
  border-top: 1px solid #e2e8f0;
}

.warning-text { color: #dc2626; font-weight: 600; margin: 0 0 6px 0; }
.warning-subtext { color: #64748b; font-size: 13px; margin: 0; }

/* Pagination */
.pagination-wrapper {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-top: 18px;
  padding: 14px 18px;
  background: #ffffff;
  border-radius: 12px;
  border: 1px solid #e2e8f0;
  flex-wrap: wrap;
  gap: 12px;
}

.pagination-showing {
  font-size: 13px;
  color: #64748b;
}

.pagination-right {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.pagination-nav-btn,
.pagination-page-btn {
  padding: 6px 12px;
  background: #ffffff;
  border: 1px solid #cbd5e1;
  border-radius: 6px;
  font-size: 13px;
  color: #334155;
  cursor: pointer;
}

.pagination-page-btn.active {
  background: #2563eb;
  color: #ffffff;
  border-color: #2563eb;
  font-weight: 600;
}

.pagination-nav-btn:disabled,
.pagination-page-btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.pagination-pages {
  display: flex;
  gap: 4px;
}

.pagination-perpage {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-left: 6px;
  padding-left: 10px;
  border-left: 1px solid #e2e8f0;
  font-size: 13px;
  color: #64748b;
}

.perpage-select {
  padding: 5px 8px;
  border: 1px solid #cbd5e1;
  border-radius: 6px;
  background: #ffffff;
}

@media (max-width: 1100px) {
  .summary-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
  .list-header {
    display: none;
  }
  .list-row {
    grid-template-columns: 1fr;
    gap: 10px;
  }
  .col-actions {
    justify-content: flex-start;
  }
}

@media (max-width: 640px) {
  .incidents {
    padding: 14px;
    padding-top: 4.5rem;
  }
  .summary-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .incidents-grid.view-card {
    grid-template-columns: 1fr;
  }
}
</style>
