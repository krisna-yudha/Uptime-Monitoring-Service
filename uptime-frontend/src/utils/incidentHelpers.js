/**
 * Shared formatting and display helpers for Incident views.
 */

export function formatDurationSeconds(totalSeconds) {
  if (totalSeconds === null || totalSeconds === undefined || Number.isNaN(Number(totalSeconds))) {
    return '-'
  }

  const seconds = Math.max(0, Math.floor(Number(totalSeconds)))
  const days = Math.floor(seconds / 86400)
  const hours = Math.floor((seconds % 86400) / 3600)
  const minutes = Math.floor((seconds % 3600) / 60)
  const secs = seconds % 60

  if (days > 0) {
    return `${days}h ${hours}j ${minutes}m`
  }
  if (hours > 0) {
    return `${hours}j ${minutes}m ${secs}d`
  }
  if (minutes > 0) {
    return `${minutes}m ${secs}d`
  }
  return `${secs}d`
}

export function getIncidentDurationSeconds(incident, nowMs = Date.now()) {
  if (!incident?.started_at) return 0
  const startMs = new Date(incident.started_at).getTime()
  const resolvedAt = incident.resolved_at || incident.ended_at
  const endMs = resolvedAt ? new Date(resolvedAt).getTime() : nowMs
  return Math.max(0, Math.floor((endMs - startMs) / 1000))
}

export function getIncidentDuration(incident, nowMs = Date.now()) {
  return formatDurationSeconds(getIncidentDurationSeconds(incident, nowMs))
}

export function formatDateTime(dateString) {
  if (!dateString) return '-'
  const date = new Date(dateString)
  if (Number.isNaN(date.getTime())) return '-'
  return date.toLocaleString('id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit'
  })
}

export function formatRelativeTime(dateString, nowMs = Date.now()) {
  if (!dateString) return ''
  const dateMs = new Date(dateString).getTime()
  if (Number.isNaN(dateMs)) return ''

  const diffSeconds = Math.floor((nowMs - dateMs) / 1000)
  if (diffSeconds < 0) return 'baru saja'
  if (diffSeconds < 60) return `${diffSeconds} detik lalu`
  const diffMins = Math.floor(diffSeconds / 60)
  if (diffMins < 60) return `${diffMins} menit lalu`
  const diffHours = Math.floor(diffMins / 60)
  if (diffHours < 24) return `${diffHours} jam lalu`
  const diffDays = Math.floor(diffHours / 24)
  if (diffDays < 30) return `${diffDays} hari lalu`
  const diffMonths = Math.floor(diffDays / 30)
  return `${diffMonths} bulan lalu`
}

export function getStatusLabel(status) {
  const statusLabels = {
    open: 'DOWN / OPEN',
    pending: 'DITANGANI',
    investigating: 'INVESTIGASI',
    resolved: 'SELESAI'
  }
  return statusLabels[status] || (status ? status.toUpperCase() : 'UNKNOWN')
}

export function getAlertStatusLabel(alertStatus) {
  const labels = {
    none: 'Belum Ada Alert',
    notified: 'Notifikasi Terkirim',
    critical_sent: 'Critical Alert Terkirim',
    acknowledged: 'Sudah Direspon',
    escalated: 'Dieskalasi'
  }
  return labels[alertStatus] || (alertStatus || 'Tidak Diketahui')
}

export function getAlertTypeLabel(type) {
  const labels = {
    incident_marked_pending: 'Ditandai Sedang Ditangani',
    incident_marked_solved: 'Diselesaikan Manual',
    incident_marked_resolved: 'Diselesaikan Manual',
    incident_solved: 'Insiden Selesai',
    incident_auto_resolved: 'Pulih Otomatis',
    incident_reopened: 'Dibuka Kembali',
    incident_escalated: 'Eskalasi Otomatis',
    note_added: 'Catatan Investigasi',
    alert_status_changed: 'Perubahan Status Alert',
    critical_alert_sent: 'Alert Kritis Terkirim',
    notification_sent: 'Notifikasi Terkirim'
  }
  return labels[type] || (type ? type.replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase()) : 'Aktivitas')
}

export function getIncidentLatestNote(incident) {
  if (incident?.latest_note) return incident.latest_note
  const logs = incident?.alert_log || []
  if (Array.isArray(logs) && logs.length > 0) {
    for (let i = logs.length - 1; i >= 0; i--) {
      const entry = logs[i]
      const meta = entry?.metadata || {}
      const note = meta.note || meta.resolution_note || meta.note_content || meta.reason
      if (note && note !== 'No additional notes' && note !== 'No resolution notes') {
        return note
      }
    }
    const last = logs[logs.length - 1]
    return last?.message || null
  }
  return null
}

export function getIncidentSummaryMessage(incident) {
  return incident?.description || incident?.error_message || incident?.message || 'Tidak ada pesan error tercatat'
}
