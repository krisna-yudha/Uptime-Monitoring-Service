<?php

namespace App\Jobs;

use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\NotificationChannel;
use App\Models\Incident;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Exception;

class SendNotification implements ShouldQueue
{
    use Queueable;

    /**
     * The number of times the job may be attempteds.
     *
     * @var int
     */
    public $tries = 3;

    /**
     * The number of seconds to wait before retrying the job.
     *
     * @var int
     */
    public $backoff = 5;

    protected Monitor $monitor;
    protected string $type; // 'down', 'up', 'test', 'critical_down', 'validation_failed'
    protected ?Incident $incident = null;
    protected ?NotificationChannel $channel = null;
    protected ?string $customMessage = null;
    protected array $metadata = [];

    /**
     * Create a new job instance.
     */
    public function __construct(Monitor $monitor, string $type, $messageOrIncident = null, ?Incident $incident = null, array $metadata = [])
    {
        $this->monitor = $monitor;
        $this->type = $type;
        $this->metadata = $metadata;

        // Set queue to notifications
        $this->onQueue('notifications');

        // Handle different parameter combinations for backward compatibility
        if (is_string($messageOrIncident)) {
            $this->customMessage = $messageOrIncident;
            $this->incident = $incident;
        } elseif ($messageOrIncident instanceof Incident) {
            $this->incident = $messageOrIncident;
            $this->customMessage = null;
        } elseif ($messageOrIncident instanceof NotificationChannel) {
            $this->channel = $messageOrIncident;
            $this->incident = $incident;
            $this->customMessage = null;
        } else {
            $this->incident = $incident;
            $this->customMessage = null;
        }
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        if ($this->monitor->exists) {
            $this->monitor->refresh();
        }
        if ($this->incident && $this->incident->exists) {
            $this->incident->refresh();
        }

        Log::info("SendNotification job started", [
            'monitor_id' => $this->monitor->id ?? 'unknown',
            'monitor_name' => $this->monitor->name ?? 'unknown',
            'notification_type' => $this->type,
            'has_manual_channel' => $this->channel ? 'yes' : 'no',
        ]);

        // Get notification channels for this monitor
        $channels = $this->channel ? [$this->channel] : $this->getMonitorChannels();

        Log::info("Channels loaded for notification", [
            'monitor_id' => $this->monitor->id ?? 'unknown',
            'channels_count' => count($channels),
            'notification_type' => $this->type,
        ]);

        if (count($channels) === 0) {
            Log::warning("No enabled channels found - notification will not be sent", [
                'monitor_id' => $this->monitor->id ?? 'unknown',
                'monitor_name' => $this->monitor->name ?? 'unknown',
                'notification_type' => $this->type,
            ]);
            return;
        }

        foreach ($channels as $channel) {
            try {
                Log::info("Attempting to send notification to channel", [
                    'monitor_id' => $this->monitor->id ?? 'test',
                    'channel_id' => $channel->id,
                    'channel_name' => $channel->name,
                    'channel_type' => $channel->type,
                    'is_enabled' => $channel->is_enabled ?? 'unknown',
                ]);

                $this->sendToChannel($channel);

                Log::info("Notification sent successfully", [
                    'monitor_id' => $this->monitor->id ?? 'test',
                    'channel_id' => $channel->id,
                    'channel_type' => $channel->type,
                    'notification_type' => $this->type,
                ]);
            } catch (Exception $e) {
                Log::error("Failed to send notification", [
                    'monitor_id' => $this->monitor->id ?? 'test',
                    'channel_id' => $channel->id,
                    'channel_type' => $channel->type,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);

                // Re-throw exception for test notifications
                if ($this->type === 'test') {
                    throw $e;
                }
            }
        }

        // Update last notification sent timestamp (skip for test or if monitor not saved)
        if ($this->type !== 'test' && $this->monitor->exists) {
            $this->monitor->update(['last_notification_sent' => now()]);
        }
    }

    protected function getMonitorChannels(): array
    {
        $channelIds = $this->monitor->notification_channels ?? [];

        if (empty($channelIds)) {
            Log::info("No notification channels configured for monitor", [
                'monitor_id' => $this->monitor->id,
                'monitor_name' => $this->monitor->name,
            ]);
            return [];
        }

        // Get all channels (including disabled ones for logging)
        $allChannels = NotificationChannel::whereIn('id', $channelIds)->get();

        // Filter only enabled channels
        $enabledChannels = $allChannels->filter(function ($channel) {
            return $channel->is_enabled === true;
        });

        // Log disabled channels that are being skipped
        $disabledChannels = $allChannels->filter(function ($channel) {
            return $channel->is_enabled === false;
        });

        if ($disabledChannels->count() > 0) {
            foreach ($disabledChannels as $channel) {
                Log::info("Skipping disabled notification channel", [
                    'monitor_id' => $this->monitor->id,
                    'monitor_name' => $this->monitor->name,
                    'channel_id' => $channel->id,
                    'channel_name' => $channel->name,
                    'channel_type' => $channel->type,
                    'is_enabled' => $channel->is_enabled,
                    'notification_type' => $this->type,
                ]);
            }
        }

        Log::info("Notification channels loaded", [
            'monitor_id' => $this->monitor->id,
            'monitor_name' => $this->monitor->name,
            'total_configured' => count($channelIds),
            'total_found' => $allChannels->count(),
            'enabled_count' => $enabledChannels->count(),
            'disabled_count' => $disabledChannels->count(),
        ]);

        return $enabledChannels->all();
    }

    protected function sendToChannel(NotificationChannel $channel): void
    {
        $message = $this->buildMessage($channel);

        switch ($channel->type) {
            case 'telegram':
                $this->sendTelegram($channel, $message);
                break;
            case 'discord':
                $this->sendDiscord($channel, $message);
                break;
            case 'slack':
                $this->sendSlack($channel, $message);
                break;
            case 'webhook':
                $this->sendWebhook($channel, $message);
                break;
            default:
                throw new Exception("Unsupported notification channel type: {$channel->type}");
        }
    }

    /**
     * Gather latest monitor check, incident context, and 24h uptime stats.
     */
    protected function collectDiagnosticContext(): array
    {
        $latestCheck = null;
        $uptime24h = null;
        $checks24hTotal = 0;
        $checks24hDown = 0;

        if ($this->monitor->exists) {
            $latestCheck = MonitorCheck::where('monitor_id', $this->monitor->id)
                ->orderBy('checked_at', 'desc')
                ->first(['id', 'status', 'latency_ms', 'http_status', 'error_message', 'response_size', 'region', 'checked_at']);

            $since24h = now()->subHours(24);
            $checks24hTotal = MonitorCheck::where('monitor_id', $this->monitor->id)
                ->where('checked_at', '>=', $since24h)
                ->count();

            if ($checks24hTotal > 0) {
                $checks24hDown = MonitorCheck::where('monitor_id', $this->monitor->id)
                    ->where('checked_at', '>=', $since24h)
                    ->where('status', 'down')
                    ->count();
                $uptime24h = round((($checks24hTotal - $checks24hDown) / $checks24hTotal) * 100, 2);
            }
        }

        $incident = $this->incident;
        if (!$incident && $this->monitor->exists && in_array($this->type, ['down', 'critical_down'])) {
            $incident = Incident::where('monitor_id', $this->monitor->id)
                ->where('resolved', false)
                ->latest('started_at')
                ->first();
        }

        $errorMessage = $latestCheck?->error_message
            ?? $this->monitor->error_message
            ?? $this->monitor->last_error
            ?? $incident?->description;

        $httpStatus = $latestCheck?->http_status;
        $latencyMs = $latestCheck?->latency_ms;
        $consecutiveFailures = (int) ($this->monitor->consecutive_failures ?? 0);

        $startedAt = $incident?->started_at
            ? Carbon::parse($incident->started_at)
            : ($this->monitor->last_error_at ? Carbon::parse($this->monitor->last_error_at) : now());

        $endedAt = $incident?->ended_at ? Carbon::parse($incident->ended_at) : now();
        $durationSeconds = max(0, $endedAt->diffInSeconds($startedAt));

        return [
            'latest_check' => $latestCheck,
            'incident' => $incident,
            'error_message' => $errorMessage,
            'http_status' => $httpStatus,
            'http_status_text' => $this->describeHttpStatus($httpStatus),
            'latency_ms' => $latencyMs,
            'response_size' => $latestCheck?->response_size,
            'checked_at' => $latestCheck?->checked_at ? Carbon::parse($latestCheck->checked_at) : now(),
            'consecutive_failures' => $consecutiveFailures,
            'started_at' => $startedAt,
            'ended_at' => $endedAt,
            'duration_seconds' => $durationSeconds,
            'duration_human' => $this->formatDuration($durationSeconds),
            'uptime_24h' => $uptime24h,
            'checks_24h_total' => $checks24hTotal,
            'checks_24h_down' => $checks24hDown,
            'frontend_url' => $this->resolveFrontendUrl(),
        ];
    }

    protected function buildMessage(?NotificationChannel $channel = null): array
    {
        $ctx = $this->collectDiagnosticContext();
        $incident = $ctx['incident'];

        $baseInfo = [
            'monitor_name' => $this->monitor->name,
            'group_name' => $this->monitor->group_name ?? null,
            'monitor_type' => $this->monitor->type,
            'target' => $this->monitor->target,
            'priority' => $this->monitor->priority ?? null,
            'http_status' => $ctx['http_status'],
            'latency_ms' => $ctx['latency_ms'],
            'error_message' => $ctx['error_message'],
            'consecutive_failures' => $ctx['consecutive_failures'],
            'uptime_24h' => $ctx['uptime_24h'],
            'incident_id' => $incident?->id,
            'timestamp' => now()->toISOString(),
        ];

        $telegramHtml = $this->buildTelegramHtml($ctx, $channel);
        $telegramKeyboard = $this->buildTelegramKeyboard($ctx);

        switch ($this->type) {
            case 'down':
                $md = "**{$this->monitor->name}** is DOWN!\n\n" .
                    ($this->monitor->group_name ? "📂 **Group:** {$this->monitor->group_name}\n" : '') .
                    "🎯 **Target:** {$this->monitor->target}\n" .
                    "🔧 **Type:** " . strtoupper((string) $this->monitor->type) . "\n" .
                    ($ctx['http_status'] ? "🌐 **HTTP Status:** {$ctx['http_status_text']}\n" : '') .
                    ($ctx['latency_ms'] !== null ? "⚡ **Latency:** {$ctx['latency_ms']} ms\n" : '') .
                    "🔁 **Consecutive Failures:** {$ctx['consecutive_failures']}x\n" .
                    "⏰ **Time:** " . now()->format('d M Y H:i:s') . " WIB\n" .
                    ($incident ? "🆔 **Incident:** #{$incident->id} (" . strtoupper($incident->status ?? 'open') . ")\n" : '') .
                    ($ctx['uptime_24h'] !== null ? "📈 **Uptime 24h:** {$ctx['uptime_24h']}%\n" : '') .
                    ($ctx['error_message'] ? "\n❗ **Error:** " . Str::limit($ctx['error_message'], 300) : '');

                return array_merge($baseInfo, [
                    'status' => '🔴 DOWN',
                    'title' => '🚨 Monitor Down Alert',
                    'message' => $md,
                    'telegram_html' => $telegramHtml,
                    'telegram_keyboard' => $telegramKeyboard,
                    'color' => '#ff4757',
                ]);

            case 'critical_down':
                $message = $this->customMessage ?: $this->buildCriticalDownMessage($ctx);

                return array_merge($baseInfo, [
                    'status' => '🚨 CRITICAL DOWN',
                    'title' => '🚨 CRITICAL SERVICE OUTAGE - IMMEDIATE ACTION REQUIRED',
                    'message' => ($this->monitor->group_name ? "📂 **Group:** {$this->monitor->group_name}\n\n" : '') . $message,
                    'telegram_html' => $telegramHtml,
                    'telegram_keyboard' => $telegramKeyboard,
                    'color' => '#ff3742',
                    'priority_level' => 'critical',
                ]);

            case 'up':
                $md = "**{$this->monitor->name}** is back UP!\n\n" .
                    ($this->monitor->group_name ? "📂 **Group:** {$this->monitor->group_name}\n" : '') .
                    "🎯 **Target:** {$this->monitor->target}\n" .
                    "🔧 **Type:** " . strtoupper((string) $this->monitor->type) . "\n" .
                    ($ctx['http_status'] ? "🌐 **HTTP Status:** {$ctx['http_status_text']}\n" : '') .
                    ($ctx['latency_ms'] !== null ? "⚡ **Latency:** {$ctx['latency_ms']} ms\n" : '') .
                    "⏰ **Recovered at:** " . $ctx['ended_at']->format('d M Y H:i:s') . " WIB\n" .
                    "⏱️ **Total Downtime:** {$ctx['duration_human']}\n" .
                    ($incident ? "🆔 **Incident:** #{$incident->id} (RESOLVED)\n" : '') .
                    ($ctx['uptime_24h'] !== null ? "📈 **Uptime 24h:** {$ctx['uptime_24h']}%\n" : '');

                return array_merge($baseInfo, [
                    'status' => '🟢 UP',
                    'title' => '✅ Monitor Recovered',
                    'message' => $md,
                    'telegram_html' => $telegramHtml,
                    'telegram_keyboard' => $telegramKeyboard,
                    'color' => '#2ed573',
                ]);

            case 'validation_failed':
                $reason = $this->customMessage ?: ($ctx['error_message'] ?: 'Monitor validation failed');
                $md = "⚠️ **Validation Failed** for **{$this->monitor->name}**\n\n" .
                    "🎯 **Target:** {$this->monitor->target}\n" .
                    "❗ **Reason:** {$reason}\n" .
                    "⏰ **Time:** " . now()->format('d M Y H:i:s') . " WIB";

                return array_merge($baseInfo, [
                    'status' => '⚠️ VALIDATION FAILED',
                    'title' => '⚠️ Monitor Validation Failed',
                    'message' => $md,
                    'telegram_html' => $telegramHtml,
                    'telegram_keyboard' => $telegramKeyboard,
                    'color' => '#ffa502',
                ]);

            case 'test':
                $md = "This is a test notification from **{$this->monitor->name}**\n\n" .
                    ($this->monitor->group_name ? "📂 **Group:** {$this->monitor->group_name}\n" : '') .
                    "🎯 **Target:** {$this->monitor->target}\n" .
                    "⏰ **Test Time:** " . now()->format('d M Y H:i:s') . " WIB\n" .
                    "✅ If you receive this, notifications are working correctly!";

                return array_merge($baseInfo, [
                    'status' => '🧪 TEST',
                    'title' => '🧪 Test Notification',
                    'message' => $md,
                    'telegram_html' => $telegramHtml,
                    'telegram_keyboard' => $telegramKeyboard,
                    'color' => '#3742fa',
                ]);

            default:
                throw new Exception("Unknown notification type: {$this->type}");
        }
    }

    /**
     * Build rich, safe HTML-formatted message for Telegram.
     */
    protected function buildTelegramHtml(array $ctx, ?NotificationChannel $channel = null): string
    {
        $e = fn (?string $val) => htmlspecialchars((string) $val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $monitorName = $e($this->monitor->name ?: 'Unknown Monitor');
        $target = $e($this->monitor->target ?: '-');
        $type = $e(strtoupper((string) ($this->monitor->type ?: 'http')));
        $group = $this->monitor->group_name ? $e($this->monitor->group_name) : null;
        $priority = $this->monitor->priority ? 'P' . $e((string) $this->monitor->priority) : null;
        $incident = $ctx['incident'];
        $incidentId = $incident?->id;
        $interval = $this->monitor->interval_seconds ? "{$this->monitor->interval_seconds}s" : '-';
        $timeout = $this->monitor->timeout_ms ? round($this->monitor->timeout_ms / 1000, 1) . 's' : '-';
        $targetDisplay = $this->monitor->port ? "{$target}:{$this->monitor->port}" : $target;

        $lines = [];

        if ($this->type === 'down') {
            $lines[] = "🚨 <b>MONITOR DOWN ALERT</b>";
            $lines[] = "━━━━━━━━━━━━━━━━━━━━━━";
            $lines[] = "🖥️ <b>Service:</b> {$monitorName}";
            if ($group) {
                $lines[] = "📂 <b>Group:</b> {$group}";
            }
            $lines[] = "🎯 <b>Target:</b> <code>{$targetDisplay}</code>";
            $lines[] = "🔧 <b>Tipe:</b> {$type}" . ($priority ? " | 🏷️ <b>Prioritas:</b> {$priority}" : "");
            $lines[] = "";
            $lines[] = "📊 <b>Detail Gangguan:</b>";
            $lines[] = "• <b>Status:</b> 🔴 DOWN ({$ctx['consecutive_failures']}x gagal beruntun)";
            if ($ctx['http_status']) {
                $lines[] = "• <b>HTTP Status:</b> <code>{$e($ctx['http_status_text'])}</code>";
            }
            if ($ctx['latency_ms'] !== null) {
                $lines[] = "• <b>Response Time:</b> {$ctx['latency_ms']} ms";
            }
            $lines[] = "• <b>Mulai Gangguan:</b> " . $ctx['started_at']->format('d M Y, H:i:s') . " WIB";
            $lines[] = "• <b>Waktu Cek:</b> " . $ctx['checked_at']->format('d M Y, H:i:s') . " WIB";
            if ($incidentId) {
                $incStatus = strtoupper((string) ($incident->status ?? 'open'));
                $lines[] = "• <b>Incident:</b> <code>#{$incidentId}</code> ({$e($incStatus)})";
            }
            if ($ctx['uptime_24h'] !== null) {
                $upChecks = $ctx['checks_24h_total'] - $ctx['checks_24h_down'];
                $lines[] = "• <b>Uptime 24 Jam:</b> {$ctx['uptime_24h']}% ({$upChecks}/{$ctx['checks_24h_total']} cek OK)";
            }
            $lines[] = "• <b>Konfigurasi Cek:</b> Interval {$interval} | Timeout {$timeout}";

            if (!empty($ctx['error_message'])) {
                $err = $e(Str::limit(trim($ctx['error_message']), 380));
                $lines[] = "";
                $lines[] = "❗ <b>Penyebab / Pesan Error:</b>";
                $lines[] = "<pre>{$err}</pre>";
            }

            $lines[] = "";
            $lines[] = "💡 <i>Gunakan</i> <code>/incidents open</code> <i>atau cek dashboard untuk tindak lanjut.</i>";
        } elseif ($this->type === 'critical_down') {
            $estMinutes = $this->calculateDowntimeDuration();
            $lines[] = "🆘 <b>CRITICAL SERVICE OUTAGE</b> 🆘";
            $lines[] = "⚠️ <i>Membutuhkan penanganan segera!</i>";
            $lines[] = "━━━━━━━━━━━━━━━━━━━━━━";
            $lines[] = "🖥️ <b>Service:</b> {$monitorName}";
            if ($group) {
                $lines[] = "📂 <b>Group:</b> {$group}";
            }
            $lines[] = "🎯 <b>Target:</b> <code>{$targetDisplay}</code>";
            $lines[] = "🔧 <b>Tipe:</b> {$type}" . ($priority ? " | 🏷️ <b>Prioritas:</b> {$priority}" : "");
            $lines[] = "";
            $lines[] = "📉 <b>Ringkasan Eskalasi:</b>";
            $lines[] = "• <b>Status:</b> 🔴 DOWN <b>{$ctx['consecutive_failures']}x berturut-turut</b>";
            $lines[] = "• <b>Durasi Berjalan:</b> {$ctx['duration_human']} (estimasi ~{$estMinutes} menit)";
            if ($ctx['http_status']) {
                $lines[] = "• <b>HTTP Status:</b> <code>{$e($ctx['http_status_text'])}</code>";
            }
            if ($ctx['latency_ms'] !== null) {
                $lines[] = "• <b>Response Time:</b> {$ctx['latency_ms']} ms";
            }
            $lines[] = "• <b>Mulai Gangguan:</b> " . $ctx['started_at']->format('d M Y, H:i:s') . " WIB";
            $lines[] = "• <b>Alert Dibuat:</b> " . now()->format('d M Y, H:i:s') . " WIB";
            if ($incidentId) {
                $incStatus = strtoupper((string) ($incident->status ?? 'pending'));
                $lines[] = "• <b>Incident:</b> <code>#{$incidentId}</code> ({$e($incStatus)})";
            }
            if ($ctx['uptime_24h'] !== null) {
                $lines[] = "• <b>Uptime 24 Jam:</b> {$ctx['uptime_24h']}% ({$ctx['checks_24h_down']}x gagal)";
            }

            if (!empty($ctx['error_message'])) {
                $err = $e(Str::limit(trim($ctx['error_message']), 380));
                $lines[] = "";
                $lines[] = "❗ <b>Error Terakhir:</b>";
                $lines[] = "<pre>{$err}</pre>";
            }

            $lines[] = "";
            $lines[] = "🚨 <b>Tindakan:</b> Segera periksa server, log aplikasi, atau koneksi jaringan target.";
        } elseif ($this->type === 'up') {
            $lines[] = "✅ <b>MONITOR RECOVERED (UP)</b>";
            $lines[] = "━━━━━━━━━━━━━━━━━━━━━━";
            $lines[] = "🖥️ <b>Service:</b> {$monitorName}";
            if ($group) {
                $lines[] = "📂 <b>Group:</b> {$group}";
            }
            $lines[] = "🎯 <b>Target:</b> <code>{$targetDisplay}</code>";
            $lines[] = "🔧 <b>Tipe:</b> {$type}" . ($priority ? " | 🏷️ <b>Prioritas:</b> {$priority}" : "");
            $lines[] = "";
            $lines[] = "📊 <b>Ringkasan Pemulihan:</b>";
            $lines[] = "• <b>Status Saat Ini:</b> 🟢 UP";
            if ($ctx['http_status']) {
                $lines[] = "• <b>HTTP Status:</b> <code>{$e($ctx['http_status_text'])}</code>";
            }
            if ($ctx['latency_ms'] !== null) {
                $lines[] = "• <b>Response Time:</b> {$ctx['latency_ms']} ms";
            }
            $lines[] = "• <b>Mulai Gangguan:</b> " . $ctx['started_at']->format('d M Y, H:i:s') . " WIB";
            $lines[] = "• <b>Pulih Pada:</b> " . $ctx['ended_at']->format('d M Y, H:i:s') . " WIB";
            $lines[] = "• <b>Total Downtime:</b> <b>{$ctx['duration_human']}</b>";
            if ($incidentId) {
                $lines[] = "• <b>Incident:</b> <code>#{$incidentId}</code> (SELESAI)";
            }
            if ($incident && $incident->acknowledged_by) {
                $lines[] = "• <b>Ditangani Oleh:</b> {$e($incident->acknowledged_by)}";
            }
            if ($ctx['uptime_24h'] !== null) {
                $lines[] = "• <b>Uptime 24 Jam:</b> {$ctx['uptime_24h']}%";
            }

            if ($incident && !empty($incident->description)) {
                $desc = $e(Str::limit(trim($incident->description), 260));
                $lines[] = "";
                $lines[] = "📝 <b>Ringkasan Insiden Sebelumnya:</b>";
                $lines[] = "<i>{$desc}</i>";
            }
        } elseif ($this->type === 'validation_failed') {
            $reason = $e(Str::limit($this->customMessage ?: ($ctx['error_message'] ?: 'Validasi layanan gagal'), 400));
            $lines[] = "⚠️ <b>MONITOR VALIDATION FAILED</b>";
            $lines[] = "━━━━━━━━━━━━━━━━━━━━━━";
            $lines[] = "🖥️ <b>Service:</b> {$monitorName}";
            if ($group) {
                $lines[] = "📂 <b>Group:</b> {$group}";
            }
            $lines[] = "🎯 <b>Target:</b> <code>{$targetDisplay}</code>";
            $lines[] = "🔧 <b>Tipe:</b> {$type}";
            if ($incidentId) {
                $lines[] = "🆔 <b>Incident:</b> <code>#{$incidentId}</code>";
            }
            $lines[] = "⏰ <b>Waktu:</b> " . now()->format('d M Y, H:i:s') . " WIB";
            $lines[] = "";
            $lines[] = "❗ <b>Alasan:</b>";
            $lines[] = "<pre>{$reason}</pre>";
        } else {
            // Test notification
            $liveStatus = $this->monitor->last_status ? strtoupper($this->monitor->last_status) : 'UNKNOWN';
            $lines[] = "🧪 <b>TEST NOTIFICATION</b>";
            $lines[] = "━━━━━━━━━━━━━━━━━━━━━━";
            $lines[] = "🖥️ <b>Monitor:</b> {$monitorName}";
            if ($group) {
                $lines[] = "📂 <b>Group:</b> {$group}";
            }
            $lines[] = "🎯 <b>Target:</b> <code>{$targetDisplay}</code>";
            $lines[] = "🔧 <b>Tipe:</b> {$type} | 📡 <b>Status Live:</b> {$e($liveStatus)}";
            if ($channel) {
                $lines[] = "📣 <b>Channel:</b> {$e($channel->name)}";
            }
            $lines[] = "⏰ <b>Waktu Test:</b> " . now()->format('d M Y, H:i:s') . " WIB";
            $lines[] = "";
            $lines[] = "✅ Konfigurasi notifikasi Telegram berfungsi dengan baik!";
        }

        if ($ctx['frontend_url'] && $incidentId) {
            $incUrl = rtrim($ctx['frontend_url'], '/') . "/incidents/{$incidentId}";
            if ($this->isPublicHttpUrl($incUrl)) {
                $lines[] = "";
                $lines[] = "🔗 <a href=\"{$e($incUrl)}\">Buka Detail Insiden #{$incidentId}</a>";
            } else {
                $lines[] = "🔗 <b>Dashboard Insiden:</b> <code>{$e($incUrl)}</code>";
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Build optional inline keyboard buttons when public dashboard/target URLs are available.
     */
    protected function buildTelegramKeyboard(array $ctx): ?array
    {
        $buttons = [];
        $incidentId = $ctx['incident']?->id;

        if ($ctx['frontend_url'] && $incidentId) {
            $incUrl = rtrim($ctx['frontend_url'], '/') . "/incidents/{$incidentId}";
            if ($this->isPublicHttpUrl($incUrl)) {
                $buttons[] = ['text' => "🔍 Detail Insiden #{$incidentId}", 'url' => $incUrl];
            }
        }

        if ($this->monitor->target && $this->isPublicHttpUrl($this->monitor->target)) {
            $buttons[] = ['text' => '🌐 Buka Target', 'url' => $this->monitor->target];
        }

        $actionRow = [
            ['text' => '🚨 Incidents Open', 'callback_data' => 'incidents:open'],
            ['text' => '📊 Status Sistem', 'callback_data' => 'status'],
        ];

        $rows = [];
        if (!empty($buttons)) {
            $rows[] = $buttons;
        }
        $rows[] = $actionRow;

        return ['inline_keyboard' => $rows];
    }

    protected function sendTelegram(NotificationChannel $channel, array $message): void
    {
        $config = $channel->config;
        $botToken = $config['bot_token'] ?? '';
        $chatId = $config['chat_id'] ?? '';

        if (empty($botToken) || empty($chatId)) {
            throw new Exception("Telegram bot token or chat ID not configured");
        }

        $text = $message['telegram_html'] ?? htmlspecialchars((string) $message['message'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $payload = [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ];

        if (!empty($message['telegram_keyboard'])) {
            $payload['reply_markup'] = $message['telegram_keyboard'];
        }

        $response = Http::withOptions([
            'verify' => false, // Disable SSL verification for local development
        ])->timeout(30)
            ->post("https://api.telegram.org/bot{$botToken}/sendMessage", $payload);

        if (!$response->successful()) {
            throw new Exception("Telegram API error: " . $response->body());
        }
    }

    protected function sendDiscord(NotificationChannel $channel, array $message): void
    {
        $config = $channel->config;
        $webhookUrl = $config['webhook_url'] ?? '';

        if (empty($webhookUrl)) {
            throw new Exception("Discord webhook URL not configured");
        }

        $payload = [
            'embeds' => [
                [
                    'title' => $message['title'] . (isset($message['group_name']) && $message['group_name'] ? " — {$message['group_name']}" : ''),
                    'description' => $message['message'],
                    'color' => hexdec(str_replace('#', '', $message['color'])),
                    'timestamp' => $message['timestamp'],
                    'footer' => [
                        'text' => 'Uptime Monitor' . (isset($message['group_name']) && $message['group_name'] ? " • {$message['group_name']}" : ''),
                    ],
                ]
            ]
        ];

        $response = Http::withOptions([
            'verify' => false, // Disable SSL verification for local development
        ])->timeout(30)->connectTimeout(10)->post($webhookUrl, $payload);

        if (!$response->successful()) {
            $errorBody = $response->body();
            $statusCode = $response->status();
            throw new Exception("Discord webhook error (HTTP {$statusCode}): {$errorBody}");
        }
    }

    protected function sendSlack(NotificationChannel $channel, array $message): void
    {
        $config = $channel->config;
        $webhookUrl = $config['webhook_url'] ?? '';

        if (empty($webhookUrl)) {
            throw new Exception("Slack webhook URL not configured");
        }

        $payload = [
            'text' => $message['title'],
            'attachments' => [
                [
                    'color' => $message['color'],
                    'title' => $message['title'] . (isset($message['group_name']) && $message['group_name'] ? " — {$message['group_name']}" : ''),
                    'text' => $message['message'],
                    'footer' => 'Uptime Monitor' . (isset($message['group_name']) && $message['group_name'] ? " • {$message['group_name']}" : ''),
                    'ts' => now()->timestamp,
                ]
            ]
        ];

        $response = Http::withOptions([
            'verify' => false, // Disable SSL verification for local development
        ])->timeout(30)->connectTimeout(10)->post($webhookUrl, $payload);

        if (!$response->successful()) {
            throw new Exception("Slack webhook error: " . $response->body());
        }
    }

    protected function sendWebhook(NotificationChannel $channel, array $message): void
    {
        $config = $channel->config;
        $webhookUrl = $config['webhook_url'] ?? '';
        $headers = $config['headers'] ?? [];

        if (empty($webhookUrl)) {
            throw new Exception("Webhook URL not configured");
        }

        $payload = array_merge($message, [
            'monitor_id' => $this->monitor->id,
            'incident_id' => $this->incident?->id,
        ]);
        unset($payload['telegram_html'], $payload['telegram_keyboard']);

        $response = Http::withOptions([
            'verify' => false, // Disable SSL verification for local development
        ])->withHeaders($headers)
            ->timeout(30)
            ->post($webhookUrl, $payload);

        if (!$response->successful()) {
            throw new Exception("Webhook error: " . $response->body());
        }
    }

    /**
     * Build critical down message when service has failed 20 consecutive times
     */
    protected function buildCriticalDownMessage(array $ctx = []): string
    {
        $downtime = $this->calculateDowntimeDuration();
        $error = $ctx['error_message'] ?? $this->monitor->last_error ?? '-';

        return "🚨 **CRITICAL SERVICE OUTAGE ALERT** 🚨\n\n" .
            "**Service:** {$this->monitor->name}\n" .
            "**Target:** {$this->monitor->target}\n" .
            "**Status:** DOWN for {$this->monitor->consecutive_failures} consecutive checks\n" .
            "**Estimated Downtime:** ~{$downtime} minutes\n" .
            "**Last Error:** {$error}\n\n" .
            "⚠️ **IMMEDIATE ACTION REQUIRED** ⚠️\n" .
            "This service has been unresponsive for an extended period.\n" .
            "Please investigate and resolve this issue immediately.\n\n" .
            "**Incident Time:** " . now()->format('Y-m-d H:i:s T') . "\n" .
            "**Alert Generated:** " . now()->toISOString() . "\n" .
            ($this->incident ? "**Incident ID:** {$this->incident->id}" : "");
    }

    /**
     * Calculate approximate downtime duration in minutes
     */
    protected function calculateDowntimeDuration(): int
    {
        $interval = max(1, (int) ($this->monitor->interval_seconds ?? 60));
        $estimatedDowntimeSeconds = $this->monitor->consecutive_failures * $interval;
        return (int) ceil($estimatedDowntimeSeconds / 60);
    }

    protected function formatDuration(int $seconds): string
    {
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $secs = $seconds % 60;

        if ($days > 0) {
            return "{$days}h {$hours}j {$minutes}m";
        }
        if ($hours > 0) {
            return "{$hours}j {$minutes}m {$secs}d";
        }
        if ($minutes > 0) {
            return "{$minutes}m {$secs}d";
        }
        return "{$secs}d";
    }

    protected function describeHttpStatus(?int $status): string
    {
        if (!$status) {
            return '-';
        }

        $reasons = [
            200 => 'OK',
            201 => 'Created',
            204 => 'No Content',
            301 => 'Moved Permanently',
            302 => 'Found',
            400 => 'Bad Request',
            401 => 'Unauthorized',
            403 => 'Forbidden',
            404 => 'Not Found',
            408 => 'Request Timeout',
            429 => 'Too Many Requests',
            500 => 'Internal Server Error',
            502 => 'Bad Gateway',
            503 => 'Service Unavailable',
            504 => 'Gateway Timeout',
        ];

        return isset($reasons[$status]) ? "{$status} {$reasons[$status]}" : (string) $status;
    }

    protected function resolveFrontendUrl(): ?string
    {
        $frontend = env('FRONTEND_URL');
        if (!empty($frontend)) {
            return $frontend;
        }

        $appUrl = config('app.url');
        if (empty($appUrl)) {
            return null;
        }

        if (str_contains($appUrl, '://api.')) {
            return str_replace('://api.', '://app.', $appUrl);
        }

        return $appUrl;
    }

    protected function isPublicHttpUrl(?string $url): bool
    {
        if (empty($url) || !filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parsed = parse_url($url);
        $scheme = strtolower($parsed['scheme'] ?? '');
        $host = strtolower($parsed['host'] ?? '');

        if (!in_array($scheme, ['http', 'https'], true) || empty($host)) {
            return false;
        }

        return !in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    }
}
