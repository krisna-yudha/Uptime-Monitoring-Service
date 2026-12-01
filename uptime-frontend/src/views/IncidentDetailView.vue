<template>
  <div class="incident-detail">
    <div v-if="loading" class="loading-box">
      <div class="spinner"></div>
      <span>Memuat detail lengkap insiden...</span>
    </div>

    <div v-else-if="error" class="error-view">
      <h2>Gagal Memuat Insiden</h2>
      <p>{{ error }}</p>
      <router-link to="/incidents" class="btn btn-primary">← Kembali ke Daftar Insiden</router-link>
    </div>

    <div v-else-if="incident" class="incident-content">
      <!-- Header -->
      <div class="incident-header" :class="`header-${incident.status || 'open'}`">
        <div class="header-top">
          <router-link to="/incidents" class="back-link">
            ← Kembali ke Incidents
          </router-link>

          <div class="header-badges">
            <span class="alert-badge" :class="`alert-${incident.alert_status || 'none'}`">
              🔔 {{ getAlertStatusLabel(incident.alert_status) }}
            </span>
            <span class="status-badge" :class="`status-${incident.status || 'open'}`">
              {{ getStatusLabel(incident.status || 'open') }}
            </span>
          </div>
        </div>

        <div class="header-title-row">
          <div>
            <h1>Insiden #{{ incident.id }} — {{ incident.monitor_name || `Monitor #${incident.monitor_id}` }}</h1>
            <p class="header-summary-text">
              {{ incident.resolved ? 'Insiden telah selesai' : 'Insiden sedang berlangsung' }}
              • Mulai {{ formatRelativeTime(incident.started_at, nowMs) }}
              <span v-if="incident.acknowledged_by"> • PIC: <strong>{{ incident.acknowledged_by }}</strong></span>
            </p>
          </div>
          <button class="btn-refresh-header" @click="fetchIncident" title="Muat ulang detail insiden">
            ↻ Refresh
          </button>
        </div>

        <div class="monitor-info">
          <router-link :to="`/monitors/${incident.monitor_id}`" class="monitor-link">
            <strong>Monitor:</strong> {{ incident.monitor_name || `#${incident.monitor_id}` }} ↗
          </router-link>

          <span v-if="incident.monitor?.last_status" class="monitor-pill" :class="incident.monitor.last_status === 'up' ? 'pill-up' : 'pill-down'">
            Status Live: {{ incident.monitor.last_status.toUpperCase() }}
          </span>

          <span v-if="incident.monitor?.type" class="monitor-pill">
            Tipe: {{ incident.monitor.type.toUpperCase() }}
          </span>

          <span v-if="incident.monitor?.group_name" class="monitor-pill">
            Grup: {{ incident.monitor.group_name }}
          </span>

          <span v-if="incident.monitor?.priority" class="monitor-pill">
            Prioritas: P{{ incident.monitor.priority }}
          </span>

          <span v-if="incident.monitor?.interval_seconds" class="monitor-pill">
            Interval Cek: {{ incident.monitor.interval_seconds }}s
          </span>

          <span v-if="incident.monitor?.target" class="monitor-target">
            Target: {{ incident.monitor.target }}
            <button class="copy-inline-btn" @click="copyText(incident.monitor.target, 'target')" title="Salin target">
              {{ copiedKey === 'target' ? '✓' : '📋' }}
            </button>
          </span>

          <a
            v-if="isHttpTarget(incident.monitor?.target)"
            :href="incident.monitor.target"
            target="_blank"
            rel="noopener noreferrer"
            class="btn-visit-website"
            title="Buka Target Website"
          >
            🔗 Buka Website
          </a>
        </div>
      </div>

      <!-- KPI Stats Grid -->
      <div class="stats-grid">
        <div class="stat-card">
          <div class="stat-label">Waktu Mulai</div>
          <div class="stat-value">{{ formatDateTime(incident.started_at) }}</div>
          <div class="stat-sub">{{ formatRelativeTime(incident.started_at, nowMs) }}</div>
        </div>

        <div class="stat-card">
          <div class="stat-label">Waktu Selesai</div>
          <div v-if="resolvedAt" class="stat-value">{{ formatDateTime(resolvedAt) }}</div>
          <div v-else class="stat-value ongoing-text">● Masih Berlangsung</div>
          <div class="stat-sub">
            {{ resolvedAt ? formatRelativeTime(resolvedAt, nowMs) : 'Menunggu pemulihan layanan' }}
          </div>
        </div>

        <div class="stat-card">
          <div class="stat-label">Total Durasi Downtime</div>
          <div class="stat-value">{{ getIncidentDuration(incident, nowMs) }}</div>
          <div class="stat-sub">{{ resolvedAt ? 'Total waktu gangguan' : 'Dihitung real-time' }}</div>
        </div>

        <div class="stat-card">
          <div class="stat-label">Respons Penanganan (MTTA)</div>
          <div class="stat-value">{{ ackDelayText }}</div>
          <div class="stat-sub">
            <template v-if="incident.acknowledged_at">
              Oleh {{ incident.acknowledged_by || 'System' }} • {{ formatDateTime(incident.acknowledged_at) }}
            </template>
            <template v-else>Belum ditandai ditangani</template>
          </div>
        </div>

        <div class="stat-card">
          <div class="stat-label">Pengecekan Selama Insiden</div>
          <div class="stat-value">
            <template v-if="incident.check_stats">
              {{ incident.check_stats.down_checks }} gagal / {{ incident.check_stats.total_checks }} cek
            </template>
            <template v-else>-</template>
          </div>
          <div class="stat-sub">
            <template v-if="incident.check_stats?.avg_latency_ms !== null && incident.check_stats?.avg_latency_ms !== undefined">
              Rata-rata latency: {{ incident.check_stats.avg_latency_ms }} ms
            </template>
            <template v-else>Tidak ada data latency</template>
          </div>
        </div>

        <div class="stat-card">
          <div class="stat-label">Kegagalan &amp; Aktivitas</div>
          <div class="stat-value">{{ incident.failure_count ?? incident.monitor?.consecutive_failures ?? 0 }}x gagal beruntun</div>
          <div class="stat-sub">
            {{ incident.alert_log?.length || 0 }} log aktivitas
            <span v-if="lastCheckedAt"> • Cek terakhir {{ formatRelativeTime(lastCheckedAt, nowMs) }}</span>
          </div>
        </div>
      </div>

      <!-- Diagnostic Details & HTTP Status Summary -->
      <div class="section-block">
        <h2>Ringkasan Masalah &amp; Diagnostik</h2>

        <div class="diagnostic-grid">
          <div class="diag-box diag-description">
            <div class="diag-box-header">
              <h3>Deskripsi Insiden</h3>
            </div>
            <p class="diag-text">
              {{ incident.description || 'Tidak ada deskripsi insiden yang tercatat.' }}
            </p>
          </div>

          <div class="diag-box diag-error">
            <div class="diag-box-header">
              <h3>Pesan Error Terakhir</h3>
              <button
                v-if="effectiveErrorMessage"
                class="copy-btn"
                @click="copyText(effectiveErrorMessage, 'error')"
              >
                {{ copiedKey === 'error' ? '✓ Tersalin' : '📋 Salin Error' }}
              </button>
            </div>
            <pre>{{ effectiveErrorMessage || 'Tidak ada pesan error aktif pada monitor saat ini.' }}</pre>
          </div>
        </div>

        <!-- Check Stats Breakdown -->
        <div v-if="incident.check_stats && incident.check_stats.total_checks > 0" class="http-summary-bar">
          <span class="http-summary-title">Distribusi Status Cek:</span>
          <span class="http-chip chip-down">DOWN: {{ incident.check_stats.down_checks }}</span>
          <span class="http-chip chip-up">UP: {{ incident.check_stats.up_checks }}</span>
          <span
            v-for="(count, code) in incident.check_stats.http_statuses"
            :key="code"
            class="http-chip chip-code"
          >
            HTTP {{ code }}: {{ count }}x
          </span>
          <span v-if="incident.check_stats.max_latency_ms !== null" class="http-chip chip-latency">
            Max Latency: {{ incident.check_stats.max_latency_ms }} ms
          </span>
        </div>
      </div>

      <!-- Timeline -->
      <div class="section-block">
        <h2>Timeline Kejadian</h2>
        <div class="timeline">
          <div class="timeline-item">
            <div class="timeline-badge timeline-start">⚠</div>
            <div class="timeline-content">
              <div class="timeline-time">{{ formatDateTime(incident.started_at) }}</div>
              <div class="timeline-text">
                <strong>Insiden Dimulai</strong>
                <p>{{ incident.description || 'Layanan terdeteksi mengalami gangguan (DOWN).' }}</p>
              </div>
            </div>
          </div>

          <div v-if="incident.acknowledged_at" class="timeline-item">
            <div class="timeline-badge timeline-acknowledged">👁</div>
            <div class="timeline-content">
              <div class="timeline-time">{{ formatDateTime(incident.acknowledged_at) }}</div>
              <div class="timeline-text">
                <strong>Ditangani / Diinvestigasi</strong>
                <p>
                  Insiden mulai ditangani
                  <span v-if="incident.acknowledged_by">oleh <strong>{{ incident.acknowledged_by }}</strong></span>
                  <span v-if="ackDelayText !== '-'"> (respons {{ ackDelayText }} sejak insiden dimulai)</span>.
                </p>
              </div>
            </div>
          </div>

          <div v-if="resolvedAt" class="timeline-item">
            <div class="timeline-badge timeline-resolved">✓</div>
            <div class="timeline-content">
              <div class="timeline-time">{{ formatDateTime(resolvedAt) }}</div>
              <div class="timeline-text">
                <strong>Insiden Selesai</strong>
                <p>
                  Layanan kembali normal setelah total downtime <strong>{{ getIncidentDuration(incident, nowMs) }}</strong>.
                </p>
              </div>
            </div>
          </div>

          <div v-else class="timeline-item">
            <div class="timeline-badge timeline-ongoing">⏳</div>
            <div class="timeline-content">
              <div class="timeline-time">Saat ini ({{ formatRelativeTime(incident.started_at, nowMs) }})</div>
              <div class="timeline-text">
                <strong>Menunggu Pemulihan</strong>
                <p>Monitor terus melakukan pengecekan setiap {{ incident.monitor?.interval_seconds || '-' }} detik.</p>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Checks During Incident -->
      <div class="section-block">
        <div class="section-header-inline">
          <h2>Riwayat Pengecekan Selama Insiden</h2>
          <span class="section-badge" v-if="incident.checks_during_incident?.length">
            {{ incident.checks_during_incident.length }} cek terbaru
          </span>
        </div>

        <div v-if="incident.checks_during_incident && incident.checks_during_incident.length" class="checks-table-wrap">
          <table class="checks-table">
            <thead>
              <tr>
                <th>Waktu Cek</th>
                <th>Status</th>
                <th>HTTP Code</th>
                <th>Latency</th>
                <th>Ukuran Respon</th>
                <th>Pesan Error</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="chk in incident.checks_during_incident" :key="chk.id">
                <td class="mono">{{ formatDateTime(chk.checked_at) }}</td>
                <td>
                  <span class="check-status-pill" :class="chk.status === 'up' ? 'chk-up' : 'chk-down'">
                    {{ (chk.status || 'unknown').toUpperCase() }}
                  </span>
                </td>
                <td class="mono">{{ chk.http_status || '-' }}</td>
                <td class="mono">{{ chk.latency_ms !== null && chk.latency_ms !== undefined ? `${chk.latency_ms} ms` : '-' }}</td>
                <td class="mono">{{ formatBytes(chk.response_size) }}</td>
                <td class="error-cell">{{ chk.error_message || '-' }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <div v-else class="empty-muted">
          Belum ada data hasil pengecekan pada rentang waktu insiden ini.
        </div>
      </div>

      <!-- Alert Log & Investigation Notes -->
      <div class="section-block">
        <div class="section-header-inline">
          <h2>Log Aktivitas &amp; Catatan Penanganan</h2>
          <span class="section-badge">{{ sortedAlertLogs.length }} entri</span>
        </div>

        <!-- Inline Add Note Form -->
        <div class="add-note-card">
          <label class="note-form-label" for="incident-note-input">Tambah Catatan Investigasi</label>
          <div class="note-form-row">
            <textarea
              id="incident-note-input"
              v-model="noteContent"
              rows="2"
              class="note-textarea"
              placeholder="Catat hasil pengecekan server, root cause sementara, atau langkah mitigasi yang dilakukan..."
            ></textarea>
            <button
              class="btn btn-primary"
              :disabled="noteLoading || !noteContent.trim()"
              @click="submitNote"
            >
              {{ noteLoading ? 'Menyimpan...' : '+ Simpan Catatan' }}
            </button>
          </div>
        </div>

        <div v-if="sortedAlertLogs.length" class="alert-log">
          <div v-for="(log, index) in sortedAlertLogs" :key="index" class="log-entry">
            <div class="log-entry-top">
              <div class="log-type-group">
                <span class="log-type-badge" :class="`log-type-${log.type || 'default'}`">
                  {{ getAlertTypeLabel(log.type) }}
                </span>
                <span v-if="log.consecutive_failures > 0" class="log-failure-chip">
                  {{ log.consecutive_failures }}x gagal
                </span>
              </div>
              <div class="log-time">{{ formatDateTime(log.timestamp || log.created_at) }}</div>
            </div>

            <div class="log-message">{{ log.message || log.error || '-' }}</div>

            <!-- Metadata details -->
            <div v-if="formatLogMetadata(log.metadata).length" class="log-metadata-list">
              <div v-for="(item, mIdx) in formatLogMetadata(log.metadata)" :key="mIdx" class="log-meta-item">
                <span class="meta-key">{{ item.label }}:</span>
                <span class="meta-val">{{ item.value }}</span>
              </div>
            </div>
          </div>
        </div>
        <div v-else class="empty-muted">
          Belum ada log alert atau catatan penanganan untuk insiden ini.
        </div>
      </div>

      <!-- Related Incidents on Same Monitor -->
      <div v-if="incident.related_incidents && incident.related_incidents.length" class="section-block">
        <div class="section-header-inline">
          <h2>Riwayat Insiden Lain pada Monitor Ini</h2>
          <span class="section-badge">{{ incident.related_incidents.length }} terbaru</span>
        </div>

        <div class="related-list">
          <router-link
            v-for="rel in incident.related_incidents"
            :key="rel.id"
            :to="`/incidents/${rel.id}`"
            class="related-item"
          >
            <div class="related-left">
              <span class="related-id">#{{ rel.id }}</span>
              <span class="status-badge-sm" :class="`status-${rel.status || 'open'}`">
                {{ getStatusLabel(rel.status || 'open') }}
              </span>
              <span class="related-desc">{{ rel.description || 'Gangguan layanan' }}</span>
            </div>
            <div class="related-right">
              <span>{{ formatDateTime(rel.started_at) }}</span>
              <span class="related-dur">⏱ {{ formatDurationSeconds(rel.duration_seconds) }}</span>
            </div>
          </router-link>
        </div>
      </div>

      <!-- Actions -->
      <div class="section-block actions-section">
        <h2>Aksi Penanganan</h2>
        <div class="action-buttons">
          <button
            v-if="incident.status !== 'pending' && incident.status !== 'resolved'"
            class="btn btn-warning"
            @click="openActionModal('pending')"
          >
            Tandai Ditangani (Pending)
          </button>

          <button
            v-if="incident.status !== 'resolved'"
            class="btn btn-success"
            @click="openActionModal('resolved')"
          >
            Tandai Selesai (Resolved)
          </button>

          <button
            v-if="incident.status === 'resolved'"
            class="btn btn-secondary"
            @click="openActionModal('reopen')"
          >
            Buka Kembali Insiden
          </button>

          <button
            class="btn btn-danger"
            @click="deleteIncident"
          >
            Hapus Insiden
          </button>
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
          <label class="form-label">
            {{ actionType === 'reopen' ? 'Alasan membuka kembali (opsional)' : 'Catatan penanganan / penyelesaian (opsional)' }}
          </label>
          <textarea
            v-model="actionNote"
            rows="4"
            class="form-control"
            placeholder="Tambahkan catatan investigasi, akar masalah, atau langkah perbaikan..."
          ></textarea>
        </div>
        <div class="modal-footer">
          <button class="btn btn-secondary" @click="showActionModal = false">Batal</button>
          <button class="btn btn-primary" :disabled="actionLoading" @click="confirmAction">
            {{ actionLoading ? 'Memproses...' : 'Simpan Status' }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, onUnmounted, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import api from '../services/api'
import {
  formatDurationSeconds,
  getIncidentDuration,
  formatDateTime,
  formatRelativeTime,
  getStatusLabel,
  getAlertStatusLabel,
  getAlertTypeLabel
} from '../utils/incidentHelpers'

const route = useRoute()
const router = useRouter()

const incident = ref(null)
const loading = ref(true)
const error = ref(null)
const nowMs = ref(Date.now())
const copiedKey = ref('')

// Note form state
const noteContent = ref('')
const noteLoading = ref(false)

// Action modal state
const showActionModal = ref(false)
const actionType = ref('')
const actionNote = ref('')
const actionLoading = ref(false)

let tickerId = null

const resolvedAt = computed(() => {
  return incident.value?.resolved_at || incident.value?.ended_at || null
})

const lastCheckedAt = computed(() => {
  return incident.value?.last_check_at || incident.value?.monitor?.last_checked_at || null
})

const effectiveErrorMessage = computed(() => {
  return (
    incident.value?.error_message ||
    incident.value?.monitor?.error_message ||
    incident.value?.monitor?.last_error ||
    ''
  )
})

const ackDelayText = computed(() => {
  if (!incident.value?.acknowledged_at || !incident.value?.started_at) return '-'
  const start = new Date(incident.value.started_at).getTime()
  const ack = new Date(incident.value.acknowledged_at).getTime()
  if (Number.isNaN(start) || Number.isNaN(ack)) return '-'
  return formatDurationSeconds(Math.max(0, Math.floor((ack - start) / 1000)))
})

const sortedAlertLogs = computed(() => {
  const logs = incident.value?.alert_log || []
  if (!Array.isArray(logs)) return []
  return [...logs].reverse()
})

const actionModalTitle = computed(() => {
  if (actionType.value === 'pending') return 'Tandai: Sedang Ditangani'
  if (actionType.value === 'resolved') return 'Tandai: Insiden Selesai'
  return 'Buka Kembali Insiden'
})

onMounted(async () => {
  await fetchIncident()
  tickerId = setInterval(() => {
    nowMs.value = Date.now()
  }, 10000)
})

onUnmounted(() => {
  if (tickerId) clearInterval(tickerId)
})

watch(() => route.params.id, async (newId, oldId) => {
  if (newId && newId !== oldId) {
    await fetchIncident()
  }
})

async function fetchIncident() {
  loading.value = true
  error.value = null

  try {
    const response = await api.incidents.getById(route.params.id)
    if (response.data && response.data.success) {
      incident.value = response.data.data
    } else {
      error.value = 'Insiden tidak ditemukan.'
    }
  } catch (err) {
    console.error('Failed to load incident:', err)
    error.value = err.response?.data?.message || 'Gagal memuat detail insiden.'
  } finally {
    loading.value = false
  }
}

function openActionModal(type) {
  actionType.value = type
  actionNote.value = ''
  showActionModal.value = true
}

async function confirmAction() {
  if (!incident.value || !actionType.value) return
  actionLoading.value = true

  try {
    let response
    if (actionType.value === 'pending') {
      response = await api.incidents.acknowledge(incident.value.id, {
        note: actionNote.value || 'Mulai ditangani oleh operator'
      })
    } else if (actionType.value === 'resolved') {
      response = await api.incidents.resolve(incident.value.id, {
        note: actionNote.value || 'Ditandai selesai dari halaman detail'
      })
    } else if (actionType.value === 'reopen') {
      response = await api.incidents.reopen(incident.value.id, {
        reason: actionNote.value || 'Dibuka kembali dari halaman detail'
      })
    }

    if (response?.data?.success) {
      showActionModal.value = false
      await fetchIncident()
    } else {
      alert(response?.data?.message || 'Gagal memperbarui status insiden')
    }
  } catch (err) {
    alert('Gagal memperbarui status insiden: ' + (err.response?.data?.message || err.message))
  } finally {
    actionLoading.value = false
  }
}

async function submitNote() {
  const content = noteContent.value.trim()
  if (!content || !incident.value) return
  noteLoading.value = true

  try {
    const response = await api.incidents.addNote(incident.value.id, { content })
    if (response?.data?.success) {
      noteContent.value = ''
      await fetchIncident()
    } else {
      alert(response?.data?.message || 'Gagal menambahkan catatan')
    }
  } catch (err) {
    alert('Gagal menambahkan catatan: ' + (err.response?.data?.message || err.message))
  } finally {
    noteLoading.value = false
  }
}

async function deleteIncident() {
  if (!confirm('Apakah Anda yakin ingin menghapus insiden ini? Tindakan ini tidak dapat dibatalkan.')) return

  try {
    await api.incidents.delete(incident.value.id)
    router.push('/incidents')
  } catch (err) {
    alert('Gagal menghapus insiden: ' + (err.response?.data?.message || err.message))
  }
}

function isHttpTarget(target) {
  return typeof target === 'string' && (target.startsWith('http://') || target.startsWith('https://'))
}

function formatBytes(bytes) {
  if (bytes === null || bytes === undefined) return '-'
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1048576) return `${(bytes / 1024).toFixed(1)} KB`
  return `${(bytes / 1048576).toFixed(2)} MB`
}

async function copyText(text, key) {
  try {
    await navigator.clipboard.writeText(String(text))
    copiedKey.value = key
    setTimeout(() => {
      if (copiedKey.value === key) copiedKey.value = ''
    }, 1800)
  } catch (e) {
    console.warn('Clipboard copy failed:', e)
  }
}

function formatLogMetadata(metadata) {
  if (!metadata || typeof metadata !== 'object') return []

  const labelMap = {
    acknowledged_by: 'Ditangani Oleh',
    solved_by: 'Diselesaikan Oleh',
    reopened_by: 'Dibuka Kembali Oleh',
    added_by: 'Ditambahkan Oleh',
    note: 'Catatan',
    resolution_note: 'Catatan Penyelesaian',
    note_content: 'Isi Catatan',
    reason: 'Alasan',
    resolution_method: 'Metode Penyelesaian',
    duration_seconds: 'Durasi',
    estimated_downtime_minutes: 'Estimasi Downtime',
    consecutive_failures: 'Gagal Beruntun',
    final_status: 'Status Akhir'
  }

  const skipKeys = new Set(['acknowledged_at', 'solved_at', 'reopened_at', 'added_at'])
  const items = []

  for (const [key, val] of Object.entries(metadata)) {
    if (skipKeys.has(key) || val === null || val === undefined || val === '') continue
    let displayVal = val
    if (key === 'duration_seconds') {
      displayVal = formatDurationSeconds(val)
    } else if (key === 'estimated_downtime_minutes') {
      displayVal = `${val} menit`
    } else if (typeof val === 'object') {
      displayVal = JSON.stringify(val)
    }

    items.push({
      label: labelMap[key] || key.replace(/_/g, ' '),
      value: String(displayVal)
    })
  }

  return items
}
</script>

<style scoped>
.incident-detail {
  max-width: 1240px;
  margin: 0 auto;
  padding: 24px 20px;
}

.loading-box {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 12px;
  padding: 72px 20px;
  background: var(--color-surface, #ffffff);
  border-radius: 16px;
  color: #667eea;
  font-weight: 600;
  box-shadow: var(--shadow-1, 0 6px 18px rgba(15, 23, 42, 0.06));
}

.spinner {
  width: 34px;
  height: 34px;
  border: 3px solid #e5e7eb;
  border-top-color: #667eea;
  border-radius: 50%;
  animation: spin 0.8s linear infinite;
}

@keyframes spin {
  to { transform: rotate(360deg); }
}

.error-view {
  text-align: center;
  padding: 60px 32px;
  background: var(--color-surface, #ffffff);
  border-radius: 16px;
  box-shadow: var(--shadow-1, 0 6px 18px rgba(15, 23, 42, 0.06));
}

.error-view h2 { color: #e53935; margin-bottom: 12px; }
.error-view p { color: #6b7280; margin-bottom: 20px; }

.incident-content {
  background: var(--color-surface, #ffffff);
  border-radius: 16px;
  box-shadow: var(--shadow-2, 0 18px 50px rgba(15, 23, 42, 0.08));
  overflow: hidden;
  border: 1px solid #e6e8f0;
}

/* Header: matches Dashboard & global indigo-purple brand gradient */
.incident-header {
  padding: 28px 32px;
  background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
  color: #ffffff;
}

.header-top {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
  margin-bottom: 18px;
}

.back-link {
  color: #ffffff;
  text-decoration: none;
  font-weight: 600;
  font-size: 13.5px;
  padding: 8px 15px;
  background: rgba(255, 255, 255, 0.2);
  border: 1px solid rgba(255, 255, 255, 0.25);
  border-radius: 8px;
  backdrop-filter: blur(10px);
  transition: all 0.2s ease;
}

.back-link:hover {
  background: rgba(255, 255, 255, 0.3);
  transform: translateX(-3px);
}

.header-badges {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.alert-badge {
  padding: 7px 13px;
  border-radius: 20px;
  font-size: 12px;
  font-weight: 600;
  background: rgba(255, 255, 255, 0.2);
  border: 1px solid rgba(255, 255, 255, 0.25);
  backdrop-filter: blur(10px);
  color: #ffffff;
}

.status-badge {
  padding: 7px 18px;
  border-radius: 20px;
  font-size: 12px;
  font-weight: 800;
  letter-spacing: 0.7px;
  text-transform: uppercase;
  color: #ffffff;
  box-shadow: 0 3px 10px rgba(0, 0, 0, 0.16);
}

.status-badge.status-open {
  background: linear-gradient(135deg, #ff6b6b 0%, #ee5a6f 100%);
}
.status-badge.status-pending,
.status-badge.status-investigating {
  background: linear-gradient(135deg, #ffa726 0%, #fb8c00 100%);
}
.status-badge.status-resolved {
  background: linear-gradient(135deg, #00b894 0%, #00a085 100%);
}

.header-title-row {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 16px;
  margin-bottom: 18px;
}

.incident-header h1 {
  margin: 0 0 6px 0;
  font-size: 27px;
  font-weight: 800;
  color: #ffffff;
  text-shadow: 0 2px 4px rgba(0, 0, 0, 0.16);
}

.header-summary-text {
  margin: 0;
  font-size: 13.5px;
  color: rgba(255, 255, 255, 0.92);
}

.btn-refresh-header {
  padding: 8px 14px;
  border: 1px solid rgba(255, 255, 255, 0.3);
  background: rgba(255, 255, 255, 0.18);
  color: #ffffff;
  border-radius: 8px;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
  backdrop-filter: blur(10px);
  flex-shrink: 0;
  transition: all 0.2s ease;
}

.btn-refresh-header:hover {
  background: rgba(255, 255, 255, 0.28);
}

.monitor-info {
  display: flex;
  gap: 10px;
  flex-wrap: wrap;
  align-items: center;
  font-size: 13px;
}

.monitor-link {
  color: #ffffff;
  text-decoration: none;
  font-weight: 600;
  padding: 6px 12px;
  background: rgba(255, 255, 255, 0.2);
  border-radius: 8px;
  backdrop-filter: blur(10px);
  transition: all 0.2s ease;
}

.monitor-link:hover {
  background: rgba(255, 255, 255, 0.3);
}

.monitor-pill,
.monitor-target {
  padding: 6px 11px;
  background: rgba(255, 255, 255, 0.16);
  border-radius: 8px;
  font-size: 12.5px;
  font-weight: 600;
  backdrop-filter: blur(10px);
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.monitor-target {
  font-family: 'Courier New', monospace;
}

.pill-up { background: rgba(0, 184, 148, 0.45); }
.pill-down { background: rgba(239, 83, 80, 0.45); }

.copy-inline-btn {
  border: none;
  background: rgba(255, 255, 255, 0.22);
  color: #ffffff;
  border-radius: 4px;
  padding: 2px 6px;
  font-size: 11px;
  cursor: pointer;
}

.btn-visit-website {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 6px 13px;
  background: rgba(255, 255, 255, 0.25);
  color: #ffffff;
  text-decoration: none;
  border-radius: 8px;
  font-weight: 600;
  backdrop-filter: blur(10px);
  transition: all 0.2s ease;
}

.btn-visit-website:hover {
  background: rgba(255, 255, 255, 0.35);
  transform: translateY(-1px);
}

/* Stats Grid */
.stats-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 16px;
  padding: 26px 32px;
  background: linear-gradient(135deg, #f8f9ff 0%, #f0f3ff 100%);
  border-bottom: 1px solid #e6e8f0;
}

.stat-card {
  background: var(--color-surface, #ffffff);
  padding: 18px 20px;
  border-radius: 12px;
  border: 1px solid #e6e8f0;
  box-shadow: 0 4px 12px rgba(15, 23, 42, 0.05);
  transition: transform 0.2s ease, box-shadow 0.2s ease;
}

.stat-card:hover {
  transform: translateY(-2px);
  box-shadow: 0 8px 20px rgba(102, 126, 234, 0.12);
}

.stat-label {
  font-size: 11px;
  color: #6b7280;
  text-transform: uppercase;
  letter-spacing: 0.7px;
  font-weight: 700;
  margin-bottom: 6px;
}

.stat-value {
  font-size: 18px;
  font-weight: 800;
  color: var(--color-text, #0f172a);
  line-height: 1.3;
}

.stat-value.ongoing-text {
  color: #e53935;
}

.stat-sub {
  font-size: 12px;
  color: #6b7280;
  margin-top: 5px;
}

/* Section Blocks */
.section-block {
  padding: 28px 32px;
  border-bottom: 1px solid #eef0f6;
}

.section-block:last-child {
  border-bottom: none;
}

.section-block h2 {
  margin: 0 0 18px 0;
  color: var(--color-text, #0f172a);
  font-size: 19px;
  font-weight: 700;
  padding-bottom: 8px;
  border-bottom: 3px solid #667eea;
  display: inline-block;
}

.section-header-inline {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  margin-bottom: 16px;
}

.section-header-inline h2 {
  margin-bottom: 0;
}

.section-badge {
  font-size: 12px;
  font-weight: 700;
  color: #667eea;
  background: #eef2ff;
  padding: 4px 11px;
  border-radius: 20px;
}

/* Diagnostics */
.diagnostic-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px;
}

.diag-box {
  border-radius: 12px;
  padding: 18px;
  border: 1px solid #e6e8f0;
}

.diag-description {
  background: #f8f9ff;
  border-left: 4px solid #667eea;
}

.diag-error {
  background: linear-gradient(135deg, #fff5f5 0%, #ffeaea 100%);
  border-left: 4px solid #ef5350;
}

.diag-box-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 10px;
}

.diag-box h3 {
  margin: 0;
  font-size: 14px;
  font-weight: 700;
  color: #1f2937;
}

.diag-error h3 {
  color: #c62828;
}

.diag-text {
  margin: 0;
  font-size: 14px;
  line-height: 1.6;
  color: #374151;
  white-space: pre-wrap;
}

.diag-error pre {
  margin: 0;
  white-space: pre-wrap;
  word-break: break-word;
  font-family: 'Courier New', monospace;
  font-size: 13px;
  color: #c62828;
  background: rgba(255, 255, 255, 0.78);
  padding: 12px;
  border-radius: 8px;
  line-height: 1.5;
}

.copy-btn {
  padding: 4px 10px;
  font-size: 11.5px;
  font-weight: 600;
  border: 1px solid #fecaca;
  background: #ffffff;
  color: #c62828;
  border-radius: 6px;
  cursor: pointer;
}

.http-summary-bar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 14px;
  padding: 12px 14px;
  background: #f8f9ff;
  border-radius: 10px;
  border: 1px solid #e6e8f0;
}

.http-summary-title {
  font-size: 12.5px;
  font-weight: 700;
  color: #4b5563;
  margin-right: 4px;
}

.http-chip {
  font-size: 12px;
  font-weight: 700;
  padding: 4px 10px;
  border-radius: 6px;
}

.chip-down { background: #fee2e2; color: #c62828; }
.chip-up { background: #e8f5e9; color: #2e7d32; }
.chip-code { background: #e0f2fe; color: #0369a1; }
.chip-latency { background: #eef2ff; color: #5b21b6; }

/* Timeline */
.timeline {
  position: relative;
  padding-left: 48px;
}

.timeline::before {
  content: '';
  position: absolute;
  left: 19px;
  top: 0;
  bottom: 0;
  width: 3px;
  background: linear-gradient(180deg, #667eea 0%, #764ba2 100%);
  border-radius: 2px;
}

.timeline-item {
  position: relative;
  padding-bottom: 20px;
}

.timeline-item:last-child {
  padding-bottom: 0;
}

.timeline-badge {
  position: absolute;
  left: -48px;
  width: 38px;
  height: 38px;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  color: #ffffff;
  font-size: 16px;
  font-weight: 700;
  box-shadow: 0 4px 12px rgba(0, 0, 0, 0.14);
}

.timeline-start { background: linear-gradient(135deg, #ff6b6b 0%, #ee5a6f 100%); }
.timeline-acknowledged { background: linear-gradient(135deg, #ffa726 0%, #fb8c00 100%); }
.timeline-resolved { background: linear-gradient(135deg, #00b894 0%, #00a085 100%); }
.timeline-ongoing { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); }

.timeline-content {
  background: linear-gradient(135deg, #f8f9ff 0%, #ffffff 100%);
  padding: 15px 18px;
  border-radius: 12px;
  border: 1px solid #e6e8f0;
  box-shadow: 0 2px 8px rgba(15, 23, 42, 0.04);
}

.timeline-time {
  font-size: 11.5px;
  color: #6b7280;
  font-weight: 700;
  margin-bottom: 4px;
}

.timeline-text strong {
  display: block;
  font-size: 15px;
  color: #667eea;
  margin-bottom: 4px;
}

.timeline-text p {
  margin: 0;
  font-size: 13.5px;
  color: #374151;
  line-height: 1.5;
}

/* Checks Table */
.checks-table-wrap {
  overflow-x: auto;
  border: 1px solid #e6e8f0;
  border-radius: 12px;
}

.checks-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;
}

.checks-table th {
  text-align: left;
  padding: 11px 14px;
  background: linear-gradient(135deg, #f8f9ff 0%, #f0f3ff 100%);
  color: #4b5563;
  font-size: 11.5px;
  text-transform: uppercase;
  letter-spacing: 0.4px;
  border-bottom: 1px solid #e6e8f0;
}

.checks-table td {
  padding: 10px 14px;
  border-bottom: 1px solid #eef0f6;
  color: #1f2937;
}

.checks-table tr:last-child td {
  border-bottom: none;
}

.mono {
  font-family: 'Courier New', monospace;
  font-size: 12.5px;
  white-space: nowrap;
}

.error-cell {
  color: #c62828;
  max-width: 340px;
  word-break: break-word;
}

.check-status-pill {
  padding: 3px 8px;
  border-radius: 5px;
  font-size: 11px;
  font-weight: 700;
}

.chk-up { background: #e8f5e9; color: #2e7d32; }
.chk-down { background: #fee2e2; color: #c62828; }

/* Add Note & Alert Log */
.add-note-card {
  background: #f8f9ff;
  border: 1px solid #e6e8f0;
  border-radius: 12px;
  padding: 14px 16px;
  margin-bottom: 18px;
}

.note-form-label {
  display: block;
  font-size: 13px;
  font-weight: 700;
  color: #374151;
  margin-bottom: 8px;
}

.note-form-row {
  display: flex;
  gap: 10px;
  align-items: flex-start;
}

.note-textarea {
  flex: 1;
  padding: 10px 12px;
  border: 1px solid #d1d5db;
  border-radius: 8px;
  font-size: 13.5px;
  font-family: inherit;
  resize: vertical;
  background: #ffffff;
}

.note-textarea:focus {
  outline: none;
  border-color: #667eea;
  box-shadow: 0 0 0 3px rgba(102, 126, 234, 0.14);
}

.alert-log {
  display: flex;
  flex-direction: column;
  gap: 12px;
  max-height: 460px;
  overflow-y: auto;
}

.log-entry {
  padding: 14px 16px;
  background: #f8f9ff;
  border-radius: 10px;
  border: 1px solid #e6e8f0;
  border-left: 4px solid #667eea;
}

.log-entry-top {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
  margin-bottom: 6px;
}

.log-type-group {
  display: flex;
  align-items: center;
  gap: 6px;
}

.log-type-badge {
  font-size: 11.5px;
  font-weight: 700;
  padding: 3px 9px;
  border-radius: 6px;
  background: #eef2ff;
  color: #4f46e5;
}

.log-type-incident_marked_pending { background: #fff8e1; color: #e65100; }
.log-type-incident_marked_solved,
.log-type-incident_marked_resolved,
.log-type-incident_auto_resolved { background: #e8f5e9; color: #2e7d32; }
.log-type-incident_reopened,
.log-type-incident_escalated { background: #fee2e2; color: #c62828; }

.log-failure-chip {
  font-size: 11px;
  font-weight: 700;
  background: #fee2e2;
  color: #c62828;
  padding: 2px 7px;
  border-radius: 4px;
}

.log-time {
  font-size: 12px;
  color: #6b7280;
  font-weight: 600;
}

.log-message {
  font-size: 13.5px;
  color: var(--color-text, #0f172a);
  line-height: 1.5;
}

.log-metadata-list {
  margin-top: 8px;
  padding-top: 8px;
  border-top: 1px dashed #d1d5db;
  display: flex;
  flex-wrap: wrap;
  gap: 8px 16px;
}

.log-meta-item {
  font-size: 12px;
  color: #4b5563;
}

.meta-key {
  font-weight: 700;
  margin-right: 4px;
}

.empty-muted {
  color: #6b7280;
  font-size: 13.5px;
  padding: 16px;
  background: #f8f9ff;
  border-radius: 10px;
  border: 1px dashed rgba(102, 126, 234, 0.35);
}

/* Related Incidents */
.related-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.related-item {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  padding: 12px 14px;
  background: #f8f9ff;
  border: 1px solid #e6e8f0;
  border-radius: 10px;
  text-decoration: none;
  color: #1f2937;
  transition: all 0.15s ease;
}

.related-item:hover {
  background: #eef2ff;
  border-color: #667eea;
}

.related-left {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  min-width: 0;
}

.related-id {
  font-weight: 700;
  color: #667eea;
}

.status-badge-sm {
  font-size: 10.5px;
  font-weight: 700;
  padding: 2px 7px;
  border-radius: 5px;
}

.status-badge-sm.status-open { background: #fee2e2; color: #c62828; }
.status-badge-sm.status-pending,
.status-badge-sm.status-investigating { background: #fff8e1; color: #e65100; }
.status-badge-sm.status-resolved { background: #e8f5e9; color: #2e7d32; }

.related-desc {
  font-size: 13px;
  color: #374151;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  max-width: 460px;
}

.related-right {
  display: flex;
  align-items: center;
  gap: 12px;
  font-size: 12px;
  color: #6b7280;
  flex-shrink: 0;
}

.related-dur {
  font-weight: 700;
  color: #374151;
}

/* Actions & Buttons */
.action-buttons {
  display: flex;
  gap: 12px;
  flex-wrap: wrap;
}

.btn {
  padding: 10px 22px;
  border: none;
  border-radius: 10px;
  font-size: 13.5px;
  font-weight: 700;
  cursor: pointer;
  transition: all 0.2s ease;
  text-decoration: none;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  box-shadow: 0 4px 12px rgba(0, 0, 0, 0.1);
}

.btn:hover:not(:disabled) {
  transform: translateY(-2px);
  box-shadow: 0 6px 18px rgba(0, 0, 0, 0.15);
}

.btn-sm { padding: 6px 10px; font-size: 12px; }
.btn:disabled { opacity: 0.55; cursor: not-allowed; }
.btn-primary {
  background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
  color: #fff;
}
.btn-primary:hover:not(:disabled) {
  background: linear-gradient(135deg, #5568d3 0%, #6a3f8f 100%);
}
.btn-secondary {
  background: linear-gradient(135deg, #94a3b8 0%, #64748b 100%);
  color: #fff;
}
.btn-secondary:hover:not(:disabled) {
  background: linear-gradient(135deg, #64748b 0%, #475569 100%);
}
.btn-warning {
  background: linear-gradient(135deg, #ffa726 0%, #fb8c00 100%);
  color: #fff;
}
.btn-warning:hover:not(:disabled) {
  background: linear-gradient(135deg, #fb8c00 0%, #ef6c00 100%);
}
.btn-success {
  background: linear-gradient(135deg, #00b894 0%, #00a085 100%);
  color: #fff;
}
.btn-success:hover:not(:disabled) {
  background: linear-gradient(135deg, #00a085 0%, #00897b 100%);
}
.btn-danger {
  background: linear-gradient(135deg, #ef5350 0%, #e53935 100%);
  color: #fff;
}
.btn-danger:hover:not(:disabled) {
  background: linear-gradient(135deg, #e53935 0%, #c62828 100%);
}

/* Modal */
.modal-overlay {
  position: fixed;
  inset: 0;
  background: rgba(15, 23, 42, 0.55);
  backdrop-filter: blur(4px);
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 1000;
}

.modal {
  background: #ffffff;
  border-radius: 16px;
  max-width: 500px;
  width: 92%;
  box-shadow: 0 20px 45px rgba(0, 0, 0, 0.22);
  overflow: hidden;
}

.modal-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 16px 20px;
  background: linear-gradient(135deg, #f8f9ff 0%, #f0f3ff 100%);
  border-bottom: 1px solid #e6e8f0;
}

.modal-header h3 { margin: 0; font-size: 1.05rem; color: var(--color-text, #0f172a); }
.modal-body { padding: 20px; }
.form-label { display: block; margin-bottom: 6px; font-weight: 600; font-size: 13px; color: #374151; }
.form-control { width: 100%; padding: 10px 12px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 13.5px; font-family: inherit; }
.form-control:focus { outline: none; border-color: #667eea; box-shadow: 0 0 0 3px rgba(102, 126, 234, 0.14); }
.modal-footer { display: flex; justify-content: flex-end; gap: 8px; padding: 14px 20px; background: #f8fafc; border-top: 1px solid #e6e8f0; }

@media (max-width: 960px) {
  .stats-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .diagnostic-grid { grid-template-columns: 1fr; }
}

@media (max-width: 640px) {
  .incident-detail { padding: 12px; padding-top: 4.5rem; }
  .incident-header, .stats-grid, .section-block { padding: 18px; }
  .stats-grid { grid-template-columns: 1fr; }
  .note-form-row { flex-direction: column; }
  .note-form-row .btn { width: 100%; }
  .related-item { flex-direction: column; align-items: flex-start; }
  .action-buttons { flex-direction: column; }
  .action-buttons .btn { width: 100%; }
}
</style>
